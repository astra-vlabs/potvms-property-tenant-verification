<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Core\Crypto;
use App\Core\Database;
use App\Core\Uuid;
use App\Repositories\Analytics\AnalyticsSnapshotRepository;
use App\Repositories\Analytics\AnalyticsSourceRepository;
use App\Services\Audit;

/**
 * Computes the nightly analytics snapshot (plan §3; TC52): every area-level aggregate the insight
 * dashboards read, from the data POTVMS already holds, into analytics_snapshots.
 *
 * - IDEMPOTENT: a run replaces the whole day it computes (delete + insert in one transaction), so running it
 *   twice, or on demand after the nightly run, leaves one identical set of rows.
 * - DE-IDENTIFIED: a row is (day, metric, area, dimension, value, n). Areas are cities, localities, wards,
 *   districts and provinces; dimensions are bands, types and months. Property, tenancy, household and member
 *   ids are used only to join in memory. Dates of birth are decrypted in memory, reduced to an age band and
 *   dropped. Suppression (SuppressionPolicy, k = 5) is applied when the rows are READ, from n, so the snapshot
 *   keeps exact counts and every view and export suppresses the same way.
 * - AREA FLOOR (plan §2 rule 3): a ward with fewer than 5 active households is not reported on its own; its
 *   properties are combined into "Other wards" of the city (which may itself be suppressed).
 * - AUDITED: analytics.refresh, in the same transaction, with the day, the row and area counts only.
 *
 * Metrics (dimension in brackets; n is what the cell is derived from):
 *   properties, properties[type], endorsement[status], spaces, occupied, landlords[1|2-4|5-9|10+] (platform and
 *   city only); current_tenancies, tenure_band[band], tenure_mean, tenancies_12m, disputes_12m, move_ins[YYYY-MM],
 *   move_outs[YYYY-MM]; households, residents, hh_size[band], hh_composition[kind], dependants[band],
 *   age_band[band|unknown], age_group[child:band|other:band], por_current, members_nonhead, dob_recorded,
 *   member_exits_12m, member_joins_12m, new_households[YYYY-MM]; rsi (the Residential Stability Index, n =
 *   households); wards_recorded (properties with a ward), district_known (properties whose city is known).
 */
final class AnalyticsRefreshService
{
    /** Months of history in the monthly metrics (move-ins, move-outs, new households). */
    public const MONTHS = 12;

    /** Snapshots older than this many days are pruned. */
    public const KEEP_DAYS = 400;

    /** Portfolio size bands of landlord entities (ZIMRA). */
    public const PORTFOLIO_BANDS = ['1' => '1 property', '2-4' => '2–4 properties', '5-9' => '5–9 properties', '10+' => '10 or more'];

    public const OTHER_WARDS = 'Other wards';

    /** The snapshot format the pages read (2: location hierarchy, derived counts, stored suppression). */
    public const FORMAT = 2;

    public const FORMAT_METRIC = '_format';

    /** Monthly flows summed over the 12 months and by quarter (move_ins_12m, move_ins_q[YYYY-Qn], ...). */
    public const FLOWS = ['move_ins', 'move_outs', 'new_households'];

    /** The hierarchy's partitions: each child level adds up to its parent. */
    public const PARTITIONS = [['platform', 'province'], ['province', 'district'], ['district', 'city'], ['city', 'ward'], ['city', 'locality']];

    /** Metrics that do not add up across areas (a landlord entity can hold property in several cities; an index). */
    public const NON_ADDITIVE = ['landlords', 'rsi'];

    /** @var array<string, array{level: string, label: string, parent: string, cells: array<string, array{0: float, 1: int}>}> */
    private array $acc = [];

    public function __construct(
        private readonly AnalyticsSourceRepository $source,
        private readonly AnalyticsSnapshotRepository $snapshots,
        private readonly StabilityIndexService $stability,
        private readonly Crypto $crypto,
        private readonly Database $db,
        private readonly Audit $audit,
    ) {
    }

