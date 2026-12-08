<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * Property-level history for the ZIMRA and council lookups (new-upgrade/LOOKUPS-PLAN.md): a property by stand,
 * its units, its confirmed tenancies (dates and status only, never a tenant column), its management history, the
 * households that lived in it (dates and member periods only), and a landlord entity's portfolio.
 *
 * No query here selects a tenant profile, a tenant's name or identity, or a member's name.
 */
final class PropertyHistoryRepository
{
    private const LET_STATUSES = '(\'active\', \'ended\', \'terminated\', \'disputed\')';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * A property by its normalised stand number, with its managing institution.
     *
     * @return array<string, mixed>|null
     */
    public function findByStand(string $standNumber): ?array
    {
        return $this->db->fetchOne(
            'SELECT p.id, p.stand_number, p.city, p.locality, p.ward, p.property_type, p.occupancy_type,
                    p.endorsement_status, p.endorsed_at, p.created_at, p.managed_by_institution_id,
                    i.name AS manager_name, i.type AS manager_type, i.code AS manager_code,
                    eu.role AS endorser_role, ei.name AS endorser_institution, ei.type AS endorser_institution_type
               FROM properties p
               JOIN institutions i ON i.id = p.managed_by_institution_id
               LEFT JOIN users eu ON eu.id = p.endorsed_by
               LEFT JOIN institutions ei ON ei.id = eu.institution_id
              WHERE p.stand_number = ?',
            [$standNumber],
        );
    }

    /**
     * Active and inactive units of a property.
     *
     * @return list<array{id: string, label: string, status: string}>
     */
    public function units(string $propertyId): array
    {
        /** @var list<array{id: string, label: string, status: string}> */
        return $this->db->fetchAll('SELECT id, label, status FROM units WHERE property_id = ? ORDER BY label', [$propertyId]);
    }

    /**
     * Confirmed tenancies of the given properties: where and when only (no tenant column).
     *
     * @param list<string> $propertyIds
     * @return list<array<string, mixed>>
     */
    public function lettings(array $propertyIds): array
    {
        if ($propertyIds === []) {
            return [];
        }

        return $this->db->fetchAll(
            'SELECT t.property_id, t.unit_id, t.start_date, t.end_date, t.moved_out_on, DATE(t.ended_at) AS ended_on,
                    CASE WHEN t.status = \'active\' AND t.start_date > CURDATE() THEN \'upcoming\' ELSE t.status END AS status
               FROM tenancies t
              WHERE t.property_id IN (' . Database::placeholders($propertyIds) . ') AND t.status IN ' . self::LET_STATUSES . '
              ORDER BY t.start_date',
            $propertyIds,
        );
    }

    /**
     * The property's management history, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function management(string $propertyId): array
    {
        return $this->db->fetchAll(
            'SELECT h.from_date, h.to_date, i.name, i.type, i.code
               FROM property_management_history h JOIN institutions i ON i.id = h.institution_id
              WHERE h.property_id = ?
              ORDER BY h.from_date, h.created_at',
            [$propertyId],
        );
    }

    /**
     * Households that lived in the property, one row per membership period (dates only, no names).
     *
     * @return list<array<string, mixed>>
     */
    public function householdPeriods(string $propertyId): array
    {
        return $this->db->fetchAll(
            'SELECT h.id AS household_id, h.status, h.created_at, h.verified_at, h.dissolved_at,
                    m.registered_at, m.delisted_at
               FROM households h
               JOIN tenancies t ON t.id = h.tenancy_id
               JOIN household_members m ON m.household_id = h.id
              WHERE t.property_id = ?
              ORDER BY h.created_at, m.registered_at',
            [$propertyId],
        );
    }

    /**
     * A landlord entity (individual landlord or managing agency) by its institution code.
     *
     * @return array<string, mixed>|null
     */
    public function landlordEntity(string $code): ?array
    {
        return $this->db->fetchOne(
            'SELECT id, name, code, type, status, created_at FROM institutions
              WHERE code = ? AND type IN (\'individual_landlord\', \'managing_agency\')',
            [strtoupper(trim($code))],
        );
    }

    /**
     * Properties an entity manages now or managed before (from the management history), with the dates.
     *
     * @return list<array<string, mixed>>
     */
    public function portfolio(string $institutionId): array
    {
        return $this->db->fetchAll(
            'SELECT p.id, p.stand_number, p.city, p.locality, p.property_type, p.occupancy_type, p.endorsement_status,
                    (p.managed_by_institution_id = ?) AS managed_now,
                    MIN(h.from_date) AS managed_from, MAX(COALESCE(h.to_date, \'9999-12-31\')) AS managed_to,
                    (SELECT COUNT(*) FROM units u WHERE u.property_id = p.id AND u.status = \'active\') AS active_units
               FROM property_management_history h
               JOIN properties p ON p.id = h.property_id
              WHERE h.institution_id = ?
              GROUP BY p.id, p.stand_number, p.city, p.locality, p.property_type, p.occupancy_type, p.endorsement_status,
                       p.managed_by_institution_id
              ORDER BY p.city, p.stand_number',
            [$institutionId, $institutionId],
        );
    }

    /**
     * Confirmed tenancies the entity created as landlord (dates only).
     *
     * @return list<array<string, mixed>>
     */
    public function entityLettings(string $institutionId): array
    {
        return $this->db->fetchAll(
            'SELECT t.property_id, t.unit_id, t.start_date, t.end_date, t.moved_out_on, DATE(t.ended_at) AS ended_on,
                    CASE WHEN t.status = \'active\' AND t.start_date > CURDATE() THEN \'upcoming\' ELSE t.status END AS status
               FROM tenancies t
              WHERE t.landlord_institution_id = ? AND t.status IN ' . self::LET_STATUSES . '
              ORDER BY t.start_date',
            [$institutionId],
        );
    }
}
