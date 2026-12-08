<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * What the Certificate Provenance Timeline reads (prompt "Visual and interactive features" 1; docs/CHAIN-ARCHITECTURE.md
 * §15, §18): the records a timeline is about, the indexed events under their chain keys, and who the wallets and
 * acting users behind those events are. Read-only: chain_events is the indexer's, chain_anchors the chain layer's,
 * and the domain rows their modules'.
 *
 * Nothing here returns a name of a person: a user comes back as a role and an institution (name and type, so the
 * service can leave out an individual landlord's name), a wallet as its binding's source.
 */
final class ProvenanceRepository
{
    /** The contracts whose events make up a record's chain of custody. */
    public const CONTRACTS = ['PropertyAnchor', 'TenancyAttestation', 'CertificateRegistry'];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * A certificate with what its guard and its timeline need: its tenancy (and that tenancy's tenant user and
     * landlord institution) and its property. The verify token stays encrypted (the service derives the key).
     *
     * @return array<string, mixed>|null
     */
    public function certificate(string $id): ?array
    {
        return $this->db->fetchOne(
            'SELECT c.id, c.reference, c.tenancy_id, c.tenant_profile_id, c.token_encrypted, c.status, c.issued_at, c.expires_at,
                    c.revoked_at, tp.user_id AS tenant_user_id, t.reference AS tenancy_reference, t.property_id,
                    t.landlord_institution_id, t.status AS tenancy_status, p.managed_by_institution_id
               FROM certificates c
               JOIN tenancies t ON t.id = c.tenancy_id
               JOIN properties p ON p.id = t.property_id
               LEFT JOIN tenant_profiles tp ON tp.id = c.tenant_profile_id
              WHERE c.id = ?',
            [$id],
        );
    }

    /**
     * A tenancy with its guard's fields (landlord institution, tenant profile, status) and its property.
     *
     * @return array<string, mixed>|null
     */
    public function tenancy(string $id): ?array
    {
        return $this->db->fetchOne(
            'SELECT t.id, t.reference, t.property_id, t.unit_id, t.tenant_profile_id, t.landlord_institution_id, t.status,
                    tp.user_id AS tenant_user_id, p.managed_by_institution_id
               FROM tenancies t
               JOIN properties p ON p.id = t.property_id
               LEFT JOIN tenant_profiles tp ON tp.id = t.tenant_profile_id
              WHERE t.id = ?',
            [$id],
        );
    }

    /**
     * A property with its guard's field (the managing institution).
     *
     * @return array<string, mixed>|null
     */
    public function property(string $id): ?array
    {
        return $this->db->fetchOne(
            'SELECT id, stand_number, managed_by_institution_id, endorsement_status FROM properties WHERE id = ?',
            [$id],
        );
    }

    /**
     * Every indexed event of the record contracts under the given keys, in chain order (block, then log), with the
     * decoded arguments as 'args'. The indexer keeps only the running chain instance's events (it clears them on a
     * reset), so this is what the chain holds now.
     *
     * @param list<string> $keys lowercase 0x record keys
     * @return list<array<string, mixed>>
     */
    public function eventsForKeys(array $keys): array
    {
        $keys = array_values(array_unique(array_map('strtolower', $keys)));
        if ($keys === []) {
            return [];
        }
        $rows = $this->db->fetchAll(
            'SELECT id, contract_name, contract_address, event_name, tx_hash, log_index, block_number, block_timestamp, tx_from,
                    record_key, args_json, gas_used
               FROM chain_events
              WHERE record_key IN (' . Database::placeholders($keys) . ')
                AND contract_name IN (' . Database::placeholders(self::CONTRACTS) . ')
              ORDER BY block_number, log_index',
            array_merge($keys, self::CONTRACTS),
        );

        return array_map(static function (array $row): array {
            $args = json_decode((string) $row['args_json'], true);
            $row['args'] = is_array($args) ? $args : [];
            unset($row['args_json']);

            return $row;
        }, $rows);
    }

    /**
     * Who the given wallets belong to, as POTVMS knows them: the binding's source ('signature' or 'demo_seed') and the
     * user's role, institution role and institution (id, name, type). Lowercase address => row; unknown wallets are
     * absent.
     *
     * @param list<string> $addresses
     * @return array<string, array<string, mixed>>
     */
    public function wallets(array $addresses): array
    {
        $addresses = array_values(array_unique(array_filter(array_map('strtolower', $addresses), static fn (string $a): bool => $a !== '')));
        if ($addresses === []) {
            return [];
        }
        $out = [];
        $rows = $this->db->fetchAll(
            'SELECT LOWER(ca.address) AS address, ca.source, ca.user_id, u.role, u.institution_role, u.institution_id,
                    i.name AS institution_name, i.type AS institution_type, tp.tvms_reference AS tenant_reference
               FROM chain_accounts ca
               JOIN users u ON u.id = ca.user_id
               LEFT JOIN institutions i ON i.id = u.institution_id
               LEFT JOIN tenant_profiles tp ON tp.user_id = u.id
              WHERE ca.address IN (' . Database::placeholders($addresses) . ')',
            $addresses,
        );
        foreach ($rows as $row) {
            $out[(string) $row['address']] = $row;
        }

        return $out;
    }

    /**
     * The acting users of anchors, as a role and an institution (never a name; a tenant's TV- reference, which
     * ProvenanceService shows only to a viewer entitled to it). User id => row.
     *
     * @param list<string> $userIds
     * @return array<string, array<string, mixed>>
     */
    public function actors(array $userIds): array
    {
        $userIds = array_values(array_unique(array_filter($userIds, static fn (string $id): bool => $id !== '')));
        if ($userIds === []) {
            return [];
        }
        $out = [];
        $rows = $this->db->fetchAll(
            'SELECT u.id AS user_id, u.role, u.institution_role, u.institution_id, i.name AS institution_name, i.type AS institution_type,
                    tp.tvms_reference AS tenant_reference
               FROM users u
               LEFT JOIN institutions i ON i.id = u.institution_id
               LEFT JOIN tenant_profiles tp ON tp.user_id = u.id
              WHERE u.id IN (' . Database::placeholders($userIds) . ')',
            $userIds,
        );
        foreach ($rows as $row) {
            $out[(string) $row['user_id']] = $row;
        }

        return $out;
    }
}