    /**
     * Compute and store the snapshot of $date (default today). Returns what was written, PII-free.
     *
     * @return array{date: string, rows: int, areas: int, pruned: int}
     */
    public function refresh(?string $date = null): array
    {
        $date ??= substr($this->db->now(), 0, 10);

        return $this->db->transaction(function () use ($date): array {
            $rows = $this->compute($date);
            $written = $this->snapshots->replaceDay($date, $rows);
            $pruned = $this->snapshots->pruneBefore((new \DateTimeImmutable($date))->modify('-' . self::KEEP_DAYS . ' days')->format('Y-m-d'));
            $areas = count(array_unique(array_map(static fn (array $r): string => $r['area_level'] . '/' . $r['area_key'], $rows)));
            $this->audit->record('analytics.refresh', 'analytics_snapshot', $date, context: [
                'snapshot_date' => $date,
                'rows' => $written,
                'areas' => $areas,
                'pruned' => $pruned,
            ]);

            return ['date' => $date, 'rows' => $written, 'areas' => $areas, 'pruned' => $pruned];
        });
    }

    /**
     * Whether a snapshot of $date already exists (the nightly job skips a day already computed).
     */
    public function hasSnapshot(string $date): bool
    {
        return $this->snapshots->existsFor($date);
    }

    /**
     * The snapshot rows of $date, computed from the live tables.
     *
     * @return list<array{id: string, snapshot_date: string, metric: string, area_level: string, area_key: string,
     *     area_label: string, parent_key: string, dimension: string, value: float, n: int, computed_at: string}>
     */
    public function compute(string $date): array
    {
        $this->acc = [];
        $asOf = $date;
        $firstMonth = (new \DateTimeImmutable(substr($date, 0, 7) . '-01'))->modify('-' . (self::MONTHS - 1) . ' months')->format('Y-m-d');
        $yearAgo = (new \DateTimeImmutable($date))->modify('-12 months')->modify('+1 day')->format('Y-m-d');

        $properties = [];
        foreach ($this->source->properties($asOf) as $p) {
            $properties[$p['id']] = $p;
        }
        $households = $this->source->households($asOf);
        $members = [];
        foreach ($this->source->activeMembers() as $m) {
            $members[$m['household_id']][] = $m;
        }

        // Ward floor: a ward is reported on its own only with at least k active households.
        $householdsPerWard = [];
        foreach ($households as $h) {
            $p = $properties[$h['property_id']] ?? null;
            if ($p !== null && $p['ward'] !== null) {
                $key = AreaReference::key($p['city'], $p['ward']);
                $householdsPerWard[$key] = ($householdsPerWard[$key] ?? 0) + 1;
            }
        }
        $targets = [];
        foreach ($properties as $id => $p) {
            $targets[$id] = $this->targets($p, $householdsPerWard);
        }

        // Properties, spaces, endorsement, completeness.
        foreach ($properties as $id => $p) {
            foreach ($targets[$id] as $t) {
                $this->add($t, 'properties', '', 1);
                $this->add($t, 'properties', $p['property_type'], 1);
                $this->add($t, 'endorsement', $p['endorsement_status'], 1);
                $this->add($t, 'spaces', '', $p['spaces']);
                $this->add($t, 'occupied', '', $p['occupied']);
                $this->add($t, 'wards_recorded', '', $p['ward'] !== null ? 1 : 0, 1);
                $this->add($t, 'district_known', '', $p['district'] !== null ? 1 : 0, 1);
            }
        }
        $this->landlordPortfolios($properties, $targets);

        // Tenancies: tenure, turnover, disputes, market activity.
        foreach ($this->source->currentTenancies($asOf) as $t) {
            $months = HouseholdDemographics::monthsBetween($t['start_date'], $asOf);
            foreach ($targets[$t['property_id']] ?? [] as $target) {
                $this->add($target, 'current_tenancies', '', 1);
                $this->add($target, 'tenure_band', HouseholdDemographics::tenureBand($months), 1);
                $this->add($target, 'tenure_months', '', $months, 1);
            }
        }
        $this->perProperty($targets, 'tenancies_12m', $this->source->tenanciesLivedIn($yearAgo, $asOf));
        $this->perProperty($targets, 'disputes_12m', $this->source->disputesRaised($yearAgo, $asOf));
        $this->perMonth($targets, 'move_ins', $this->source->moveIns($firstMonth, $asOf));
        $this->perMonth($targets, 'move_outs', $this->source->moveOuts($firstMonth, $asOf));

        // Households: composition, size, dependants, age bands (from dates of birth, in memory only).
        foreach ($households as $h) {
            $list = $members[$h['id']] ?? [];
            $relationships = array_values(array_filter(
                array_column($list, 'relationship'),
                static fn (string $r): bool => $r !== 'head_of_household',
            ));
            $size = count($list);
            $ages = [];
            $groups = [];
            $recorded = 0;
            foreach ($list as $m) {
                $band = $m['date_of_birth_encrypted'] !== null
                    ? HouseholdDemographics::ageBand($this->crypto->decrypt($m['date_of_birth_encrypted']), $asOf)
                    : null;
                $ages[] = $band ?? HouseholdDemographics::AGE_UNKNOWN;
                if ($band !== null) {
                    $recorded++;
                    $groups[] = ($m['relationship'] === 'child' ? 'child' : 'other') . ':' . $band;
                }
            }
            foreach ($targets[$h['property_id']] ?? [] as $target) {
                $this->add($target, 'households', '', 1);
                $this->add($target, 'residents', '', $size, 1); // n = households: a resident count describes its households
                $this->add($target, 'hh_size', HouseholdDemographics::sizeBand($size), 1);
                $this->add($target, 'hh_composition', HouseholdDemographics::composition($relationships), 1);
                $this->add($target, 'dependants', HouseholdDemographics::dependantsBand($relationships), 1);
                $this->add($target, 'por_current', '', $h['has_proof'] ? 1 : 0, 1);
                $this->add($target, 'members_nonhead', '', count($relationships));
                $this->add($target, 'dob_recorded', '', $recorded);
                foreach ($ages as $band) {
                    $this->add($target, 'age_band', $band, 1);
                }
                foreach ($groups as $group) {
                    $this->add($target, 'age_group', $group, 1);
                }
            }
        }
        $this->perProperty($targets, 'member_exits_12m', $this->source->memberExits($yearAgo, $asOf));
        $this->perProperty($targets, 'member_joins_12m', $this->source->memberJoins($yearAgo, $asOf));
        $this->perMonth($targets, 'new_households', $this->source->newHouseholds($firstMonth, $asOf));

        return $this->rows($date);
    }

