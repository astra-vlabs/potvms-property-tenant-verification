<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * Read-only access to the domain rows the chain layer commits to (CHAIN-ARCHITECTURE.md §4): each
 * method returns the columns ChainRecordBuilder needs plus the state (status, dates, parties) the
 * anchoring logic decides on. It never writes: domain rows change only through their own services.
 */
final class ChainRecordRepository
{
    private const PROPERTY_COLUMNS = 'p.id, p.stand_number, p.address_encrypted, p.city, p.locality, p.property_type,
        p.occupancy_type, p.endorsement_status, p.endorsed_at, p.managed_by_institution_id, p.created_at';

    private const TENANCY_COLUMNS = 't.id, t.reference, t.property_id, t.unit_id, t.tenant_profile_id, t.landlord_institution_id,
        t.start_date, t.end_date, t.status, t.confirmed_at, t.rejected_at, t.ended_at, t.moved_out_on, t.created_at,
        tp.user_id AS tenant_user_id';

    private const CERTIFICATE_COLUMNS = 'c.id, c.reference, c.tenancy_id, c.tenant_profile_id, c.token_encrypted,
        c.holder_name_encrypted, c.certified_address_encrypted, c.certified_city, c.certified_unit_label,
        c.disclose_address, c.issued_at, c.expires_at, c.status, c.revoked_at, c.revoked_by,
        ru.role AS revoked_by_role, t.status AS tenancy_status, t.ended_at AS tenancy_ended_at';

    private const ZRP_COLUMNS = 'r.id, r.reference, r.officer_user_id, r.institution_id, r.docket_reference_encrypted,
        r.lawful_purpose_encrypted, r.requested_scope, r.approved_scope, r.requested_expires_at, r.expires_at, r.status,
        r.decided_by, r.decided_at, r.revoked_by, r.revoked_at, r.created_at';

    public function __construct(private readonly Database $db)
    {
    }

    // ------------------------------------------------------------------ single records

