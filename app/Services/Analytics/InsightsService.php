<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Core\AuthUser;
use App\Core\Database;
use App\Core\Hasher;
use App\Core\HttpException;
use App\Repositories\Analytics\AnalyticsSnapshotRepository;
use App\Repositories\Analytics\InsightsActivityRepository;
use App\Repositories\InstitutionRepository;
use App\Services\Audit;
use App\Services\Guards\AnalyticsGuard;
use App\Services\ReportService;

/**
 * The institutional insight dashboards (new-upgrade/ANALYTICS-IMPLEMENTATION-PLAN.md §2, §4; TC46–TC49, TC53–TC58):
 * bank and ZIMRA (/institution/insights), council (/council/insights), ZRP supervisor (/zrp/insights), and the
 * platform view for administrators and auditors (/admin/analytics), each with a CSV export.
 *
 * Every public method follows the house shape: AnalyticsGuard first, then one transaction that reads the latest
 * snapshot (analytics_snapshots, already de-identified), builds the view data through SnapshotSet (so every
 * figure is suppressed below k = 5, and wherever the coordinated suppression stored with the snapshot hid it, on
 * the way out), and records analytics.view or analytics.export. The audit context names the dashboard, whether a
 * filter was applied, the snapshot day and how many cells were suppressed; the location filter itself is only a
 * digest, and no figure is ever written to the audit log (TC49, TC57).
 *
 * LOCATION (TC56): every page takes the same filter (province → district → city → ward or locality, LocationScope)
 * and shows every chart for the selected area, plus a "By location" section comparing the next level down
 * (LocationBreakdown). Scope (TC48): a bank and ZRP see platform-wide area aggregates; ZIMRA the same areas but
 * only property, unit, landlord-portfolio and market-activity metrics (never a household, resident or tenure
 * figure); a council only its jurisdiction city and the wards and localities in it (the filter cannot leave it);
 * administrators and oversight auditors everything aggregated. No builder reads a name, identity number,
 * reference or address (TC47): the snapshot holds none.
 */
final class InsightsService
{
    /** The dashboards and the ability each needs. */
    public const DASHBOARDS = [
        'bank' => AnalyticsGuard::BANK,
        'zimra' => AnalyticsGuard::ZIMRA,
        'council' => AnalyticsGuard::COUNCIL,
        'zrp' => AnalyticsGuard::ZRP,
        'platform' => AnalyticsGuard::PLATFORM,
    ];

    /** Metrics ZIMRA may read (property and market data only; no tenant or household data). */
    public const ZIMRA_METRICS = ['properties', 'spaces', 'occupied', 'landlords', 'move_ins', 'move_outs', 'move_ins_12m', 'move_outs_12m',
        'move_ins_q', 'move_outs_q'];

    /** Rows in the access log on /admin/analytics. */
    public const LOG_ROWS = 12;

    /** Days of the access calendar on /admin/analytics. */
    public const ACCESS_DAYS = 91;

    /** The trend flows each dashboard may chart by quarter (key → label, metric). */
    private const TRENDS = [
        'move_outs' => 'Tenancies ended',
        'move_ins' => 'Tenancies started',
        'new_households' => 'Households registered',
    ];

    private const DASH = '–';

    public function __construct(
        private readonly AnalyticsGuard $guard,
        private readonly AnalyticsSnapshotRepository $snapshots,
        private readonly InsightsActivityRepository $activity,
        private readonly InstitutionRepository $institutions,
        private readonly AnalyticsRefreshService $refresher,
        private readonly Database $db,
        private readonly Audit $audit,
        private readonly Hasher $hasher,
    ) {
    }

    /**
     * Which verifier dashboard the user's institution gets (bank or zimra), or 403 for any other type.
     */
    public function verifierDashboard(AuthUser $user): string
    {
        $type = (string) $user->institutionType;
        if (!isset(AnalyticsGuard::VERIFIER_TYPES[$type])) {
            throw HttpException::forbidden();
        }

        return $type;
    }

    /**
     * One dashboard's view data (audited as analytics.view).
     *
     * @param array<string, mixed> $filters  the validated location filter (LocationScope::RULES)
     * @return array<string, mixed>
     */
    public function view(AuthUser $user, string $dashboard, array $filters = []): array
    {
        return $this->run($user, $dashboard, $filters, false)['data'];
    }

    /**
     * One dashboard as CSV, suppressed exactly as on the page and for the same location (audited as analytics.export).
     *
     * @param array<string, mixed> $filters
     * @return array{filename: string, content: string, rows: int}
     */
    public function export(AuthUser $user, string $dashboard, array $filters = []): array
    {
        $result = $this->run($user, $dashboard, $filters, true);
        $rows = $result['export']->rows();
        $scope = $result['data']['scope'];

        return [
            'filename' => 'potvms-insights-' . $dashboard
                . ($scope['filtered'] ? '-' . self::slug((string) $scope['label']) : '')
                . '-' . ($result['data']['snapshot']['date'] ?? 'no-snapshot') . '.csv',
            'content' => ReportService::csv(InsightsExport::HEADER, $rows),
            'rows' => count($rows),
        ];
    }

