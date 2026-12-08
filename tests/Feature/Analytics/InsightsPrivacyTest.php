<?php

declare(strict_types=1);

namespace Tests\Feature\Analytics;

use Tests\Support\AnalyticsFactory;
use Tests\Support\FeatureTestCase;

/**
 * The privacy controls of every insight dashboard (new-upgrade/ANALYTICS-IMPLEMENTATION-PLAN.md §2):
 *  - TC46: a cell under k = 5 never shows its value or feeds a rate, on the page and in the CSV export;
 *  - TC47: institutions' analytics contain no names, identity numbers or references of people;
 *  - TC49: every view and export is audited, with no figure and no filter value in the context;
 *  - TC53: the "Not captured by POTVMS" panels render, and no figure is invented for an uncaptured source.
 */
final class InsightsPrivacyTest extends FeatureTestCase
{
    private AnalyticsFactory $analytics;

    /** @var array<string, string> path => user id */
    private array $viewers = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->analytics = new AnalyticsFactory($this->factory);
    }

    /**
     * @return array{big: array<string, mixed>, small: array<string, mixed>}
     */
    private function world(): array
    {
        $big = $this->analytics->area(7, 'Bigville', [['spouse', '1987-03-03'], ['child', '2014-07-07']]);
        $small = $this->analytics->area(3, 'Smallville', [['spouse', '1979-02-02']]);
        // A third city of 6: with Smallville hidden (3), the total minus Bigville would give Smallville away, so the
        // coordinated suppression hides the next-smallest city too (TC55).
        $this->analytics->area(6, 'Midville', [['spouse', '1983-05-05']]);
        $this->analytics->refresh();
        $this->viewers = [
            '/institution/insights' => $this->analytics->institutionUser('institution.verifier', 'bank'),
            '/institution/insights#zimra' => $this->analytics->institutionUser('institution.verifier', 'zimra'),
            '/council/insights' => $this->analytics->institutionUser('institution.endorser', 'council', 'validity', 'Bigville'),
            '/council/insights#small' => $this->analytics->institutionUser('institution.endorser', 'council', 'validity', 'Smallville'),
            '/zrp/insights' => $this->factory->user('institution.supervisor'),
            '/admin/analytics' => $this->factory->user('institution.auditor'),
            '/landlord/insights' => $small['landlord_id'],
        ];

        return ['big' => $big, 'small' => $small];
    }

    private static function path(string $key): string
    {
        return explode('#', $key)[0];
    }

    /**
     * @return list<list<string>>
     */
    private static function csvRows(string $csv): array
    {
        $rows = [];
        foreach (preg_split('/\r\n/', trim(str_replace("\xEF\xBB\xBF", '', $csv))) ?: [] as $line) {
            $rows[] = str_getcsv($line);
        }

        return $rows;
    }

    public function testTc46SmallCellsAreNeverShownOnThePageOrInTheExport(): void
    {
        $this->world();
        $bank = $this->viewers['/institution/insights'];
        $page = $this->actingAs($bank)->get('/institution/insights')->assertOk()->body();
        $this->assertMatchesRegularExpression(
            '/<th scope="row"><a href="[^"]*">Smallville<\/a><\/th><td class="chart-heat-cell is-missing">/',
            $page,
        );
        $this->assertStringContainsString('Fewer than 5: not shown', $page);

        $rows = self::csvRows($this->actingAs($bank)->get('/institution/insights/export')->assertOk()->body());
        $this->assertSame(['Section', 'Area', 'Measure', 'Value'], $rows[0]);
        $smallville = array_values(array_filter($rows, static fn (array $r): bool => ($r[1] ?? '') === 'Smallville'));
        $this->assertNotEmpty($smallville);
        $byMeasure = array_column($smallville, 3, 2);
        $this->assertSame('Fewer than 5', $byMeasure['Households'], 'three households are never "3"');
        $this->assertSame('Fewer than 5', $byMeasure['Holding a current proof (%)'], 'a small cell never feeds a rate');
        $this->assertSame('Not enough data', $byMeasure['Residential Stability Index']);
        $bigville = array_column(array_values(array_filter($rows, static fn (array $r): bool => ($r[1] ?? '') === 'Bigville')), 3, 2);
        $this->assertSame('7', $bigville['Households']);
        $midville = array_column(array_values(array_filter($rows, static fn (array $r): bool => ($r[1] ?? '') === 'Midville')), 3, 2);
        $this->assertSame(
            'Hidden to protect a smaller group',
            $midville['Households'],
            'all areas minus Bigville minus Midville would be Smallville'
        );

        // A council whose whole city holds 3 households sees no count of them anywhere.
        $small = $this->viewers['/council/insights#small'];
        $councilRows = self::csvRows($this->actingAs($small)->get('/council/insights/export')->assertOk()->body());
        foreach ($councilRows as $row) {
            if (in_array($row[2] ?? '', ['Households', 'Registered residents', 'Average household size'], true)) {
                $this->assertSame('Fewer than 5', $row[3], implode(',', $row));
            }
        }
        $councilPage = $this->actingAs($small)->get('/council/insights')->assertOk()->body();
        $this->assertStringContainsString('Fewer than 5 households are registered in Smallville yet', $councilPage);

        // The landlord's own 3 tenant households: their composition is never shown.
        $landlord = $this->actingAs($this->viewers['/landlord/insights'])->get('/landlord/insights')->assertOk()->body();
        $this->assertStringContainsString('Fewer than 5 <span>households</span>', $landlord);
        $this->assertStringContainsString('Fewer than 5 households: not shown.', $landlord);
    }

    public function testTc47InstitutionalAnalyticsNameNoOne(): void
    {
        $world = $this->world();
        $forbidden = [];
        foreach ($world as $area) {
            $forbidden = array_merge($forbidden, $area['names'], $area['national_ids'], $area['references']);
        }
        $this->assertNotEmpty($forbidden);
        foreach ($this->viewers as $key => $user) {
            if ($key === '/landlord/insights') {
                continue;
            }
            $path = self::path($key);
            $page = $this->actingAs($user)->get($path)->assertOk()->body();
            $csv = $this->actingAs($user)->get($path . '/export')->assertOk()->body();
            foreach ($forbidden as $value) {
                $this->assertStringNotContainsString($value, $page, $key . ' shows ' . $value);
                $this->assertStringNotContainsString($value, $csv, $key . ' exports ' . $value);
            }
        }
    }

    public function testTc49EveryViewAndExportIsAuditedWithoutFigures(): void
    {
        $this->world();
        $expected = 0;
        foreach ($this->viewers as $key => $user) {
            $path = self::path($key);
            $this->actingAs($user)->get($path)->assertOk();
            $this->actingAs($user)->get($path . '/export')->assertOk();
            $expected++;
        }
        $bank = $this->viewers['/institution/insights'];
        $this->actingAs($bank)->get('/institution/insights', ['city' => 'Bigville'])->assertOk();

        $views = $this->auditEntries('analytics.view');
        $exports = $this->auditEntries('analytics.export');
        $this->assertCount($expected + 1, $views);
        $this->assertCount($expected, $exports);
        $allowed = ['dashboard', 'filtered', 'snapshot_date', 'suppressed_cells', 'format', 'rows'];
        foreach (array_merge($views, $exports) as $entry) {
            $this->assertSame('analytics_dashboard', $entry['subject_type']);
            $this->assertNotNull($entry['query_digest'], 'the filter is kept as a digest');
            $context = json_decode((string) $entry['context'], true);
            $this->assertIsArray($context);
            $this->assertSame([], array_diff(array_keys($context), $allowed), 'no other key: ' . $entry['context']);
            $this->assertStringNotContainsString('Bigville', (string) $entry['context'], 'a filter value is never written');
            $this->assertStringNotContainsString('Smallville', (string) $entry['context']);
            $this->assertIsInt($context['suppressed_cells']);
        }
        $filtered = array_values(array_filter($views, static fn (array $e): bool => str_contains((string) $e['context'], '"filtered":true')));
        $this->assertCount(1, $filtered);
        $this->assertSame('csv', json_decode((string) $exports[0]['context'], true)['format']);

        // The platform page lists these entries in its access log, with no figure.
        $log = $this->actingAs($this->viewers['/admin/analytics'])->get('/admin/analytics')->assertOk()->body();
        $this->assertStringContainsString('Analytics access log', $log);
        $this->assertStringContainsString('Exported CSV', $log);
    }

    public function testTc53UncapturedSourcesArePanelsNeverFigures(): void
    {
        $this->world();
        $topics = [
            '/institution/insights' => ['Property valuations and transactions', 'Rent payments and collection'],
            '/institution/insights#zimra' => ['Tax assessments and payments'],
            '/council/insights' => ['Infrastructure and service inventory', 'Gender, employment and education'],
            '/zrp/insights' => ['Crime incident records'],
            '/admin/analytics' => ['Crime incident records', 'Tax assessments and payments', 'GPS positions, ward boundaries and area sizes'],
            '/landlord/insights' => ['Rent payments and collection'],
        ];
        foreach ($topics as $key => $expected) {
            $path = self::path($key);
            $page = $this->actingAs($this->viewers[$key])->get($path)->assertOk()->body();
            $this->assertStringContainsString('Not captured by POTVMS', $page, $key);
            $this->assertStringContainsString('None is shown and none is estimated', $page, $key);
            $this->assertStringContainsString('Not built, by design', $page, $key);
            foreach ($expected as $topic) {
                $this->assertStringContainsString(e($topic), $page, $key);
            }
            // No figure for an uncaptured source: no money, no risk score, no crime or collection rate.
            $this->assertDoesNotMatchRegularExpression('/(US\$|ZWL|ZiG)\s?\d/', $page, $key);
            $this->assertDoesNotMatchRegularExpression(
                '/(risk score|credit rating|crime rate|collection rate|eviction probability)[^<]{0,40}\d/i',
                $page,
                $key,
            );
            $csv = $this->actingAs($this->viewers[$key])->get($path . '/export')->assertOk()->body();
            foreach (self::csvRows($csv) as $row) {
                $this->assertDoesNotMatchRegularExpression(
                    '/\b(rent|tax|crime|valuation|credit|risk|income|gender)\b/i',
                    ($row[0] ?? '') . ' ' . ($row[2] ?? ''),
                    $key . ': ' . implode(',', $row),
                );
            }
        }
    }
}
