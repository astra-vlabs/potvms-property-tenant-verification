<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * chain_accounts (CHAIN-ARCHITECTURE.md §13): the one wallet each user has proven control of (personal_sign,
 * signer recovered by the bridge, source 'signature'), or a demo binding of a public Ganache test key
 * (source 'demo_seed', chain 1337 only). Addresses are stored lowercase. The map address → person lives
 * only here, never on chain.
 *
 * The §10 demo mapping itself is data in database/seeds/chain_accounts.sql (demoWalletMapping()).
 */
final class ChainAccountRepository
{
    public const SOURCE_SIGNATURE = 'signature';
    public const SOURCE_DEMO_SEED = 'demo_seed';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM chain_accounts WHERE id = ?', [$id]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByUser(string $userId): ?array
    {
        return $this->db->fetchOne('SELECT * FROM chain_accounts WHERE user_id = ?', [$userId]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByAddress(string $address): ?array
    {
        return $this->db->fetchOne('SELECT * FROM chain_accounts WHERE address = ?', [strtolower($address)]);
    }

    /**
     * @param array<string, mixed> $row chain_accounts columns; the address must already be lowercase
     */
    public function insert(array $row): void
    {
        $this->db->insert('chain_accounts', $row);
    }

    public function updateChainRole(string $id, ?int $chainRole): int
    {
        return $this->db->updateById('chain_accounts', $id, ['chain_role' => $chainRole]);
    }

    /**
     * Sets chain_role on whichever binding holds $address now (a RoleGranted / RoleRevoked event applied by
     * ChainSyncService). A wallet no longer linked to anyone changes nothing.
     *
     * @return int affected rows (0 or 1)
     */
    public function setChainRoleByAddress(string $address, ?int $chainRole): int
    {
        return $this->db->run(
            'UPDATE chain_accounts SET chain_role = ? WHERE address = ?',
            [$chainRole, strtolower($address)],
        )->rowCount();
    }

    /**
     * The user's binding, locked for the rest of the transaction (wallet binding and unbinding).
     *
     * @return array<string, mixed>|null
     */
    public function lockByUser(string $userId): ?array
    {
        return $this->db->fetchOne('SELECT * FROM chain_accounts WHERE user_id = ? FOR UPDATE', [$userId]);
    }

    /**
     * @param array<string, mixed> $changes
     */
    public function update(string $id, array $changes): int
    {
        return $this->db->updateById('chain_accounts', $id, $changes);
    }

    public function delete(string $id): int
    {
        return $this->db->run('DELETE FROM chain_accounts WHERE id = ?', [$id])->rowCount();
    }

    /**
     * What ChainRoles::derive needs about one account: role, institution (id, access level, status) and, for a
     * tenant, the profile and its trust tier.
     *
     * @return array<string, mixed>|null
     */
    public function accountFacts(string $userId): ?array
    {
        return $this->db->fetchOne(
            'SELECT u.id AS user_id, u.role, u.institution_role, u.institution_id, u.status AS user_status,
                    i.code AS institution_code, i.type AS institution_type, i.access_level, i.status AS institution_status,
                    tp.id AS tenant_profile_id, tp.trust_tier
               FROM users u
               LEFT JOIN institutions i ON i.id = u.institution_id
               LEFT JOIN tenant_profiles tp ON tp.user_id = u.id
              WHERE u.id = ?',
            [$userId],
        );
    }

    /**
     * Every binding with what the chain layer needs to know about its user: POTVMS role, institution
     * (code, type, access level, status) and, for tenants, the profile and its trust tier.
     *
     * @return list<array<string, mixed>>
     */
    public function bindings(): array
    {
        return $this->db->fetchAll(
            'SELECT ca.id, ca.user_id, ca.address, ca.chain_role, ca.source, ca.verified_at,
                    u.role, u.institution_role, u.institution_id, u.status AS user_status,
                    i.code AS institution_code, i.type AS institution_type, i.access_level, i.status AS institution_status,
                    tp.id AS tenant_profile_id, tp.trust_tier
               FROM chain_accounts ca
               JOIN users u ON u.id = ca.user_id
               LEFT JOIN institutions i ON i.id = u.institution_id
               LEFT JOIN tenant_profiles tp ON tp.user_id = u.id
              ORDER BY ca.created_at, ca.address',
        );
    }

    /**
     * The linked wallets of an institution's active landlords that hold the LANDLORD role on chain: the wallets the
     * contract may hold as the manager of a property that institution manages (CHAIN-ARCHITECTURE.md §18).
     *
     * @return list<array{user_id: string, address: string, display_name: string}>
     */
    public function landlordWallets(string $institutionId, int $landlordRole): array
    {
        return $this->db->fetchAll(
            'SELECT ca.user_id, LOWER(ca.address) AS address, u.display_name
               FROM chain_accounts ca
               JOIN users u ON u.id = ca.user_id
              WHERE u.role = ? AND u.institution_id = ? AND u.status = ? AND ca.chain_role = ?
              ORDER BY u.display_name, ca.address',
            ['landlord', $institutionId, 'active', $landlordRole],
        );
    }

    /**
     * The §10 demo mapping from database/seeds/chain_accounts.sql, in account order.
     *
     * @return list<array{account_index: int, identifier: string, address: string, chain_role: int, label: string}>
     */
    public function demoWalletMapping(): array
    {
        $file = dirname(__DIR__, 2) . '/database/seeds/chain_accounts.sql';
        $sql = is_file($file) ? (string) file_get_contents($file) : '';
        // One statement: drop the comment lines and the trailing semicolon.
        $sql = trim((string) preg_replace('/^\s*--.*$/m', '', $sql));
        $sql = rtrim($sql, "; \t\r\n");
        if ($sql === '') {
            throw new \RuntimeException('database/seeds/chain_accounts.sql is missing or empty.');
        }

        return array_map(static fn (array $row): array => [
            'account_index' => (int) $row['account_index'],
            'identifier' => (string) $row['identifier'],
            'address' => strtolower((string) $row['address']),
            'chain_role' => (int) $row['chain_role'],
            'label' => (string) $row['label'],
        ], $this->db->fetchAll($sql));
    }
}