    /**
     * Recompute today's snapshot now (platform administrators; the nightly job does the same). The refresh is
     * audited as analytics.refresh in its own transaction.
     *
     * @return array{date: string, rows: int, areas: int, pruned: int}
     */
    public function refresh(AuthUser $user): array
    {
        $this->guard->authorize($user, AnalyticsGuard::REFRESH, ['scope' => 'platform']);

        return $this->refresher->refresh();
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{data: array<string, mixed>, export: InsightsExport}
     */
    private function run(AuthUser $user, string $dashboard, array $filters, bool $export): array
    {
        $ability = self::DASHBOARDS[$dashboard] ?? throw HttpException::notFound();
        $institution = $dashboard === 'platform' ? ['scope' => 'platform'] : ($this->institutions->find((string) $user->institutionId) ?? []);
        $this->guard->authorize($user, $ability, $institution);

        return $this->db->transaction(function () use ($user, $dashboard, $filters, $export, $institution): array {
            $latest = $this->snapshots->latest();
            $jurisdiction = $dashboard === 'council' ? self::jurisdiction($institution) : null;
            $metrics = $dashboard === 'zimra' ? self::ZIMRA_METRICS : [];
            $rows = $latest === null || ($dashboard === 'council' && $jurisdiction === null)
                ? []
                : $this->snapshots->cells($latest['date'], [], $metrics, $dashboard === 'council' ? $jurisdiction : null);
            $set = new SnapshotSet($rows, $latest['date'] ?? null, $latest['computed_at'] ?? null);
            $tree = AreaTree::fromSnapshot($set);
            $root = AreaTree::ROOT;
            if ($dashboard === 'council' && $jurisdiction !== null && $tree->has('city|' . $jurisdiction)) {
                $root = 'city|' . $jurisdiction; // a council's filter can never leave its city (TC48, TC56)
            }
            $scope = new LocationScope($tree, $filters, $root);
            $area = $dashboard === 'council' && $root === AreaTree::ROOT ? null : $set->areaOf($scope->node['id']);
            $label = $dashboard === 'council' && $jurisdiction === null ? 'No jurisdiction set'
                : ($root === AreaTree::ROOT && $dashboard === 'council' ? (string) $jurisdiction : $scope->node['label']);
            $x = new InsightsExport();
            $today = substr($this->db->now(), 0, 10);
            $quarters = LocationBreakdown::quarters($latest['date'] ?? $today);
            $ctx = ['set' => $set, 'scope' => $scope, 'area' => $area, 'label' => $label, 'x' => $x, 'filters' => $filters, 'quarters' => $quarters];

            $data = match ($dashboard) {
                'bank' => $this->bank($ctx, (string) $user->institutionId, $today),
                'zimra' => $this->zimra($ctx),
                'council' => $this->council($ctx, $jurisdiction !== null),
                'zrp' => $this->zrp($ctx, (string) $user->institutionId, $today),
                default => $this->platform($ctx, $today, $this->guard->can($user, AnalyticsGuard::REFRESH, ['scope' => 'platform'])),
            };
            $keep = array_filter(['rank' => $filters['rank'] ?? null, 'trend' => $filters['trend'] ?? null, 'by' => $filters['by'] ?? null]);
            $data += [
                'dashboard' => $dashboard,
                'snapshot' => $latest === null ? null : ['date' => $latest['date'], 'computed_at' => $latest['computed_at']],
                'scope' => [
                    'label' => $label,
                    'level' => $scope->node['level'] ?? 'platform',
                    'filtered' => $scope->filtered(),
                    'query' => $scope->query($scope->node['id'], array_map('strval', $keep)),
                ],
                'filter' => [
                    'crumbs' => array_map(static fn (array $c): array => $c + ['query' => $scope->query($c['id'])], $scope->crumbs()),
                    'selects' => $scope->selects(),
                    'keep' => $keep,
                    'council' => $dashboard === 'council',
                ],
                'gaps' => DataGaps::notCaptured($dashboard),
                'declined' => DataGaps::declined($dashboard),
                'suppressed' => $set->suppressedCount(),
                'k' => SuppressionPolicy::K,
            ];

            $this->audit->record(
                $export ? 'analytics.export' : 'analytics.view',
                'analytics_dashboard',
                $dashboard,
                queryDigest: $this->hasher->digest(['dashboard' => $dashboard] + $scope->digestInput() + $keep),
                context: array_filter([
                    'dashboard' => $dashboard,
                    'filtered' => $scope->filtered(),
                    'snapshot_date' => $latest['date'] ?? null,
                    'suppressed_cells' => $set->suppressedCount(),
                    'format' => $export ? 'csv' : null,
                    'rows' => $export ? count($x->rows()) : null,
                ], static fn (mixed $v): bool => $v !== null),
            );

            return ['data' => $data, 'export' => $x];
        });
    }

    // ------------------------------------------------------------------ bank

    /**
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    private function bank(array $ctx, string $institutionId, string $today): array
    {
        /** @var SnapshotSet $set */
        ['set' => $set, 'scope' => $scope, 'area' => $area, 'label' => $label, 'x' => $x] = $ctx;
        $f = self::getters($set, $ctx);

        $rsi = $f['rsi']($area);
        $kpis = [
            self::kpi('Households on record', $f['households']($area), ['hint' => 'Verified, living in a current tenancy']),
            self::kpi('Holding a current proof', $f['proof']($area), ['suffix' => '%', 'hint' => 'Household proof or certificate']),
            self::kpi('Mean tenure', $f['tenure']($area), ['decimals' => 1, 'suffix' => ' mo', 'hint' => 'Current tenancies']),
            self::kpi('Member turnover', $f['turnover']($area), ['suffix' => '%', 'hint' => 'Members who left, last 12 months']),
        ];
        self::exportKpis($x, 'Summary', $label, $kpis);
        $x->add('Summary', $label, 'Residential Stability Index (0–100)', $rsi[0], 0, '', $rsi[1]);

        $location = LocationBreakdown::build(
            $scope,
            [$set, 'areaOf'],
            [
            self::metric('households', 'Households', 'Households', 'count', $f['households'], ['compare' => false]),
            self::metric('share', 'Share', 'Share of the households above', 'percent', $f['share:households'], ['delta' => false, 'rank' => false]),
            self::metric('rsi', 'Stability index', 'Residential Stability Index', 'index', $f['rsi']),
            self::metric('proof', 'Current proof', 'Holding a current proof', 'percent', $f['proof']),
            self::metric('tenure', 'Mean tenure', 'Mean tenure of current tenancies', 'months', $f['tenure']),
            self::metric('size', 'Avg size', 'Average household size', 'decimal', $f['size'], ['compare' => false]),
            self::metric('turnover', 'Member turnover', 'Member turnover, 12 months', 'percent', $f['turnover'], ['compare' => false]),
            ],
            $ctx['filters'],
            'households',
            $this->trends($f, ['move_ins', 'move_outs', 'new_households']),
            $ctx['quarters'],
            $x,
            'households',
            $f['lived']
        );

        // The tenure table follows the same areas as the comparison (the ones anyone lives in).
        $areas = array_values(array_filter(array_map(
            static fn (array $node): ?array => $set->areaOf($node['id']),
            $scope->areas,
        ), static fn (?array $a): bool => ($f['lived'])($a)));

        return [
            'focus' => [
                'rsi' => $rsi[0],
                'band' => StabilityIndexService::band($rsi[0] === null ? null : (int) $rsi[0]),
                'households' => $kpis[0]['value'],
                'households_reason' => $kpis[0]['reason'],
                'areas' => $location['count'],
                'scored' => count(array_filter($location['heat']['rows'], static fn (array $r): bool => $r['cells']['rsi'] !== null)),
            ],
            'kpis' => $kpis,
            'formula' => self::formula(),
            'rsi_bars' => self::top($location['heat']['rows'], 'rsi'),
            'tenure' => $this->bandTable(
                $set,
                $areas,
                'tenure_band',
                HouseholdDemographics::TENURE_BANDS,
                $x,
                'Tenure of current tenancies',
                'current_tenancies'
            ),
            'size' => $this->distributionRows($set, $area, 'hh_size', HouseholdDemographics::SIZES, $x, 'Household size', $label, 'households'),
            'composition' => $this->distributionRows(
                $set,
                $area,
                'hh_composition',
                HouseholdDemographics::COMPOSITIONS,
                $x,
                'Household composition',
                $label,
                'households',
            ),
            'checks' => $this->checks($institutionId, $today),
            'location' => $location,
        ];
    }

