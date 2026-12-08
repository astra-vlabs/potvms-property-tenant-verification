<?php

declare(strict_types=1);

namespace App\Services\Dashboards;

use App\Core\AuthUser;
use App\Core\Database;
use App\Repositories\Analytics\LandlordAnalyticsRepository;
use App\Services\PropertyService;

/**
 * The landlord workspace home (POTVMS.md §7): occupancy as the one focal figure, the work
 * waiting, move-in/move-out trends, open tenancies per property and recent tenancy events.
 *
 * Authorisation and the audit entry stay where they always were: PropertyService::dashboard()
 * checks PropertyGuard 'list' for the landlord's own institution and records
 * `landlord.dashboard`. Everything added here is read afterwards, in the same transaction, from
 * LandlordAnalyticsRepository, which binds every query to that same institution. The figures
 * are therefore exactly the data the landlord can already open elsewhere (portfolio, tenancy
 * list and tenancy history), aggregated.
 */
final class LandlordDashboardService
{
    /** Months in the move-in/move-out trend and the current-tenancies sparkline. */
    public const TREND_MONTHS = 12;

    /** Tenancies in the activity feed (the most recently changed ones). */
    public const FEED_LIMIT = 6;

    /** Days of tenancy history the activity feed looks back over. */
    public const FEED_DAYS = 180;

    /** Status changes read to fill the feed (several can belong to one tenancy). */
    private const FEED_SCAN = 40;

    /** Properties charted by name before the rest fold into "Other properties". */
    public const STATUS_CHART_ROWS = 7;

    /** Cities (or properties) in the occupancy chart before the rest fold into one row. */
    public const OCCUPANCY_CHART_ROWS = 5;

    /** The unit matrix's states, in legend and drawing order (spaceMatrix()). */
    public const SPACE_STATES = ['occupied', 'disputed', 'upcoming', 'invited', 'vacant'];

    public function __construct(
        private readonly PropertyService $properties,
        private readonly LandlordAnalyticsRepository $analytics,
        private readonly Database $db,
    ) {
    }

    /**
     * @return array<string, mixed> the PropertyService::dashboard() figures plus occupancy, queues,
     *     trend, open tenancies per property and the activity feed (see the view's docblock)
     */
    public function build(AuthUser $user): array
    {
        return $this->db->transaction(function () use ($user): array {
            // Guard + audit (landlord.dashboard) first: nothing below runs for anyone else.
            $base = $this->properties->dashboard($user);
            $institutionId = (string) $user->institutionId;
            $now = (string) $base['retrieved_at'];
            $today = substr($now, 0, 10);

            $portfolio = $this->analytics->occupancyByProperty($institutionId);
            $spaceStates = $this->analytics->spaceStatesByProperty($institutionId);
            $statusCounts = $this->analytics->tenancyStatusCounts($institutionId);
            $open = $this->analytics->openTenanciesByProperty($institutionId);
            $months = self::months($today, self::TREND_MONTHS);
            $in = $this->analytics->moveInsByMonth($institutionId, $months[0]['first']);
            $out = $this->analytics->moveOutsByMonth($institutionId, $months[0]['first']);
            $currentOn = $this->analytics->currentTenanciesOn($institutionId, array_column($months, 'last'));

            $spaces = array_sum(array_column($portfolio, 'spaces'));
            $occupied = array_sum(array_column($portfolio, 'occupied'));
            $upcoming = array_sum(array_column($open, 'upcoming'));
            $currentSeries = array_values($currentOn);

            return $base + [
                'occupancy' => [
                    'spaces' => $spaces,
                    'occupied' => $occupied,
                    'vacant' => $spaces - $occupied,
                    'percent' => $spaces > 0 ? (int) round($occupied / $spaces * 100) : null,
                    'properties_with_vacancy' => count(array_filter($portfolio, static fn (array $p): bool => $p['occupied'] < $p['spaces'])),
                    'chart' => self::occupancyChart($portfolio),
                ],
                'spaces' => self::spaceMatrix($portfolio, $spaceStates),
                'portfolio' => [
                    'properties' => count($portfolio),
                    'endorsed' => count(array_filter($portfolio, static fn (array $p): bool => $p['endorsement_status'] === 'endorsed')),
                    'units' => array_sum(array_column($portfolio, 'units_total')),
                    'multi' => count(array_filter($portfolio, static fn (array $p): bool => $p['occupancy_type'] === 'multi')),
                    'cities' => count(array_unique(array_column($portfolio, 'city'))),
                ],
                'tenancy_counts' => $statusCounts,
                'current_tenancies' => (int) end($currentSeries),
                'current_series' => $currentSeries,
                'current_year_ago' => (int) ($currentSeries[0] ?? 0),
                'upcoming' => $upcoming,
                'drafts' => $statusCounts['draft'] ?? 0,
                'rateable' => $this->analytics->rateableCount($institutionId),
                'trend' => [
                    'labels' => array_column($months, 'label'),
                    'axis' => array_column($months, 'axis'),
                    'span' => $months[0]['long'] . ' to ' . $months[count($months) - 1]['long'],
                    'partial' => $months[count($months) - 1]['long_month'],
                    'in' => array_map(static fn (array $m): int => $in[$m['key']] ?? 0, $months),
                    'out' => array_map(static fn (array $m): int => $out[$m['key']] ?? 0, $months),
                ],
                'open_chart' => self::openChart($open),
                'feed' => $this->feed($institutionId, $now, $base['recent']),
            ];
        });
    }

