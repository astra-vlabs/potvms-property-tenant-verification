<?php

declare(strict_types=1);

namespace App\Repositories\Analytics;

use App\Core\Database;
use App\Repositories\RatingRepository;

/**
 * Read-only aggregates for the landlord workspace (dashboard, portfolio and property pages).
 *
 * Scope: every query is bound to ONE landlord institution and returns only what that
 * institution's landlords already see elsewhere (PropertyGuard / TenancyGuard): properties it
 * manages (properties.managed_by_institution_id) and tenancies it created
 * (tenancies.landlord_institution_id). Both conditions are applied wherever a tenancy is
 * joined to a property, so a property transferred away never leaks its old tenancies and
 * another institution's tenancies are never counted.
 *
 * Definitions (POTVMS.md §5.3, §5.5 and the "current residence" rule in docs/architecture-and-domain-rules.md):
 *  - a lettable SPACE is an active unit of a multi-occupancy property, or a single-occupancy
 *    property as a whole;
 *  - a space is OCCUPIED when it holds a tenancy in active/disputed whose start date is on or
 *    before today (database clock). A confirmed tenancy that starts later is upcoming, not
 *    occupying; a shared unit with several tenancies is still one space.
 *
 * No personal data is selected: references, stand numbers, unit labels, statuses, dates and
 * counts only. Date ranges are bounded and every value is a bound parameter.
 */
final class LandlordAnalyticsRepository
{
    /** Tenancy statuses that count as living there once the start date has come. */
    public const CURRENT_STATUSES = ['active', 'disputed'];

    /** Statuses a tenancy passes through once the tenant confirmed it. */
    private const CONFIRMED_STATUSES = ['active', 'disputed', 'ended', 'terminated'];

    /** Tenancy statuses that end a tenancy (a move-out date is recorded). */
    private const FINISHED_STATUSES = ['ended', 'terminated'];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Occupancy of every property the institution manages: lettable spaces, occupied spaces,
     * open invitations and units, with the property's endorsement status. Ordered by stand number.
     *
     * @return list<array{id: string, stand_number: string, city: string, locality: string|null, property_type: string,
     *     occupancy_type: string, endorsement_status: string, spaces: int, occupied: int, units_total: int}>
     */
    public function occupancyByProperty(string $institutionId): array
    {
        return array_map(
            static fn (array $row): array => self::occupancyRow($row),
            $this->db->fetchAll(
                self::OCCUPANCY_SELECT . ' WHERE p.managed_by_institution_id = ? ORDER BY p.stand_number',
                [$institutionId, $institutionId, $institutionId],
            ),
        );
    }

    /**
     * The same occupancy figures for a chosen set of the institution's properties (a portfolio
     * page). Ids that the institution does not manage are silently left out.
     *
     * @param list<string> $propertyIds
     * @return array<string, array{spaces: int, occupied: int, units_total: int}> keyed by property id
     */
    public function occupancyForProperties(string $institutionId, array $propertyIds): array
    {
        if ($propertyIds === []) {
            return [];
        }
        $rows = $this->db->fetchAll(
            self::OCCUPANCY_SELECT . ' WHERE p.managed_by_institution_id = ? AND p.id IN (' . Database::placeholders($propertyIds) . ')',
            array_merge([$institutionId, $institutionId, $institutionId], $propertyIds),
        );
        $out = [];
        foreach ($rows as $row) {
            $shaped = self::occupancyRow($row);
            $out[$shaped['id']] = ['spaces' => $shaped['spaces'], 'occupied' => $shaped['occupied'], 'units_total' => $shaped['units_total']];
        }

        return $out;
    }

