<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * password_resets (§5.1 account recovery). Only the keyed hash of a reset token is stored;
 * the token itself exists only in the link sent to the account holder.
 */
final class PasswordResetRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param array<string, mixed> $row
     */
    public function insert(array $row): void
    {
        $this->db->insert('password_resets', $row);
    }

    /**
     * An unused, unexpired reset joined with its account, or null. With $forUpdate (inside a
     * transaction) it locks the reset row — and, through the join, the account row — so a
     * token can be consumed only once. Lock the account row FIRST (UserRepository::findForUpdate)
     * and only then call this with $forUpdate: every recovery path locks users before
     * password_resets (RecoveryService), so two of them never wait for each other in opposite
     * orders.
     *
     * @return array<string, mixed>|null
     */
    public function findUsableByHash(string $tokenHash, bool $forUpdate = false): ?array
    {
        return $this->db->fetchOne(
            'SELECT r.id, r.user_id, r.issued_by, r.expires_at, u.status AS user_status, u.role,
                    i.status AS institution_status
               FROM password_resets r
               JOIN users u ON u.id = r.user_id
               LEFT JOIN institutions i ON i.id = u.institution_id
              WHERE r.token_hash = ? AND r.used_at IS NULL AND r.expires_at > NOW()'
            . ($forUpdate ? ' FOR UPDATE' : ''),
            [$tokenHash],
        );
    }

    /**
     * Mark a link as consumed (only if it is still unused).
     */
    public function markUsed(string $id): void
    {
        $this->db->run('UPDATE password_resets SET used_at = NOW() WHERE id = ? AND used_at IS NULL', [$id]);
    }

    /**
     * Close every outstanding link of an account (a newer link or a completed reset supersedes them).
     *
     * @return int number of links closed
     */
    public function closeOutstanding(string $userId): int
    {
        return $this->db->run(
            'UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL',
            [$userId],
        )->rowCount();
    }

    /**
     * Whether a still-usable self-service link was issued to this user within the last
     * $minutes (coalescing: one reset email per account per window).
     */
    public function recentSelfServiceLinkExists(string $userId, int $minutes): bool
    {
        return $this->db->fetchValue(
            'SELECT 1 FROM password_resets
              WHERE user_id = ? AND issued_by IS NULL AND used_at IS NULL AND expires_at > NOW()
                AND created_at > NOW() - INTERVAL ? MINUTE
              LIMIT 1',
            [$userId, $minutes],
        ) !== null;
    }
}