    /**
     * The areas a property counts in: the platform, its province and district (when the city is known), its
     * city, its locality and its ward (or the city's "Other wards" below the floor).
     *
     * @param array<string, mixed> $p
     * @param array<string, int> $householdsPerWard
     * @return list<array{level: string, key: string, label: string, parent: string}>
     */
    private function targets(array $p, array $householdsPerWard): array
    {
        $city = (string) $p['city'];
        $province = $p['province'] !== null ? (string) $p['province'] : null;
        $district = $p['district'] !== null ? (string) $p['district'] : null;
        $provinceKey = $province ?? AreaTree::UNKNOWN;
        $districtKey = $district ?? AreaTree::UNKNOWN;
        // Every property sits in exactly one province, district and city (a city the reference does not know sits
        // in "Province not recorded"), so each level partitions the one above it and the coordinated suppression
        // can protect every hidden area from subtraction (AreaSuppression).
        $out = [
            ['level' => 'platform', 'key' => 'all', 'label' => 'All areas', 'parent' => ''],
            ['level' => 'province', 'key' => $provinceKey, 'label' => $province ?? 'Province not recorded', 'parent' => ''],
            ['level' => 'district', 'key' => $districtKey, 'label' => $district ?? 'District not recorded', 'parent' => $provinceKey],
            ['level' => 'city', 'key' => $city, 'label' => $city, 'parent' => $districtKey],
        ];
        if ($p['locality'] !== null) {
            $locality = (string) $p['locality'];
            $out[] = ['level' => 'locality', 'key' => AreaReference::key($city, $locality), 'label' => $locality, 'parent' => $city];
        }
        if ($p['ward'] !== null) {
            $ward = (string) $p['ward'];
            $shown = ($householdsPerWard[AreaReference::key($city, $ward)] ?? 0) >= SuppressionPolicy::K;
            $label = $shown ? $ward : self::OTHER_WARDS;
            $out[] = ['level' => 'ward', 'key' => AreaReference::key($city, $label), 'label' => $label, 'parent' => $city];
        }

        return $out;
    }

