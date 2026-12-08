<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * chain_anchors (CHAIN-ARCHITECTURE.md §6, §13): one row per intended chain write about a POTVMS
 * record. PHP creates rows 'pending' (the record always saves in MySQL first) and records the tx hash
 * as 'submitted'; only the indexer moves a row to 'confirmed', 'reverted' or 'orphaned', by matching
 * the mined receipt and event; ChainSyncService sets applied_at.
 *
 * Submission contract (who sends a pending row): a Path B row is sent by the anchor-chain job only when
 * next_attempt_at is set and due (dueForSubmission). Rows the demo seed plans (bin/chain-seed-plan.php)
 * have next_attempt_at NULL: contracts/scripts/seed-demo.js sends them, and --apply records the hashes.
 * Path A rows are sent by the user's wallet, never by the system.
 */
final class ChainAnchorRepository
{
    public const STATUSES = ['pending', 'submitted', 'confirmed', 'failed', 'reverted', 'orphaned'];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Every anchor records the exact calldata it means (CHAIN-ARCHITECTURE.md §15): Path A what the page
     * renders for the wallet, Path B what PHP encodes before calling the bridge. The indexer never confirms
     * an anchor without it (calldata_missing), so a row without it is refused here, at the source.
     *
     * @param array<string, mixed> $row chain_anchors columns (id, record_type, record_id, action, record_key, …)
     */
    public function insert(array $row): void
    {
        $calldata = $row['calldata'] ?? null;
        if (!is_string($calldata) || preg_match('/^0x[0-9a-fA-F]{8}(?:[0-9a-fA-F]{2})*$/D', $calldata) !== 1) {
            throw new \InvalidArgumentException('A chain anchor must record the ABI-encoded calldata it means (0x, selector, arguments).');
        }
        $this->db->insert('chain_anchors', ['calldata' => strtolower($calldata)] + $row);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM chain_anchors WHERE id = ?', [$id]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByTxHash(string $txHash): ?array
    {
        return $this->db->fetchOne('SELECT * FROM chain_anchors WHERE tx_hash = ?', [strtolower($txHash)]);
    }

    /**
     * Every anchor of one record, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function forRecord(string $recordType, string $recordId): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM chain_anchors WHERE record_type = ? AND record_id = ? ORDER BY created_at, id',
            [$recordType, $recordId],
        );
    }

    /**
     * The newest anchor that committed content for a record (it holds the salt and the canonical JSON the
     * IntegrityChecker recomputes), excluding failed, reverted and orphaned attempts.
     *
     * @return array<string, mixed>|null
     */
    public function latestCommitment(string $recordType, string $recordId): ?array
    {
        return $this->db->fetchOne(
            'SELECT * FROM chain_anchors
              WHERE record_type = ? AND record_id = ? AND content_hash IS NOT NULL AND salt IS NOT NULL
                AND status IN (?, ?, ?)
              ORDER BY created_at DESC, id DESC
              LIMIT 1',
            [$recordType, $recordId, 'pending', 'submitted', 'confirmed'],
        );
    }

    /**
     * How many anchors were created for one chain instance (genesis hash).
     */
    public function countForGenesis(string $genesisHash): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM chain_anchors WHERE genesis_hash = ?', [strtolower($genesisHash)]);
    }

    /**
     * status => count for one chain instance.
     *
     * @return array<string, int>
     */
    public function statusCountsForGenesis(string $genesisHash): array
    {
        $rows = $this->db->fetchAll(
            'SELECT status, COUNT(*) AS n FROM chain_anchors WHERE genesis_hash = ? GROUP BY status ORDER BY status',
            [strtolower($genesisHash)],
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['status']] = (int) $row['n'];
        }

