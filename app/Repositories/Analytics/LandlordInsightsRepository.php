<?php

declare(strict_types=1);

namespace App\Repositories\Analytics;

use App\Core\Database;

/**
 * Live aggregates for the landlord's insights page (/landlord/insights), beside the ones
 * LandlordAnalyticsRepository already computes for the dashboard.
 *
 * Scope is the same as there: ONE institution, and both conditions wherever a tenancy meets a property
 * (the institution created the tenancy AND manages the property today), so a transferred property never
 * leaks its old tenancies. Households are counted only through such a current tenancy. Nothing personal is
 * selected: dates, statuses, relationships and counts only; no name, no identity number, no date of birth.
 */
final class LandlordInsightsRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * The start date and the property's city of each of the institution's current tenancies (for the tenure
     * bands, the mean tenure and the comparison with each city).
     *
     * @return list<array{start_date: string, city: string}>
     */
    public function currentTenancyStarts(string $institutionId): array
    {
        $shape = static fn (array $r): array => ['start_date' => (string) $r['start_date'], 'city' => (string) $r['city']];

        return array_map($shape, $this->db->fetchAll(
            'SELECT t.start_date, p.city FROM tenancies t
               JOIN properties p ON p.id = t.property_id
              WHERE t.landlord_institution_id = ? AND p.managed_by_institution_id = ?
                AND t.status IN (\'active\', \'disputed\') AND t.start_date <= CURDATE()',
            [$institutionId, $institutionId],
        ));
    }

    /**
     * Tenancies of the institution that entered "disputed", per month, from $fromDate (each tenancy once a month).
     *
     * @return array<string, int> keyed 'YYYY-MM'
     */
    public function disputesByMonth(string $institutionId, string $fromDate): array
    {
        $out = [];
        foreach (
            $this->db->fetchAll(
                'SELECT DATE_FORMAT(h.created_at, \'%Y-%m\') AS k, COUNT(DISTINCT h.tenancy_id) AS n
                   FROM tenancy_status_history h
                   JOIN tenancies t ON t.id = h.tenancy_id
                   JOIN properties p ON p.id = t.property_id
                  WHERE t.landlord_institution_id = ? AND p.managed_by_institution_id = ?
                    AND h.to_status = \'disputed\' AND h.created_at >= ?
                  GROUP BY k',
                [$institutionId, $institutionId, $fromDate],
            ) as $row
        ) {
            $out[(string) $row['k']] = (int) $row['n'];
        }

        return $out;
    }

    /**
     * The relationships of the active members of each verified household living in one of the institution's
     * current tenancies: household id → relationships (the head included). Ids join in memory only.
     *
     * @return array<string, list<string>>
     */
    public function householdRelationships(string $institutionId): array
    {
        $out = [];
        foreach (
            $this->db->fetchAll(
                'SELECT m.household_id, m.relationship
                   FROM household_members m
                   JOIN households h ON h.id = m.household_id
                   JOIN tenancies t ON t.id = h.tenancy_id
                   JOIN properties p ON p.id = t.property_id
                  WHERE t.landlord_institution_id = ? AND p.managed_by_institution_id = ?
                    AND h.status = \'active\' AND m.status = \'active\'
                    AND t.status IN (\'active\', \'disputed\') AND t.start_date <= CURDATE()',
                [$institutionId, $institutionId],
            ) as $row
        ) {
            $out[(string) $row['household_id']][] = (string) $row['relationship'];
        }

        return $out;
    }

    /**
     * Members who left, and members (other than heads) who joined, households in the institution's tenancies
     * since $fromDate.
     *
     * @return array{exits: int, joins: int}
     */
    public function memberMovement(string $institutionId, string $fromDate): array
    {
        $row = $this->db->fetchOne(
            'SELECT COALESCE(SUM(m.status IN (\'delisted\', \'transferred\') AND m.delisted_at >= ?), 0) AS exits_n,
                    COALESCE(SUM(m.relationship <> \'head_of_household\' AND m.registered_at >= ?), 0) AS joins_n
               FROM household_members m
               JOIN households h ON h.id = m.household_id
               JOIN tenancies t ON t.id = h.tenancy_id
               JOIN properties p ON p.id = t.property_id
              WHERE t.landlord_institution_id = ? AND p.managed_by_institution_id = ?',
            [$fromDate, $fromDate, $institutionId, $institutionId],
        );

        return ['exits' => (int) ($row['exits_n'] ?? 0), 'joins' => (int) ($row['joins_n'] ?? 0)];
    }
    /**
     * The area of each property the institution manages (city, locality, ward, district, province), keyed by
     * property id, for the location filter and the "By location" section. Areas only: no address, no stand number.
     *
     * @return array<string, array{city: string, locality: string|null, ward: string|null, district: string|null, province: string|null}>
     */
    public function propertyAreas(string $institutionId): array
    {
        $out = [];
        foreach (
            $this->db->fetchAll(
                'SELECT id, city, locality, ward, district, province FROM properties WHERE managed_by_institution_id = ?',
                [$institutionId],
            ) as $r
        ) {
            $blank = static fn (mixed $v): ?string => $v === null || trim((string) $v) === '' ? null : (string) $v;
            $out[(string) $r['id']] = [
                'city' => (string) $r['city'],
                'locality' => $blank($r['locality']),
                'ward' => $blank($r['ward']),
                'district' => $blank($r['district']),
                'province' => $blank($r['province']),
            ];
        }

        return $out;
    }

    /**
     * The institution's confirmed tenancies (both scope conditions): property, status, start date and the day the
     * tenant moved out (the recorded move-out date, or the day the tenancy was ended). Dates and statuses only.
     *
     * @return list<array{property_id: string, status: string, start_date: string, out_date: string|null}>
     */
    public function tenancyFacts(string $institutionId): array
    {
        return array_map(static fn (array $r): array => [
            'property_id' => (string) $r['property_id'],
            'status' => (string) $r['status'],
            'start_date' => (string) $r['start_date'],
            'out_date' => $r['out_date'] !== null ? (string) $r['out_date'] : null,
        ], $this->db->fetchAll(
            'SELECT t.property_id, t.status, t.start_date, COALESCE(t.moved_out_on, DATE(t.ended_at)) AS out_date
               FROM tenancies t
               JOIN properties p ON p.id = t.property_id
              WHERE t.landlord_institution_id = ? AND p.managed_by_institution_id = ?
                AND t.status IN (\'active\', \'disputed\', \'ended\', \'terminated\') AND t.confirmed_at IS NOT NULL',
            [$institutionId, $institutionId],
        ));
    }

    /**
     * Tenancies that entered "disputed" from $fromDate, per property and month (each tenancy once a month).
     *
     * @return list<array{property_id: string, month: string, n: int}>
     */
    public function disputesByPropertyMonth(string $institutionId, string $fromDate): array
    {
        return array_map(static fn (array $r): array => [
            'property_id' => (string) $r['property_id'],
            'month' => (string) $r['k'],
            'n' => (int) $r['n'],
        ], $this->db->fetchAll(
            'SELECT t.property_id, DATE_FORMAT(h.created_at, \'%Y-%m\') AS k, COUNT(DISTINCT h.tenancy_id) AS n
               FROM tenancy_status_history h
               JOIN tenancies t ON t.id = h.tenancy_id
               JOIN properties p ON p.id = t.property_id
              WHERE t.landlord_institution_id = ? AND p.managed_by_institution_id = ?
                AND h.to_status = \'disputed\' AND h.created_at >= ?
              GROUP BY t.property_id, k',
            [$institutionId, $institutionId, $fromDate],
        ));
    }

    /**
     * The verified households living in the institution's current tenancies: household id → its property and the
     * relationships of its active members (the head included). Ids join in memory only.
     *
     * @return array<string, array{property_id: string, relationships: list<string>}>
     */
    public function householdsByProperty(string $institutionId): array
    {
        $out = [];
        foreach (
            $this->db->fetchAll(
                'SELECT m.household_id, t.property_id, m.relationship
                   FROM household_members m
                   JOIN households h ON h.id = m.household_id
                   JOIN tenancies t ON t.id = h.tenancy_id
                   JOIN properties p ON p.id = t.property_id
                  WHERE t.landlord_institution_id = ? AND p.managed_by_institution_id = ?
                    AND h.status = \'active\' AND m.status = \'active\'
                    AND t.status IN (\'active\', \'disputed\') AND t.start_date <= CURDATE()',
                [$institutionId, $institutionId],
            ) as $row
        ) {
            $id = (string) $row['household_id'];
            $out[$id] ??= ['property_id' => (string) $row['property_id'], 'relationships' => []];
            $out[$id]['relationships'][] = (string) $row['relationship'];
        }

        return $out;
    }

    /**
     * Members who left, and members (other than heads) who joined, households in the institution's tenancies since
     * $fromDate, per property.
     *
     * @return array<string, array{exits: int, joins: int}>
     */
    public function memberMovementByProperty(string $institutionId, string $fromDate): array
    {
        $out = [];
        foreach (
            $this->db->fetchAll(
                'SELECT t.property_id,
                        COALESCE(SUM(m.status IN (\'delisted\', \'transferred\') AND m.delisted_at >= ?), 0) AS exits_n,
                        COALESCE(SUM(m.relationship <> \'head_of_household\' AND m.registered_at >= ?), 0) AS joins_n
                   FROM household_members m
                   JOIN households h ON h.id = m.household_id
                   JOIN tenancies t ON t.id = h.tenancy_id
                   JOIN properties p ON p.id = t.property_id
                  WHERE t.landlord_institution_id = ? AND p.managed_by_institution_id = ?
                  GROUP BY t.property_id',
                [$fromDate, $fromDate, $institutionId, $institutionId],
            ) as $r
        ) {
            $out[(string) $r['property_id']] = ['exits' => (int) $r['exits_n'], 'joins' => (int) $r['joins_n']];
        }

        return $out;
    }
}
