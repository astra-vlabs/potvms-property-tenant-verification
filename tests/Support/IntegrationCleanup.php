<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Crypto;
use App\Core\Database;
use App\Core\Hasher;
use PDO;

/**
 * Removes what an integration test committed to the shared test database: its accounts (and
 * their links and profiles), the deferred actions its requests queued and the mail those
 * actions queued, decoys included. Integration tests (tests/Integration) boot the real app and
 * commit, and the database is shared by every run, so a test that left rows behind would feed
 * them to every later run's worker, purge job and statistics.
 *
 * Only the test's OWN rows are touched: accounts by id; deferred actions by their decrypted
 * payload (the identifiers the test typed); mail by the outbox ids its outcome audit entries
 * name (any context key ending in 'outbox_id': the email, a holder alert, a decoy). Audit
 * entries themselves are append-only (database triggers) and stay.
 */
final class IntegrationCleanup
{
    public function __construct(private readonly PDO $pdo, private readonly Crypto $crypto, private readonly Hasher $hasher)
    {
    }

    /**
     * From the test database's configuration (config/config.php under APP_ENV=testing).
     */
    public static function fromConfig(PDO $pdo): self
    {
        $config = require __DIR__ . '/../../config/config.php';

        return new self(
            $pdo,
            Crypto::fromConfig((string) $config['app']['key'], (array) ($config['app']['previous_keys'] ?? [])),
            new Hasher((string) $config['app']['hash_pepper']),
        );
    }

    /**
     * The audit query_digest of a typed identifier (how no_match entries name what was typed).
     */
    public function identifierDigest(string $identifier): string
    {
        return $this->hasher->digest(['identifier' => Hasher::normalise($identifier, Hasher::KIND_IDENTIFIER)]);
    }

    /**
     * The outbox ids named by audit entries for $action since $since whose subject is one of
     * $subjectIds or whose query digest is one of $digests (context keys ending in 'outbox_id').
     *
     * @param list<string> $subjectIds
     * @param list<string> $digests
     * @return list<string>
     */
    public function outboxIdsNamedBy(string $action, string $since, array $subjectIds = [], array $digests = []): array
    {
        $stmt = $this->pdo->prepare('SELECT subject_id, actor_user_id, query_digest, context FROM audit_logs WHERE action = ? AND created_at >= ?');
        $stmt->execute([$action, $since]);
        $ids = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $entry) {
            $ours = in_array((string) $entry['subject_id'], $subjectIds, true)
                || in_array((string) $entry['actor_user_id'], $subjectIds, true)
                || in_array((string) $entry['query_digest'], $digests, true);
            if (!$ours) {
                continue;
            }
            foreach ((array) json_decode((string) $entry['context'], true) as $key => $value) {
                if (is_string($value) && str_ends_with((string) $key, 'outbox_id')) {
                    $ids[] = $value;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param list<string> $ids
     */
    public function deleteOutbox(array $ids): void
    {
        if ($ids !== []) {
            $this->pdo->prepare('DELETE FROM mail_outbox WHERE id IN (' . Database::placeholders($ids) . ')')->execute($ids);
        }
    }

    /**
     * Delete the deferred actions queued since $since whose payload names one of $identifiers
     * (its 'identifier' or 'email', compared normalised). Rows under another run's key are skipped.
     *
     * @param list<string> $identifiers
     */
    public function deleteDeferredActionsNaming(array $identifiers, string $since): void
    {
        $wanted = array_map(static fn (string $v): string => Hasher::normalise($v, Hasher::KIND_IDENTIFIER), $identifiers);
        $stmt = $this->pdo->prepare('SELECT id, payload_encrypted FROM deferred_actions WHERE created_at >= ?');
        $stmt->execute([$since]);
        $ids = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            try {
                $payload = json_decode($this->crypto->decrypt((string) $row['payload_encrypted']), true);
            } catch (\RuntimeException) {
                continue;
            }
            $named = is_array($payload) ? (string) ($payload['identifier'] ?? $payload['email'] ?? '') : '';
            if (in_array(Hasher::normalise($named, Hasher::KIND_IDENTIFIER), $wanted, true)) {
                $ids[] = (string) $row['id'];
            }
        }
        $this->deleteDeferredActions($ids);
    }

    /**
     * @param list<string> $ids
     */
    public function deleteDeferredActions(array $ids): void
    {
        if ($ids !== []) {
            $this->pdo->prepare('DELETE FROM deferred_actions WHERE id IN (' . Database::placeholders($ids) . ')')->execute($ids);
        }
    }

    /**
     * Delete accounts and what hangs off them (links, verification links, identity profiles).
     *
     * @param list<string> $userIds
     */
    public function deleteAccounts(array $userIds): void
    {
        foreach ($userIds as $userId) {
            foreach (
                [
                    'DELETE FROM password_resets WHERE user_id = ?',
                    'DELETE FROM email_verifications WHERE user_id = ?',
                    'DELETE FROM tenant_profiles WHERE user_id = ?',
                    'DELETE FROM users WHERE id = ?',
                ] as $sql
            ) {
                $this->pdo->prepare($sql)->execute([$userId]);
            }
        }
    }

    /**
     * The ids of the accounts signing in with these identifiers.
     *
     * @param list<string> $identifiers
     * @return list<string>
     */
    public function userIds(array $identifiers): array
    {
        if ($identifiers === []) {
            return [];
        }
        $stmt = $this->pdo->prepare('SELECT id FROM users WHERE identifier IN (' . Database::placeholders($identifiers) . ')');
        $stmt->execute($identifiers);

        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
}
