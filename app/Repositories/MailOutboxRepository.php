<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * mail_outbox (migration 011): messages queued by Mailer::queue() (decoys included) and
 * delivered later by OutboxDispatcher. The recipient and both bodies are stored encrypted
 * (Crypto); only the generic subject and the delivery bookkeeping are in clear.
 *
 * Delivery is "claim, send, record": claim() moves a due row's available_at forward (a lease)
 * and counts the attempt in one conditional UPDATE, so two scheduler runs never send the same
 * row at the same time, and a run that dies after claiming leaves the row due again once the
 * lease is over. Finished rows are deleted after a retention period (deleteFinishedBefore(),
 * the 'send-queued-mail' job).
 */
final class MailOutboxRepository
{
    public const STATUS_QUEUED = 'queued';
    public const STATUS_SENT = 'sent';
    public const STATUS_SUPPRESSED = 'suppressed';
    public const STATUS_FAILED = 'failed';

    /** Columns Mailer::queue() writes (available_at is computed by the database). */
    private const INSERT_COLUMNS = ['id', 'purpose', 'recipient_encrypted', 'subject', 'text_encrypted', 'html_encrypted', 'status'];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Insert a queued message, due $delaySeconds from now by the database clock (0: at once).
     * The same statement for every message, delayed or not.
     *
     * @param array<string, mixed> $row the INSERT_COLUMNS
     */
    public function insert(array $row, int $delaySeconds = 0): void
    {
        $values = [];
        foreach (self::INSERT_COLUMNS as $column) {
            $values[] = $row[$column] ?? null;
        }
        $values[] = max(0, $delaySeconds);
        $this->db->run(
            'INSERT INTO mail_outbox (id, purpose, recipient_encrypted, subject, text_encrypted, html_encrypted, status, available_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, NOW() + INTERVAL ? SECOND)',
            $values,
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM mail_outbox WHERE id = ?', [$id]);
    }

    /**
     * Ids of queued messages whose time has come (available_at <= NOW()), oldest first.
     *
     * @return list<string>
     */
    public function dueIds(int $limit): array
    {
        $rows = $this->db->fetchAll(
            'SELECT id FROM mail_outbox
              WHERE status = \'queued\' AND available_at <= NOW()
              ORDER BY available_at, created_at, id
              LIMIT ?',
            [$limit],
        );

        return array_map(static fn (array $r): string => (string) $r['id'], $rows);
    }

    /**
     * Claim one due message for delivery: count the attempt and hold it for $leaseSeconds.
     * Returns the claimed row (encrypted columns as stored), or null when another run claimed
     * it first or it is no longer due.
     *
     * @return array<string, mixed>|null
     */
    public function claim(string $id, int $leaseSeconds): ?array
    {
        $claimed = $this->db->run(
            'UPDATE mail_outbox
                SET attempts = attempts + 1, available_at = NOW() + INTERVAL ? SECOND
              WHERE id = ? AND status = \'queued\' AND available_at <= NOW()',
            [$leaseSeconds, $id],
        )->rowCount();

        return $claimed === 1 ? $this->find($id) : null;
    }

    /**
     * Record a final outcome: 'sent' (sent_at = NOW()), 'suppressed' or 'failed'.
     */
    public function finish(string $id, string $status, ?string $error = null): void
    {
        $this->db->run(
            'UPDATE mail_outbox
                SET status = ?, sent_at = CASE WHEN ? = \'sent\' THEN NOW() ELSE sent_at END, last_error = ?
              WHERE id = ?',
            [$status, $status, $error, $id],
        );
    }

    /**
     * A delivery failed but may be retried: stay queued, due again after $delaySeconds.
     */
    public function retryLater(string $id, int $delaySeconds, string $error): void
    {
        $this->db->run(
            'UPDATE mail_outbox SET status = \'queued\', available_at = NOW() + INTERVAL ? SECOND, last_error = ? WHERE id = ?',
            [$delaySeconds, $error, $id],
        );
    }

    /**
     * Delete finished messages (sent, suppressed — decoys included — or failed) whose outcome
     * was recorded more than $days days ago: their encrypted recipient and bodies are not kept
     * longer than needed. updated_at is the time of the outcome (finish() is the row's last
     * change; key rotation re-encrypts without touching it). A failure the outbox gave up on
     * stays in the audit trail (mail.delivery_failed, outbox id and purpose only).
     *
     * @return int rows deleted
     */
    public function deleteFinishedBefore(int $days): int
    {
        return $this->db->run(
            'DELETE FROM mail_outbox
              WHERE status IN (\'sent\', \'suppressed\', \'failed\') AND updated_at < NOW() - INTERVAL ? DAY',
            [$days],
        )->rowCount();
    }
}
