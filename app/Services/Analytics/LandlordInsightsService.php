<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Core\AuthUser;
use App\Core\Database;
use App\Core\Hasher;
use App\Repositories\Analytics\AnalyticsSnapshotRepository;
use App\Repositories\Analytics\LandlordAnalyticsRepository;
use App\Repositories\Analytics\LandlordInsightsRepository;
use App\Repositories\InstitutionRepository;
use App\Services\Audit;
use App\Services\Guards\AnalyticsGuard;
use App\Services\ReportService;

/**
 * The landlord's insights page (/landlord/insights; plan §4 "Landlord"; TC48, TC56): live figures about the
 * landlord's OWN portfolio, for the whole portfolio or one of its locations, plus how each location compares with
 * the same area across every landlord.
 *
 * - The location filter (LocationScope) offers only the provinces, districts, cities, wards and localities of the
 *   institution's own properties; a location outside them is ignored (TC56).
 * - Occupancy, tenure, move-outs and disputes are the landlord's own tenancies, which the landlord already sees
 *   one by one on the tenancy pages, so they are not suppressed.
 * - Household composition, size, dependants and member movement come from tenants' households, which the
 *   landlord does NOT otherwise see, so they are aggregates with small-cell suppression (k = 5), coordinated across
 *   the landlord's own locations (AreaSuppression), so filtering to a ward and then to its city never reveals a
 *   hidden household by subtraction (TC55).
 * - The area figures beside the landlord's own read the nightly snapshot (all landlords, suppressed and
 *   coordinated the same way as every institutional page).
 * - Nothing here scores a tenant (plan §1 C): no risk score, no eviction probability.
 *
 * Audited as analytics.view / analytics.export (dashboard, filtered, suppressed cells; the location only as a
 * digest; no values), inside the read's transaction, after AnalyticsGuard has checked the landlord's own institution.
 */
final class LandlordInsightsService
{
    private const HH_METRICS = ['hh_composition' => HouseholdDemographics::COMPOSITIONS, 'hh_size' => HouseholdDemographics::SIZES,
        'dependants' => HouseholdDemographics::DEPENDANTS];

    public function __construct(
        private readonly AnalyticsGuard $guard,
        private readonly LandlordAnalyticsRepository $portfolio,
        private readonly LandlordInsightsRepository $insights,
        private readonly AnalyticsSnapshotRepository $snapshots,
        private readonly InstitutionRepository $institutions,
        private readonly Database $db,
        private readonly Audit $audit,
        private readonly Hasher $hasher,
    ) {
    }

