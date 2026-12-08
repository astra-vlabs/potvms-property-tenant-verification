<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Core\Uuid;

/**
 * tenancies and tenancy_status_history. Owned by the Tenancy module.
 *
 * Also holds the read-only property/unit queries the tenancy screens need (property
 * options, the property row lock used by the overlap rule) and the tenant dashboard's
 * count of valid certificates, so the Tenancy module does not depend on another module's
 * repository methods. Encrypted columns are returned as stored; services decrypt.
 */
final class TenancyRepository
{
    /** Statuses in which a tenancy occupies its property/unit (TC14 overlap rule). */
    public const OCCUPYING_STATUSES = ['awaiting_tenant_confirmation', 'active', 'disputed'];

    /** Far-future date standing in for an open-ended lease in range comparisons. */
    private const OPEN_END = '9999-12-31';

    private const DETAIL_SELECT = 'SELECT t.*, p.stand_number, p.address_encrypted, p.city, p.locality,
            p.occupancy_type AS property_occupancy, p.managed_by_institution_id,
            un.label AS unit_label, un.occupancy_type AS unit_occupancy,
            i.name AS landlord_institution_name,
            tp.tvms_reference, tp.full_name_encrypted, tp.trust_tier
       FROM tenancies t
       JOIN properties p ON p.id = t.property_id
       LEFT JOIN units un ON un.id = t.unit_id
       JOIN institutions i ON i.id = t.landlord_institution_id
       LEFT JOIN tenant_profiles tp ON tp.id = t.tenant_profile_id';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM tenancies WHERE id = ?', [$id]);
    }

    /**
     * Locking read of one tenancy for a status change inside a transaction.
     *
     * @return array<string, mixed>|null
     */
    public function findForUpdate(string $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM tenancies WHERE id = ? FOR UPDATE', [$id]);
    }

    /**
     * Tenancy joined with its property, unit, landlord institution and tenant profile.
     *
     * @return array<string, mixed>|null
     */
    public function findDetailed(string $id): ?array
    {
        return $this->db->fetchOne(self::DETAIL_SELECT . ' WHERE t.id = ?', [$id]);
    }

    /**
     * Open invitations addressed to a national ID hash that no profile has claimed yet.
     *
     * @return list<array<string, mixed>>
     */
    public function unclaimedInvitesForNationalIdHash(string $hash): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM tenancies
              WHERE invited_national_id_hash = ? AND tenant_profile_id IS NULL
                AND status IN (\'draft\', \'awaiting_tenant_confirmation\')
              FOR UPDATE',
            [$hash],
        );
    }

    /**
     * Link an invitation to the profile that has just registered (never overwrites a tenant).
     */
    public function attachTenant(string $tenancyId, string $tenantProfileId): void
    {
        $this->db->run(
            'UPDATE tenancies SET tenant_profile_id = ? WHERE id = ? AND tenant_profile_id IS NULL',
            [$tenantProfileId, $tenancyId],
        );
    }

    /**
     * Append a status change to the tenancy's history (history is never overwritten).
     */
    public function addHistory(string $tenancyId, ?string $fromStatus, string $toStatus, ?string $changedBy, ?string $reason): void
    {
        $this->db->insert('tenancy_status_history', [
            'id' => Uuid::v4(),
            'tenancy_id' => $tenancyId,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'changed_by' => $changedBy,
            'reason' => $reason,
        ]);
    }

    /**
     * Status history of a tenancy, oldest first, with the name and role of whoever changed it.
     *
     * @return list<array<string, mixed>>
     */
    public function history(string $tenancyId): array
    {
        return $this->db->fetchAll(
            'SELECT h.from_status, h.to_status, h.reason, h.created_at, h.changed_by,
                    us.display_name AS changed_by_name, us.role AS changed_by_role
               FROM tenancy_status_history h
               LEFT JOIN users us ON us.id = h.changed_by
              WHERE h.tenancy_id = ?
              ORDER BY h.created_at, h.id',
            [$tenancyId],
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    public function insert(array $row): void
    {
        $this->db->insert('tenancies', $row);
    }

    /**
     * @param array<string, mixed> $changes
     */
    public function update(string $id, array $changes): void
    {
        $this->db->updateById('tenancies', $id, $changes);
    }

    /**
     * Set a lifecycle timestamp column to the database clock and change the status in one statement.
     *
     * @param 'confirmed_at'|'rejected_at'|'ended_at' $timestampColumn
     * @param array<string, mixed> $changes other columns to set
     */
    public function transition(string $id, string $status, string $timestampColumn, array $changes = []): void
    {
        $changes = ['status' => $status, $timestampColumn => $this->db->now()] + $changes;
        $this->db->updateById('tenancies', $id, $changes);
    }

    /**
     * Page of an institution's tenancies, newest first, optionally filtered.
     *
     * @return list<array<string, mixed>>
     */
    public function searchForInstitution(string $institutionId, ?string $status, ?string $propertyId, int $limit, int $offset): array
    {
        [$where, $params] = $this->institutionWhere($institutionId, $status, $propertyId);
        $params[] = $limit;
        $params[] = $offset;

        return $this->db->fetchAll(
            'SELECT t.id, t.reference, t.status, t.start_date, t.end_date, t.created_at, t.tenant_profile_id,
                    p.stand_number, un.label AS unit_label, tp.tvms_reference, tp.full_name_encrypted
               FROM tenancies t
               JOIN properties p ON p.id = t.property_id
               LEFT JOIN units un ON un.id = t.unit_id
               LEFT JOIN tenant_profiles tp ON tp.id = t.tenant_profile_id
             ' . $where . ' ORDER BY t.created_at DESC, t.reference LIMIT ? OFFSET ?',
            $params,
        );
    }

    /**
     * Number of an institution's tenancies matching the same filters as searchForInstitution().
     */
    public function countForInstitution(string $institutionId, ?string $status, ?string $propertyId): int
    {
        [$where, $params] = $this->institutionWhere($institutionId, $status, $propertyId);

        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM tenancies t ' . $where, $params);
    }

    /**
     * Confirmed occupancies (active or disputed tenancies) of an institution, for its tenant
     * list. `upcoming` is 1 when the start date is still in the future (database clock): that
     * tenant has not moved in yet.
     *
     * @return list<array<string, mixed>>
     */
    public function currentForInstitution(string $institutionId): array
    {
        return $this->db->fetchAll(
            'SELECT t.id, t.reference, t.status, t.start_date, t.end_date, t.confirmed_at,
                    (t.start_date > CURDATE()) AS upcoming,
                    p.stand_number, un.label AS unit_label, tp.tvms_reference, tp.full_name_encrypted
               FROM tenancies t
               JOIN properties p ON p.id = t.property_id
               LEFT JOIN units un ON un.id = t.unit_id
               JOIN tenant_profiles tp ON tp.id = t.tenant_profile_id
              WHERE t.landlord_institution_id = ? AND t.status IN (\'active\', \'disputed\')
              ORDER BY p.stand_number, un.label, t.start_date',
            [$institutionId],
        );
    }

    /**
     * Every tenancy of one tenant profile (with property, unit and landlord), newest first.
     * Drafts are the landlord's work in progress and are never shown to the tenant.
     * `upcoming` is 1 when the start date is still in the future (database clock).
     *
     * @return list<array<string, mixed>>
     */
    public function forTenant(string $tenantProfileId): array
    {
        return $this->db->fetchAll(
            'SELECT t.id, t.reference, t.status, t.start_date, t.end_date, t.moved_out_on, t.confirmed_at, t.created_at,
                    (t.start_date > CURDATE()) AS upcoming,
                    p.stand_number, p.city, un.label AS unit_label, i.name AS landlord_institution_name
               FROM tenancies t
               JOIN properties p ON p.id = t.property_id
               LEFT JOIN units un ON un.id = t.unit_id
               JOIN institutions i ON i.id = t.landlord_institution_id
              WHERE t.tenant_profile_id = ? AND t.status <> \'draft\'
              ORDER BY t.created_at DESC, t.reference',
            [$tenantProfileId],
        );
    }

    /**
     * Minimal-disclosure tenancy statistics for landlord tenant lookup: counts only, plus the
     * earliest start date of a confirmed tenancy that has not begun yet (database clock). A
     * tenancy starting in the future is upcoming, never "currently housed".
     *
     * @return array{past: int, current: bool, upcoming_start: string|null}
     */
    public function lookupStats(string $tenantProfileId): array
    {
        $row = $this->db->fetchOne(
            'SELECT COALESCE(SUM(status IN (\'ended\', \'terminated\')), 0) AS past,
                    COALESCE(SUM(status IN (\'active\', \'disputed\') AND start_date <= CURDATE()), 0) AS current_count,
                    MIN(CASE WHEN status IN (\'active\', \'disputed\') AND start_date > CURDATE() THEN start_date END) AS upcoming_start
               FROM tenancies WHERE tenant_profile_id = ?',
            [$tenantProfileId],
        ) ?? [];

        return [
            'past' => (int) ($row['past'] ?? 0),
            'current' => (int) ($row['current_count'] ?? 0) > 0,
            'upcoming_start' => isset($row['upcoming_start']) ? substr((string) $row['upcoming_start'], 0, 10) : null,
        ];
    }

    /**
     * Ids of active tenancies whose fixed end date is before today (database clock).
     *
     * @return list<string>
     */
    public function expiredActiveIds(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT id FROM tenancies
              WHERE status = \'active\' AND end_date IS NOT NULL AND end_date < CURDATE()
              ORDER BY end_date, id',
        );

        return array_map(static fn (array $row): string => (string) $row['id'], $rows);
    }

    /**
     * Occupying tenancies on the same property and unit (NULL-safe) whose date range overlaps
     * [start, end] (a NULL end is open-ended). A locking read, so rows committed by other
     * transactions after this one began are seen; call it after lockProperty().
     *
     * @return list<array<string, mixed>>
     */
    public function overlappingForUpdate(string $propertyId, ?string $unitId, string $startDate, ?string $endDate, ?string $excludeId): array
    {
        $statuses = self::OCCUPYING_STATUSES;

        return $this->db->fetchAll(
            'SELECT id, reference, status, start_date, end_date, tenant_profile_id, invited_national_id_hash,
                    landlord_institution_id
               FROM tenancies
              WHERE property_id = ? AND unit_id <=> ? AND id <> ?
                AND status IN (' . Database::placeholders($statuses) . ')
                AND start_date <= ?
                AND COALESCE(end_date, ?) >= ?
              FOR UPDATE',
            array_merge(
                [$propertyId, $unitId, $excludeId ?? ''],
                $statuses,
                [$endDate ?? self::OPEN_END, self::OPEN_END, $startDate],
            ),
        );
    }

    /**
     * Lock a property row: serialises every invite/confirm/renew on that property so the
     * overlap check and the write that follows it cannot interleave (TC14).
     *
     * @return array<string, mixed>|null
     */
    public function lockProperty(string $propertyId): ?array
    {
        return $this->db->fetchOne('SELECT * FROM properties WHERE id = ? FOR UPDATE', [$propertyId]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findUnit(string $unitId): ?array
    {
        return $this->db->fetchOne('SELECT * FROM units WHERE id = ?', [$unitId]);
    }

    /**
     * Properties an institution currently manages (for the tenancy form and filters).
     *
     * @return list<array<string, mixed>>
     */
    public function propertiesManagedBy(string $institutionId): array
    {
        return $this->db->fetchAll(
            'SELECT id, stand_number, city, locality, occupancy_type, endorsement_status
               FROM properties WHERE managed_by_institution_id = ? ORDER BY stand_number',
            [$institutionId],
        );
    }

    /**
     * Active units of the properties an institution manages.
     *
     * @return list<array<string, mixed>>
     */
    public function activeUnitsManagedBy(string $institutionId): array
    {
        return $this->db->fetchAll(
            'SELECT un.id, un.property_id, un.label, un.occupancy_type, p.stand_number
               FROM units un
               JOIN properties p ON p.id = un.property_id
              WHERE p.managed_by_institution_id = ? AND un.status = \'active\'
              ORDER BY p.stand_number, un.label',
            [$institutionId],
        );
    }

    /**
     * Read-only count of a tenant's currently valid certificates (tenant dashboard).
     */
    public function countValidCertificatesForTenant(string $tenantProfileId): int
    {
        return (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM certificates
              WHERE tenant_profile_id = ? AND status = \'valid\' AND expires_at > NOW()',
            [$tenantProfileId],
        );
    }

    /**
     * @return array{0: string, 1: list<mixed>}
     */
    private function institutionWhere(string $institutionId, ?string $status, ?string $propertyId): array
    {
        $clauses = ['t.landlord_institution_id = ?'];
        $params = [$institutionId];
        if ($status !== null) {
            $clauses[] = 't.status = ?';
            $params[] = $status;
        }
        if ($propertyId !== null) {
            $clauses[] = 't.property_id = ?';
            $params[] = $propertyId;
        }

        return ['WHERE ' . implode(' AND ', $clauses), $params];
    }
}
