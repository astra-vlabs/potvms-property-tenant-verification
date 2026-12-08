<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * email_verifications: one-time links that finish a tenant self-registration (migration 010).
 * Only the keyed hash of a token is stored (Hasher::lookup(token, KIND_TOKEN)); the token
 * itself exists only in the email sent to the registrant.
 */
final class EmailVerificationRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param array<string, mixed> $row
     */
    public function insert(array $row): void
    {
        $this->db->insert('email_verifications', $row);
    }

    /**
     * A verification link by token hash, whatever its state, with its account's status.
     * `usable` is 1 when the link is unused and unexpired (evaluated by the database clock).
     * Locks the link row when $forUpdate is true (call inside a transaction).
     *
     * @return array<string, mixed>|null
     */
    public function findByHash(string $tokenHash, bool $forUpdate = false): ?array
    {
        return $this->db->fetchOne(
            'SELECT v.id, v.user_id, v.expires_at, v.used_at,
                    (v.used_at IS NULL AND v.expires_at > NOW()) AS usable
               FROM email_verifications v
              WHERE v.token_hash = ?'
            . ($forUpdate ? ' FOR UPDATE' : ''),
            [$tokenHash],
        );
    }

    /**
     * Mark one link as used (it can never be followed again).
     */
    public function markUsed(string $id): void
    {
        $this->db->run('UPDATE email_verifications SET used_at = NOW() WHERE id = ? AND used_at IS NULL', [$id]);
    }

    /**
     * Close every outstanding link of an account (a newer link or a completed verification
     * supersedes them).
     *
     * @return int number of links closed
     */
    public function closeOutstanding(string $userId): int
    {
        return $this->db->run(
            'UPDATE email_verifications SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL',
            [$userId],
        )->rowCount();
    }

    /**
     * Whether the account still has a link that can be followed (unused and unexpired).
     */
    public function hasUsableLink(string $userId): bool
    {
        return $this->db->fetchValue(
            'SELECT 1 FROM email_verifications WHERE user_id = ? AND used_at IS NULL AND expires_at > NOW() LIMIT 1',
            [$userId],
        ) !== null;
    }

    /**
     * Whether a verification link was ever issued to the account (used, expired or not): the
     * account is a self-registration made under email verification (migration 010 onwards).
     */
    public function everIssuedFor(string $userId): bool
    {
        return $this->db->fetchValue('SELECT 1 FROM email_verifications WHERE user_id = ? LIMIT 1', [$userId]) !== null;
    }

    /**
     * Delete every link of an account (purge of an expired registration).
     *
     * @return int number of rows deleted
     */
    public function deleteForUser(string $userId): int
    {
        return $this->db->run('DELETE FROM email_verifications WHERE user_id = ?', [$userId])->rowCount();
    }

    /**
     * Self-registered tenant accounts that were never verified and whose time is up: status
     * 'pending', email_verified_at NULL, not created by an administrator, created more than
     * $hours ago, and holding no link that can still be followed (a resent link keeps the
     * registration alive until it expires). Oldest first. Registrations with an identity
     * conflict (tenant_profiles.claimed_identity_hash) are included like any other.
     *
     * @return list<array{user_id: string, tenant_profile_id: string|null, created_at: string}>
     */
    public function expiredUnverifiedRegistrations(int $hours, int $limit = 500): array
    {
        /** @var list<array{user_id: string, tenant_profile_id: string|null, created_at: string}> $rows */
        $rows = $this->db->fetchAll(
            'SELECT u.id AS user_id, p.id AS tenant_profile_id, u.created_at
               FROM users u
               LEFT JOIN tenant_profiles p ON p.user_id = u.id
              WHERE u.role = \'tenant\'
                AND u.status = \'pending\'
                AND u.email_verified_at IS NULL
                AND u.created_by IS NULL
                AND u.created_at < NOW() - INTERVAL ? HOUR
                AND NOT EXISTS (
                    SELECT 1 FROM email_verifications v
                     WHERE v.user_id = u.id AND v.used_at IS NULL AND v.expires_at > NOW()
                )
              ORDER BY u.created_at, u.id
              LIMIT ?',
            [$hours, $limit],
        );

        return $rows;
    }

    /**
     * Whether a still-usable verification link was issued to this user within the last
     * $minutes (coalescing: one resend email per registration per window).
     */
    public function recentUsableLinkExists(string $userId, int $minutes): bool
    {
        return $this->db->fetchValue(
            'SELECT 1 FROM email_verifications
              WHERE user_id = ? AND used_at IS NULL AND expires_at > NOW()
                AND created_at > NOW() - INTERVAL ? MINUTE
              LIMIT 1',
            [$userId, $minutes],
        ) !== null;
    }
}