    // ------------------------------------------------------------------ zimra

    /**
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    private function zimra(array $ctx): array
    {
        /** @var SnapshotSet $set */
        ['set' => $set, 'scope' => $scope, 'area' => $area, 'label' => $label, 'x' => $x, 'quarters' => $quarters] = $ctx;
        $f = self::getters($set, $ctx);

        $kpis = [
            self::kpi('Registered properties', $f['properties']($area), ['hint' => 'Residential and commercial']),
            self::kpi('Lettable spaces', $f['spaces']($area), ['hint' => 'Units, or whole properties']),
            self::kpi('Rented spaces', $f['occupied']($area), ['hint' => 'With a tenancy lived in today']),
            self::kpi('Landlord entities', $f['landlords']($area), ['hint' => 'Agencies and individual landlords']),
        ];
        self::exportKpis($x, 'Summary', $label, $kpis);
        $rate = $f['occupancy']($area);
        $x->add('Summary', $label, 'Occupancy (%)', $rate[0], 1, '', $rate[1]);

        $location = LocationBreakdown::build($scope, [$set, 'areaOf'], [
            self::metric('properties', 'Properties', 'Registered properties', 'count', $f['properties'], ['compare' => false]),
            self::metric('residential', 'Residential', 'Residential properties', 'count', $f['properties:residential'], ['compare' => false,
                'rank' => false]),
            self::metric('commercial', 'Commercial', 'Commercial properties', 'count', $f['properties:commercial'], ['compare' => false,
                'rank' => false]),
            self::metric('spaces', 'Lettable spaces', 'Lettable spaces', 'count', $f['spaces'], ['compare' => false]),
            self::metric('occupied', 'Rented', 'Rented spaces', 'count', $f['occupied'], ['compare' => false]),
            self::metric('occupancy', 'Occupancy', 'Occupancy', 'percent', $f['occupancy']),
            self::metric('share', 'Share of spaces', 'Share of the lettable spaces above', 'percent', $f['share:spaces'], ['delta' => false,
                'heat' => false, 'rank' => false]),
            self::metric('started', 'Started', 'Tenancies started, 12 months', 'count', $f['move_ins_12m'], ['compare' => false]),
            self::metric(
                'starts_rate',
                'Starts per 100 spaces',
                'Tenancies started per 100 lettable spaces, 12 months',
                'percent',
                $f['starts_rate'],
                ['heat' => false]
            ),
        ], $ctx['filters'], 'spaces', $this->trends($f, ['move_ins', 'move_outs']), $quarters, $x, 'occupancy');

        $market = $this->quarterly($set, $area, ['in' => 'move_ins', 'out' => 'move_outs'], $quarters);
        foreach ($market['labels'] as $i => $quarter) {
            $x->add('Market activity', $label, 'Tenancies started, ' . $quarter, $market['in'][$i], 0, '', $market['reasons']['in'][$i]);
            $x->add('Market activity', $label, 'Tenancies ended, ' . $quarter, $market['out'][$i], 0, '', $market['reasons']['out'][$i]);
        }

