<?php

declare(strict_types=1);

namespace App\Services\Analytics;

/**
 * Coordinated (complementary) small-cell suppression across the area hierarchy and within each area
 * (new-upgrade/ANALYTICS-IMPLEMENTATION-NOTES.md §4 "Location breakdowns"; TC54, TC55).
 *
 * Per-cell suppression (SuppressionPolicy, k = 5) hides a cell derived from 1–4 people or households. On its own
 * that is not enough wherever a total and its parts are both published: a hidden ward is "the city total minus
 * every other ward". This engine decides, once per snapshot and for every cell, whether it may be shown, so that
 * no hidden cell can be worked out by subtraction, and so that the same cell reads the same on every page, for
 * every role and in every export (the decision is stored with the cell by the analytics-refresh job).
 *
 * THE RULE (for each constraint "a total T and its parts"):
 *  - A constraint is a parent area and its children at one level (platform → provinces → districts → cities →
 *    wards, and cities → localities), for every additive measure; or one area's distribution (households by
 *    size, tenancies by tenure band, residents by age band, ...).
 *  - PRIMARY: a cell with 1–4 behind it is hidden.
 *  - The UNKNOWN MASS U of a constraint is the sum of its hidden parts plus its residual (T minus all its parts,
 *    e.g. the city's households in properties with no ward recorded), which no page ever shows.
 *  - When T is shown, U must be 0, or at least k and spread over at least two unknowns (two hidden parts, or a
 *    hidden part and a residual). When T itself is hidden, U must be at least k (otherwise T would be the sum of
 *    its shown parts and the cell that hid T could be worked out).
 *  - While a constraint fails, the smallest shown non-zero part is hidden too (SECONDARY). Hiding only ever
 *    adds, so the repeated passes end; a total is never hidden to satisfy its own parts.
 *
 * Measures that do not add up across areas (landlord entities, who can manage property in several cities; the
 * stability index) take no part in the area constraints. The result per cell is SHOWN, PRIMARY or SECONDARY;
 * pages say "Fewer than 5" for PRIMARY and "Hidden to protect a smaller group" for SECONDARY.
 *
 * This is the standard hierarchical heuristic statistical offices use, not a full linear-programming audit; the
 * residual risk is recorded in the notes (§8).
 */
final class AreaSuppression
{
    public const SHOWN = 0;
    public const PRIMARY = 1;
    public const SECONDARY = 2;

    /** Passes over every constraint before giving up (each pass that changes nothing ends the loop earlier). */
    private const MAX_PASSES = 50;

    /**
     * @param array<string, array{level: string, key: string, parent: string}> $areas  area id ("level|key") → area
     * @param array<string, array<string, int>> $counts  area id → column ("metric|dim") → the count behind the cell
     * @param list<list<string>> $partitions  pairs [parent level, child level] of the hierarchy, e.g. ['city', 'ward']
     * @param list<string> $nonAdditive  metrics that take no part in the area constraints
     * @param list<array{total: string, parts: list<string>}> $rows  distributions inside one area (columns)
     * @param array<string, array<string, int>> $rowTotals  area id → total column → its count when it differs from
     *     the column's own count (e.g. residents counted in people while the cell's n is households)
     * @return array<string, array<string, int>>  area id → column → SHOWN | PRIMARY | SECONDARY (cells with a count only)
     */
    public static function decide(
        array $areas,
        array $counts,
        array $partitions,
        array $nonAdditive = [],
        array $rows = [],
        array $rowTotals = [],
    ): array {
        $k = SuppressionPolicy::K;
        $state = [];
        foreach ($counts as $area => $columns) {
            foreach ($columns as $column => $n) {
                $state[$area][$column] = $n > 0 && $n < $k ? self::PRIMARY : self::SHOWN;
            }
        }

        // The area constraints: parent → its children at one level, per additive column.
        $children = [];
        foreach ($areas as $id => $area) {
            foreach ($partitions as [$parentLevel, $childLevel]) {
                if ($area['level'] !== $childLevel) {
                    continue;
                }
                $parentId = $parentLevel . '|' . ($parentLevel === 'platform' ? 'all' : $area['parent']);
                if (isset($areas[$parentId])) {
                    $children[$parentId][$childLevel][] = $id;
                }
            }
        }
        $skip = array_fill_keys($nonAdditive, true);
        $constraints = [];
        foreach ($children as $parentId => $byLevel) {
            foreach ($byLevel as $ids) {
                foreach (array_keys($counts[$parentId] ?? []) as $column) {
                    if (isset($skip[explode('|', $column, 2)[0]])) {
                        continue;
                    }
                    $constraints[] = [[$parentId, $column], array_map(static fn (string $c): array => [$c, $column], $ids), null];
                }
            }
        }
        foreach (array_keys($counts) as $area) {
            foreach ($rows as $row) {
                if (!isset($counts[$area][$row['total']])) {
                    continue;
                }
                $constraints[] = [
                    [$area, $row['total']],
                    array_map(static fn (string $c): array => [$area, $c], $row['parts']),
                    $rowTotals[$area][$row['total']] ?? null,
                ];
            }
        }

        for ($pass = 0; $pass < self::MAX_PASSES; $pass++) {
            $changed = false;
            foreach ($constraints as [$total, $parts, $totalCount]) {
                $changed = self::enforce($state, $counts, $total, $parts, $totalCount) || $changed;
            }
            if (!$changed) {
                break;
            }
        }

        return $state;
    }

    /**
     * Make one constraint hold by hiding its smallest shown parts. Returns whether anything changed.
     *
     * @param array<string, array<string, int>> $state
     * @param array<string, array<string, int>> $counts
     * @param array{0: string, 1: string} $total
     * @param list<array{0: string, 1: string}> $parts
     */
    private static function enforce(array &$state, array $counts, array $total, array $parts, ?int $totalCount): bool
    {
        $k = SuppressionPolicy::K;
        $t = $totalCount ?? ($counts[$total[0]][$total[1]] ?? 0);
        if ($t <= 0) {
            return false;
        }
        $sum = 0;
        $hidden = 0;
        $unknown = 0;
        $shown = [];
        foreach ($parts as $i => [$area, $column]) {
            $n = $counts[$area][$column] ?? 0;
            $sum += $n;
            if ($n <= 0) {
                continue;
            }
            if (($state[$area][$column] ?? self::SHOWN) !== self::SHOWN) {
                $hidden++;
                $unknown += $n;
            } else {
                $shown[$i] = $n;
            }
        }
        $residual = $t - $sum;
        if ($residual < 0) {
            return false; // the parts do not add up to the total: not a partition, no subtraction to protect
        }
        $unknown += $residual;
        $totalShown = ($state[$total[0]][$total[1]] ?? self::SHOWN) === self::SHOWN;
        $holds = static fn (int $u, int $h): bool => $totalShown
            ? $u === 0 || ($u >= $k && ($h >= 2 || ($h >= 1 && $residual > 0) || ($h === 0 && $residual >= $k)))
            : $u >= $k || $u === 0 && $h === 0 && $shown === [];

        if ($holds($unknown, $hidden)) {
            return false;
        }
        asort($shown);
        $changed = false;
        foreach ($shown as $i => $n) {
            [$area, $column] = $parts[$i];
            $state[$area][$column] = self::SECONDARY;
            $hidden++;
            $unknown += $n;
            $changed = true;
            if ($holds($unknown, $hidden)) {
                break;
            }
        }

        return $changed;
    }
}