    /**
     * Open tenancies per property, split the way the dashboard charts them: living there now,
     * confirmed but starting later, awaiting the tenant's confirmation, disputed.
     *
     * @return list<array{property_id: string, stand_number: string, current: int, upcoming: int, awaiting: int, disputed: int}>
     */
    public function openTenanciesByProperty(string $institutionId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT p.id AS property_id, p.stand_number,
                    COALESCE(SUM(t.status = \'active\' AND t.start_date <= CURDATE()), 0) AS current_n,
                    COALESCE(SUM(t.status IN (\'active\', \'disputed\') AND t.start_date > CURDATE()), 0) AS upcoming_n,
                    COALESCE(SUM(t.status = \'awaiting_tenant_confirmation\'), 0) AS awaiting_n,
                    COALESCE(SUM(t.status = \'disputed\' AND t.start_date <= CURDATE()), 0) AS disputed_n
               FROM tenancies t
               JOIN properties p ON p.id = t.property_id
              WHERE t.landlord_institution_id = ?
                AND p.managed_by_institution_id = ?
                AND t.status IN (\'active\', \'disputed\', \'awaiting_tenant_confirmation\')
              GROUP BY p.id, p.stand_number
              ORDER BY p.stand_number',
            [$institutionId, $institutionId],
        );

        return array_map(static fn (array $row): array => [
            'property_id' => (string) $row['property_id'],
            'stand_number' => (string) $row['stand_number'],
            'current' => (int) $row['current_n'],
            'upcoming' => (int) $row['upcoming_n'],
            'awaiting' => (int) $row['awaiting_n'],
            'disputed' => (int) $row['disputed_n'],
        ], $rows);
    }

    /**
     * Confirmed tenancies that started in each month from $fromDate to today (move-ins), keyed
     * 'YYYY-MM'. A tenancy whose start date is still ahead has not moved in and is not counted.
     *
     * @return array<string, int>
     */
    public function moveInsByMonth(string $institutionId, string $fromDate): array
    {
        $statuses = self::CONFIRMED_STATUSES;

        return $this->pairs($this->db->fetchAll(
            'SELECT DATE_FORMAT(t.start_date, \'%Y-%m\') AS k, COUNT(*) AS n
               FROM tenancies t
              WHERE t.landlord_institution_id = ?
                AND t.status IN (' . Database::placeholders($statuses) . ')
                AND t.confirmed_at IS NOT NULL
                AND t.start_date >= ? AND t.start_date <= CURDATE()
              GROUP BY k',
            array_merge([$institutionId], $statuses, [$fromDate]),
        ));
    }

    /**
     * Ended or terminated tenancies per month of the move-out (the recorded move-out date, or the
     * day the tenancy was ended when none was recorded), from $fromDate to today, keyed 'YYYY-MM'.
     *
     * @return array<string, int>
     */
    public function moveOutsByMonth(string $institutionId, string $fromDate): array
    {
        $statuses = self::FINISHED_STATUSES;

        return $this->pairs($this->db->fetchAll(
            'SELECT DATE_FORMAT(COALESCE(t.moved_out_on, DATE(t.ended_at)), \'%Y-%m\') AS k, COUNT(*) AS n
               FROM tenancies t
              WHERE t.landlord_institution_id = ?
                AND t.status IN (' . Database::placeholders($statuses) . ')
                AND COALESCE(t.moved_out_on, DATE(t.ended_at)) >= ?
                AND COALESCE(t.moved_out_on, DATE(t.ended_at)) <= CURDATE()
              GROUP BY k',
            array_merge([$institutionId], $statuses, [$fromDate]),
        ));
    }

    /**
     * How many tenants were living in the institution's properties on each given date (a
     * confirmed tenancy that had started and not yet been moved out of). Keyed by the date given.
     *
     * @param list<string> $dates 'YYYY-MM-DD', at most 24
     * @return array<string, int>
     */
    public function currentTenanciesOn(string $institutionId, array $dates): array
    {
        $dates = array_values(array_slice($dates, 0, 24));
        if ($dates === []) {
            return [];
        }
        $derived = implode(' UNION ALL ', array_fill(0, count($dates), 'SELECT CAST(? AS DATE) AS d'));
        $statuses = self::CONFIRMED_STATUSES;
        $rows = $this->db->fetchAll(
            'SELECT DATE_FORMAT(m.d, \'%Y-%m-%d\') AS k, COUNT(t.id) AS n
               FROM (' . $derived . ') m
               LEFT JOIN tenancies t
                 ON t.landlord_institution_id = ?
                AND t.status IN (' . Database::placeholders($statuses) . ')
                AND t.confirmed_at IS NOT NULL
                AND t.start_date <= m.d
                AND (t.status IN (\'active\', \'disputed\') OR COALESCE(t.moved_out_on, DATE(t.ended_at)) > m.d)
              GROUP BY m.d',
            array_merge($dates, [$institutionId], $statuses),
        );
        $out = array_fill_keys($dates, 0);

        return array_merge($out, $this->pairs($rows));
    }

    /**
     * Confirmed tenancies of the institution that the Ratings module would accept a rating for
     * and that the institution has not rated yet (the same rule as RatingRepository::rateableTenancies).
     */
    public function rateableCount(string $institutionId): int
    {
        $statuses = RatingRepository::RATEABLE_TENANCY_STATUSES;

        return (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM tenancies t
              WHERE t.landlord_institution_id = ?
                AND t.confirmed_at IS NOT NULL
                AND t.tenant_profile_id IS NOT NULL
                AND t.status IN (' . Database::placeholders($statuses) . ')
                AND NOT EXISTS (
                    SELECT 1 FROM ratings r WHERE r.tenancy_id = t.id AND r.landlord_institution_id = t.landlord_institution_id)',
            array_merge([$institutionId], $statuses),
        );
    }

    /**
     * The newest tenancy status changes on the institution's own tenancies of properties it still
     * manages (the history each tenancy page already shows the landlord), newest first, from
     * $sinceDate on. Creating a tenancy is a change with from_status NULL. No personal data:
     * references, stand numbers, unit labels, statuses, the time and who acted (by role only).
     *
     * @return list<array{tenancy_id: string, reference: string, stand_number: string, unit_label: string|null,
     *     status: string, from_status: string|null, to_status: string, at: string, actor: string}>
     */
    public function recentStatusEvents(string $institutionId, string $sinceDate, int $limit): array
    {
        $rows = $this->db->fetchAll(
            'SELECT h.tenancy_id, h.from_status, h.to_status, h.created_at, h.changed_by, us.role AS changed_by_role,
                    t.reference, t.status, p.stand_number, un.label AS unit_label
               FROM tenancy_status_history h
               JOIN tenancies t ON t.id = h.tenancy_id
               JOIN properties p ON p.id = t.property_id
               LEFT JOIN units un ON un.id = t.unit_id
               LEFT JOIN users us ON us.id = h.changed_by
              WHERE t.landlord_institution_id = ?
                AND p.managed_by_institution_id = ?
                AND h.created_at >= ?
              ORDER BY h.created_at DESC, h.id DESC
              LIMIT ?',
            [$institutionId, $institutionId, $sinceDate, max(1, min(100, $limit))],
        );

        return array_map(static fn (array $row): array => [
            'tenancy_id' => (string) $row['tenancy_id'],
            'reference' => (string) $row['reference'],
            'stand_number' => (string) $row['stand_number'],
            'unit_label' => $row['unit_label'] !== null ? (string) $row['unit_label'] : null,
            'status' => (string) $row['status'],
            'from_status' => $row['from_status'] !== null ? (string) $row['from_status'] : null,
            'to_status' => (string) $row['to_status'],
            'at' => (string) $row['created_at'],
            'actor' => self::actor($row['changed_by'], $row['changed_by_role']),
        ], $rows);
    }

    /**
     * The latest status change of each given tenancy (the activity feed describes what last
     * happened to the institution's most recently updated tenancies). Only tenancies the
     * institution created are read; ids of anyone else's tenancies are silently left out.
     * Creating a tenancy counts as a change (from_status NULL). Keyed by tenancy id.
     *
     * @param list<string> $tenancyIds
     * @return array<string, array{from_status: string|null, to_status: string, at: string, actor: string}>
     */
    public function latestStatusChanges(string $institutionId, array $tenancyIds): array
    {
        $tenancyIds = array_values(array_slice($tenancyIds, 0, 50));
        if ($tenancyIds === []) {
            return [];
        }
        $rows = $this->db->fetchAll(
            'SELECT h.tenancy_id, h.from_status, h.to_status, h.created_at, h.changed_by, us.role AS changed_by_role
               FROM tenancy_status_history h
               JOIN tenancies t ON t.id = h.tenancy_id
               LEFT JOIN users us ON us.id = h.changed_by
              WHERE t.landlord_institution_id = ?
                AND h.tenancy_id IN (' . Database::placeholders($tenancyIds) . ')
              ORDER BY h.created_at DESC, h.id DESC',
            array_merge([$institutionId], $tenancyIds),
        );
        $out = [];
        foreach ($rows as $row) {
            $id = (string) $row['tenancy_id'];
            if (isset($out[$id])) {
                continue;
            }
            $out[$id] = [
                'from_status' => $row['from_status'] !== null ? (string) $row['from_status'] : null,
                'to_status' => (string) $row['to_status'],
                'at' => (string) $row['created_at'],
                'actor' => self::actor($row['changed_by'], $row['changed_by_role']),
            ];
        }

        return $out;
    }

    /**
     * Who made a status change, by role only: the system (no user), the tenant or the landlord side.
     */
    private static function actor(mixed $changedBy, mixed $role): string
    {
        return match (true) {
            $changedBy === null => 'system',
            $role === 'tenant' => 'tenant',
            default => 'landlord',
        };
    }

    /**
     * Occupancy state of each space of one property: per unit (key = unit id, '' for a
     * single-occupancy property as a whole) the number of tenancies living there now, disputed,
     * confirmed but starting later, and awaiting the tenant. Scoped to the institution's tenancies.
     *
     * @return array<string, array{current: int, disputed: int, upcoming: int, awaiting: int, next_start: string|null}>
     */
    public function spaceStates(string $institutionId, string $propertyId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT COALESCE(t.unit_id, \'\') AS space,
                    COALESCE(SUM(t.status IN (\'active\', \'disputed\') AND t.start_date <= CURDATE()), 0) AS current_n,
                    COALESCE(SUM(t.status = \'disputed\' AND t.start_date <= CURDATE()), 0) AS disputed_n,
                    COALESCE(SUM(t.status IN (\'active\', \'disputed\') AND t.start_date > CURDATE()), 0) AS upcoming_n,
                    COALESCE(SUM(t.status = \'awaiting_tenant_confirmation\'), 0) AS awaiting_n,
                    MIN(CASE WHEN t.status IN (\'active\', \'disputed\') AND t.start_date > CURDATE() THEN t.start_date END) AS next_start
               FROM tenancies t
               JOIN properties p ON p.id = t.property_id
              WHERE t.property_id = ?
                AND t.landlord_institution_id = ?
                AND p.managed_by_institution_id = ?
                AND t.status IN (\'active\', \'disputed\', \'awaiting_tenant_confirmation\')
              GROUP BY space',
            [$propertyId, $institutionId, $institutionId],
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['space']] = [
                'current' => (int) $row['current_n'],
                'disputed' => (int) $row['disputed_n'],
                'upcoming' => (int) $row['upcoming_n'],
                'awaiting' => (int) $row['awaiting_n'],
                'next_start' => $row['next_start'] !== null ? substr((string) $row['next_start'], 0, 10) : null,
            ];
        }

        return $out;
    }

    /**
     * Occupancy state of every lettable space the institution manages that holds an open tenancy
     * (the dashboard's unit matrix): per property and space (unit id, '' for a single-occupancy
     * property as a whole) the tenancies living there now (active / disputed, started), confirmed
     * but starting later, and awaiting the tenant. Spaces are the headline's: a single-occupancy
     * property, or an ACTIVE unit of a multi-occupancy one; a tenancy left on a unit taken out of
     * letting fills no space. Spaces with no open tenancy are the vacant rest (occupancyByProperty
     * gives each property's number of spaces). Scoped to the institution's own tenancies of
     * properties it still manages.
     *
     * @return array<string, array<string, array{current: int, disputed: int, upcoming: int, awaiting: int}>>
     *     keyed by property id, then by space
     */
    public function spaceStatesByProperty(string $institutionId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT t.property_id,
                    CASE WHEN p.occupancy_type = \'single\' THEN \'\' ELSE COALESCE(t.unit_id, \'\') END AS space,
                    COALESCE(SUM(t.status = \'active\' AND t.start_date <= CURDATE()), 0) AS current_n,
                    COALESCE(SUM(t.status = \'disputed\' AND t.start_date <= CURDATE()), 0) AS disputed_n,
                    COALESCE(SUM(t.status IN (\'active\', \'disputed\') AND t.start_date > CURDATE()), 0) AS upcoming_n,
                    COALESCE(SUM(t.status = \'awaiting_tenant_confirmation\'), 0) AS awaiting_n
               FROM tenancies t
               JOIN properties p ON p.id = t.property_id
               LEFT JOIN units tu ON tu.id = t.unit_id
              WHERE t.landlord_institution_id = ?
                AND p.managed_by_institution_id = ?
                AND t.status IN (\'active\', \'disputed\', \'awaiting_tenant_confirmation\')
                AND (t.unit_id IS NULL OR tu.status = \'active\')
              GROUP BY t.property_id, space',
            [$institutionId, $institutionId],
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['property_id']][(string) $row['space']] = [
                'current' => (int) $row['current_n'],
                'disputed' => (int) $row['disputed_n'],
                'upcoming' => (int) $row['upcoming_n'],
                'awaiting' => (int) $row['awaiting_n'],
            ];
        }

        return $out;
    }

    /**
     * The newest tenancies of one property (institution's own), for the property page: reference,
     * unit, period, status and whether a confirmed tenancy has not started yet. Drafts included
     * (they are the landlord's own work); no tenant names.
     *
     * @return list<array<string, mixed>>
     */
    public function tenanciesForProperty(string $institutionId, string $propertyId, int $limit): array
    {
        return $this->db->fetchAll(
            'SELECT t.id, t.reference, t.status, t.start_date, t.end_date, t.moved_out_on, t.updated_at,
                    (t.start_date > CURDATE()) AS upcoming, un.label AS unit_label
               FROM tenancies t
               JOIN properties p ON p.id = t.property_id
               LEFT JOIN units un ON un.id = t.unit_id
              WHERE t.property_id = ?
                AND t.landlord_institution_id = ?
                AND p.managed_by_institution_id = ?
              ORDER BY t.start_date DESC, t.reference
              LIMIT ?',
            [$propertyId, $institutionId, $institutionId, max(1, min(100, $limit))],
        );
    }

    /**
     * Number of the institution's tenancies per status (the tenancy list's filter chips).
     *
     * @return array<string, int>
     */
    public function tenancyStatusCounts(string $institutionId): array
    {
        return $this->pairs($this->db->fetchAll(
            'SELECT status AS k, COUNT(*) AS n FROM tenancies WHERE landlord_institution_id = ? GROUP BY status',
            [$institutionId],
        ));
    }

    /**
     * Number of the institution's properties per endorsement status (the portfolio's filter chips).
     *
     * @return array<string, int>
     */
    public function endorsementCounts(string $institutionId): array
    {
        return $this->pairs($this->db->fetchAll(
            'SELECT endorsement_status AS k, COUNT(*) AS n FROM properties WHERE managed_by_institution_id = ? GROUP BY endorsement_status',
            [$institutionId],
        ));
    }

    /**
     * Occupancy SELECT shared by the portfolio queries. Parameters, in order: the institution
     * (units sub-query), the institution (tenancies sub-query), then the caller's WHERE values.
     */
    private const OCCUPANCY_SELECT = 'SELECT p.id, p.stand_number, p.city, p.locality, p.property_type, p.occupancy_type,
            p.endorsement_status, COALESCE(u.active_units, 0) AS active_units, COALESCE(u.units_total, 0) AS units_total,
            COALESCE(o.occupied, 0) AS occupied
       FROM properties p
       LEFT JOIN (SELECT un.property_id, SUM(un.status = \'active\') AS active_units, COUNT(*) AS units_total
                    FROM units un
                    JOIN properties up ON up.id = un.property_id
                   WHERE up.managed_by_institution_id = ?
                   GROUP BY un.property_id) u ON u.property_id = p.id
       LEFT JOIN (SELECT t.property_id, COUNT(DISTINCT COALESCE(t.unit_id, \'\')) AS occupied
                    FROM tenancies t
                    LEFT JOIN units tu ON tu.id = t.unit_id
                   WHERE t.landlord_institution_id = ?
                     AND t.status IN (\'active\', \'disputed\')
                     AND t.start_date <= CURDATE()
                     AND (t.unit_id IS NULL OR tu.status = \'active\')
                   GROUP BY t.property_id) o ON o.property_id = p.id';

    /**
     * @param array<string, mixed> $row
     * @return array{id: string, stand_number: string, city: string, locality: string|null, property_type: string,
     *     occupancy_type: string, endorsement_status: string, spaces: int, occupied: int, units_total: int}
     */
    private static function occupancyRow(array $row): array
    {
        $spaces = $row['occupancy_type'] === 'single' ? 1 : (int) $row['active_units'];

        return [
            'id' => (string) $row['id'],
            'stand_number' => (string) $row['stand_number'],
            'city' => (string) $row['city'],
            'locality' => $row['locality'] !== null ? (string) $row['locality'] : null,
            'property_type' => (string) $row['property_type'],
            'occupancy_type' => (string) $row['occupancy_type'],
            'endorsement_status' => (string) $row['endorsement_status'],
            'spaces' => $spaces,
            // A space is occupied once, however many tenancies a shared unit holds.
            'occupied' => min($spaces, (int) $row['occupied']),
            'units_total' => (int) $row['units_total'],
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows rows with k and n
     * @return array<string, int>
     */
    private function pairs(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['k']] = (int) $row['n'];
        }

        return $out;
    }
}
