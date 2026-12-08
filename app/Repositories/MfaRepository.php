<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Core\Uuid;

/**
 * Second-factor state (§5.1 MFA): the TOTP columns on users (migration 010:
 * mfa_secret_encrypted, mfa_enabled_at, mfa_last_step) and the one-time recovery codes in
 * mfa_recovery_codes (password_hash() values; the codes themselves are never stored).
 *
 * Locking: every change to an account's MFA state first locks its users row
 * (stateForUpdate / UserRepository::findForUpdate), which serialises them per account. The
 * recovery-code statements therefore read without locks and write by primary key only, so
 * they take no gap locks on the user_id index (a DELETE ... WHERE user_id = ? followed by an
 * INSERT could otherwise deadlock with another account doing the same).
 */
final class MfaRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * The account's MFA columns (id, mfa_secret_encrypted, mfa_enabled_at, mfa_last_step), or null.
     *
     * @return array<string, mixed>|null
     */
    public function state(string $userId): ?array
    {
        return $this->db->fetchOne(
            'SELECT id, mfa_secret_encrypted, mfa_enabled_at, mfa_last_step FROM users WHERE id = ?',
            [$userId],
        );
    }

    /**
     * Locking read of the MFA columns: serialises concurrent code checks for one account, so
     * a code accepted by one request cannot also be accepted by a parallel one.
     *
     * @return array<string, mixed>|null
     */
    public function stateForUpdate(string $userId): ?array
    {
        return $this->db->fetchOne(
            'SELECT id, mfa_secret_encrypted, mfa_enabled_at, mfa_last_step FROM users WHERE id = ? FOR UPDATE',
            [$userId],
        );
    }

    public function isEnrolled(string $userId): bool
    {
        return $this->db->fetchValue(
            'SELECT 1 FROM users WHERE id = ? AND mfa_secret_encrypted IS NOT NULL',
            [$userId],
        ) !== null;
    }

    /**
     * Store a confirmed secret (already encrypted) and the step of the code that confirmed it.
     */
    public function enable(string $userId, string $encryptedSecret, int $step): void
    {
        $this->db->run(
            'UPDATE users SET mfa_secret_encrypted = ?, mfa_enabled_at = NOW(), mfa_last_step = ? WHERE id = ?',
            [$encryptedSecret, $step, $userId],
        );
    }

    /**
     * Record an accepted time step. Returns false if an equal or later step was already
     * recorded (the code was used by a concurrent request).
     */
    public function advanceLastStep(string $userId, int $step): bool
    {
        return $this->db->run(
            'UPDATE users SET mfa_last_step = ? WHERE id = ? AND (mfa_last_step IS NULL OR mfa_last_step < ?)',
            [$step, $userId, $step],
        )->rowCount() === 1;
    }

    /**
     * Remove the second factor entirely (administrator reset): the account enrols again at
     * its next sign-in.
     */
    public function disable(string $userId): void
    {
        $this->db->run(
            'UPDATE users SET mfa_secret_encrypted = NULL, mfa_enabled_at = NULL, mfa_last_step = NULL WHERE id = ?',
            [$userId],
        );
    }

    /**
     * Replace every recovery code of the account with new ones (hashes only).
     *
     * @param list<string> $hashes password_hash() values
     */
    public function replaceRecoveryCodes(string $userId, array $hashes): void
    {
        $this->deleteRecoveryCodes($userId);
        foreach ($hashes as $hash) {
            $this->db->insert('mfa_recovery_codes', [
                'id' => Uuid::v4(),
                'user_id' => $userId,
                'code_hash' => $hash,
            ]);
        }
    }

    /**
     * Remove every recovery code of the account (used or not), by primary key. The caller
     * holds the account's users row lock.
     *
     * @return int number of codes removed
     */
    public function deleteRecoveryCodes(string $userId): int
    {
        $ids = array_column($this->db->fetchAll('SELECT id FROM mfa_recovery_codes WHERE user_id = ?', [$userId]), 'id');
        if ($ids === []) {
            return 0;
        }

        return $this->db->run('DELETE FROM mfa_recovery_codes WHERE id IN (' . Database::placeholders($ids) . ')', $ids)->rowCount();
    }

    /**
     * Unused recovery codes of the account. The caller holds the account's users row lock;
     * markRecoveryCodeUsed() still refuses a code that was used meanwhile.
     *
     * @return list<array{id: string, code_hash: string}>
     */
    public function unusedRecoveryCodes(string $userId): array
    {
        /** @var list<array{id: string, code_hash: string}> $rows */
        $rows = $this->db->fetchAll(
            'SELECT id, code_hash FROM mfa_recovery_codes WHERE user_id = ? AND used_at IS NULL ORDER BY created_at, id',
            [$userId],
        );

        return $rows;
    }

    /**
     * Mark a recovery code used. Returns false if it was already used.
     */
    public function markRecoveryCodeUsed(string $codeId): bool
    {
        return $this->db->run(
            'UPDATE mfa_recovery_codes SET used_at = NOW() WHERE id = ? AND used_at IS NULL',
            [$codeId],
        )->rowCount() === 1;
    }

    public function countUnusedRecoveryCodes(string $userId): int
    {
        return (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM mfa_recovery_codes WHERE user_id = ? AND used_at IS NULL',
            [$userId],
        );
    }
}
