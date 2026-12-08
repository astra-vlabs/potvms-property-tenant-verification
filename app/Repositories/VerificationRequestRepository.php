<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * verification_requests: a tenant's request for a Proof of Residence Certificate (§5.6),
 * plus the tenancy/property/holder reads the eligibility rules need.
 * Encrypted columns are returned as stored; services decrypt only what a screen needs.
 */
final class VerificationRequestRepository
{
    /** Statuses in which a request is still waiting for the tenant or the administrator. */
    public const OPEN_STATUSES = ['requested', 'under_review', 'more_info_requested'];

    private const DETAIL_SELECT = 'SELECT vr.*,
            t.reference AS tenancy_reference, t.status AS tenancy_status, t.start_date AS tenancy_start_date,
            t.end_date AS tenancy_end_date, t.property_id,
            p.stand_number, p.city, p.locality, p.address_encrypted, p.endorsement_status, u.label AS unit_label,
            tp.tvms_reference, tp.full_name_encrypted, tp.trust_tier, tp.user_id AS tenant_user_id,
            du.display_name AS decided_by_name
       FROM verification_requests vr
       JOIN tenancies t ON t.id = vr.tenancy_id
       JOIN properties p ON p.id = t.property_id
       LEFT JOIN units u ON u.id = t.unit_id
       JOIN tenant_profiles tp ON tp.id = vr.tenant_profile_id
       LEFT JOIN users du ON du.id = vr.decided_by';

    /** A tenancy with everything the certificate eligibility rules look at. */
    private const TENANCY_SELECT = 'SELECT t.id, t.reference, t.status, t.start_date, t.end_date, t.tenant_profile_id,
            t.property_id, t.unit_id,
            (t.end_date IS NOT NULL AND t.end_date < CURDATE()) AS end_date_passed,
            (t.start_date > CURDATE()) AS start_date_future,
            p.stand_number, p.city, p.locality, p.address_encrypted, p.endorsement_status, u.label AS unit_label,
            tp.trust_tier, tp.user_id AS tenant_user_id, tp.tvms_reference, tp.full_name_encrypted
       FROM tenancies t
       JOIN properties p ON p.id = t.property_id
       LEFT JOIN units u ON u.id = t.unit_id
       LEFT JOIN tenant_profiles tp ON tp.id = t.tenant_profile_id';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param array<string, mixed> $row
     */
    public function insert(array $row): void
    {
        $this->db->insert('verification_requests', $row);
    }

    /**
     * Request with tenancy, property, unit and holder details.
     *
     * @return array<string, mixed>|null
     */
    public function findDetailed(string $id): ?array
    {
        return $this->db->fetchOne(self::DETAIL_SELECT . ' WHERE vr.id = ?', [$id]);
    }

    /**
     * Bare row with the holder's user id, locked for a status change.
     *
     * @return array<string, mixed>|null
     */
    public function findForUpdate(string $id): ?array
    {
        return $this->db->fetchOne(
            'SELECT vr.*, tp.user_id AS tenant_user_id
               FROM verification_requests vr JOIN tenant_profiles tp ON tp.id = vr.tenant_profile_id
              WHERE vr.id = ? FOR UPDATE',
            [$id],
        );
    }

    /**
     * @param array<string, mixed> $changes
     */
    public function update(string $id, array $changes): void
    {
        $this->db->updateById('verification_requests', $id, $changes);
    }

    /**
     * Whether a tenancy already has a request waiting for a decision.
     */
    public function hasOpenForTenancy(string $tenancyId): bool
    {
        return $this->db->fetchValue(
            'SELECT 1 FROM verification_requests WHERE tenancy_id = ? AND status IN ('
                . Database::placeholders(self::OPEN_STATUSES) . ') LIMIT 1',
            array_merge([$tenancyId], self::OPEN_STATUSES),
        ) !== null;
    }

    /**
     * A tenant's requests, newest first, with the certificate issued for each (if any).
     *
     * @return list<array<string, mixed>>
     */
    public function forTenantProfile(string $tenantProfileId): array
    {
        return $this->db->fetchAll(
            'SELECT vr.id, vr.reference, vr.status, vr.disclose_address, vr.created_at, vr.decided_at,
                    t.reference AS tenancy_reference, p.stand_number, p.city, u.label AS unit_label,
                    c.id AS certificate_id, c.reference AS certificate_reference
               FROM verification_requests vr
               JOIN tenancies t ON t.id = vr.tenancy_id
               JOIN properties p ON p.id = t.property_id
               LEFT JOIN units u ON u.id = t.unit_id
               LEFT JOIN certificates c ON c.verification_request_id = vr.id
              WHERE vr.tenant_profile_id = ?
              ORDER BY vr.created_at DESC',
            [$tenantProfileId],
        );
    }

