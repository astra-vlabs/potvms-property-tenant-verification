<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * Read-only queries behind the attestation network (prompt feature 6; docs/CHAIN-ARCHITECTURE.md §15, §18.3):
 * the confirmed anchors of properties, tenancies and certificates on one chain instance, with the transaction's
 * sender as the indexer read it, and the register rows those anchors are about.
 *
 * Nothing here decrypts anything: tenant names come back encrypted and only the service decides who may read one.
 * chain_anchors and chain_events are owned by the indexer and ChainSyncService; this class never writes.
 */
final class AttestationNetworkRepository
{
    /** The record types the network draws (audit batches, ZRP requests and accounts are not relationships). */
    public const RECORD_TYPES = ['property', 'tenancy', 'certificate'];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Every confirmed anchor of a property, tenancy or certificate on one chain instance, in chain order, with its
     * event's sender (tx_from, lowercase) and the acting user's institution (a council endorser's council).
     *
     * @return list<array<string, mixed>>
     */
    public function confirmedAnchors(string $genesisHash): array
    {
        return $this->db->fetchAll(
            'SELECT a.id, a.record_type, a.record_id, a.action, a.signing_path, a.tx_hash, a.block_number, a.block_timestamp,
                    a.actor_user_id, u.institution_id AS actor_institution_id, e.tx_from, e.log_index, e.args_json
               FROM chain_anchors a
               LEFT JOIN chain_events e ON e.id = a.event_id
               LEFT JOIN users u ON u.id = a.actor_user_id
              WHERE a.status = ? AND a.genesis_hash = ? AND a.record_type IN (' . Database::placeholders(self::RECORD_TYPES) . ')
              ORDER BY a.block_number, e.log_index, a.id',
            array_merge(['confirmed', strtolower($genesisHash)], self::RECORD_TYPES),
        );
    }

    /**
     * @param list<string> $ids
     * @return array<string, array<string, mixed>> id => row
     */
    public function properties(array $ids): array
    {
        return $this->keyed(
            'SELECT id, stand_number, city, locality, managed_by_institution_id, created_at, endorsed_at
               FROM properties WHERE id IN (%s)',
            $ids,
        );
    }

    /**
     * @param list<string> $ids
     * @return array<string, array<string, mixed>>
     */
    public function tenancies(array $ids): array
    {
        return $this->keyed(
            'SELECT id, reference, property_id, tenant_profile_id, landlord_institution_id, start_date, end_date, status,
                    confirmed_at, ended_at, created_at
               FROM tenancies WHERE id IN (%s)',
            $ids,
        );
    }

    /**
     * @param list<string> $ids
     * @return array<string, array<string, mixed>>
     */
    public function certificates(array $ids): array
    {
        return $this->keyed(
            'SELECT id, reference, verification_request_id, tenancy_id, tenant_profile_id, issued_at, expires_at, status, revoked_at
               FROM certificates WHERE id IN (%s)',
            $ids,
        );
    }

    /**
     * Tenant profiles with their name still encrypted.
     *
     * @param list<string> $ids
     * @return array<string, array<string, mixed>>
     */
    public function tenantProfiles(array $ids): array
    {
        return $this->keyed('SELECT id, user_id, tvms_reference, full_name_encrypted FROM tenant_profiles WHERE id IN (%s)', $ids);
    }

    /**
     * @param list<string> $ids
     * @return array<string, array<string, mixed>>
     */
    public function institutions(array $ids): array
    {
        return $this->keyed('SELECT id, name, code, type FROM institutions WHERE id IN (%s)', $ids);
    }

    /**
     * How POTVMS knows each of these wallets: address => 'signature' | 'demo_seed' (absent: nobody is linked to it).
     *
     * @param list<string> $addresses lowercase
     * @return array<string, string>
     */
    public function bindingSources(array $addresses): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($addresses)), 500) as $chunk) {
            $rows = $this->db->fetchAll(
                'SELECT address, source FROM chain_accounts WHERE address IN (' . Database::placeholders($chunk) . ')',
                $chunk,
            );
            foreach ($rows as $row) {
                $out[strtolower((string) $row['address'])] = (string) $row['source'];
            }
        }

        return $out;
    }

    /**
     * Rows of one query keyed by id, the id list bound in chunks (never interpolated).
     *
     * @param list<string> $ids
     * @return array<string, array<string, mixed>>
     */
    private function keyed(string $sql, array $ids): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
            foreach ($this->db->fetchAll(sprintf($sql, Database::placeholders($chunk)), $chunk) as $row) {
                $out[(string) $row['id']] = $row;
            }
        }

        return $out;
    }
}
