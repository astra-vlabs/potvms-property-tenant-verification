<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * deferred_actions (migration 012): work a public form defers until after its request
 * (App\Services\DeferredActions). The payload is stored encrypted; only the kind and the
 * processing bookkeeping are in clear.
 *
 * Processing is "claim, run, record", like mail_outbox: claim() moves a due row's available_at
 * forward (a lease) and counts the attempt in one conditional UPDATE, so two processors (the
 * PHP-FPM request that queued it, bin/worker.php, the cron job) never run the same action at
 * the same time, and a processor that dies after claiming leaves the row due again once the
 * lease is over.
 */
final class DeferredActionRepository
{
    public const STATUS_QUEUED = 'queued';
    public const STATUS_DONE = 'done';
    public const STATUS_FAILED = 'failed';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param array<string, mixed> $row
     */
    public function insert(array $row): void
    {
        $this->db->insert('deferred_actions', $row);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM deferred_actions WHERE id = ?', [$id]);
    }

    /**
     * Ids of queued actions whose time has come (available_at <= NOW()), oldest first.
     *
     * @return list<string>
     */
    public function dueIds(int $limit): array
    {
        $rows = $this->db->fetchAll(
            'SELECT id FROM deferred_actions
              WHERE status = \'queued\' AND available_at <= NOW()
              ORDER BY available_at, created_at, id
              LIMIT ?',
            [$limit],
        );

        return array_map(static fn (array $r): string => (string) $r['id'], $rows);
    }

    /**
     * Claim one due action: count the attempt and hold it for $leaseSeconds. Returns the
     * claimed row (payload encrypted as stored), or null when another processor claimed it
     * first or it is no longer due.
     *
     * @return array<string, mixed>|null
     */
    public function claim(string $id, int $leaseSeconds): ?array
    {
        $claimed = $this->db->run(
            'UPDATE deferred_actions
                SET attempts = attempts + 1, available_at = NOW() + INTERVAL ? SECOND
              WHERE id = ? AND status = \'queued\' AND available_at <= NOW()',
            [$leaseSeconds, $id],
        )->rowCount();

        return $claimed === 1 ? $this->find($id) : null;
    }

    /**
     * Record a final outcome: 'done' or 'failed' (with a fixed error code), replacing the payload
     * with $scrubbedPayload (an encrypted empty object). A finished action keeps no personal
     * data — a registration payload holds the identity number, full name and password hash, and
     * must not outlive the unverified-registration purge (§9.3 data minimisation).
     */
    public function finish(string $id, string $status, string $scrubbedPayload, ?string $error = null): void
    {
        $this->db->run(
            'UPDATE deferred_actions SET status = ?, finished_at = NOW(), last_error = ?, payload_encrypted = ? WHERE id = ?',
            [$status, $error, $scrubbedPayload, $id],
        );
    }

    /**
     * The handler failed but may be retried: stay queued, due again after $delaySeconds.
     */
    public function retryLater(string $id, int $delaySeconds, string $error): void
    {
        $this->db->run(
            'UPDATE deferred_actions SET status = \'queued\', available_at = NOW() + INTERVAL ? SECOND, last_error = ? WHERE id = ?',
            [$delaySeconds, $error, $id],
        );
    }

    /**
     * Delete finished actions (done or failed) that finished more than $days days ago: their
     * encrypted payload (an identifier and an IP address) is not kept longer than needed.
     *
     * @return int rows deleted
     */
    public function deleteFinishedBefore(int $days): int
    {
        return $this->db->run(
            'DELETE FROM deferred_actions
              WHERE status IN (\'done\', \'failed\') AND finished_at < NOW() - INTERVAL ? DAY',
            [$days],
        )->rowCount();
    }
}