    /**
     * The activity feed: what last happened to the institution's most recently changed tenancies,
     * newest first, one line per tenancy (a draft that was then sent reads "invitation sent", not
     * two lines). Events come from the tenancy status history the landlord already sees on each
     * tenancy page, over the last FEED_DAYS days. A recently updated tenancy with no recorded
     * history at all (PropertyService::dashboard() lists them) still appears, at its last update.
     *
     * @param list<array<string, mixed>> $recent
     * @return list<array{tenancy_id: string, reference: string, stand_number: string, unit_label: string|null,
     *     status: string, from_status: string|null, to_status: string, at: string, actor: string, ago: string}>
     */
    private function feed(string $institutionId, string $now, array $recent): array
    {
        $since = (new \DateTimeImmutable(substr($now, 0, 10)))->modify('-' . self::FEED_DAYS . ' days')->format('Y-m-d');
        $feed = [];
        foreach ($this->analytics->recentStatusEvents($institutionId, $since, self::FEED_SCAN) as $event) {
            $feed[$event['tenancy_id']] ??= $event;
        }

        $recent = array_values(array_filter($recent, static fn (array $row): bool => !isset($feed[(string) $row['id']])));
        $known = $this->analytics->latestStatusChanges(
            $institutionId,
            array_map(static fn (array $row): string => (string) $row['id'], $recent),
        );
        foreach ($recent as $row) {
            if (isset($known[(string) $row['id']])) {
                continue; // its history is older than the feed window
            }
            $feed[(string) $row['id']] = [
                'tenancy_id' => (string) $row['id'],
                'reference' => (string) $row['reference'],
                'stand_number' => (string) $row['stand_number'],
                'unit_label' => $row['unit_label'] !== null ? (string) $row['unit_label'] : null,
                'status' => (string) $row['status'],
                'from_status' => null,
                'to_status' => (string) $row['status'],
                'at' => (string) $row['updated_at'],
                'actor' => 'landlord',
            ];
        }
        $feed = array_values($feed);
        usort($feed, static fn (array $a, array $b): int => [$b['at'], $a['reference']] <=> [$a['at'], $b['reference']]);
        $clock = new \DateTimeImmutable($now);

        return array_map(
            static fn (array $event): array => $event + ['ago' => RelativeTime::ago($event['at'], $clock)],
            array_slice($feed, 0, self::FEED_LIMIT),
        );
    }

