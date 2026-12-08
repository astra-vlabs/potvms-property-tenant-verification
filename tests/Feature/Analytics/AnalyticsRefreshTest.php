<?php

declare(strict_types=1);

namespace Tests\Feature\Analytics;

use App\Jobs\AnalyticsRefreshJob;
use App\Services\Analytics\HouseholdDemographics;
use Tests\Support\AnalyticsFactory;
use Tests\Support\FeatureTestCase;

/**
 * The analytics-refresh snapshot (new-upgrade/ANALYTICS-IMPLEMENTATION-PLAN.md §3):
 *  - TC52: idempotent (a second run leaves the identical set of cells) and de-identified (no person key, name,
 *    reference, identity number or date of birth anywhere in analytics_snapshots);
 *  - TC50: the stored Residential Stability Index equals its documented formula on factory data;
 *  - TC51: age bands come from members' dates of birth, and no raw date is stored or shown.
 */
final class AnalyticsRefreshTest extends FeatureTestCase
{
    private AnalyticsFactory $analytics;

    protected function setUp(): void
    {
        parent::setUp();
        $this->analytics = new AnalyticsFactory($this->factory);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function cells(): array
    {
        return $this->db->fetchAll(
            'SELECT metric, area_level, area_key, area_label, parent_key, dimension, value, n, suppressed FROM analytics_snapshots
              WHERE snapshot_date = CURDATE() ORDER BY metric, area_level, area_key, dimension',
        );
    }

    private function cell(string $metric, string $level, string $key, string $dimension = ''): ?array
    {
        return $this->db->fetchOne(
            'SELECT value, n FROM analytics_snapshots
              WHERE snapshot_date = CURDATE() AND metric = ? AND area_level = ? AND area_key = ? AND dimension = ?',
            [$metric, $level, $key, $dimension],
        );
    }

    public function testTc52TheSnapshotIsIdempotentAndHoldsNoPersonKey(): void
    {
        $area = $this->analytics->area(6, 'Idemville', [['spouse', '1988-04-12'], ['child', '2015-02-03']]);
        $first = $this->analytics->refresh();
        $cellsFirst = $this->cells();
        $second = $this->analytics->refresh();

        $this->assertSame($first['rows'], $second['rows']);
        $this->assertSame($cellsFirst, $this->cells(), 'a re-run replaces the day with identical cells');
        $this->assertSame(6.0, (float) $this->cell('households', 'city', 'Idemville')['value']);
        $this->assertSame(2, $this->auditCount('analytics.refresh'));

        // Only these columns exist: no user, profile, household, member, tenancy or property key. "suppressed" is the
        // stored decision about the figure (shown, fewer than 5, hidden to protect a smaller group; migration 192).
        $columns = array_column($this->db->fetchAll(
            'SELECT column_name AS c FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = \'analytics_snapshots\'',
        ), 'c');
        sort($columns);
        $this->assertSame(
            ['area_key', 'area_label', 'area_level', 'computed_at', 'dimension', 'id', 'metric', 'n', 'parent_key', 'snapshot_date',
                'suppressed', 'value'],
            $columns,
        );

        $dump = json_encode($this->db->fetchAll('SELECT * FROM analytics_snapshots'), JSON_UNESCAPED_UNICODE);
        $forbidden = array_merge(
            $area['property_ids'],
            $area['tenancy_ids'],
            $area['household_ids'],
            $area['profile_ids'],
            $area['national_ids'],
            $area['names'],
            $area['references'],
            [$area['institution_id'], $area['landlord_id'], '1988-04-12', '2015-02-03'],
        );
        foreach ($forbidden as $value) {
            $this->assertStringNotContainsString($value, (string) $dump, 'the snapshot must not hold ' . $value);
        }
        $this->assertAudited('analytics.refresh', 'success');
        $context = (string) $this->auditEntries('analytics.refresh')[0]['context'];
        $this->assertSame(['snapshot_date', 'rows', 'areas', 'pruned'], array_keys(json_decode($context, true)));
    }

    public function testTc52TheNightlyJobRunsOnceADayUnlessForced(): void
    {
        $this->analytics->area(5, 'Jobville');
        $job = $this->container()->get(AnalyticsRefreshJob::class);
        $this->assertStringStartsWith('snapshot ', $job->run());
        $this->assertStringStartsWith('skipped', $job->run());
        putenv('ANALYTICS_FORCE=1');
        try {
            $this->assertStringStartsWith('snapshot ', $job->run());
        } finally {
            putenv('ANALYTICS_FORCE');
        }
        $this->assertSame('analytics-refresh', $job->name());
    }

    public function testTc50TheStoredStabilityIndexMatchesItsFormula(): void
    {
        $start = date('Y-m-d', strtotime('-24 months'));
        $area = $this->analytics->area(5, 'Formulaville', [['spouse', '1985-01-01']], ['start_date' => $start]);
        // One former member who left 3 months ago: M = 1 / (10 members now + 1).
        $headUser = (string) $this->db->fetchValue('SELECT created_by FROM households WHERE id = ?', [$area['household_ids'][0]]);
        $this->analytics->member($area['household_ids'][0], $headUser, 'extended_family', '2001-05-05', date('Y-m-d H:i:s', strtotime('-3 months')));
        // One of the five tenancies was disputed 2 months ago: D = 1 / 5.
        $this->db->insert('tenancy_status_history', [
            'id' => \App\Core\Uuid::v4(),
            'tenancy_id' => $area['tenancy_ids'][1],
            'from_status' => 'active',
            'to_status' => 'disputed',
            'created_at' => date('Y-m-d H:i:s', strtotime('-2 months')),
        ]);
        $this->analytics->refresh();

        $t = min(HouseholdDemographics::monthsBetween($start, date('Y-m-d')), 60) / 60;
        $m = 1 / 11;
        $d = 1 / 5;
        $p = 0.0; // nobody holds a proof yet
        $expected = (int) round(100 * (0.35 * $t + 0.25 * (1 - $m) + 0.15 * (1 - $d) + 0.25 * $p));

        $rsi = $this->cell('rsi', 'city', 'Formulaville');
        $this->assertNotNull($rsi);
        $this->assertSame($expected, (int) $rsi['value']);
        $this->assertSame(5, (int) $rsi['n'], 'n is the households behind the index');
        $this->assertSame(10.0, (float) $this->cell('residents', 'city', 'Formulaville')['value']);
        $this->assertSame(1.0, (float) $this->cell('member_exits_12m', 'city', 'Formulaville')['value']);
        $this->assertSame(1.0, (float) $this->cell('disputes_12m', 'city', 'Formulaville')['value']);
        $this->assertSame(5.0, (float) $this->cell('tenancies_12m', 'city', 'Formulaville')['value']);

        // Below five households no index is computed at all.
        $this->analytics->area(4, 'Tinyville');
        $this->analytics->refresh();
        $this->assertNull($this->cell('rsi', 'city', 'Tinyville'));
    }

    public function testTc51AgeBandsComeFromDatesOfBirthAndNoDateIsStoredOrShown(): void
    {
        $child = date('Y-m-d', strtotime('-6 years -40 days'));
        $youth = date('Y-m-d', strtotime('-19 years -3 days'));
        $adult = date('Y-m-d', strtotime('-41 years -9 days'));
        $elder = date('Y-m-d', strtotime('-71 years -2 days'));
        $members = [['child', $child], ['child', $youth], ['spouse', $adult], ['extended_family', $elder], ['dependent', null]];
        $this->analytics->area(5, 'Ageville', $members);
        $this->analytics->refresh();

        $this->assertSame(5.0, (float) $this->cell('age_band', 'city', 'Ageville', '0-14')['value']);
        $this->assertSame(5.0, (float) $this->cell('age_band', 'city', 'Ageville', '15-24')['value']);
        $this->assertSame(5.0, (float) $this->cell('age_band', 'city', 'Ageville', '25-64')['value']);
        $this->assertSame(5.0, (float) $this->cell('age_band', 'city', 'Ageville', '65+')['value']);
        $this->assertSame(10.0, (float) $this->cell('age_band', 'city', 'Ageville', 'unknown')['value'], 'heads and the dependant without a date');
        $this->assertSame(5.0, (float) $this->cell('age_group', 'city', 'Ageville', 'child:0-14')['value']);
        $this->assertSame(5.0, (float) $this->cell('age_group', 'city', 'Ageville', 'other:65+')['value']);
        $this->assertSame(20.0, (float) $this->cell('dob_recorded', 'city', 'Ageville')['value']);

        $dump = (string) json_encode($this->db->fetchAll('SELECT * FROM analytics_snapshots'));
        $council = $this->analytics->institutionUser('institution.endorser', 'council', 'validity', 'Ageville');
        $page = $this->actingAs($council)->get('/council/insights')->assertOk()->body();
        $csv = $this->actingAs($council)->get('/council/insights/export')->assertOk()->body();
        foreach ([$child, $youth, $adult, $elder] as $date) {
            $this->assertStringNotContainsString($date, $dump);
            $this->assertStringNotContainsString($date, $page);
            $this->assertStringNotContainsString($date, $csv);
            $this->assertStringNotContainsString(format_date($date), $page);
        }
        $this->assertStringContainsString('Age bands by relationship to the head', $page);
        $this->assertStringContainsString('<th scope="row">0–14</th><td>5</td>', $page);
    }
}