    /**
     * Landlord entities by the size of their portfolio within each platform and city area.
     *
     * @param array<string, array<string, mixed>> $properties
     * @param array<string, list<array{level: string, key: string, label: string, parent: string}>> $targets
     */
    private function landlordPortfolios(array $properties, array $targets): void
    {
        $portfolio = [];
        $areas = [];
        foreach ($properties as $id => $p) {
            foreach ($targets[$id] as $t) {
                if ($t['level'] === 'platform' || $t['level'] === 'city') {
                    $key = $t['level'] . '/' . $t['key'];
                    $areas[$key] = $t;
                    $portfolio[$key][$p['institution_id']] = ($portfolio[$key][$p['institution_id']] ?? 0) + 1;
                }
            }
        }
        foreach ($portfolio as $key => $sizes) {
            foreach ($sizes as $count) {
                $band = match (true) {
                    $count >= 10 => '10+',
                    $count >= 5 => '5-9',
                    $count >= 2 => '2-4',
                    default => '1',
                };
                $this->add($areas[$key], 'landlords', $band, 1);
                $this->add($areas[$key], 'landlords', '', 1);
            }
        }
    }

    /**
     * @param array<string, list<array<string, string>>> $targets
     * @param array<string, int> $counts keyed by property id
     */
    private function perProperty(array $targets, string $metric, array $counts): void
    {
        foreach ($counts as $propertyId => $n) {
            foreach ($targets[$propertyId] ?? [] as $t) {
                $this->add($t, $metric, '', $n);
            }
        }
    }

    /**
     * @param array<string, list<array<string, string>>> $targets
     * @param list<array{property_id: string, month: string, n: int}> $rows
     */
    private function perMonth(array $targets, string $metric, array $rows): void
    {
        foreach ($rows as $row) {
            foreach ($targets[$row['property_id']] ?? [] as $t) {
                $this->add($t, $metric, $row['month'], $row['n']);
            }
        }
    }

    /**
     * Add to one cell: $value to its value and $n (default: the value itself) to its n.
     *
     * @param array{level: string, key: string, label: string, parent: string} $target
     */
    private function add(array $target, string $metric, string $dimension, int|float $value, ?int $n = null): void
    {
        $area = $target['level'] . '|' . $target['key'];
        $this->acc[$area] ??= ['level' => $target['level'], 'key' => $target['key'], 'label' => $target['label'],
            'parent' => $target['parent'], 'cells' => []];
        $cell = $metric . '|' . $dimension;
        $this->acc[$area]['cells'][$cell] ??= [0.0, 0];
        $this->acc[$area]['cells'][$cell][0] += $value;
        $this->acc[$area]['cells'][$cell][1] += $n ?? (int) round($value);
    }