    /**
     * @return array<string, mixed>|null
     */
    public function institution(string $id): ?array
    {
        return $this->db->fetchOne('SELECT id, code, type, access_level, status FROM institutions WHERE id = ?', [$id]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function property(string $id): ?array
    {
        return $this->db->fetchOne('SELECT ' . self::PROPERTY_COLUMNS . ' FROM properties p WHERE p.id = ?', [$id]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function tenancy(string $id): ?array
    {
        return $this->db->fetchOne(
            'SELECT ' . self::TENANCY_COLUMNS . ' FROM tenancies t LEFT JOIN tenant_profiles tp ON tp.id = t.tenant_profile_id WHERE t.id = ?',
            [$id],
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function certificate(string $id): ?array
    {
        return $this->db->fetchOne(
            'SELECT ' . self::CERTIFICATE_COLUMNS . '
               FROM certificates c
               JOIN tenancies t ON t.id = c.tenancy_id
               LEFT JOIN users ru ON ru.id = c.revoked_by
              WHERE c.id = ?',
            [$id],
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function zrpRequest(string $id): ?array
    {
        $row = $this->db->fetchOne('SELECT ' . self::ZRP_COLUMNS . ' FROM investigative_access_requests r WHERE r.id = ?', [$id]);

        return $row === null ? null : $row + ['subjects' => $this->zrpSubjects([$id])[$id] ?? []];
    }

    /**
     * The subjects of requests, as a zrp_request v2 record commits them (CHAIN-ARCHITECTURE.md §18): per request,
     * every subject row whatever its status (the set the officer asked for), with its identifier kind (which lookup
     * hash is set) and the encrypted normalised identifier. Lookup hashes are never committed; they are returned so
     * a caller can check a row against its own identifier.
     *
     * @param list<string> $requestIds
     * @return array<string, list<array{id: string, kind: string, identifier_encrypted: string|null,
     *     national_id_hash: string|null, passport_hash: string|null, status: string}>> request id => subjects
     */
    public function zrpSubjects(array $requestIds): array
    {
        $requestIds = array_values(array_unique($requestIds));
        $out = [];
        foreach (array_chunk($requestIds, 500) as $chunk) {
            $rows = $this->db->fetchAll(
                'SELECT id, request_id, subject_national_id_hash, subject_passport_hash, subject_identifier_encrypted, status
                   FROM investigative_access_subjects
                  WHERE request_id IN (' . Database::placeholders($chunk) . ')
                  ORDER BY created_at, id',
                $chunk,
            );
            foreach ($rows as $row) {
                $out[(string) $row['request_id']][] = [
                    'id' => (string) $row['id'],
                    'kind' => $row['subject_national_id_hash'] !== null ? 'national_id' : 'passport',
                    'identifier_encrypted' => $row['subject_identifier_encrypted'] === null ? null : (string) $row['subject_identifier_encrypted'],
                    'national_id_hash' => $row['subject_national_id_hash'] === null ? null : (string) $row['subject_national_id_hash'],
                    'passport_hash' => $row['subject_passport_hash'] === null ? null : (string) $row['subject_passport_hash'],
                    'status' => (string) $row['status'],
                ];
            }
        }

        return $out;
    }

    /**
     * An audit_logs row, every column exactly as stored (text columns are raw bytes; see RCS-1 §12).
     *
     * @return array<string, mixed>|null
     */
    public function auditLog(string $id): ?array
    {
        return $this->db->fetchOne(
            'SELECT id, actor_user_id, actor_institution_id, actor_role, action, subject_type, subject_id, outcome, purpose,
                    query_digest, ip_address, user_agent, context, created_at
               FROM audit_logs WHERE id = ?',
            [$id],
        );
    }

    // ------------------------------------------------------------------ whole register (demo seeding)

    /**
     * @param list<string> $ids
     * @return array<string, array<string, mixed>> id => institution
     */
    public function institutions(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $rows = $this->db->fetchAll(
                'SELECT id, code, type, access_level, status FROM institutions
                  WHERE id IN (' . Database::placeholders($chunk) . ')
                  ORDER BY created_at, id',
                $chunk,
            );
            foreach ($rows as $row) {
                $out[(string) $row['id']] = $row;
            }
        }

        return $out;
    }

    /**
     * Every property, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function properties(): array
    {
        return $this->db->fetchAll('SELECT ' . self::PROPERTY_COLUMNS . ' FROM properties p ORDER BY p.created_at, p.id');
    }

    /**
     * Every tenancy by start date, with the tenant's user id, who moved it to 'rejected' (if anyone) and
     * whether it ended out of a dispute.
     *
     * @return list<array<string, mixed>>
     */
    public function tenancies(): array
    {
        return $this->db->fetchAll(
            'SELECT ' . self::TENANCY_COLUMNS . ',
                    (SELECT h.changed_by FROM tenancy_status_history h
                      WHERE h.tenancy_id = t.id AND h.to_status = ?
                      ORDER BY h.created_at DESC LIMIT 1) AS rejected_by,
                    EXISTS (SELECT 1 FROM tenancy_status_history h
                             WHERE h.tenancy_id = t.id AND h.from_status = ? AND h.to_status IN (?, ?)) AS ended_from_dispute
               FROM tenancies t
               LEFT JOIN tenant_profiles tp ON tp.id = t.tenant_profile_id
              ORDER BY t.start_date, t.created_at, t.id',
            ['rejected', 'disputed', 'ended', 'terminated'],
        );
    }

    /**
     * Every certificate by issue time, with its tenancy's status and end, and the role of whoever revoked it.
     *
     * @return list<array<string, mixed>>
     */
    public function certificates(): array
    {
        return $this->db->fetchAll(
            'SELECT ' . self::CERTIFICATE_COLUMNS . '
               FROM certificates c
               JOIN tenancies t ON t.id = c.tenancy_id
               LEFT JOIN users ru ON ru.id = c.revoked_by
              ORDER BY c.issued_at, c.id',
        );
    }

    /**
     * Every ZRP investigative access request, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function zrpRequests(): array
    {
        $rows = $this->db->fetchAll('SELECT ' . self::ZRP_COLUMNS . ' FROM investigative_access_requests r ORDER BY r.created_at, r.id');
        $subjects = $this->zrpSubjects(array_map(static fn (array $r): string => (string) $r['id'], $rows));

        return array_map(static fn (array $r): array => $r + ['subjects' => $subjects[(string) $r['id']] ?? []], $rows);
    }

    /**
     * The latest approved extension of each request that has one: request_id => {decided_by,
     * requested_expires_at, decided_at}.
     *
     * @return array<string, array<string, mixed>>
     */
    public function approvedExtensions(): array
    {
        $out = [];
        $rows = $this->db->fetchAll(
            'SELECT request_id, decided_by, requested_expires_at, decided_at
               FROM investigative_extensions WHERE status = ? ORDER BY decided_at, id',
            ['approved'],
        );
        foreach ($rows as $row) {
            $out[(string) $row['request_id']] = $row;
        }

        return $out;
    }
}
