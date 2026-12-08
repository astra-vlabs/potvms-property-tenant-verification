<?php

declare(strict_types=1);

namespace Tests\Feature\Analytics;

use App\Services\Analytics\AreaSuppression;
use App\Services\Analytics\SuppressionPolicy;
use Tests\Support\AnalyticsFactory;
use Tests\Support\FeatureTestCase;

/**
 * Location analytics on every insight page (new-upgrade/ANALYTICS-IMPLEMENTATION-NOTES.md §9):
 *  - TC55: the differencing rule: a hidden area can never be worked out as the total minus the other areas, on any
 *    page, in any export, at any level (the snapshot stores the coordinated decision; the landlord's live figures
 *    are coordinated the same way across the landlord's own locations);
 *  - TC56: the location filter is scoped per role (a council never leaves its city, a landlord never sees a place
 *    outside their portfolio, ZIMRA still sees no household data) and filtered pages show the location's figures;
 *  - TC57: a filter is audited only as a digest: no place name in any audit context;
 *  - TC58: the "By location" section: drill-down links, the export for the same location, rank and trend choices
 *    that keep the location, a ward shown among its siblings.
 */
final class LocationInsightsTest extends FeatureTestCase
{
    private AnalyticsFactory $analytics;

    /** @var array<string, mixed> */
    private array $locburg = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->analytics = new AnalyticsFactory($this->factory);
    }

    /**
     * Locburg (province Testprov, district Testdist): Ward 1 with 7 households, Ward 2 with 6, Ward 3 with 3 (under the
     * ward floor, so "Other wards"); all one landlord's. Otherburg: another landlord's 6 households elsewhere.
     */
    private function world(): void
    {
        $where = ['province' => 'Testprov', 'district' => 'Testdist'];
        $first = $this->analytics->area(7, 'Locburg', [['spouse', '1985-01-01']], $where + ['ward' => 'Ward 1', 'locality' => 'Northside']);
        $own = ['institution_id' => $first['institution_id'], 'landlord_id' => $first['landlord_id']];
        $this->analytics->area(6, 'Locburg', [['spouse', '1986-01-01']], $where + $own + ['ward' => 'Ward 2', 'locality' => 'Southside']);
        $this->analytics->area(3, 'Locburg', [], $where + $own + ['ward' => 'Ward 3', 'locality' => 'Southside']);
        $this->analytics->area(6, 'Otherburg', [], ['province' => 'Elsewhereprov', 'district' => 'Elsewheredist', 'ward' => 'Ward 8']);
        $this->analytics->refresh();
        $this->locburg = $first;
    }

    private function state(string $level, string $key, string $metric = 'households'): int
    {
        return (int) $this->db->fetchValue(
            'SELECT suppressed FROM analytics_snapshots
              WHERE snapshot_date = CURDATE() AND area_level = ? AND area_key = ? AND metric = ? AND dimension = \'\'',
            [$level, $key, $metric],
        );
    }

    /**
     * @return list<list<string>>
     */
    private static function csv(string $body): array
    {
        return array_map('str_getcsv', preg_split('/\r\n/', trim(str_replace("\xEF\xBB\xBF", '', $body))) ?: []);
    }

    public function testTc55AHiddenWardCannotBeWorkedOutFromTheCityTotal(): void
    {
        $this->world();
        $this->assertSame(AreaSuppression::PRIMARY, $this->state('ward', 'Locburg|Other wards'));
        $this->assertSame(AreaSuppression::SECONDARY, $this->state('ward', 'Locburg|Ward 2'), '16 − 7 − 6 would be the 3 in Other wards');
        $this->assertSame(AreaSuppression::SHOWN, $this->state('ward', 'Locburg|Ward 1'));
        $this->assertSame(AreaSuppression::SHOWN, $this->state('city', 'Locburg'));

        $bank = $this->analytics->institutionUser('institution.verifier', 'bank');
        $page = $this->actingAs($bank)->get('/institution/insights', ['city' => 'Locburg', 'by' => 'ward'])->assertOk()->body();
        $this->assertMatchesRegularExpression('/>Ward 2<\/a><\/th><td class="chart-heat-cell is-missing is-withheld">/', $page);
        $this->assertStringContainsString('Hidden so a smaller group cannot be worked out from the totals', $page);

        $rows = self::csv($this->actingAs($bank)->get('/institution/insights/export', ['city' => 'Locburg', 'by' => 'ward'])->assertOk()->body());
        $ward2 = array_column(array_values(array_filter($rows, static fn (array $r): bool => ($r[1] ?? '') === 'Ward 2')), 3, 2);
        $this->assertSame(SuppressionPolicy::WITHHELD, $ward2['Households']);
        $this->assertNotContains('6', array_values($ward2), 'Ward 2 never shows its 6 households');

        // Ward 2's own page reads the same decision: its count is not shown there either.
        $own = $this->actingAs($bank)->get('/institution/insights', ['city' => 'Locburg', 'ward' => 'Ward 2'])->assertOk()->body();
        $this->assertStringContainsString(SuppressionPolicy::WITHHELD, $own);
        $this->assertStringNotContainsString('6 verified households', $own);

        // Across the whole snapshot: wherever a total is shown, the hidden mass of its parts is 0, or at least k
        // spread over at least two unknowns.
        foreach ([['province', 'district'], ['district', 'city'], ['city', 'ward'], ['city', 'locality']] as [$parentLevel, $childLevel]) {
            $parents = $this->db->fetchAll(
                'SELECT area_key, n, suppressed FROM analytics_snapshots
                  WHERE snapshot_date = CURDATE() AND metric = \'households\' AND dimension = \'\' AND area_level = ?',
                [$parentLevel],
            );
            foreach ($parents as $parent) {
                $children = $this->db->fetchAll(
                    'SELECT n, suppressed FROM analytics_snapshots
                      WHERE snapshot_date = CURDATE() AND metric = \'households\' AND dimension = \'\' AND area_level = ? AND parent_key = ?',
                    [$childLevel, $parent['area_key']],
                );
                $residual = (int) $parent['n'] - array_sum(array_map('intval', array_column($children, 'n')));
                $hidden = array_filter($children, static fn (array $c): bool => (int) $c['n'] > 0 && (int) $c['suppressed'] !== 0);
                $unknown = $residual + array_sum(array_map('intval', array_column($hidden, 'n')));
                if ((int) $parent['suppressed'] === 0 && $unknown > 0) {
                    $this->assertGreaterThanOrEqual(SuppressionPolicy::K, $unknown, $parentLevel . ' ' . $parent['area_key']);
                    $this->assertTrue(count($hidden) >= 2 || $residual > 0, $parentLevel . ' ' . $parent['area_key'] . ': a lone hidden part');
                }
            }
        }
    }

    public function testTc55ALandlordsOwnLocationsAreCoordinatedToo(): void
    {
        $this->world();
        $landlord = $this->locburg['landlord_id'];
        $all = $this->actingAs($landlord)->get('/landlord/insights', ['city' => 'Locburg'])->assertOk()->body();
        $this->assertStringContainsString('16 <span>households</span>', $all);
        // Ward 3 holds 3 of this landlord's tenant households; Ward 2's 6 would give them away.
        $ward2 = $this->actingAs($landlord)->get('/landlord/insights', ['city' => 'Locburg', 'ward' => 'Ward 2'])->assertOk()->body();
        $this->assertStringContainsString('Hidden <span>households</span>', $ward2);
        $ward3 = $this->actingAs($landlord)->get('/landlord/insights', ['city' => 'Locburg', 'ward' => 'Ward 3'])->assertOk()->body();
        $this->assertStringContainsString('Fewer than 5 <span>households</span>', $ward3);
        // The landlord's own tenancies are theirs to see, location by location.
        $this->assertStringContainsString('6 of 6 spaces have a tenant living there', $ward2);
    }

    public function testTc56TheFilterIsScopedPerRole(): void
    {
        $this->world();

        // A council never leaves its city: another city (and its ward) is ignored.
        $council = $this->analytics->institutionUser('institution.endorser', 'council', 'validity', 'Locburg');
        $page = $this->actingAs($council)->get('/council/insights', ['city' => 'Otherburg', 'ward' => 'Ward 8'])->assertOk()->body();
        $this->assertStringNotContainsString('Otherburg', $page);
        $this->assertStringNotContainsString('Testprov', $page, 'no province or district above the council\'s city');
        $this->assertStringContainsString('Wards of Locburg', $page);
        $ward = $this->actingAs($council)->get('/council/insights', ['ward' => 'Ward 1'])->assertOk()->body();
        $this->assertStringContainsString('<span aria-current="location">Ward 1</span>', $ward);
        $this->assertStringContainsString('Wards of Locburg', $ward, 'a ward is compared with its city\'s other wards');

        // A landlord's filter offers only their own places; another landlord's city is ignored.
        $landlord = $this->actingAs($this->locburg['landlord_id'])->get('/landlord/insights', ['city' => 'Otherburg'])->assertOk()->body();
        $this->assertStringNotContainsString('Otherburg', $landlord);
        $this->assertStringContainsString('<option value="Locburg">Locburg</option>', $landlord);

        // ZIMRA filtered to a ward still reads property data only.
        $zimra = $this->analytics->institutionUser('institution.verifier', 'zimra');
        $csv = self::csv($this->actingAs($zimra)->get('/institution/insights/export', ['city' => 'Locburg', 'ward' => 'Ward 1'])->assertOk()->body());
        foreach (array_slice($csv, 1) as $row) {
            $this->assertDoesNotMatchRegularExpression(
                '/\b(households?|residents?|tenure|age|members?|proof|stability)\b/i',
                $row[0] . ' ' . $row[2],
                implode(',', $row)
            );
        }

        // A filtered page shows the location's own figures, and the export is for the same location.
        $bank = $this->analytics->institutionUser('institution.verifier', 'bank');
        $province = $this->actingAs($bank)->get('/institution/insights', ['province' => 'Testprov'])->assertOk();
        $province->assertSee('Residential Stability Index · Testprov');
        $province->assertSeeRaw('href="' . e(url('/institution/insights/export', ['province' => 'Testprov'])) . '"');
        $export = $this->actingAs($bank)->get('/institution/insights/export', ['province' => 'Testprov'])->assertOk();
        $this->assertStringContainsString('potvms-insights-bank-testprov-', (string) $export->response->header('Content-Disposition'));
        $summary = array_values(array_filter(self::csv($export->body()), static fn (array $r): bool => $r[0] === 'Summary'));
        $this->assertSame('Testprov', $summary[0][1]);
        $this->assertSame('16', array_column($summary, 3, 2)['Households on record']);
    }

    public function testTc57AFilterIsAuditedAsADigestOnly(): void
    {
        $this->world();
        $bank = $this->analytics->institutionUser('institution.verifier', 'bank');
        $this->actingAs($bank)->get('/institution/insights', ['city' => 'Locburg', 'ward' => 'Ward 1'])->assertOk();
        $this->actingAs($bank)->get('/institution/insights', ['city' => 'Locburg', 'ward' => 'Ward 1'])->assertOk();
        $this->actingAs($bank)->get('/institution/insights', ['city' => 'Locburg', 'ward' => 'Ward 2'])->assertOk();
        $this->actingAs($bank)->get('/institution/insights/export', ['province' => 'Testprov', 'rank' => 'rsi'])->assertOk();
        $this->actingAs($this->locburg['landlord_id'])->get('/landlord/insights', ['city' => 'Locburg', 'ward' => 'Ward 3'])->assertOk();

        $entries = array_merge($this->auditEntries('analytics.view'), $this->auditEntries('analytics.export'));
        $this->assertCount(5, $entries);
        foreach ($entries as $entry) {
            foreach (['Locburg', 'Ward', 'Testprov', 'Testdist', 'rsi'] as $value) {
                $this->assertStringNotContainsString($value, (string) $entry['context'], 'a filter value is never written');
            }
            $this->assertTrue(json_decode((string) $entry['context'], true)['filtered']);
        }
        $views = $this->auditEntries('analytics.view');
        $digests = array_column($views, 'query_digest');
        $bankDigests = array_slice($digests, 0, 3);
        $this->assertSame(2, count(array_unique($bankDigests)), 'the same location gives the same digest, another a different one');
    }

    public function testTc58TheByLocationSectionDrillsDownAndKeepsTheLocation(): void
    {
        $this->world();
        $admin = $this->factory->user('platform_admin');
        $province = $this->actingAs($admin)->get('/admin/analytics', ['province' => 'Testprov'])->assertOk()->body();
        // Testprov has one district with one city: the section goes straight to Locburg's wards or localities.
        $this->assertStringContainsString('of Locburg', $province);
        $this->assertStringContainsString(e(url('/admin/analytics', ['province' => 'Testprov', 'district' => 'Testdist',
            'city' => 'Locburg', 'ward' => 'Ward 1'])), $province);
        // The rank and trend choices keep the location.
        $this->assertStringContainsString(e(url('/admin/analytics', ['province' => 'Testprov', 'rank' => 'rsi', 'by' => 'ward'])), $province);

        // A ward is shown among its siblings, marked as the current one.
        $ward = $this->actingAs($admin)->get('/admin/analytics', ['city' => 'Locburg', 'ward' => 'Ward 1'])->assertOk()->body();
        $this->assertMatchesRegularExpression('/<tr class="is-current"><th scope="row"><a href="[^"]*" aria-current="true">Ward 1<\/a>/', $ward);

        // The root compares provinces, a city with no province on the reference list under "Province not recorded".
        $root = $this->actingAs($admin)->get('/admin/analytics')->assertOk()->body();
        $this->assertStringContainsString('>Testprov</a>', $root);
        $this->assertStringContainsString('By location', $root);
        $this->assertStringContainsString('No maps: POTVMS holds no ward boundaries', $root);

        // An invalid partition is refused like any invalid filter.
        $this->actingAs($admin)->get('/admin/analytics', ['by' => 'street'])->assertRedirect('/admin/analytics');
    }
}