    /**
     * Flatten the accumulator into rows: means, the stability index and the derived counts the location pages
     * compare (12-month and quarterly sums, proof held and missing, turnover, working and dependent ages) are
     * added per area here, and every cell gets its coordinated suppression decision (AreaSuppression).
     *
     * @return list<array<string, mixed>>
     */
    private function rows(string $date): array
    {
        $now = $this->db->now();
        $areas = [];
        $all = [];
        foreach ($this->acc as $id => $area) {
            $cells = $area['cells'];
            $get = static fn (string $metric, string $dim = ''): array => $cells[$metric . '|' . $dim] ?? [0.0, 0];

            // Mean tenure replaces the sum of months.
            [$months, $tenancies] = $get('tenure_months');
            unset($cells['tenure_months|']);
            if ($tenancies > 0) {
                $cells['tenure_mean|'] = [round($months / $tenancies, 2), $tenancies];
            }

            $households = (int) $get('households')[0];
            $rsi = $this->stability->compute([
                'households' => $households,
                'current_tenancies' => (int) $get('current_tenancies')[0],
                'tenure_mean_months' => $tenancies > 0 ? $months / $tenancies : 0.0,
                'members_now' => (int) $get('residents')[0],
                'member_exits_12m' => (int) $get('member_exits_12m')[0],
                'disputes_12m' => (int) $get('disputes_12m')[0],
                'tenancies_12m' => (int) $get('tenancies_12m')[0],
                'por_current' => (int) $get('por_current')[0],
            ]);
            if ($rsi['score'] !== null) {
                $cells['rsi|'] = [(float) $rsi['score'], $households];
            }
            $cells += self::derived($cells, $households);

            ksort($cells);
            $areas[$id] = ['level' => $area['level'], 'key' => $area['key'], 'parent' => $area['parent']];
            $all[$id] = ['area' => $area, 'cells' => $cells];
        }
        if (isset($all['platform|all'])) {
            // The format marker: pages read only a snapshot written with these columns and decisions.
            $all['platform|all']['cells'][self::FORMAT_METRIC . '|'] = [(float) self::FORMAT, 0];
        }

        $state = $this->decide($areas, $all);
        $rows = [];
        foreach ($all as $id => ['area' => $area, 'cells' => $cells]) {
            foreach ($cells as $key => [$value, $n]) {
                [$metric, $dimension] = explode('|', $key, 2);
                $rows[] = [
                    'id' => Uuid::v4(),
                    'snapshot_date' => $date,
                    'metric' => $metric,
                    'area_level' => $area['level'],
                    'area_key' => mb_substr($area['key'], 0, 200),
                    'area_label' => mb_substr($area['label'], 0, 160),
                    'parent_key' => mb_substr($area['parent'], 0, 200),
                    'dimension' => $dimension,
                    'value' => (float) $value,
                    'n' => max(0, $n),
                    'suppressed' => $state[$id][$key] ?? AreaSuppression::SHOWN,
                    'computed_at' => $now,
                ];
            }
        }

        return $rows;
    }