        return $out;
    }

    /**
     * status => count over every anchor.
     *
     * @return array<string, int>
     */
    public function statusCounts(): array
    {
        $out = array_fill_keys(self::STATUSES, 0);
        foreach ($this->db->fetchAll('SELECT status, COUNT(*) AS n FROM chain_anchors GROUP BY status') as $row) {
            $out[(string) $row['status']] = (int) $row['n'];
        }

        return $out;
    }

    /**
     * [action, status, count] rows for one chain instance (genesis hash), or over every anchor when null.
     *
     * @return list<array{action: string, status: string, n: int}>
     */
    public function actionStatusCounts(?string $genesisHash = null): array
    {
        $rows = $genesisHash === null
            ? $this->db->fetchAll('SELECT action, status, COUNT(*) AS n FROM chain_anchors GROUP BY action, status ORDER BY action, status')
            : $this->db->fetchAll(
                'SELECT action, status, COUNT(*) AS n FROM chain_anchors WHERE genesis_hash = ? GROUP BY action, status ORDER BY action, status',
                [strtolower($genesisHash)],
            );

        return array_map(
            static fn (array $row): array => ['action' => (string) $row['action'], 'status' => (string) $row['status'], 'n' => (int) $row['n']],
            $rows,
        );
    }

    /**
     * genesis hash ('' for anchors not tied to a chain instance yet) => status => count, so a report can
     * show what belongs to the current chain and what was left behind by earlier ones (orphaned by a reset).
     *
     * @return array<string, array<string, int>>
     */
    public function statusCountsByGenesis(): array
    {
        $out = [];
        $rows = $this->db->fetchAll(
            'SELECT genesis_hash, status, COUNT(*) AS n FROM chain_anchors GROUP BY genesis_hash, status ORDER BY genesis_hash, status',
        );
        foreach ($rows as $row) {
            $out[strtolower((string) ($row['genesis_hash'] ?? ''))][(string) $row['status']] = (int) $row['n'];
        }

        return $out;
    }

    /**
     * Path B anchors the anchor-chain job may send now: pending, scheduled (next_attempt_at set) and due.
     *
     * @return list<array<string, mixed>>
     */
    public function dueForSubmission(int $limit): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM chain_anchors
              WHERE status = ? AND signing_path = ? AND next_attempt_at IS NOT NULL AND next_attempt_at <= NOW()
              ORDER BY next_attempt_at, created_at, id
              LIMIT ?',
            ['pending', 'B', max(1, $limit)],
        );
    }

    /**
     * pending → submitted with the transaction hash. Only a row still pending changes.
     *
     * $sender is the system signer the bridge (or the seed script) reports, and fills signer_address only
     * on a Path B row that has none. A Path A row's expected sender is the acting user's bound wallet,
     * which the indexer always looks up itself: whatever a submitter claims (e.g. a browser post-back) is
     * never stored there (review F6).
     *
     * @return int affected rows (0 or 1)
     */
    public function markSubmitted(string $id, string $txHash, ?string $sender, int $chainId, string $genesisHash): int
    {
        return $this->db->run(
            'UPDATE chain_anchors
                SET status = ?, tx_hash = ?,
                    signer_address = CASE WHEN signing_path = ? THEN COALESCE(signer_address, ?) ELSE signer_address END,
                    chain_id = ?, genesis_hash = ?,
                    attempts = attempts + 1, submitted_at = NOW(), next_attempt_at = NULL, last_error = NULL
              WHERE id = ? AND status = ?',
            [
                'submitted', strtolower($txHash), 'B', $sender === null ? null : strtolower($sender), $chainId, strtolower($genesisHash),
                $id, 'pending',
            ],
        )->rowCount();
    }

    /**
     * failed | reverted → submitted, for a later attempt of the same planned step that produced a new
     * transaction (a resumed demo seed). The previous outcome is the caller's to audit. Only a row still
     * failed or reverted, of this chain instance, with another hash than $txHash, changes.
     *
     * @return int affected rows (0 or 1)
     */
    public function markResubmitted(string $id, string $txHash, ?string $sender, int $chainId, string $genesisHash): int
    {
        return $this->db->run(
            'UPDATE chain_anchors
                SET status = ?, tx_hash = ?,
                    signer_address = CASE WHEN signing_path = ? THEN COALESCE(signer_address, ?) ELSE signer_address END,
                    chain_id = ?, attempts = attempts + 1, submitted_at = NOW(), next_attempt_at = NULL, last_error = NULL,
                    block_number = NULL, block_timestamp = NULL, gas_used = NULL, event_id = NULL
              WHERE id = ? AND status IN (?, ?) AND genesis_hash = ? AND (tx_hash IS NULL OR tx_hash <> ?)',
            [
                'submitted', strtolower($txHash), 'B', $sender === null ? null : strtolower($sender), $chainId,
                $id, 'failed', 'reverted', strtolower($genesisHash), strtolower($txHash),
            ],
        )->rowCount();
    }

    /**
     * pending → failed with a fixed code or a decoded revert name (never personal data). Only a row still
     * pending changes.
     *
     * @return int affected rows (0 or 1)
     */
    public function markFailed(string $id, string $code): int
    {
        return $this->db->run(
            'UPDATE chain_anchors SET status = ?, attempts = attempts + 1, next_attempt_at = NULL, last_error = ?
              WHERE id = ? AND status = ?',
            ['failed', mb_substr($code, 0, 255), $id, 'pending'],
        )->rowCount();
    }

    // ------------------------------------------------------------------ stage 5 (CHAIN-ARCHITECTURE.md §16)

    /**
     * The anchor, locked for the rest of the transaction.
     *
     * @return array<string, mixed>|null
     */
    public function lock(string $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM chain_anchors WHERE id = ? FOR UPDATE', [$id]);
    }

    /**
     * The newest anchor of a record, optionally of one action and one acting user.
     *
     * @return array<string, mixed>|null
     */
    public function latestFor(string $recordType, string $recordId, ?string $action = null, ?string $actorUserId = null): ?array
    {
        $sql = 'SELECT * FROM chain_anchors WHERE record_type = ? AND record_id = ?';
        $params = [$recordType, $recordId];
        if ($action !== null) {
            $sql .= ' AND action = ?';
            $params[] = $action;
        }
        if ($actorUserId !== null) {
            $sql .= ' AND actor_user_id = ?';
            $params[] = $actorUserId;
        }

        // created_at has one-second resolution: within one second a superseded (failed/orphaned) row never wins.
        return $this->db->fetchOne(
            $sql . " ORDER BY created_at DESC, status IN ('failed', 'orphaned') ASC, id DESC LIMIT 1",
            $params,
        );
    }

    /**
     * The newest anchor with one of $actions for a record key (e.g. the role anchors of one address).
     *
     * @param list<string> $actions
     * @return array<string, mixed>|null
     */
    public function latestByKey(string $recordKey, array $actions): ?array
    {
        return $this->db->fetchOne(
            'SELECT * FROM chain_anchors WHERE record_key = ? AND action IN (' . Database::placeholders($actions) . ')
              ORDER BY created_at DESC, id DESC LIMIT 1',
            array_merge([strtolower($recordKey)], $actions),
        );
    }

    /**
     * The newest anchor of a record that committed content through one of $actions (it holds the salt the
     * commitment is recomputed with), in any state but failed, reverted and orphaned.
     *
     * @param list<string> $actions
     * @return array<string, mixed>|null
     */
    public function latestCommitmentOf(string $recordType, string $recordId, array $actions): ?array
    {
        return $this->db->fetchOne(
            'SELECT * FROM chain_anchors
              WHERE record_type = ? AND record_id = ? AND content_hash IS NOT NULL AND salt IS NOT NULL
                AND action IN (' . Database::placeholders($actions) . ') AND status IN (?, ?, ?)
              ORDER BY created_at DESC, id DESC
              LIMIT 1',
            array_merge([$recordType, $recordId], $actions, ['pending', 'submitted', 'confirmed']),
        );
    }

    /**
     * The record's newest CONFIRMED committing anchor in chain order (block, then event), whatever was prepared since:
     * the commitment the chain holds now. Two anchors prepared in the same second are ordered by the chain, never by
     * their random ids.
     *
     * @param list<string> $actions
     * @return array<string, mixed>|null
     */
    public function latestConfirmedCommitmentOf(string $recordType, string $recordId, array $actions): ?array
    {
        return $this->db->fetchOne(
            'SELECT * FROM chain_anchors
              WHERE record_type = ? AND record_id = ? AND content_hash IS NOT NULL AND salt IS NOT NULL
                AND action IN (' . Database::placeholders($actions) . ') AND status = ?
              ORDER BY block_number DESC, event_id DESC, created_at DESC, id DESC
              LIMIT 1',
            array_merge([$recordType, $recordId], $actions, ['confirmed']),
        );
    }

    /**
     * Closes the user's still-unsent Path A anchors of one action on one record (a newer prepare() replaces
     * them): pending → failed 'superseded'. A row that already carries a transaction hash is left alone.
     *
     * @return list<string> the ids closed
     */
    public function supersedeUnsent(string $action, string $recordType, string $recordId, string $actorUserId): array
    {
        $ids = array_map('strval', array_column($this->db->fetchAll(
            'SELECT id FROM chain_anchors
              WHERE action = ? AND record_type = ? AND record_id = ? AND actor_user_id = ? AND signing_path = ?
                AND status = ? AND tx_hash IS NULL
              FOR UPDATE',
            [$action, $recordType, $recordId, $actorUserId, 'A', 'pending'],
        ), 'id'));
        foreach ($ids as $id) {
            $this->markFailed($id, 'superseded');
        }

        return $ids;
    }

    /**
     * Closes still-unsent Path B anchors of $actions for one record key (e.g. a role grant for a wallet that
     * was unlinked before the grant went out): pending → failed 'superseded'.
     *
     * @param list<string> $actions
     * @return list<string> the ids closed
     */
    public function supersedeUnsentByKey(string $recordKey, array $actions): array
    {
        $ids = array_map('strval', array_column($this->db->fetchAll(
            'SELECT id FROM chain_anchors
              WHERE record_key = ? AND action IN (' . Database::placeholders($actions) . ') AND signing_path = ?
                AND status = ? AND tx_hash IS NULL
              FOR UPDATE',
            array_merge([strtolower($recordKey)], $actions, ['B', 'pending']),
        ), 'id'));
        foreach ($ids as $id) {
            $this->markFailed($id, 'superseded');
        }

        return $ids;
    }

    /**
     * Whether $actions for $recordKey have an anchor that is not settled yet (pending or submitted).
     *
     * @param list<string> $actions
     */
    public function hasUnsettledByKey(string $recordKey, array $actions): bool
    {
        return $this->db->fetchValue(
            'SELECT 1 FROM chain_anchors
              WHERE record_key = ? AND action IN (' . Database::placeholders($actions) . ') AND status IN (?, ?) LIMIT 1',
            array_merge([strtolower($recordKey)], $actions, ['pending', 'submitted']),
        ) !== null;
    }

    /**
     * pending → pending again later: nothing was sent (the bridge or the chain is down, or the registry is
     * paused). attempts + 1, the next attempt in $delaySeconds, and the fixed code of why.
     *
     * @return int affected rows (0 or 1)
     */
    public function reschedule(string $id, int $delaySeconds, string $code): int
    {
        return $this->db->run(
            'UPDATE chain_anchors
                SET attempts = attempts + 1, next_attempt_at = DATE_ADD(NOW(), INTERVAL ? SECOND), last_error = ?
              WHERE id = ? AND status = ?',
            [max(1, $delaySeconds), mb_substr($code, 0, 255), $id, 'pending'],
        )->rowCount();
    }

    /**
     * Moves a pending anchor's next attempt $delaySeconds away without counting an attempt (it waits for an
     * earlier write about the same record to settle).
     *
     * @return int affected rows (0 or 1)
     */
    public function deferBy(string $id, int $delaySeconds): int
    {
        return $this->db->run(
            'UPDATE chain_anchors SET next_attempt_at = DATE_ADD(NOW(), INTERVAL ? SECOND) WHERE id = ? AND status = ?',
            [max(1, $delaySeconds), $id, 'pending'],
        )->rowCount();
    }

    /**
     * Puts an unscheduled pending anchor (next_attempt_at NULL) in the anchor-chain job's queue now.
     *
     * @return int affected rows (0 or 1)
     */
    public function scheduleNow(string $id): int
    {
        return $this->db->run(
            'UPDATE chain_anchors SET next_attempt_at = NOW() WHERE id = ? AND status = ? AND next_attempt_at IS NULL',
            [$id, 'pending'],
        )->rowCount();
    }

    /**
     * Whether an EARLIER Path B anchor of the same record key and chain instance is still unsettled (pending
     * or submitted): the anchor-chain job sends one record's system writes in the order they were made
     * (a certificate's revocation never before its issue, a wallet's grant never before the revocation of the
     * role it held).
     *
     * @param array<string, mixed> $anchor
     */
    public function hasEarlierUnsettled(array $anchor): bool
    {
        return $this->db->fetchValue(
            'SELECT 1 FROM chain_anchors
              WHERE record_key = ? AND signing_path = ? AND status IN (?, ?) AND id <> ?
                AND (genesis_hash IS NULL OR genesis_hash = ?)
                AND (created_at < ? OR (created_at = ? AND id < ?))
              LIMIT 1',
            [
                strtolower((string) $anchor['record_key']), 'B', 'pending', 'submitted', (string) $anchor['id'],
                strtolower((string) ($anchor['genesis_hash'] ?? '')),
                (string) $anchor['created_at'], (string) $anchor['created_at'], (string) $anchor['id'],
            ],
        ) !== null;
    }

    /**
     * Anchors of one action and chain instance that are not settled yet (pending or submitted), oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function unsettledOf(string $action, string $genesisHash): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM chain_anchors WHERE action = ? AND genesis_hash = ? AND status IN (?, ?) ORDER BY created_at, id',
            [$action, strtolower($genesisHash), 'pending', 'submitted'],
        );
    }

    /**
     * Confirmed anchors ChainSyncService has not applied yet and may try now, in chain order (block, then the
     * event's position), so a proposal is applied before its confirmation.
     *
     * @return list<array<string, mixed>>
     */
    public function dueForApply(int $limit): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM chain_anchors
              WHERE status = ? AND applied_at IS NULL
                AND ((apply_error IS NULL AND apply_next_at IS NULL) OR apply_next_at <= NOW())
              ORDER BY block_number, event_id, confirmed_at, id
              LIMIT ?',
            ['confirmed', max(1, $limit)],
        );
    }

    /**
     * The anchor, locked, while it is still confirmed and not applied (null otherwise).
     *
     * @return array<string, mixed>|null
     */
    public function lockForApply(string $id): ?array
    {
        return $this->db->fetchOne(
            'SELECT * FROM chain_anchors WHERE id = ? AND status = ? AND applied_at IS NULL FOR UPDATE',
            [$id, 'confirmed'],
        );
    }

    /**
     * @return int affected rows (0 or 1)
     */
    public function markApplied(string $id): int
    {
        return $this->db->run(
            'UPDATE chain_anchors SET applied_at = NOW(), apply_error = NULL, apply_next_at = NULL
              WHERE id = ? AND status = ? AND applied_at IS NULL',
            [$id, 'confirmed'],
        )->rowCount();
    }

    /**
     * An effect could not be applied: attempts + 1, the fixed code, and the next try in $retryInSeconds (null:
     * never again, the anchor stays "confirmed, not applied" for the integrity views).
     *
     * @return int affected rows (0 or 1)
     */
    public function recordApplyFailure(string $id, string $code, ?int $retryInSeconds): int
    {
        return $this->db->run(
            'UPDATE chain_anchors
                SET apply_attempts = apply_attempts + 1, apply_error = ?,
                    apply_next_at = CASE WHEN ? IS NULL THEN NULL ELSE DATE_ADD(NOW(), INTERVAL ? SECOND) END
              WHERE id = ? AND status = ? AND applied_at IS NULL',
            [mb_substr($code, 0, 64), $retryInSeconds, $retryInSeconds ?? 0, $id, 'confirmed'],
        )->rowCount();
    }

    /**
     * Certificates of a tenancy that POTVMS holds valid, whose issue on this chain instance failed with $code and
     * that have no issue (or import) in flight or confirmed there any more.
     *
     * @return list<string> certificate ids
     */
    public function certificatesWithFailedIssue(string $tenancyId, string $genesisHash, string $code): array
    {
        $genesis = strtolower($genesisHash);

        return array_map('strval', array_column($this->db->fetchAll(
            'SELECT DISTINCT a.record_id
               FROM chain_anchors a
               JOIN certificates c ON c.id = a.record_id
              WHERE a.record_type = ? AND a.action = ? AND a.status = ? AND a.last_error = ? AND a.genesis_hash = ?
                AND c.tenancy_id = ? AND c.status = ?
                AND NOT EXISTS (
                    SELECT 1 FROM chain_anchors b
                     WHERE b.record_type = a.record_type AND b.record_id = a.record_id AND b.action IN (?, ?)
                       AND b.status IN (?, ?, ?) AND b.genesis_hash = ?)
              ORDER BY a.record_id',
            [
                'certificate', 'issue_certificate', 'failed', $code, $genesis, $tenancyId, 'valid',
                'issue_certificate', 'import_certificate', 'pending', 'submitted', 'confirmed', $genesis,
            ],
        ), 'record_id'));
    }

    /**
     * Whether an anchor holding a hash holds it only as an unverified user claim (a Path A row not confirmed with it),
     * which the system anchor whose transaction it really is takes back (releaseTxHashFromUnconfirmedPathA).
     *
     * @param array<string, mixed> $row
     */
    public static function isUnconfirmedUserClaim(array $row): bool
    {
        return ($row['signing_path'] ?? null) === 'A' && in_array($row['status'] ?? null, ['submitted', 'failed', 'reverted'], true);
    }

    /**
     * Frees a transaction hash a user-signed (Path A) anchor holds without having been confirmed with it, for the
     * system anchor $forAnchorId whose own transaction it is (the bridge said so). Such a row got the hash from a
     * browser post-back; it becomes failed 'tx_released' (retryable: its user can still send their own step), its
     * hash cleared. A confirmed row keeps its hash: the indexer checked it came from that row's wallet.
     *
     * @return list<string> the ids released
     */
    public function releaseTxHashFromUnconfirmedPathA(string $txHash, string $forAnchorId): array
    {
        $ids = array_map('strval', array_column($this->db->fetchAll(
            'SELECT id FROM chain_anchors WHERE tx_hash = ? AND id <> ? AND signing_path = ? AND status IN (?, ?, ?)',
            [strtolower($txHash), $forAnchorId, 'A', 'submitted', 'failed', 'reverted'],
        ), 'id'));
        foreach ($ids as $id) {
            $this->db->run(
                'UPDATE chain_anchors SET tx_hash = NULL, status = ?, last_error = ?, block_number = NULL, block_timestamp = NULL,
                        gas_used = NULL, event_id = NULL, next_attempt_at = NULL
                  WHERE id = ? AND tx_hash = ?',
                ['failed', 'tx_released', $id, strtolower($txHash)],
            );
        }

        return $ids;
    }

    /**
     * Frees a transaction hash still held by an anchor of ANOTHER chain instance. Ganache -d replays the
     * same keys and nonces after a restart, so an identical transaction (e.g. the same role grant) gets
     * the same hash on the new chain; the old row belongs to a chain that no longer exists.
     *
     * @return int rows released
     */
    public function releaseTxHashFromOtherChains(string $txHash, string $genesisHash): int
    {
        return $this->db->run(
            'UPDATE chain_anchors SET tx_hash = NULL
              WHERE tx_hash = ? AND genesis_hash IS NOT NULL AND genesis_hash <> ?',
            [strtolower($txHash), strtolower($genesisHash)],
        )->rowCount();
    }
}