    /**
     * Administrator queue, oldest first (first come, first served).
     *
     * @param list<string> $statuses
     * @return list<array<string, mixed>>
     */
    public function queue(array $statuses, int $limit, int $offset): array
    {
        $params = array_merge($statuses, [$limit, $offset]);

        return $this->db->fetchAll(
            'SELECT vr.id, vr.reference, vr.status, vr.created_at, vr.updated_at, vr.decided_at,
                    t.reference AS tenancy_reference, p.stand_number, p.city, p.endorsement_status,
                    u.label AS unit_label, tp.tvms_reference, tp.trust_tier
               FROM verification_requests vr
               JOIN tenancies t ON t.id = vr.tenancy_id
               JOIN properties p ON p.id = t.property_id
               LEFT JOIN units u ON u.id = t.unit_id
               JOIN tenant_profiles tp ON tp.id = vr.tenant_profile_id
              WHERE vr.status IN (' . Database::placeholders($statuses) . ')
              ORDER BY vr.created_at ASC, vr.reference ASC
              LIMIT ? OFFSET ?',
            $params,
        );
    }

    /**
     * @param list<string> $statuses
     */
    public function countQueue(array $statuses): int
    {
        return (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM verification_requests WHERE status IN (' . Database::placeholders($statuses) . ')',
            $statuses,
        );
    }

    /**
     * Supporting evidence an administrator may open while reviewing: documents attached to the
     * request itself, the holder's identity documents and the tenancy's lease.
     *
     * @return list<array<string, mixed>>
     */
    public function supportingDocuments(string $requestId, string $tenantProfileId, string $tenancyId): array
    {
        return $this->db->fetchAll(
            'SELECT id, owner_type, document_type, original_name, mime_type, size_bytes, created_at
               FROM documents
              WHERE (owner_type = ? AND owner_id = ?)
                 OR (owner_type = ? AND owner_id = ?)
                 OR (owner_type = ? AND owner_id = ?)
              ORDER BY created_at DESC',
            ['verification_request', $requestId, 'tenant_profile', $tenantProfileId, 'tenancy', $tenancyId],
        );
    }

    /**
     * A tenancy with the property, unit and holder fields the eligibility rules check.
     * With $lock the tenancy row is read with FOR UPDATE, so it cannot end while a
     * certificate is being issued on it.
     *
     * @return array<string, mixed>|null
     */
    public function tenancyForCertificate(string $tenancyId, bool $lock = false): ?array
    {
        if ($lock && $this->db->fetchValue('SELECT id FROM tenancies WHERE id = ? FOR UPDATE', [$tenancyId]) === null) {
            return null;
        }

        return $this->db->fetchOne(self::TENANCY_SELECT . ' WHERE t.id = ?', [$tenancyId]);
    }

    /**
     * A tenant's active tenancies (the only ones a certificate can be requested for), with flags
     * for those that have not started yet and those that already have an open request.
     *
     * @return list<array<string, mixed>>
     */
    public function activeTenanciesForProfile(string $tenantProfileId): array
    {
        return $this->db->fetchAll(
            'SELECT t.id, t.reference, t.start_date, t.end_date, p.stand_number, p.city, p.locality,
                    p.endorsement_status, u.label AS unit_label, (t.start_date > CURDATE()) AS not_started,
                    EXISTS (SELECT 1 FROM verification_requests vr
                             WHERE vr.tenancy_id = t.id
                               AND vr.status IN (' . Database::placeholders(self::OPEN_STATUSES) . ')) AS has_open_request
               FROM tenancies t
               JOIN properties p ON p.id = t.property_id
               LEFT JOIN units u ON u.id = t.unit_id
              WHERE t.tenant_profile_id = ? AND t.status = ?
              ORDER BY t.start_date DESC',
            array_merge(self::OPEN_STATUSES, [$tenantProfileId, 'active']),
        );
    }
}