    /**
     * @param array<string, mixed> $filters  the validated location filter (LocationScope::RULES)
     * @return array<string, mixed>
     */
    public function view(AuthUser $user, array $filters = []): array
    {
        return $this->run($user, $filters, false)['data'];
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{filename: string, content: string, rows: int}
     */
    public function export(AuthUser $user, array $filters = []): array
    {
        $result = $this->run($user, $filters, true);
        $rows = $result['export']->rows();
        $scope = $result['data']['scope'];

        return [
            'filename' => 'potvms-insights-landlord' . ($scope['filtered'] ? '-' . trim((string) preg_replace(
                '/[^a-z0-9]+/',
                '-',
                strtolower($scope['label'])
            ), '-') : '')
                . '-' . substr($this->db->now(), 0, 10) . '.csv',
            'content' => ReportService::csv(InsightsExport::HEADER, $rows),
            'rows' => count($rows),
        ];
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{data: array<string, mixed>, export: InsightsExport}
     */
    private function run(AuthUser $user, array $filters, bool $export): array
    {
        $institution = $this->institutions->find((string) $user->institutionId) ?? [];
        $this->guard->authorize($user, AnalyticsGuard::LANDLORD, $institution);
        $institutionId = (string) $institution['id'];

        return $this->db->transaction(function () use ($institutionId, $filters, $export): array {
            $x = new InsightsExport();
            $now = $this->db->now();
            $today = substr($now, 0, 10);
            $months = InsightsService::months($today);
            $monthKeys = array_column($months, 'key');
            $yearAgo = (new \DateTimeImmutable($today))->modify('-12 months')->modify('+1 day')->format('Y-m-d');
            $quarters = LocationBreakdown::quarters($today);

            // The portfolio by property: its area and its spaces.
            $areas = $this->insights->propertyAreas($institutionId);
            $props = [];
            foreach ($this->portfolio->occupancyByProperty($institutionId) as $p) {
                if (isset($areas[$p['id']])) {
                    $props[$p['id']] = $areas[$p['id']] + ['spaces' => $p['spaces'], 'occupied' => $p['occupied']];
                }
            }
            $tree = AreaTree::fromProperties(array_values($props));
            $scope = new LocationScope($tree, $filters);
            $members = [AreaTree::ROOT => []];
            foreach ($props as $id => $p) {
                $members[AreaTree::ROOT][] = $id;
                foreach (AreaTree::path($p) as $node) {
                    $members[$node['level'] . '|' . $node['key']][] = $id;
                }
            }
            $in = static fn (string $node): array => array_fill_keys($members[$node] ?? [], true);

            // Own tenancies, disputes, households and member movement, by property.
            $tenancies = $this->insights->tenancyFacts($institutionId);
            $disputes = $this->insights->disputesByPropertyMonth($institutionId, $months[0]['key'] . '-01');
            $households = $this->insights->householdsByProperty($institutionId);
            $movement = $this->insights->memberMovementByProperty($institutionId, $yearAgo);
            $compute = static function (string $node) use (
                $in,
                $props,
                $tenancies,
                $disputes,
                $today,
                $yearAgo,
                $months,
                $monthKeys,
                $quarters
): array {
                $set = $in($node);
                $spaces = 0;
                $occupied = 0;
                foreach ($set as $id => $_) {
                    $spaces += $props[$id]['spaces'];
                    $occupied += $props[$id]['occupied'];
                }
                $monthEnd = static fn (string $key): string
                    => (new \DateTimeImmutable($key . '-01'))->modify('last day of this month')->format('Y-m-d');
                $ends = array_map(static fn (array $m): string => min($monthEnd($m['key']), $today), $months);
                $quarterEnds = array_map(static function (array $q) use ($today): string {
                    $month = ((int) substr($q['key'], -1)) * 3;
                    $end = (new \DateTimeImmutable(substr($q['key'], 0, 4) . '-' . sprintf(
                        '%02d',
                        $month
                    ) . '-01'))->modify('last day of this month')->format('Y-m-d');

                    return min($end, $today);
                }, $quarters);
                $lived = array_fill(0, count($ends), 0);
                $livedQ = array_fill(0, count($quarterEnds), 0);
                $outsQ = array_fill_keys(array_column($quarters, 'key'), 0);
                $outs = array_fill_keys($monthKeys, 0);
                $tenure = [];
                $livedYear = 0;
                foreach ($tenancies as $t) {
                    if (!isset($set[$t['property_id']])) {
                        continue;
                    }
                    $current = in_array($t['status'], ['active', 'disputed'], true);
                    $livedOn = static fn (string $d): bool => $t['start_date'] <= $d
                        && ($current || ($t['out_date'] !== null && $t['out_date'] > $d));
                    foreach ($ends as $i => $d) {
                        $lived[$i] += $livedOn($d) ? 1 : 0;
                    }
                    foreach ($quarterEnds as $i => $d) {
                        $livedQ[$i] += $livedOn($d) ? 1 : 0;
                    }
                    if ($current && $t['start_date'] <= $today) {
                        $tenure[] = HouseholdDemographics::monthsBetween($t['start_date'], $today);
                    }
                    if ($t['start_date'] <= $today && ($current || ($t['out_date'] !== null && $t['out_date'] >= $yearAgo))) {
                        $livedYear++;
                    }
                    if (!$current && $t['out_date'] !== null && $t['out_date'] >= $months[0]['key'] . '-01' && $t['out_date'] <= $today) {
                        $month = substr($t['out_date'], 0, 7);
                        $outs[$month] = ($outs[$month] ?? 0) + 1;
                        $quarter = AnalyticsRefreshService::quarterOf($month);
                        if (isset($outsQ[$quarter])) {
                            $outsQ[$quarter]++;
                        }
                    }
                }
                $disputed = array_fill_keys($monthKeys, 0);
                foreach ($disputes as $d) {
                    if (isset($set[$d['property_id']], $disputed[$d['month']])) {
                        $disputed[$d['month']] += $d['n'];
                    }
                }
                $outs12 = array_sum(array_intersect_key($outs, array_flip($monthKeys)));

                return [
                    'spaces' => $spaces,
                    'occupied' => $occupied,
                    'percent' => $spaces > 0 ? round($occupied / $spaces * 100, 1) : null,
                    'current' => count($tenure),
                    'tenure' => $tenure,
                    'mean_tenure' => $tenure !== [] ? round(array_sum($tenure) / count($tenure), 1) : null,
                    'lived' => $lived,
                    'lived_q' => $livedQ,
                    'outs' => array_values(array_intersect_key($outs, array_flip($monthKeys))),
                    'outs_q' => array_values($outsQ),
                    'outs_12m' => $outs12,
                    'out_rate' => $livedYear > 0 ? round($outs12 / $livedYear * 100, 1) : null,
                    'disputed' => array_values($disputed),
                ];
            };

            $memo = [];
            $own = static function (string $node) use (&$memo, $compute): array {
                return $memo[$node] ??= $compute($node);
            };

            // Tenants' households, by location, with suppression coordinated across the landlord's own locations.
            $counts = [];
            foreach ($households as $h) {
                $others = array_values(array_filter($h['relationships'], static fn (string $r): bool => $r !== 'head_of_household'));
                $cells = [
                    'households|' => 1,
                    'hh_composition|' . HouseholdDemographics::composition($others) => 1,
                    'hh_size|' . HouseholdDemographics::sizeBand(count($h['relationships'])) => 1,
                    'dependants|' . HouseholdDemographics::dependantsBand($others) => 1,
                ];
                foreach ($this->nodesOf($props, $h['property_id']) as $node) {
                    foreach ($cells as $column => $n) {
                        $counts[$node][$column] = ($counts[$node][$column] ?? 0) + $n;
                    }
                }
            }
            foreach ($movement as $propertyId => $m) {
                foreach ($this->nodesOf($props, $propertyId) as $node) {
                    $counts[$node]['member_exits|'] = ($counts[$node]['member_exits|'] ?? 0) + $m['exits'];
                    $counts[$node]['member_joins|'] = ($counts[$node]['member_joins|'] ?? 0) + $m['joins'];
                }
            }
            $treeAreas = [];
            foreach ($members as $node => $_) {
                $n = $tree->node($node);
                if ($n !== null) {
                    $parent = $n['parent'] !== null ? (string) substr($n['parent'], strpos($n['parent'], '|') + 1) : '';
                    $treeAreas[$node] = ['level' => $n['level'], 'key' => $n['key'], 'parent' => $n['level'] === 'province' ? '' : $parent];
                }
            }
            $rows = [];
            foreach (self::HH_METRICS as $metric => $labels) {
                $rows[] = ['total' => 'households|', 'parts' => array_map(static fn (string $k): string => $metric . '|' . $k, array_keys($labels))];
            }
            $state = AreaSuppression::decide($treeAreas, $counts, AnalyticsRefreshService::PARTITIONS, [], $rows);
            $suppressed = 0;
            $hh = static function (string $node, string $column) use ($counts, $state, &$suppressed): array {
                $n = $counts[$node][$column] ?? 0;
                $s = $state[$node][$column] ?? AreaSuppression::SHOWN;
                if ($n > 0 && $s !== AreaSuppression::SHOWN) {
                    $suppressed++;

                    return [null, $s === AreaSuppression::SECONDARY ? 'secondary' : 'primary'];
                }

                return [$n, null];
            };

            // The selected location: every existing chart for it.
            $nodeId = $scope->node['id'];
            $o = $own($nodeId);
            [$householdsShown, $householdsWhy] = $hh($nodeId, 'households|');
            $dist = function (string $metric, array $labels) use ($nodeId, $counts, $state, &$suppressed): array {
                $cells = [];
                $pre = [];
                foreach ($labels as $key => $text) {
                    $column = $metric . '|' . $key;
                    $cells[(string) $key] = (int) ($counts[$nodeId][$column] ?? 0);
                    if (($state[$nodeId][$column] ?? AreaSuppression::SHOWN) !== AreaSuppression::SHOWN) {
                        $pre[] = (string) $key;
                    }
                }
                $out = SuppressionPolicy::distribution($cells, $pre);
                $suppressed += $out['suppressed'];
                $rows = [];
                foreach ($labels as $key => $text) {
                    $rows[] = ['label' => $text, 'value' => $out['cells'][(string) $key] ?? 0];
                }

                return ['rows' => $out['total'] === 0 || $out['total'] === null ? [] : $rows, 'total' => $out['total']];
            };
            [$exits, $exitsWhy] = $hh($nodeId, 'member_exits|');
            [$joins, $joinsWhy] = $hh($nodeId, 'member_joins|');

            // The same area across all landlords (the snapshot).
            $latest = $this->snapshots->latest();
            $cells = $latest === null ? [] : $this->snapshots->cells(
                $latest['date'],
                [],
                ['spaces', 'occupied', 'tenure_mean', 'current_tenancies', 'move_outs_12m', 'tenancies_12m', 'households'],
            );
            $snap = new SnapshotSet($cells, $latest['date'] ?? null, $latest['computed_at'] ?? null);
            $areaFig = static function (string $node, string $what) use ($snap): array {
                $area = $snap->areaOf($node);
                if ($area === null) {
                    return [null, 'missing'];
                }

                return match ($what) {
                    'occupancy' => [$snap->share($area, 'occupied', 'spaces'), $snap->why()],
                    'tenure' => [$snap->optional($area, 'tenure_mean'), $snap->why()],
                    default => [$snap->share($area, 'move_outs_12m', 'tenancies_12m'), $snap->why()],
                };
            };

            $metrics = [
                ['key' => 'spaces', 'label' => 'Spaces', 'long' => 'Your lettable spaces', 'format' => 'count', 'compare' => false,
                    'get' => static fn (array $a): array => [$own($a['id'])['spaces'], null]],
                ['key' => 'occupancy', 'label' => 'Your occupancy', 'long' => 'Your occupancy', 'format' => 'percent', 'delta' => false,
                    'get' => static function (array $a) use ($own): array {
                        $v = $own($a['id'])['percent'];

                        return [$v, $v === null ? 'none' : null];
                    }],
                ['key' => 'area_occupancy', 'label' => 'Area occupancy', 'long' => 'Occupancy, all landlords in the area', 'format' => 'percent',
                    'delta' => false, 'rank' => false, 'get' => static fn (array $a): array => $areaFig($a['id'], 'occupancy')],
                ['key' => 'current', 'label' => 'Tenancies', 'long' => 'Your current tenancies', 'format' => 'count', 'compare' => false,
                    'get' => static fn (array $a): array => [$own($a['id'])['current'], null]],
                ['key' => 'tenure', 'label' => 'Your tenure', 'long' => 'Your mean tenure', 'format' => 'months', 'delta' => false,
                    'get' => static function (array $a) use ($own): array {
                        $v = $own($a['id'])['mean_tenure'];

                        return [$v, $v === null ? 'none' : null];
                    }],
                ['key' => 'area_tenure', 'label' => 'Area tenure', 'long' => 'Mean tenure, all landlords in the area', 'format' => 'months',
                    'delta' => false, 'rank' => false, 'get' => static fn (array $a): array => $areaFig($a['id'], 'tenure')],
                ['key' => 'outs', 'label' => 'Move-outs', 'long' => 'Your move-outs, 12 months', 'format' => 'count', 'compare' => false,
                    'get' => static fn (array $a): array => [$own($a['id'])['outs_12m'], null]],
                ['key' => 'out_rate', 'label' => 'Your move-out rate', 'long' => 'Your move-outs per 100 tenancies, 12 months', 'format' => 'percent',
                    'delta' => false, 'heat' => false, 'get' => static function (array $a) use ($own): array {
                        $v = $own($a['id'])['out_rate'];

                        return [$v, $v === null ? 'none' : null];
                    }],
                ['key' => 'area_out_rate', 'label' => 'Area move-out rate',
                    'long' => 'Move-outs per 100 tenancies, all landlords in the area, 12 months',
                    'format' => 'percent', 'delta' => false, 'heat' => false, 'rank' => false,
                    'get' => static fn (array $a): array => $areaFig($a['id'], 'out_rate')],
                ['key' => 'households', 'label' => 'Households', 'long' => 'Your tenants\' households', 'format' => 'count', 'compare' => false,
                    'get' => static fn (array $a): array => $hh($a['id'], 'households|')],
            ];
            $trends = [
                'lived' => ['label' => 'Tenancies lived in at quarter end', 'get' => static function (
                    array $a,
                    string $quarter
                ) use (
                    $own,
                    $quarters
): array {
                    $i = array_search($quarter, array_column($quarters, 'key'), true);

                    return [$own($a['id'])['lived_q'][(int) $i] ?? 0, null];
                }],
                'move_outs' => ['label' => 'Move-outs', 'get' => static function (array $a, string $quarter) use ($own, $quarters): array {
                    $i = array_search($quarter, array_column($quarters, 'key'), true);

                    return [$own($a['id'])['outs_q'][(int) $i] ?? 0, null];
                }],
            ];
            $location = LocationBreakdown::build(
                $scope,
                static fn (string $id): array => ['id' => $id],
                $metrics,
                $filters,
                'spaces',
                $trends,
                $quarters,
                $x,
                'occupancy',
            );
            $suppressed += $snap->suppressedCount();
            $label = $scope->node['label'];

            $tenureBands = array_fill_keys(array_keys(HouseholdDemographics::TENURE_BANDS), 0);
            foreach ($o['tenure'] as $m) {
                $tenureBands[HouseholdDemographics::tenureBand($m)]++;
            }
            $keep = array_filter(['rank' => $filters['rank'] ?? null, 'trend' => $filters['trend'] ?? null, 'by' => $filters['by'] ?? null]);

            $data = [
                'dashboard' => 'landlord',
                'retrieved_at' => $now,
                'snapshot' => $latest === null ? null : ['date' => $latest['date'], 'computed_at' => $latest['computed_at']],
                'scope' => [
                    'label' => $label,
                    'level' => $scope->node['level'],
                    'filtered' => $scope->filtered(),
                    'query' => $scope->query($nodeId, array_map('strval', $keep)),
                ],
                'filter' => [
                    'crumbs' => array_map(static fn (array $c): array => $c + ['query' => $scope->query($c['id'])], $scope->crumbs()),
                    'selects' => $scope->selects(),
                    'keep' => $keep,
                    'council' => false,
                    'rootLabel' => 'Your portfolio',
                ],
                'occupancy' => ['spaces' => $o['spaces'], 'occupied' => $o['occupied'], 'percent' => $o['percent']],
                'kpis' => [
                    ['label' => 'Occupancy', 'value' => $o['percent'], 'suffix' => '%', 'decimals' => 0,
                        'hint' => $o['occupied'] . ' of ' . $o['spaces'] . ' spaces lived in'],
                    ['label' => 'Current tenancies', 'value' => $o['current'], 'hint' => 'Lived in today'],
                    ['label' => 'Mean tenure', 'value' => $o['mean_tenure'], 'suffix' => ' mo', 'decimals' => 1, 'hint' => 'Current tenancies'],
                    ['label' => 'Move-outs', 'value' => array_sum($o['outs']), 'hint' => 'Last 12 months'],
                    ['label' => 'Disputes raised', 'value' => array_sum($o['disputed']), 'hint' => 'Last 12 months'],
                ],
                'trend' => ['labels' => array_column($months, 'label'), 'tips' => array_column($months, 'long'), 'values' => $o['lived'],
                    'spaces' => $o['spaces']],
                'tenure' => array_map(
                    static fn (string $key, string $text): array => ['label' => $text, 'value' => $tenureBands[$key]],
                    array_keys(HouseholdDemographics::TENURE_BANDS),
                    HouseholdDemographics::TENURE_BANDS,
                ),
                'churn' => ['labels' => array_column($months, 'label'), 'tips' => array_column($months, 'long'), 'out' => $o['outs'],
                    'disputed' => $o['disputed']],
                'households' => [
                    'count' => $householdsShown,
                    'count_reason' => $householdsWhy,
                    'composition' => $dist('hh_composition', HouseholdDemographics::COMPOSITIONS),
                    'size' => $dist('hh_size', HouseholdDemographics::SIZES),
                    'dependants' => $dist('dependants', HouseholdDemographics::DEPENDANTS),
                    'exits' => $exits,
                    'joins' => $joins,
                ],
                'location' => $location,
                'gaps' => DataGaps::notCaptured('landlord'),
                'declined' => DataGaps::declined('landlord'),
                'k' => SuppressionPolicy::K,
            ];
            $data['suppressed'] = $suppressed;

            foreach ($data['kpis'] as $kpi) {
                $x->add('Summary', $label, (string) $kpi['label'], $kpi['value'], (int) ($kpi['decimals'] ?? 0));
            }
            foreach ($months as $i => $m) {
                $x->add('Tenancies lived in', $label, $m['long'], $o['lived'][$i] ?? 0);
                $x->add('Move-outs and disputes', $label, 'Move-outs, ' . $m['long'], $o['outs'][$i]);
                $x->add('Move-outs and disputes', $label, 'Disputes raised, ' . $m['long'], $o['disputed'][$i]);
            }
            foreach ($data['tenure'] as $row) {
                $x->add('Tenure of current tenancies', $label, $row['label'], $row['value']);
            }
            $x->add('Tenant households', $label, 'Households', $householdsShown, 0, '', $householdsWhy);
            $sections = ['composition' => 'Household composition', 'size' => 'Household size', 'dependants' => 'Children and dependants'];
            foreach ($sections as $key => $section) {
                foreach ($data['households'][$key]['rows'] as $row) {
                    $x->add($section, $label, $row['label'], $row['value']);
                }
            }
            $x->add('Tenant households', $label, 'Members who left, 12 months', $exits, 0, '', $exitsWhy);
            $x->add('Tenant households', $label, 'Members who joined, 12 months', $joins, 0, '', $joinsWhy);

            $this->audit->record(
                $export ? 'analytics.export' : 'analytics.view',
                'analytics_dashboard',
                'landlord',
                queryDigest: $this->hasher->digest(['dashboard' => 'landlord'] + $scope->digestInput() + $keep),
                context: array_filter([
                    'dashboard' => 'landlord',
                    'filtered' => $scope->filtered(),
                    'snapshot_date' => $latest['date'] ?? null,
                    'suppressed_cells' => $suppressed,
                    'format' => $export ? 'csv' : null,
                    'rows' => $export ? count($x->rows()) : null,
                ], static fn (mixed $v): bool => $v !== null),
            );

            return ['data' => $data, 'export' => $x];
        });
    }

    /**
     * The location nodes a property counts in (the root, its province, district, city, ward and locality).
     *
     * @param array<string, array<string, mixed>> $props
     * @return list<string>
     */
    private function nodesOf(array $props, string $propertyId): array
    {
        if (!isset($props[$propertyId])) {
            return [];
        }
        $out = [AreaTree::ROOT];
        foreach (AreaTree::path($props[$propertyId]) as $node) {
            $out[] = $node['level'] . '|' . $node['key'];
        }

        return $out;
    }
}