    /**
     * The last $count calendar months ending with the current one: key (YYYY-MM), first day,
     * last day (today for the current month), a label ("Oct 2025"), a compact axis label and a
     * long label. Axis labels carry the year only where it changes ("Oct ’25", "Nov" … "Jan ’26"),
     * so twelve months fit under a column chart; the running month is marked "Sep*" (to date).
     *
     * @return list<array{key: string, first: string, last: string, label: string, axis: string, long: string, long_month: string}>
     */
    public static function months(string $today, int $count): array
    {
        $current = new \DateTimeImmutable(substr($today, 0, 7) . '-01');
        $out = [];
        for ($i = $count - 1; $i >= 0; $i--) {
            $first = $current->modify('-' . $i . ' months');
            $last = $i === 0 ? new \DateTimeImmutable($today) : $first->modify('last day of this month');
            $axis = $first->format('M') . (($i === $count - 1 && $i > 0) || $first->format('n') === '1' ? ' ’' . $first->format('y') : '');
            $out[] = [
                'key' => $first->format('Y-m'),
                'first' => $first->format('Y-m-d'),
                'last' => $last->format('Y-m-d'),
                'label' => $first->format('M Y'),
                'axis' => $i === 0 ? $axis . '*' : $axis,
                'long' => $first->format('F Y'),
                'long_month' => $first->format('F'),
            ];
        }

        return $out;
    }

    /**
     * Occupied and vacant spaces per city (largest first). With a single city the rows are the
     * properties instead. Rows past OCCUPANCY_CHART_ROWS fold into one "Other" row.
     *
     * @param list<array<string, mixed>> $portfolio
     * @return array{by: string, categories: list<string>, occupied: list<int>, vacant: list<int>}
     */
    private static function occupancyChart(array $portfolio): array
    {
        $withSpaces = array_values(array_filter($portfolio, static fn (array $p): bool => $p['spaces'] > 0));
        $byCity = count(array_unique(array_column($withSpaces, 'city'))) > 1;
        $groups = [];
        foreach ($withSpaces as $property) {
            $key = $byCity ? (string) $property['city'] : (string) $property['stand_number'];
            $groups[$key] ??= ['occupied' => 0, 'spaces' => 0];
            $groups[$key]['occupied'] += (int) $property['occupied'];
            $groups[$key]['spaces'] += (int) $property['spaces'];
        }
        uksort($groups, static fn (string $a, string $b): int => [$groups[$b]['spaces'], $a] <=> [$groups[$a]['spaces'], $b]);
        if (count($groups) > self::OCCUPANCY_CHART_ROWS) {
            $head = array_slice($groups, 0, self::OCCUPANCY_CHART_ROWS - 1, true);
            $tail = array_slice($groups, self::OCCUPANCY_CHART_ROWS - 1, null, true);
            $head[($byCity ? 'Other cities' : 'Other properties') . ' (' . count($tail) . ')'] = [
                'occupied' => array_sum(array_column($tail, 'occupied')),
                'spaces' => array_sum(array_column($tail, 'spaces')),
            ];
            $groups = $head;
        }

        return [
            'by' => $byCity ? 'city' : 'property',
            'categories' => array_map('strval', array_keys($groups)),
            'occupied' => array_values(array_map(static fn (array $g): int => $g['occupied'], $groups)),
            'vacant' => array_values(array_map(static fn (array $g): int => $g['spaces'] - $g['occupied'], $groups)),
        ];
    }

