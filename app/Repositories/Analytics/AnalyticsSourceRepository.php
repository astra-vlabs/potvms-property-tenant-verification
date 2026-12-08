<?php

declare(strict_types=1);

namespace App\Repositories\Analytics;

use App\Core\Database;

/**
 * The source rows the analytics-refresh job aggregates (AnalyticsRefreshService; plan §3). Read-only.
 *
 * What leaves this repository is the minimum the aggregates need: a property's area and counts, a
 * tenancy's property, dates and status, a household's property and flags, a member's household,
 * relationship and ENCRYPTED date of birth (reduced to an age band in memory by the service and then
 * dropped). No name, identity number, address or reference is selected. Row ids are used only to join in
 * memory; none is ever written to analytics_snapshots (TC52).
 *
 * "Current" follows the platform rule: a tenancy in active/disputed whose start date is on or before the
 * snapshot date. Every date is a bound parameter, so a snapshot can be computed for a given day.
 */
final class AnalyticsSourceRepository
{
    /** Statuses a tenancy passes through once the tenant confirmed it. */
    private const CONFIRMED = ['active', 'disputed', 'ended', 'terminated'];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Every property with its area, type, endorsement, managing institution, lettable spaces (active units of
     * a multi-occupancy property, or 1) and spaces occupied on $asOf.
     *
     * @return list<array{id: string, city: string, locality: string|null, ward: string|null, district: string|null,
     *     province: string|null, property_type: string, endorsement_status: string, institution_id: string,
     *     spaces: int, occupied: int}>
     */
    public function properties(string $asOf): array
    {
        $rows = $this->db->fetchAll(
            'SELECT p.id, p.city, p.locality, p.ward, p.district, p.province, p.property_type, p.occupancy_type,
                    p.endorsement_status, p.managed_by_institution_id,
                    COALESCE(u.active_units, 0) AS active_units, COALESCE(o.occupied, 0) AS occupied
               FROM properties p
               LEFT JOIN (SELECT property_id, SUM(status = \'active\') AS active_units FROM units GROUP BY property_id) u
                      ON u.property_id = p.id
               LEFT JOIN (SELECT t.property_id, COUNT(DISTINCT COALESCE(t.unit_id, \'\')) AS occupied
                            FROM tenancies t
                            LEFT JOIN units tu ON tu.id = t.unit_id
                           WHERE t.status IN (\'active\', \'disputed\') AND t.start_date <= ?
                             AND (t.unit_id IS NULL OR tu.status = \'active\')
                           GROUP BY t.property_id) o ON o.property_id = p.id
              ORDER BY p.city, p.id',
            [$asOf],
        );

        return array_map(static function (array $r): array {
            $spaces = $r['occupancy_type'] === 'multi' ? (int) $r['active_units'] : 1;

            return [
                'id' => (string) $r['id'],
                'city' => (string) $r['city'],
                'locality' => $r['locality'] !== null && trim((string) $r['locality']) !== '' ? (string) $r['locality'] : null,
                'ward' => $r['ward'] !== null && trim((string) $r['ward']) !== '' ? (string) $r['ward'] : null,
                'district' => $r['district'] !== null ? (string) $r['district'] : null,
                'province' => $r['province'] !== null ? (string) $r['province'] : null,
                'property_type' => (string) $r['property_type'],
                'endorsement_status' => (string) $r['endorsement_status'],
                'institution_id' => (string) $r['managed_by_institution_id'],
                'spaces' => $spaces,
                'occupied' => min($spaces, (int) $r['occupied']),
            ];
        }, $rows);
    }

    /**
     * Current tenancies on $asOf: the property and the start date.
     *
     * @return list<array{property_id: string, start_date: string}>
     */
    public function currentTenancies(string $asOf): array
    {
        return array_map(static fn (array $r): array => [
            'property_id' => (string) $r['property_id'],
            'start_date' => (string) $r['start_date'],
        ], $this->db->fetchAll(
            'SELECT property_id, start_date FROM tenancies
              WHERE status IN (\'active\', \'disputed\') AND start_date <= ?',
            [$asOf],
        ));
    }

    /**
     * Confirmed tenancies lived in at any time from $from to $to, per property.
     *
     * @return array<string, int> keyed by property id
     */
    public function tenanciesLivedIn(string $from, string $to): array
    {
        return $this->pairs($this->db->fetchAll(
            'SELECT property_id AS k, COUNT(*) AS n FROM tenancies
              WHERE status IN (' . Database::placeholders(self::CONFIRMED) . ') AND confirmed_at IS NOT NULL
                AND start_date <= ?
                AND (status IN (\'active\', \'disputed\') OR COALESCE(moved_out_on, DATE(ended_at)) >= ?)
              GROUP BY property_id',
            array_merge(self::CONFIRMED, [$to, $from]),
        ));
    }

    /**
     * Tenancies that entered "disputed" from $from to $to, per property (each tenancy once).
     *
     * @return array<string, int>
     */
    public function disputesRaised(string $from, string $to): array
    {
        return $this->pairs($this->db->fetchAll(
            'SELECT t.property_id AS k, COUNT(DISTINCT h.tenancy_id) AS n
               FROM tenancy_status_history h
               JOIN tenancies t ON t.id = h.tenancy_id
              WHERE h.to_status = \'disputed\' AND h.created_at >= ? AND h.created_at < DATE_ADD(?, INTERVAL 1 DAY)
              GROUP BY t.property_id',
            [$from, $to],
        ));
    }

    /**
     * Move-ins (confirmed tenancies by start month) from $from to $to, per property and month.
     *
     * @return list<array{property_id: string, month: string, n: int}>
     */
    public function moveIns(string $from, string $to): array
    {
        return $this->monthly($this->db->fetchAll(
            'SELECT property_id, DATE_FORMAT(start_date, \'%Y-%m\') AS month, COUNT(*) AS n
               FROM tenancies
              WHERE status IN (' . Database::placeholders(self::CONFIRMED) . ') AND confirmed_at IS NOT NULL
                AND start_date >= ? AND start_date <= ?
              GROUP BY property_id, month',
            array_merge(self::CONFIRMED, [$from, $to]),
        ));
    }

    /**
     * Move-outs (ended or terminated tenancies by the month of the move-out, or of the end when no move-out
     * date was recorded) from $from to $to, per property and month.
     *
     * @return list<array{property_id: string, month: string, n: int}>
     */
    public function moveOuts(string $from, string $to): array
    {
        return $this->monthly($this->db->fetchAll(
            'SELECT property_id, DATE_FORMAT(COALESCE(moved_out_on, DATE(ended_at)), \'%Y-%m\') AS month, COUNT(*) AS n
               FROM tenancies
              WHERE status IN (\'ended\', \'terminated\')
                AND COALESCE(moved_out_on, DATE(ended_at)) >= ? AND COALESCE(moved_out_on, DATE(ended_at)) <= ?
              GROUP BY property_id, month',
            [$from, $to],
        ));
    }

    /**
     * Verified (active) households living in a current tenancy on $asOf: the property, and whether the
     * household holds a current proof of residence (a household proof valid that day, or the head's valid
     * certificate for the household's tenancy).
     *
     * @return list<array{id: string, property_id: string, has_proof: bool}>
     */
    public function households(string $asOf): array
    {
        return array_map(static fn (array $r): array => [
            'id' => (string) $r['id'],
            'property_id' => (string) $r['property_id'],
            'has_proof' => (int) $r['por_n'] > 0 || (int) $r['cert_n'] > 0,
        ], $this->db->fetchAll(
            'SELECT h.id, t.property_id,
                    (SELECT COUNT(*) FROM household_por por
                      WHERE por.household_id = h.id AND por.status <> \'archived\'
                        AND por.valid_from <= ? AND por.valid_to >= ?) AS por_n,
                    (SELECT COUNT(*) FROM certificates c
                      WHERE c.tenancy_id = h.tenancy_id AND c.tenant_profile_id = h.head_tenant_profile_id
                        AND c.status = \'valid\' AND c.expires_at >= ?) AS cert_n
               FROM households h
               JOIN tenancies t ON t.id = h.tenancy_id
              WHERE h.status = \'active\' AND t.status IN (\'active\', \'disputed\') AND t.start_date <= ?',
            [$asOf, $asOf, $asOf, $asOf],
        ));
    }

    /**
     * The active members of active households: household, relationship and the encrypted date of birth.
     *
     * @return list<array{household_id: string, relationship: string, date_of_birth_encrypted: string|null}>
     */
    public function activeMembers(): array
    {
        return array_map(static fn (array $r): array => [
            'household_id' => (string) $r['household_id'],
            'relationship' => (string) $r['relationship'],
            'date_of_birth_encrypted' => $r['date_of_birth_encrypted'] !== null ? (string) $r['date_of_birth_encrypted'] : null,
        ], $this->db->fetchAll(
            'SELECT m.household_id, m.relationship, m.date_of_birth_encrypted
               FROM household_members m
               JOIN households h ON h.id = m.household_id
              WHERE m.status = \'active\' AND h.status = \'active\'',
        ));
    }

    /**
     * Members who left a household (delisted or transferred) from $from to $to, per property of the
     * household's tenancy.
     *
     * @return array<string, int>
     */
    public function memberExits(string $from, string $to): array
    {
        return $this->pairs($this->db->fetchAll(
            'SELECT t.property_id AS k, COUNT(*) AS n
               FROM household_members m
               JOIN households h ON h.id = m.household_id
               JOIN tenancies t ON t.id = h.tenancy_id
              WHERE m.status IN (\'delisted\', \'transferred\')
                AND m.delisted_at >= ? AND m.delisted_at < DATE_ADD(?, INTERVAL 1 DAY)
              GROUP BY t.property_id',
            [$from, $to],
        ));
    }

    /**
     * Members (other than heads) registered into a household from $from to $to, per property.
     *
     * @return array<string, int>
     */
    public function memberJoins(string $from, string $to): array
    {
        return $this->pairs($this->db->fetchAll(
            'SELECT t.property_id AS k, COUNT(*) AS n
               FROM household_members m
               JOIN households h ON h.id = m.household_id
               JOIN tenancies t ON t.id = h.tenancy_id
              WHERE m.relationship <> \'head_of_household\'
                AND m.registered_at >= ? AND m.registered_at < DATE_ADD(?, INTERVAL 1 DAY)
              GROUP BY t.property_id',
            [$from, $to],
        ));
    }

    /**
     * Households registered (any status) from $from to $to, per property and month.
     *
     * @return list<array{property_id: string, month: string, n: int}>
     */
    public function newHouseholds(string $from, string $to): array
    {
        return $this->monthly($this->db->fetchAll(
            'SELECT t.property_id, DATE_FORMAT(h.created_at, \'%Y-%m\') AS month, COUNT(*) AS n
               FROM households h
               JOIN tenancies t ON t.id = h.tenancy_id
              WHERE h.created_at >= ? AND h.created_at < DATE_ADD(?, INTERVAL 1 DAY)
              GROUP BY t.property_id, month',
            [$from, $to],
        ));
    }

    /**
     * @param list<array<string, mixed>> $rows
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

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array{property_id: string, month: string, n: int}>
     */
    private function monthly(array $rows): array
    {
        return array_map(static fn (array $r): array => [
            'property_id' => (string) $r['property_id'],
            'month' => (string) $r['month'],
            'n' => (int) $r['n'],
        ], $rows);
    }
}