        return [
            'focus' => [
                'occupancy' => $rate[0],
                'properties' => $kpis[0]['value'],
                'spaces' => $kpis[1]['value'],
                'occupied' => $kpis[2]['value'],
            ],
            'kpis' => $kpis,
            'portfolio' => $this->distributionRows(
                $set,
                $area,
                'landlords',
                AnalyticsRefreshService::PORTFOLIO_BANDS,
                $x,
                'Landlord entities by portfolio size',
                $label,
            ),
            'market' => $market,
            'occupied_rows' => self::top($location['heat']['rows'], 'occupied'),
            'location' => $location,
        ];
    }

    // ------------------------------------------------------------------ council

    /**
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    private function council(array $ctx, bool $configured): array
    {
        /** @var SnapshotSet $set */
        ['set' => $set, 'scope' => $scope, 'area' => $area, 'label' => $label, 'x' => $x, 'quarters' => $quarters] = $ctx;
        $f = self::getters($set, $ctx);

        $kpis = [
            self::kpi('Households', $f['households']($area), ['hint' => 'Verified households']),
            self::kpi('Registered residents', $f['residents']($area), ['hint' => 'Active household members']),
            self::kpi('Average household size', $f['size']($area), ['decimals' => 1, 'hint' => 'People per household']),
            self::kpi('Dependency ratio', $f['dependency']($area), ['decimals' => 0, 'hint' => 'Per 100 aged 15–64']),
            self::kpi('New households', $f['new_households_12m']($area), ['hint' => 'Registered, last 12 months']),
        ];
        self::exportKpis($x, 'Summary', $label, $kpis);

        $bandsTop = array_reverse(array_keys(HouseholdDemographics::AGE_BANDS));
        $pyramid = [
            'bands' => array_map(static fn (string $b): string => HouseholdDemographics::AGE_BANDS[$b], $bandsTop),
            'child' => [],
            'other' => [],
        ];
        foreach ($bandsTop as $band) {
            foreach (['child', 'other'] as $group) {
                $value = $area !== null ? $set->value($area, 'age_group', $group . ':' . $band) : null;
                $pyramid[$group][] = $value;
                $x->add(
                    'Age bands',
                    $label,
                    HouseholdDemographics::AGE_GROUPS[$group] . ', aged ' . HouseholdDemographics::AGE_BANDS[$band],
                    $value,
                    0,
                    '',
                    $area !== null ? $set->why() : 'none'
                );
            }
        }
        $unknown = $area !== null ? $set->value($area, 'age_band', HouseholdDemographics::AGE_UNKNOWN) : null;
        $x->add(
            'Age bands',
            $label,
            'Age not recorded (heads of household and members without a date of birth)',
            $unknown,
            0,
            '',
            $area !== null ? $set->why() : 'none'
        );

        $location = LocationBreakdown::build($scope, [$set, 'areaOf'], [
            self::metric('households', 'Households', 'Households', 'count', $f['households'], ['compare' => false]),
            self::metric('residents', 'Residents', 'Registered residents', 'count', $f['residents'], ['compare' => false]),
            self::metric('share', 'Share', 'Share of the households above', 'percent', $f['share:households'], ['delta' => false,
                'rank' => false, 'heat' => false]),
            self::metric('size', 'Avg size', 'Average household size', 'decimal', $f['size']),
            self::metric('young', 'Aged 0–14', 'Residents aged 0–14', 'count', $f['age:0-14'], ['compare' => false]),
            self::metric('old', 'Aged 65+', 'Residents aged 65 and over', 'count', $f['age:65+'], ['compare' => false]),
            self::metric('dependency', 'Dependency ratio', 'Dependency ratio (per 100 aged 15–64)', 'index', $f['dependency']),
            self::metric('growth', 'New households', 'New households, 12 months', 'count', $f['new_households_12m'], ['compare' => false]),
        ], $ctx['filters'], 'households', $this->trends($f, ['new_households', 'move_ins', 'move_outs']), $quarters, $x, 'households', $f['lived']);

        $growth = $this->quarterly($set, $area, ['values' => 'new_households'], $quarters);
        foreach ($growth['labels'] as $i => $quarter) {
            $x->add('New households', $label, $quarter, $growth['values'][$i], 0, '', $growth['reasons']['values'][$i]);
        }
        $city = $scope->tree->cityOf($scope->node['id']);

        return [
            'configured' => $configured,
            'focus' => [
                'residents' => $kpis[1]['value'],
                'households' => $kpis[0]['value'],
                'size' => $kpis[2]['value'],
                'localities' => $city !== null ? count($scope->tree->children('city|' . $city, 'locality')) : 0,
                'wards' => $city !== null ? count($scope->tree->children('city|' . $city, 'ward')) : 0,
            ],
            'kpis' => $kpis,
            'pyramid' => $pyramid + ['unknown' => $unknown, 'recorded' => $area !== null ? $set->value($area, 'dob_recorded') : null],
            'composition' => $this->distributionRows(
                $set,
                $area,
                'hh_composition',
                HouseholdDemographics::COMPOSITIONS,
                $x,
                'Household composition',
                $label,
                'households',
            ),
            'size' => $this->distributionRows($set, $area, 'hh_size', HouseholdDemographics::SIZES, $x, 'Household size', $label, 'households'),
            'growth' => $growth,
            'endorsement' => $this->distributionRows($set, $area, 'endorsement', [
                'endorsed' => 'Endorsed',
                'pending' => 'Awaiting endorsement',
                'rejected' => 'Not endorsed',
            ], $x, 'Properties by endorsement', $label, 'properties'),
            'location' => $location,
        ];
    }

    // ------------------------------------------------------------------ zrp

    /**
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    private function zrp(array $ctx, string $institutionId, string $today): array
    {
        /** @var SnapshotSet $set */
        ['set' => $set, 'scope' => $scope, 'area' => $area, 'label' => $label, 'x' => $x, 'quarters' => $quarters] = $ctx;
        $f = self::getters($set, $ctx);
        $months = self::months($today);
        $keys = array_column($months, 'key');

        $kpis = [
            self::kpi('Households', $f['households']($area), ['hint' => 'Verified households']),
            self::kpi('Registered residents', $f['residents']($area), ['hint' => 'Active household members']),
            self::kpi('Move-ins', $f['move_ins_12m']($area), ['hint' => 'Tenancies started, 12 months']),
            self::kpi('Move-outs', $f['move_outs_12m']($area), ['hint' => 'Tenancies ended, 12 months']),
            self::kpi('Members who left', $f['turnover_left']($area), ['hint' => 'Delisted or moved, 12 months']),
        ];
        self::exportKpis($x, 'Summary', $label, $kpis);

        $location = LocationBreakdown::build($scope, [$set, 'areaOf'], [
            self::metric('households', 'Households', 'Households', 'count', $f['households'], ['compare' => false]),
            self::metric('residents', 'Residents', 'Registered residents', 'count', $f['residents'], ['compare' => false]),
            self::metric('share', 'Share of residents', 'Share of the residents above', 'percent', $f['share:residents'], ['delta' => false,
                'rank' => false, 'heat' => false]),
            self::metric('in', 'Move-ins', 'Move-ins, 12 months', 'count', $f['move_ins_12m'], ['compare' => false]),
            self::metric('out', 'Move-outs', 'Move-outs, 12 months', 'count', $f['move_outs_12m'], ['compare' => false]),
            self::metric(
                'in_rate',
                'Move-ins per 100 households',
                'Move-ins per 100 households, 12 months',
                'percent',
                $f['ins_rate'],
                ['heat' => false]
            ),
            self::metric(
                'out_rate',
                'Move-outs per 100 households',
                'Move-outs per 100 households, 12 months',
                'percent',
                $f['outs_rate'],
                ['heat' => false]
            ),
            self::metric('turnover', 'Member turnover', 'Member turnover, 12 months', 'percent', $f['turnover']),
        ], $ctx['filters'], 'residents', $this->trends($f, ['move_ins', 'move_outs']), $quarters, $x, 'households', $f['lived']);

        $moves = $this->quarterly($set, $area, ['in' => 'move_ins', 'out' => 'move_outs'], $quarters);
        foreach ($moves['labels'] as $i => $quarter) {
            $x->add('Moves by quarter', $label, 'Move-ins, ' . $quarter, $moves['in'][$i], 0, '', $moves['reasons']['in'][$i]);
            $x->add('Moves by quarter', $label, 'Move-outs, ' . $quarter, $moves['out'][$i], 0, '', $moves['reasons']['out'][$i]);
        }

        $requests = $this->activity->investigativeByMonth($institutionId, $months[0]['key'] . '-01');
        $access = ['approved' => [], 'pending' => [], 'refused' => []];
        foreach ($keys as $key) {
            foreach ($access as $status => $values) {
                $access[$status][] = $requests[$key][$status] ?? 0;
            }
        }

        return [
            'focus' => ['residents' => $kpis[1]['value'], 'households' => $kpis[0]['value'], 'in' => $kpis[2]['value'], 'out' => $kpis[3]['value']],
            'kpis' => $kpis,
            'moves' => $moves,
            'resident_rows' => self::top($location['heat']['rows'], 'residents'),
            'access' => ['labels' => array_column($months, 'label'), 'tips' => array_column($months, 'long')] + $access,
            'location' => $location,
        ];
    }

    // ------------------------------------------------------------------ platform (admin, auditor)

    /**
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    private function platform(array $ctx, string $today, bool $canRefresh): array
    {
        /** @var SnapshotSet $set */
        ['set' => $set, 'scope' => $scope, 'area' => $area, 'label' => $label, 'x' => $x, 'quarters' => $quarters] = $ctx;
        $f = self::getters($set, $ctx);
        $rsi = $f['rsi']($area);

        $kpis = [
            self::kpi('Properties', $f['properties']($area), ['hint' => 'Registered']),
            self::kpi('Households', $f['households']($area), ['hint' => 'Verified, current tenancy']),
            self::kpi('Registered residents', $f['residents']($area), ['hint' => 'Active household members']),
            self::kpi('Stability index', $rsi, ['hint' => StabilityIndexService::band($rsi[0] === null ? null : (int) $rsi[0])]),
        ];
        self::exportKpis($x, 'Summary', $label, $kpis);

        $completeness = [];
        if ($area !== null) {
            $completeness = [
                ['label' => 'Properties with a ward', 'value' => (int) $set->raw($area, 'wards_recorded')[0],
                    'max' => (int) $set->raw($area, 'properties')[0], 'unit' => 'properties', 'of' => 'properties'],
                ['label' => 'Properties in a known district', 'value' => (int) $set->raw($area, 'district_known')[0],
                    'max' => (int) $set->raw($area, 'properties')[0], 'unit' => 'properties', 'of' => 'properties'],
                ['label' => 'Members with a date of birth', 'value' => (int) $set->raw($area, 'dob_recorded')[0],
                    'max' => (int) $set->raw($area, 'residents')[0], 'unit' => 'residents', 'of' => 'residents'],
                ['label' => 'Households holding a current proof', 'value' => (int) $set->raw($area, 'por_current')[0],
                    'max' => (int) $set->raw($area, 'households')[0], 'unit' => 'households', 'of' => 'households'],
            ];
            // Completeness is about the platform's records, but a meter is also a rate: it is shown only where the
            // rate rule allows it (for residents and households, the complement too: "2 of 5 households hold a proof"
            // would describe the other 3) and where the area's total is not hidden.
            foreach ($completeness as $i => $c) {
                $people = $c['of'] !== 'properties';
                $hidden = SuppressionPolicy::rate($c['value'], $c['max'], $people) === null
                    || $set->state($area, $c['of']) !== AreaSuppression::SHOWN;
                if ($hidden) {
                    $completeness[$i]['value'] = null;
                    $completeness[$i]['max'] = null;
                    $set->countSuppressed();
                }
                $x->add('Data completeness', $label, $c['label'], $completeness[$i]['value']);
                $x->add('Data completeness', $label, $c['label'] . ' (of)', $completeness[$i]['max']);
            }
        }

        $location = LocationBreakdown::build($scope, [$set, 'areaOf'], [
            self::metric('properties', 'Properties', 'Registered properties', 'count', $f['properties'], ['compare' => false]),
            self::metric('households', 'Households', 'Households', 'count', $f['households'], ['compare' => false]),
            self::metric('residents', 'Residents', 'Registered residents', 'count', $f['residents'], ['compare' => false]),
            self::metric('rsi', 'Stability index', 'Residential Stability Index', 'index', $f['rsi']),
            self::metric('occupancy', 'Occupancy', 'Occupancy', 'percent', $f['occupancy']),
            self::metric('tenure', 'Mean tenure', 'Mean tenure of current tenancies', 'months', $f['tenure']),
            self::metric('proof', 'Current proof', 'Holding a current proof', 'percent', $f['proof']),
            self::metric('wards', 'Ward recorded', 'Properties with a ward recorded', 'percent', $f['ward_complete']),
            self::metric('dob', 'Age recorded', 'Residents with a date of birth', 'percent', $f['dob_complete']),
        ], $ctx['filters'], 'households', $this->trends($f, ['new_households', 'move_ins', 'move_outs']), $quarters, $x, 'households');

        $bandsTop = array_reverse(array_keys(HouseholdDemographics::AGE_BANDS));
        $pyramid = [
            'bands' => array_map(static fn (string $b): string => HouseholdDemographics::AGE_BANDS[$b], $bandsTop),
            'child' => [],
            'other' => [],
        ];
        foreach ($bandsTop as $band) {
            foreach (['child', 'other'] as $group) {
                $value = $area !== null ? $set->value($area, 'age_group', $group . ':' . $band) : null;
                $pyramid[$group][] = $value;
                $x->add(
                    'Age bands',
                    $label,
                    HouseholdDemographics::AGE_GROUPS[$group] . ', aged ' . HouseholdDemographics::AGE_BANDS[$band],
                    $value,
                    0,
                    '',
                    $area !== null ? $set->why() : 'none'
                );
            }
        }
        $pyramid['unknown'] = $area !== null ? $set->value($area, 'age_band', HouseholdDemographics::AGE_UNKNOWN) : null;

        $since = (new \DateTimeImmutable($today))->modify('-' . (self::ACCESS_DAYS - 1) . ' days')->format('Y-m-d');
        $log = array_map(static function (array $row): array {
            $context = json_decode((string) $row['context'], true);
            $context = is_array($context) ? $context : [];

            return $row + [
                'dashboard' => isset($context['dashboard']) ? (string) $context['dashboard'] : null,
                'suppressed_cells' => isset($context['suppressed_cells']) ? (int) $context['suppressed_cells'] : null,
                'rows' => isset($context['rows']) ? (int) $context['rows'] : null,
                'filtered' => !empty($context['filtered']),
            ];
        }, $this->activity->accessLog(self::LOG_ROWS));

        return [
            'focus' => [
                'rsi' => $rsi[0],
                'band' => StabilityIndexService::band($rsi[0] === null ? null : (int) $rsi[0]),
                'areas' => $location['count'],
                'cities' => in_array($scope->node['level'], ['ward', 'locality'], true) ? 1 : count($scope->tree->descendants(
                    'city',
                    $scope->node['id']
                )),
                'wards' => count($scope->tree->descendants('ward', $scope->node['id'])),
            ],
            'kpis' => $kpis,
            'formula' => self::formula(),
            'completeness' => $completeness,
            'pyramid' => $pyramid,
            'access' => ['daily' => $this->activity->accessPerDay($since), 'since' => $since, 'log' => $log],
            'declined_all' => DataGaps::DECLINED,
            'can_refresh' => $canRefresh,
            'location' => $location,
        ];
    }

    // ------------------------------------------------------------------ figure getters

    /**
     * The figure getters every dashboard composes: each takes a snapshot area (or null) and returns
     * [value, reason], suppressed through SnapshotSet (primary, coordinated and the rate rules).
     *
     * @param array<string, mixed> $ctx
     * @return array<string, \Closure>
     */
    private static function getters(SnapshotSet $set, array $ctx): array
    {
        /** @var LocationScope $scope */
        $scope = $ctx['scope'];
        $none = [null, 'none'];
        $value = static fn (string $metric, string $dim = ''): \Closure => static fn (?array $a): array => $a === null ? $none
            : [$set->value($a, $metric, $dim), $set->why()];
        $share = static fn (string $num, string $den, ?string $complement): \Closure => static fn (?array $a): array => $a === null ? $none
            : [$set->share($a, $num, $den, $complement), $set->why()];
        // A share of the figure of the area the compared areas sit in (both must be shown).
        $ofParent = static function (string $metric) use ($set, $scope, $none): \Closure {
            return static function (?array $a) use ($set, $scope, $metric, $none): array {
                $parent = $set->areaOf($scope->parentId);
                if ($a === null || $parent === null) {
                    return $none;
                }
                $own = $set->value($a, $metric);
                $ownWhy = $set->why();
                $total = $set->value($parent, $metric);
                if ($own === null || $total === null) {
                    return [null, $own === null ? $ownWhy : $set->why()];
                }

                return $total > 0 ? [round($own / $total * 100, 1), null] : $none;
            };
        };

        return [
            'households' => $value('households'),
            'residents' => $value('residents'),
            'properties' => $value('properties'),
            'properties:residential' => $value('properties', 'residential'),
            'properties:commercial' => $value('properties', 'commercial'),
            'spaces' => $value('spaces'),
            'occupied' => $value('occupied'),
            'landlords' => $value('landlords'),
            'age:0-14' => $value('age_band', '0-14'),
            'age:65+' => $value('age_band', '65+'),
            'move_ins_12m' => $value('move_ins_12m'),
            'move_outs_12m' => $value('move_outs_12m'),
            'new_households_12m' => $value('new_households_12m'),
            'turnover_left' => $value('turnover_left'),
            'occupancy' => $share('occupied', 'spaces', null),
            'proof' => $share('proof_held', 'households', 'proof_missing'),
            'turnover' => $share('turnover_left', 'turnover_base', 'turnover_stayed'),
            'starts_rate' => $share('move_ins_12m', 'spaces', null),
            'ins_rate' => $share('move_ins_12m', 'households', null),
            'outs_rate' => $share('move_outs_12m', 'households', null),
            'ward_complete' => $share('wards_recorded', 'properties', null),
            'dob_complete' => $share('dob_recorded', 'residents', null),
            'share:households' => $ofParent('households'),
            'share:residents' => $ofParent('residents'),
            'share:spaces' => $ofParent('spaces'),
            'tenure' => static fn (?array $a): array => $a === null ? $none : [$set->optional($a, 'tenure_mean'), $set->why()],
            'rsi' => static fn (?array $a): array => $a === null ? $none : [$set->optional($a, 'rsi', '', 'households'), $set->why()],
            'size' => static fn (?array $a): array => $a === null ? $none : [$set->mean($a, 'residents', 'households'), $set->why()],
            'dependency' => static fn (?array $a): array => $a === null ? $none : self::dependency($set, $a),
            'quarter' => static fn (string $metric): \Closure => static fn (array $a, string $quarter): array
                => [$set->value($a, $metric . '_q', $quarter), $set->why()],
            // Areas with anyone living there (the comparison leaves out offices-only areas).
            'lived' => static fn (?array $a): bool => $a !== null && ($set->raw($a, 'households')[0] > 0 || $set->raw(
                $a,
                'current_tenancies'
            )[0] > 0),
        ];
    }

    /**
     * @param array<string, \Closure> $f
     * @param list<string> $keys
     * @return array<string, array{label: string, get: callable}>
     */
    private function trends(array $f, array $keys): array
    {
        $out = [];
        foreach ($keys as $key) {
            $out[$key] = ['label' => self::TRENDS[$key], 'get' => ($f['quarter'])($key)];
        }

        return $out;
    }

    /**
     * The focus panel's bars: the areas whose figure can be shown, largest first, at most $limit (the "By location"
     * section and its tables carry every area, hidden ones included).
     *
     * @param list<array<string, mixed>> $rows  heat-table rows of the location section
     * @return list<array{label: string, value: int|float}>
     */
    private static function top(array $rows, string $key, int $limit = 8): array
    {
        $out = [];
        foreach ($rows as $r) {
            if ($r['cells'][$key] !== null) {
                $out[] = ['label' => (string) $r['label'], 'value' => $r['cells'][$key]];
            }
        }
        usort($out, static fn (array $a, array $b): int => [$b['value'], $a['label']] <=> [$a['value'], $b['label']]);

        return array_slice($out, 0, $limit);
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function metric(string $key, string $label, string $long, string $format, \Closure $get, array $extra = []): array
    {
        return ['key' => $key, 'label' => $label, 'long' => $long, 'format' => $format, 'get' => $get] + $extra;
    }

    /**
     * @param array{0: int|float|null, 1: string|null} $figure
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function kpi(string $label, array $figure, array $extra = []): array
    {
        return ['label' => $label, 'value' => $figure[0], 'reason' => $figure[0] === null ? ($figure[1] ?? 'primary') : null] + $extra;
    }

    // ------------------------------------------------------------------ shared builders

    /**
     * Bars rows for one distribution in the scope area (hidden cells read "Fewer than 5" or "Hidden").
     *
     * @param array{level: string, key: string}|null $scope
     * @param array<string, string> $labels dimension => label
     * @return array{rows: list<array{label: string, value: int|float|null}>, total: int|null}
     */
    private function distributionRows(
        SnapshotSet $set,
        ?array $scope,
        string $metric,
        array $labels,
        InsightsExport $x,
        string $section,
        string $area,
        ?string $totalMetric = null,
    ): array {
        if ($scope === null) {
            return ['rows' => [], 'total' => null];
        }
        $dist = $set->distribution($scope, $metric, array_map('strval', array_keys($labels)), $totalMetric);
        $rows = [];
        foreach ($labels as $key => $text) {
            $value = array_key_exists((string) $key, $dist['cells']) ? $dist['cells'][(string) $key] : 0;
            $rows[] = ['label' => $text, 'value' => $value];
            $x->add($section, $area, $text, $value, 0, '', $dist['reasons'][(string) $key] ?? null);
        }

        return ['rows' => $dist['total'] === 0 ? [] : $rows, 'total' => $dist['total']];
    }

    /**
     * A heat table of a banded distribution per area (e.g. tenure bands by ward), each row suppressed as a
     * distribution and with the stored coordinated suppression.
     *
     * @param list<array{level: string, key: string, label: string, parent: string}> $areas
     * @param array<string, string> $bands
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>}
     */
    private function bandTable(
        SnapshotSet $set,
        array $areas,
        string $metric,
        array $bands,
        InsightsExport $x,
        string $section,
        string $totalMetric
    ): array {
        $columns = [];
        foreach ($bands as $key => $text) {
            $columns[] = ['key' => (string) $key, 'label' => $text];
        }
        $columns[] = ['key' => 'total', 'label' => 'Total', 'shade' => false];
        $rows = [];
        foreach ($areas as $area) {
            $dist = $set->distribution($area, $metric, array_map('strval', array_keys($bands)), $totalMetric);
            if ($dist['total'] === 0) {
                continue;
            }
            $cells = $dist['cells'] + ['total' => $dist['total']];
            $notes = array_filter($dist['reasons'], static fn (string $r): bool => $r === 'secondary');
            if ($dist['total'] === null && $set->state($area, $totalMetric) === AreaSuppression::SECONDARY) {
                $notes['total'] = 'secondary';
            }
            $rows[] = ['label' => $area['label'], 'sub' => '', 'cells' => $cells, 'notes' => $notes];
            foreach ($bands as $key => $text) {
                $x->add($section, $area['label'], $text, $cells[(string) $key], 0, '', $dist['reasons'][(string) $key] ?? null);
            }
            $x->add($section, $area['label'], 'Total', $dist['total'], 0, '', $notes['total'] ?? null);
        }

        return ['columns' => $columns, 'rows' => $rows];
    }

    /**
     * Stored quarterly flows of the scope area (AnalyticsRefreshService stores *_q cells per quarter of the
     * snapshot's 12-month window), each quarter suppressed below k and by the coordinated suppression. A quarter only
     * partly inside the window says so in its tip.
     *
     * @param array{level: string, key: string}|null $area
     * @param array<string, string> $series  output key => flow metric
     * @param list<array{key: string, label: string, tip: string}> $quarters
     * @return array<string, mixed>  labels, tips, one list per series, and the reasons per series
     */
    private function quarterly(SnapshotSet $set, ?array $area, array $series, array $quarters): array
    {
        $out = ['labels' => array_column($quarters, 'label'), 'tips' => array_column($quarters, 'tip'), 'reasons' => []];
        foreach ($series as $key => $metric) {
            $out[$key] = [];
            $out['reasons'][$key] = [];
            foreach ($quarters as $quarter) {
                $out[$key][] = $area !== null ? $set->value($area, $metric . '_q', $quarter['key']) : null;
                $out['reasons'][$key][] = $area !== null ? $set->why() : 'none';
            }
        }

        return $out;
    }

    /**
     * The dependency ratio of an area from its stored working-age and dependent counts: shown only when the
     * working-age group has at least k people, the dependants are none or at least k, and neither is hidden.
     *
     * @param array{level: string, key: string} $area
     * @return array{0: float|null, 1: string|null}
     */
    private static function dependency(SnapshotSet $set, array $area): array
    {
        $working = (int) $set->raw($area, 'age_working')[0];
        $dependants = (int) $set->raw($area, 'age_dependent')[0];
        if ($working === 0 && $dependants === 0) {
            return [null, 'none'];
        }
        $states = [$set->state($area, 'age_working'), $set->state($area, 'age_dependent')];
        if ($working < SuppressionPolicy::K || SuppressionPolicy::suppressed($dependants) || in_array(AreaSuppression::PRIMARY, $states, true)) {
            $set->countSuppressed();

            return [null, 'primary'];
        }
        if (in_array(AreaSuppression::SECONDARY, $states, true)) {
            $set->countSuppressed();

            return [null, 'secondary'];
        }

        return [round($dependants / $working * 100, 1), null];
    }

    /**
     * The institution's own checks per month (live; its own verification history, not an area aggregate).
     *
     * @return array{labels: list<string>, tips: list<string>, verified: list<int>, other: list<int>}
     */
    private function checks(string $institutionId, string $today): array
    {
        $months = self::months($today);
        $counts = $this->activity->checksByMonth($institutionId, $months[0]['key'] . '-01');

        return [
            'labels' => array_column($months, 'label'),
            'tips' => array_column($months, 'long'),
            'verified' => array_map(static fn (array $m): int => $counts[$m['key']]['verified'] ?? 0, $months),
            'other' => array_map(static fn (array $m): int => $counts[$m['key']]['other'] ?? 0, $months),
        ];
    }

    /**
     * @param list<array<string, mixed>> $kpis
     */
    private static function exportKpis(InsightsExport $x, string $section, string $area, array $kpis): void
    {
        foreach ($kpis as $kpi) {
            $x->add(
                $section,
                $area,
                (string) $kpi['label'],
                $kpi['value'],
                (int) ($kpi['decimals'] ?? (($kpi['suffix'] ?? '') === '%' ? 1 : 0)),
                '',
                $kpi['reason'] ?? null,
            );
        }
    }

    /**
     * The twelve months ending with the current one (the last is a month to date).
     *
     * @return list<array{key: string, label: string, long: string}>
     */
    public static function months(string $today, int $count = 12): array
    {
        $first = (new \DateTimeImmutable(substr($today, 0, 7) . '-01'))->modify('-' . ($count - 1) . ' months');
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $m = $first->modify('+' . $i . ' months');
            $out[] = ['key' => $m->format('Y-m'), 'label' => $m->format('M'), 'long' => $m->format('F Y')];
        }

        return $out;
    }

    /**
     * @return array{text: string, components: array<string, string>, weights: array<string, float>}
     */
    public static function formula(): array
    {
        return [
            'text' => StabilityIndexService::FORMULA,
            'components' => StabilityIndexService::COMPONENTS,
            'weights' => [
                'T' => StabilityIndexService::WEIGHT_TENURE,
                'M' => StabilityIndexService::WEIGHT_TURNOVER,
                'D' => StabilityIndexService::WEIGHT_DISPUTES,
                'P' => StabilityIndexService::WEIGHT_PROOF,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $institution
     */
    private static function jurisdiction(array $institution): ?string
    {
        $city = trim((string) ($institution['jurisdiction_city'] ?? ''));

        return $city === '' ? null : $city;
    }

    private static function slug(string $text): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($text)), '-');
    }
}