    /**
     * Every lettable space of the portfolio in one state each, grouped by property (the unit
     * matrix), with the same occupancy definition as the headline: a space is OCCUPIED (or
     * DISPUTED, a tenant living there under a disputed tenancy) while it holds a tenancy in
     * active/disputed that has started; otherwise UPCOMING (a confirmed tenant moves in later),
     * INVITED (an invitation is waiting for the tenant) or VACANT. A space that holds several
     * tenancies takes the first state that applies, in that order. Properties without a lettable
     * space are left out; the largest property comes first.
     *
     * The occupied and disputed spaces of a property add up to its `occupied` figure exactly: both
     * count the distinct spaces holding a started active/disputed tenancy, capped at the property's
     * spaces.
     *
     * @param list<array<string, mixed>> $portfolio occupancyByProperty() rows
     * @param array<string, array<string, array{current: int, disputed: int, upcoming: int, awaiting: int}>> $states
     * @return array{groups: list<array{property_id: string, stand_number: string, cells: list<string>}>,
     *     counts: array<string, int>, spaces: int}
     */
    public static function spaceMatrix(array $portfolio, array $states): array
    {
        $order = array_flip(self::SPACE_STATES);
        $counts = array_fill_keys(self::SPACE_STATES, 0);
        $groups = [];
        foreach ($portfolio as $property) {
            $spaces = (int) $property['spaces'];
            if ($spaces <= 0) {
                continue;
            }
            $cells = [];
            foreach ($states[(string) $property['id']] ?? [] as $space) {
                $cells[] = match (true) {
                    $space['disputed'] > 0 => 'disputed',
                    $space['current'] > 0 => 'occupied',
                    $space['upcoming'] > 0 => 'upcoming',
                    default => 'invited',
                };
            }
            usort($cells, static fn (string $a, string $b): int => $order[$a] <=> $order[$b]);
            $cells = array_slice(array_pad($cells, $spaces, 'vacant'), 0, $spaces);
            foreach ($cells as $cell) {
                $counts[$cell]++;
            }
            $groups[] = ['property_id' => (string) $property['id'], 'stand_number' => (string) $property['stand_number'], 'cells' => $cells];
        }
        usort($groups, static fn (array $a, array $b): int => [count($b['cells']), $a['stand_number']] <=> [count($a['cells']), $b['stand_number']]);

        return ['groups' => $groups, 'counts' => $counts, 'spaces' => array_sum($counts)];
    }

    /**
     * Open tenancies per property for the stacked chart, busiest first; the tail folds into
     * "Other properties (n)".
     *
     * @param list<array{property_id: string, stand_number: string, current: int, upcoming: int, awaiting: int, disputed: int}> $open
     * @return array{categories: list<string>, current: list<int>, upcoming: list<int>, awaiting: list<int>, disputed: list<int>,
     *     total: int, properties: int}
     */
    private static function openChart(array $open): array
    {
        $parts = ['current', 'upcoming', 'awaiting', 'disputed'];
        $total = static fn (array $r): int => $r['current'] + $r['upcoming'] + $r['awaiting'] + $r['disputed'];
        $open = array_values(array_filter($open, static fn (array $r): bool => $total($r) > 0));
        usort($open, static fn (array $a, array $b): int => [$total($b), $a['stand_number']] <=> [$total($a), $b['stand_number']]);
        $properties = count($open);
        if (count($open) > self::STATUS_CHART_ROWS) {
            $tail = array_slice($open, self::STATUS_CHART_ROWS - 1);
            $open = array_slice($open, 0, self::STATUS_CHART_ROWS - 1);
            $folded = ['stand_number' => 'Other properties (' . count($tail) . ')'];
            foreach ($parts as $part) {
                $folded[$part] = array_sum(array_column($tail, $part));
            }
            $open[] = $folded;
        }
        $out = ['categories' => array_map(static fn (array $r): string => (string) $r['stand_number'], $open)];
        foreach ($parts as $part) {
            $out[$part] = array_map(static fn (array $r): int => (int) $r[$part], $open);
        }
        $out['total'] = array_sum(array_map($total, $open));
        $out['properties'] = $properties;

        return $out;
    }
}