    /**
     * The derived counts of one area. Each is a plain count (its n is itself), so the coordinated suppression can
     * treat it like any other cell: a rate is shown only when its numerator, denominator and (for people) its
     * complement are all shown.
     *
     * @param array<string, array{0: float, 1: int}> $cells
     * @return array<string, array{0: float, 1: int}>
     */
    private static function derived(array $cells, int $households): array
    {
        $count = static fn (int|float $v): array => [(float) max(0, (int) round($v)), max(0, (int) round($v))];
        $value = static fn (string $metric, string $dim = ''): float => (float) ($cells[$metric . '|' . $dim][0] ?? 0.0);
        $out = [];

        $held = (int) $value('por_current');
        $out['proof_held|'] = $count($held);
        $out['proof_missing|'] = $count($households - $held);

        $left = (int) $value('member_exits_12m');
        $stayed = (int) $value('residents');
        $out['turnover_left|'] = $count($left);
        $out['turnover_stayed|'] = $count($stayed);
        $out['turnover_base|'] = $count($left + $stayed);

        $out['age_working|'] = $count($value('age_band', '15-24') + $value('age_band', '25-64'));
        $out['age_dependent|'] = $count($value('age_band', '0-14') + $value('age_band', '65+'));

        foreach (self::FLOWS as $metric) {
            $total = 0;
            $quarters = [];
            foreach ($cells as $key => [$v]) {
                [$m, $month] = explode('|', $key, 2);
                if ($m !== $metric || $month === '') {
                    continue;
                }
                $total += (int) $v;
                $quarter = self::quarterOf($month);
                $quarters[$quarter] = ($quarters[$quarter] ?? 0) + (int) $v;
            }
            $out[$metric . '_12m|'] = $count($total);
            foreach ($quarters as $quarter => $v) {
                $out[$metric . '_q|' . $quarter] = $count($v);
            }
        }

        return $out;
    }

    /**
     * The coordinated suppression decision of every cell (AreaSuppression), keyed area id → "metric|dim".
     *
     * @param array<string, array{level: string, key: string, parent: string}> $areas
     * @param array<string, array{area: array<string, mixed>, cells: array<string, array{0: float, 1: int}>}> $all
     * @return array<string, array<string, int>>
     */
    private function decide(array $areas, array $all): array
    {
        $counts = [];
        $peopleTotals = [];
        $dims = [];
        foreach ($all as $id => ['cells' => $cells]) {
            foreach ($cells as $key => [$value, $n]) {
                if (str_starts_with($key, '_')) {
                    continue;
                }
                $counts[$id][$key] = $n;
                [$metric, $dim] = explode('|', $key, 2);
                if ($dim !== '') {
                    $dims[$metric][$key] = true;
                }
            }
            // Residents are suppressed by the households behind them, but their age bands add up to people.
            $peopleTotals[$id]['residents|'] = (int) round($cells['residents|'][0] ?? 0);
        }
        $parts = static fn (string $metric): array => array_keys($dims[$metric] ?? []);
        $rows = [
            ['total' => 'current_tenancies|', 'parts' => $parts('tenure_band')],
            ['total' => 'households|', 'parts' => $parts('hh_size')],
            ['total' => 'households|', 'parts' => $parts('hh_composition')],
            ['total' => 'households|', 'parts' => $parts('dependants')],
            ['total' => 'households|', 'parts' => ['proof_held|', 'proof_missing|']],
            ['total' => 'residents|', 'parts' => $parts('age_band')],
            ['total' => 'dob_recorded|', 'parts' => ['age_working|', 'age_dependent|']],
            ['total' => 'dob_recorded|', 'parts' => $parts('age_group')],
            ['total' => 'properties|', 'parts' => $parts('properties')],
            ['total' => 'properties|', 'parts' => $parts('endorsement')],
            ['total' => 'turnover_base|', 'parts' => ['turnover_left|', 'turnover_stayed|']],
            ['total' => 'landlords|', 'parts' => $parts('landlords')],
        ];
        foreach (self::FLOWS as $metric) {
            $rows[] = ['total' => $metric . '_12m|', 'parts' => $parts($metric . '_q')];
            $rows[] = ['total' => $metric . '_12m|', 'parts' => $parts($metric)];
        }

        return AreaSuppression::decide(
            $areas,
            $counts,
            self::PARTITIONS,
            self::NON_ADDITIVE,
            array_values(array_filter($rows, static fn (array $r): bool => $r['parts'] !== [])),
            $peopleTotals,
        );
    }

    /**
     * The calendar quarter of a 'YYYY-MM' month, as stored: 'YYYY-Qn'.
     */
    public static function quarterOf(string $month): string
    {
        return substr($month, 0, 4) . '-Q' . (int) ceil((int) substr($month, 5, 2) / 3);
    }
}
