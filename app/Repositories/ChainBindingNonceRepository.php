<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * chain_binding_nonces (CHAIN-ARCHITECTURE.md §15 F1, §16): the one-time challenges a user signs with
 * personal_sign to prove a wallet. A nonce is the user's own, lives ten minutes, and is used once, whatever the
 * outcome of the attempt that used it (a replay never gets a second try).
 */
final class ChainBindingNonceRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param array<string, mixed> $row id, user_id, nonce, address (the wallet it is issued for), expires_at
     */
    public function insert(array $row): void
    {
        $this->db->insert('chain_binding_nonces', $row);
    }

    /**
     * The user's unused nonce with this value, locked, whether or not it has expired (the caller decides).
     *
     * @return array<string, mixed>|null id, user_id, nonce, address, expires_at, used_at, created_at, expired (0/1)
     */
    public function lockUnused(string $userId, string $nonce): ?array
    {
        return $this->db->fetchOne(
            'SELECT id, user_id, nonce, address, expires_at, used_at, created_at, (expires_at <= NOW()) AS expired
               FROM chain_binding_nonces
              WHERE user_id = ? AND nonce = ? AND used_at IS NULL
              FOR UPDATE',
            [$userId, strtolower($nonce)],
        );
    }

    public function markUsed(string $id): int
    {
        return $this->db->run(
            'UPDATE chain_binding_nonces SET used_at = NOW() WHERE id = ? AND used_at IS NULL',
            [$id],
        )->rowCount();
    }

    /**
     * Removes the user's expired or used challenges older than a day (they prove nothing any more).
     */
    public function pruneForUser(string $userId): int
    {
        return $this->db->run(
            'DELETE FROM chain_binding_nonces
              WHERE user_id = ? AND (used_at IS NOT NULL OR expires_at <= NOW()) AND created_at < DATE_SUB(NOW(), INTERVAL 1 DAY)',
            [$userId],
        )->rowCount();
    }
}
