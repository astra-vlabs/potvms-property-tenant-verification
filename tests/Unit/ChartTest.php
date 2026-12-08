<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Chart;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * App\Core\Chart (docs/design-system.md §3 "Data visualisation"): escaping, CSP safety (no style attributes,
 * no gradients), mark geometry (square baseline, rounded data-end, thickness cap, surface gap), clean ticks,
 * compact figures, the table view, the empty state, legend rules and the keyboard/pointer layer; the shared
 * scale ('yMax'), sizes in bytes, grouped columns, the calendar heatmap, the unit matrix and the timeline.
 */
final class ChartTest extends TestCase
{
    private const HOSTILE = '<script>alert("x")</script>" onmouseover="alert(1)';

    /**
     * One rendering of every builder with ordinary data.
     *
     * @return array<string, string>
     */
    private static function gallery(): array
    {
        $days = ['1 Sep', '2 Sep', '3 Sep', '4 Sep', '5 Sep', '6 Sep', '7 Sep'];

        return [
            'line' => Chart::line('Verifications per day', $days, [['name' => 'Verifications', 'values' => [12, 40, 33, 51, 48, 20, 64]]]),
            'multi-line' => Chart::line('By type', $days, [
                'Banks' => [100, 120, 130, 125, 140, 150, 160],
                'Employers' => [40, 42, 50, null, 55, 58, 61],
            ]),
            'bars' => Chart::bars('Tenancies by status', ['Active' => 1842, 'Awaiting tenant confirmation' => 214, 'Ended' => 1106]),
            'columns' => Chart::bars('Per month', ['Jan' => 4, 'Feb' => 9, 'Mar' => 7], ['orientation' => 'vertical', 'emphasis' => 2]),
            'stacked' => Chart::stacked('Outcomes', ['W1', 'W2'], [
                ['name' => 'Verified', 'status' => 'good', 'values' => [90, 95]],
                ['name' => 'No match', 'status' => 'serious', 'values' => [10, 5]],
            ], ['status' => true]),
            'stacked-rows' => Chart::stacked('Lookups', ['Banks and building societies', 'Employers'], [
                ['name' => 'Reference', 'values' => [60, 30]],
                ['name' => 'QR scan', 'values' => [40, 70]],
            ], ['percent' => true]),
            'meter' => Chart::meter('Occupancy', 412, 474, ['unit' => 'units']),
            'tile' => Chart::statTile('Verifications today', 12873, ['delta' => 4.2, 'deltaGood' => true, 'spark' => range(1, 12)]),
            'hero' => Chart::hero('Verifications this month', 12873, 'Up on August'),
            'spark' => Chart::sparkline([3, 5, 4, 6]),
            'empty' => Chart::line('Nothing yet', [], []),
            'grouped' => Chart::grouped('By week', ['W1', 'W2'], ['Banks' => [5, 7], 'Employers' => [3, 4]]),
            'calendar' => Chart::calendar('Checks per day', ['2026-09-21' => 3, '2026-09-22' => 9], ['today' => '2026-09-25', 'unit' => 'checks']),
            'waffle' => Chart::waffle('Units', [['label' => 'Kopje Court', 'cells' => ['a', 'b', 'a']]], [
                'states' => ['a' => ['label' => 'Occupied', 'status' => 'good'], 'b' => ['label' => 'Vacant', 'status' => 'none']],
            ]),
            'timeline' => Chart::timeline('Windows', [['label' => 'ZRP-1', 'start' => '2026-09-01', 'end' => '2026-10-01', 'status' => 'good']], [
                'today' => '2026-09-25',
            ]),
            'pyramid' => Chart::pyramid('Age bands', ['65+', '25–64', '0–14'], ['name' => 'Children', 'values' => [0, 3, 19]], [
                'name' => 'Others', 'values' => [6, 41, null],
            ], ['missing' => 'Fewer than 5']),
            'heat' => Chart::heatTable('Areas', [
                ['key' => 'hh', 'label' => 'Households'],
                ['key' => 'rate', 'label' => 'Proof', 'format' => 'percent'],
            ], [
                ['label' => 'Harare', 'sub' => 'Harare Metropolitan', 'cells' => ['hh' => 32, 'rate' => 59.4]],
                ['label' => 'Mutare', 'cells' => ['hh' => null, 'rate' => null]],
            ]),
        ];
    }

    public function testEscapesEveryPieceOfTextAndAttributeData(): void
    {
        $x = self::HOSTILE;
        $outputs = [
            Chart::line($x, [$x, 'b'], [
                ['name' => $x, 'values' => [1, 2]],
                ['name' => 'Other', 'values' => [2, 3]],
            ], ['subtitle' => $x, 'xLabel' => $x]),
            Chart::line($x, [$x, 'b'], [['name' => $x, 'values' => [1, 2]]], ['summary' => ['value' => $x, 'label' => $x]]),
            Chart::bars($x, [$x => 4, 'b' => 2], ['orientation' => 'vertical', 'valueLabel' => $x]),
            Chart::bars($x, [$x => 4, 'b' => 2], ['orientation' => 'horizontal']),
            Chart::stacked($x, [$x, 'b'], [['name' => $x, 'values' => [1, 2]], ['name' => 'y', 'values' => [3, 4]]]),
            Chart::stacked($x, [$x, 'b'], [['name' => $x, 'values' => [1, 2]]], ['orientation' => 'horizontal', 'percent' => true]),
            Chart::statTile($x, $x, ['hint' => $x, 'delta' => $x, 'suffix' => $x]),
            Chart::hero($x, 5, $x, ['suffix' => $x]),
            Chart::meter($x, 1, 2, ['hint' => $x, 'status' => 'good', 'statusLabel' => $x]),
            Chart::sparkline([1, 2], ['label' => $x]),
            Chart::line($x, [], [], ['empty' => $x]),
        ];
        foreach ($outputs as $html) {
            $this->assertStringNotContainsString('<script>', $html);
            $this->assertStringNotContainsString('" onmouseover="', $html);
            $this->assertStringContainsString('&lt;script&gt;', $html);
        }
    }

    public function testHostileIdAndClassOptionsAreSanitised(): void
    {
        $html = Chart::bars('t', ['a' => 1], ['id' => 'x" onclick="evil', 'class' => 'ok" onload="evil']);

        $this->assertStringNotContainsString('onclick=', $html);
        $this->assertStringNotContainsString('onload=', $html);
        $this->assertStringContainsString('id="xonclickevil"', $html);
    }

    public function testOutputIsCspSafeAndGradientFree(): void
    {
        foreach (self::gallery() as $name => $html) {
            $this->assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html, $name . ' must not use style attributes');
            $this->assertStringNotContainsStringIgnoringCase('gradient', $html, $name . ' must not use gradients');
            $this->assertStringNotContainsStringIgnoringCase('<script', $html, $name);
            $this->assertDoesNotMatchRegularExpression('/="[^"]*\b(-?nan|-?inf)\b/i', $html, $name . ' has a broken coordinate');
        }
    }

    public function testVerticalBarIsSquareAtTheBaselineAndRoundedAtTheDataEnd(): void
    {
        $html = Chart::bars('t', ['a' => 10, 'b' => 5], ['orientation' => 'vertical']);
        $paths = $this->barPaths($html);

        $this->assertCount(2, $paths);
        // Leaves the baseline (y = 200) square, rises to the tip, two 4px arcs at the tip, returns square.
        $this->assertMatchesRegularExpression(
            '/^M-12,200V4A4,4 0 0 1 -8,0H8A4,4 0 0 1 12,4V200Z$/',
            $paths[0],
        );
        $this->assertSame(2, substr_count($paths[1], 'A4,4'));
        $this->assertStringStartsWith('M-12,200V', $paths[1]);
        $this->assertStringEndsWith('V200Z', $paths[1]);
    }

    public function testBarThicknessNeverExceeds24px(): void
    {
        foreach ([1, 2, 5, 12, 24] as $count) {
            $rows = [];
            for ($i = 1; $i <= $count; $i++) {
                $rows['M' . $i] = $i * 3;
            }
            foreach ($this->barPaths(Chart::bars('t', $rows, ['orientation' => 'vertical'])) as $d) {
                $this->assertMatchesRegularExpression('/^M-([\d.]+),/', $d);
                preg_match('/^M-([\d.]+),/', $d, $m);
                $thickness = 2 * (float) $m[1];
                $this->assertLessThanOrEqual(Chart::MAX_THICKNESS, $thickness, $count . ' bars');
                $this->assertGreaterThanOrEqual(6, $thickness);
            }
        }

        $this->assertSame(['M-12,'], array_unique(array_map(
            static fn (string $d): string => substr($d, 0, 5),
            $this->barPaths(Chart::bars('t', ['a' => 1, 'b' => 2], ['orientation' => 'vertical'])),
        )), 'Two bars in a wide band are capped at exactly 24px, never filling the slot.');
    }

    public function testHorizontalBarRoundsOnlyTheTipAndIsClippedSquareAtTheBaseline(): void
    {
        $html = Chart::bars('t', ['A long category name' => 8, 'Short' => 2], ['orientation' => 'horizontal']);
        $paths = $this->barPaths($html);

        $this->assertCount(2, $paths);
        $this->assertSame('M-4000,0H-4A4,4 0 0 1 0,4V12A4,4 0 0 1 -4,16H-4000Z', $paths[0], '16px thick, rounded at the tip only');
        $this->assertStringContainsString('<svg class="chart-hbar chart-anchor" x="0" y="22" width="100%" height="16" overflow="hidden"', $html);
        $this->assertStringContainsString('width="25%" height="16" overflow="hidden"', $html, 'the clip starts at the baseline');
    }

    public function testStackedSegmentsLeaveASurfaceGapAndOnlyTheTopIsRounded(): void
    {
        $html = Chart::stacked('t', ['W1'], [['name' => 'A', 'values' => [10]], ['name' => 'B', 'values' => [10]]], ['orientation' => 'vertical']);
        preg_match_all('/class="chart-mark chart-seg s\d" d="([^"]+)"/', $html, $m);

        $this->assertSame([
            'M-12,200V102H12V200Z',                                  // bottom: square, stops 2px short of the next
            'M-12,100V4A4,4 0 0 1 -8,0H8A4,4 0 0 1 12,4V100Z',       // top: rounded data-end
        ], $m[1]);
    }

    /**
     * @return array<string, array{0: float, 1: float, 2: bool, 3: list<int|float>}>
     */
    public static function tickCases(): array
    {
        return [
            'counts to 128' => [0, 128, true, [0, 50, 100, 150]],
            'small counts' => [0, 10, true, [0, 5, 10]],
            'thousands' => [0, 1284, true, [0, 500, 1000, 1500]],
            'all zero' => [0, 0, true, [0, 1, 2, 3, 4]],
            'percent' => [0, 100, true, [0, 25, 50, 75, 100]],
            'fractions' => [0, 0.87, false, [0, 0.25, 0.5, 0.75, 1]],
            'three' => [0, 3, true, [0, 1, 2, 3]],
            'negative' => [-30, 90, true, [-50, 0, 50, 100]],
        ];
    }

    /**
     * @param list<int|float> $expected
     */
    #[DataProvider('tickCases')]
    public function testTicksAreCleanRoundNumbers(float $min, float $max, bool $integer, array $expected): void
    {
        $this->assertSame($expected, Chart::ticks($min, $max, 4, $integer));
    }

    public function testAxisLabelsUseThousandsSeparators(): void
    {
        $html = Chart::line('t', ['a', 'b'], [['name' => 'n', 'values' => [0, 1284]]]);

        $this->assertStringContainsString('>1,500</text>', $html);
        $this->assertStringContainsString('>1,000</text>', $html);
        $this->assertStringContainsString('>0</text>', $html);
    }

    /**
     * @return array<string, array{0: int|float, 1: string}>
     */
    public static function compactCases(): array
    {
        return [
            'small' => [999, '999'],
            'separated' => [1284, '1,284'],
            'under ten thousand' => [9999, '9,999'],
            'thousands' => [12873, '12.9K'],
            'whole thousands' => [12000, '12K'],
            'hundreds of thousands' => [128400, '128K'],
            'rolls over to millions' => [999950, '1M'],
            'millions' => [4210000, '4.2M'],
            'billions' => [1100000000, '1.1B'],
            'negative' => [-12873, "\u{2212}12.9K"],
            'fraction' => [2.45, '2.5'],
        ];
    }

    #[DataProvider('compactCases')]
    public function testCompactFormatting(int|float $value, string $expected): void
    {
        $this->assertSame($expected, Chart::compact($value));
    }

    public function testNumberFormatting(): void
    {
        $this->assertSame('1,284', Chart::number(1284));
        $this->assertSame("\u{2212}3.5", Chart::number(-3.5, 1));
        $this->assertSame('87', Chart::number(87.0, 1));
        $this->assertSame('0', Chart::number(-0.001, 1));
        $this->assertSame('1,234,567.9', Chart::number(1234567.89, 1));
    }

    public function testEveryChartHasATableView(): void
    {
        foreach (['line', 'multi-line', 'bars', 'columns', 'stacked', 'stacked-rows'] as $name) {
            $html = self::gallery()[$name];
            $this->assertStringContainsString('<details class="chart-table"><summary>View as table</summary>', $html, $name);
            $this->assertStringContainsString('<th scope="col">', $html, $name);
            $this->assertStringContainsString('<th scope="row">', $html, $name);
        }

        $bars = self::gallery()['bars'];
        $this->assertStringContainsString('<th scope="row">Awaiting tenant confirmation</th><td>214</td>', $bars);
        $stacked = self::gallery()['stacked'];
        $this->assertStringContainsString('<th scope="col">Total</th>', $stacked);
        $this->assertStringContainsString('<th scope="row">W1</th><td>90</td><td>10</td><td>100</td>', $stacked);
        $multi = self::gallery()['multi-line'];
        $this->assertStringContainsString('<th scope="row">4 Sep</th><td>125</td><td>—</td>', $multi, 'gaps are shown, not invented');
    }

    public function testEmptyDataShowsAnEmptyStateNeverABrokenAxis(): void
    {
        $cases = [
            Chart::line('No labels', [], [['name' => 'n', 'values' => []]], ['empty' => 'Nothing to show yet.']),
            Chart::line('All gaps', ['a', 'b'], [['name' => 'n', 'values' => [null, null]]], ['empty' => 'Nothing to show yet.']),
            Chart::bars('No rows', [], ['empty' => 'Nothing to show yet.']),
            Chart::bars('No values', ['a' => null], ['empty' => 'Nothing to show yet.']),
            Chart::stacked('All zero', ['a', 'b'], [['name' => 'n', 'values' => [0, 0]]], ['empty' => 'Nothing to show yet.']),
        ];
        foreach ($cases as $html) {
            $this->assertStringContainsString('class="chart-empty"', $html);
            $this->assertStringContainsString('Nothing to show yet.', $html);
            $this->assertStringContainsString('<figcaption', $html);
            $this->assertStringNotContainsString('chart-svg', $html);
            $this->assertStringNotContainsString('chart-table', $html);
            $this->assertStringNotContainsString('chart-hits', $html);
        }
        $this->assertStringContainsString('No data for this period yet.', Chart::bars('Default message', []));
    }

    public function testLegendOnlyForTwoOrMoreSeries(): void
    {
        $gallery = self::gallery();

        $this->assertStringNotContainsString('chart-legend', $gallery['line'], 'one series: the title names it');
        $this->assertStringNotContainsString('chart-legend', $gallery['bars']);
        $this->assertStringNotContainsString('chart-legend', $gallery['columns']);

        $this->assertSame(1, substr_count($gallery['multi-line'], '<ul class="chart-legend"'));
        $this->assertStringContainsString('chart-key--line', $gallery['multi-line'], 'lines get line keys');
        $this->assertStringContainsString('<span>Banks</span>', $gallery['multi-line']);
        $this->assertStringContainsString('<span>Employers</span>', $gallery['multi-line']);

        $this->assertStringContainsString('chart-key-rect s1', $gallery['stacked-rows'], 'bars get rectangle keys');
        $this->assertSame(2, substr_count($gallery['stacked'], 'chart-key--status'), 'status series carry icons');
        $this->assertStringContainsString('chart-glyph st-good', $gallery['stacked']);
        $this->assertStringContainsString('chart-glyph st-serious', $gallery['stacked']);
    }

    public function testDirectEndLabelsAreDroppedWhenTheyWouldCollide(): void
    {
        $apart = Chart::line('t', ['a', 'b'], ['High' => [10, 100], 'Low' => [10, 5]]);
        $close = Chart::line('t', ['a', 'b'], ['High' => [10, 51], 'Low' => [10, 50]]);

        $this->assertStringContainsString('class="chart-end chart-end-name"', $apart);
        $this->assertStringNotContainsString('chart-end', $close, 'converging ends fall back to the legend');
        $this->assertStringContainsString('<ul class="chart-legend"', $close);
    }

    public function testAccessibleStructureAndKeyboardTargets(): void
    {
        $html = Chart::line('Daily', ['a', 'b', 'c'], [['name' => 'n', 'values' => [1, 2, 3]]], ['id' => 'daily']);

        $this->assertStringStartsWith('<figure class="chart chart--line" id="daily"', $html);
        $this->assertStringContainsString('<figcaption class="chart-head">', $html);
        $this->assertStringContainsString('role="img" aria-labelledby="daily-t daily-d"', $html);
        $this->assertStringContainsString('<title id="daily-t">Daily</title>', $html);
        $this->assertMatchesRegularExpression('/<desc id="daily-d">Line chart of 3 points from a to c\. n: latest 3/', $html);
        $this->assertStringContainsString('class="chart-svg pl-3 pr-4 chart-hits" height="248" role="group"', $html);
        $this->assertSame(3, substr_count($html, 'class="chart-hit" tabindex="0" role="img"'));
        $this->assertStringContainsString('aria-label="b: 2" data-i="1" data-label="b" data-value="2" data-tip="b: 2"', $html);
        $this->assertStringContainsString('chart-crosshair', $html, 'the crosshair finds the X');
    }

    public function testEveryMarkCarriesTooltipDataAndHitTargetsAreAtLeast24px(): void
    {
        foreach (['bars', 'columns', 'stacked', 'stacked-rows', 'line'] as $name) {
            $html = self::gallery()[$name];
            preg_match_all('/<(?:path|rect|circle) class="chart-(?:mark|dot)[^"]*"[^>]*>/', $html, $marks);
            $this->assertNotEmpty($marks[0], $name);
            foreach ($marks[0] as $mark) {
                if (str_contains($mark, 'chart-dot--sm')) {
                    continue;
                }
                $this->assertStringContainsString('data-tip="', $mark, $name);
                $this->assertStringContainsString('data-label="', $mark, $name);
                $this->assertStringContainsString('data-value="', $mark, $name);
            }
            preg_match_all('/class="chart-hit-area"[^>]* height="(\d+)"/', $html, $heights);
            $this->assertNotEmpty($heights[1], $name);
            foreach ($heights[1] as $height) {
                $this->assertGreaterThanOrEqual(Chart::MIN_HIT, (int) $height, $name);
            }
        }
    }

    public function testEmphasisHighlightsOneBarAndGreysTheRest(): void
    {
        $html = Chart::bars('t', ['a' => 1, 'b' => 2, 'c' => 3], ['orientation' => 'vertical', 'emphasis' => 1]);

        $this->assertSame(1, substr_count($html, 'chart-bar s1"'));
        $this->assertSame(2, substr_count($html, 'chart-bar s-other"'));
    }

    public function testNominalBarsShareSlotOneAndColourFollowsTheEntity(): void
    {
        $bars = Chart::bars('t', ['a' => 1, 'b' => 2, 'c' => 3]);
        $this->assertSame(3, substr_count($bars, 'chart-bar s1"'));

        $line = Chart::line('t', ['a', 'b'], [
            ['name' => 'Employers', 'slot' => 3, 'values' => [1, 2]],
            ['name' => 'Banks', 'slot' => 1, 'values' => [2, 3]],
        ]);
        $this->assertStringContainsString('chart-line s3"', $line);
        $this->assertStringContainsString('chart-line s1"', $line);
        $this->assertStringNotContainsString('chart-line s2"', $line);
    }

    public function testLineChartsCarryAtMostFourSeries(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Chart::line('t', ['a'], ['1' => [1], '2' => [1], '3' => [1], '4' => [1], '5' => [1]]);
    }

    public function testSingleSeriesLineGetsAWashAndAnEndDot(): void
    {
        $html = self::gallery()['line'];

        $this->assertSame(1, substr_count($html, 'class="chart-area s1"'));
        $this->assertStringContainsString('vector-effect="non-scaling-stroke"', $html);
        $this->assertMatchesRegularExpression('/<circle class="chart-dot s1" cx="100%" cy="[\d.]+" r="5"/', $html);
        $this->assertStringContainsString('class="chart-end" x="12"', $html);
        $this->assertStringNotContainsString('chart-area', self::gallery()['multi-line'], 'no wash under several series');
    }

    public function testXAxisLabelsAreThinnedAndKeepTheLatest(): void
    {
        $labels = [];
        for ($day = 1; $day <= 30; $day++) {
            $labels[] = $day . ' Sep';
        }
        $html = Chart::line('t', $labels, [['name' => 'n', 'values' => range(1, 30)]]);
        $narrow = substr_count($html, 'xt-n');
        $wide = substr_count($html, 'xt-w');

        $this->assertGreaterThan(1, $narrow);
        $this->assertLessThan(15, $narrow, 'labels never crowd a phone-width plot');
        $this->assertGreaterThanOrEqual($narrow, $wide);
        $this->assertMatchesRegularExpression('/class="chart-xtick xt-n xt-s xt-m xt-l xt-w" x="100%"[^>]*text-anchor="end">30 Sep</', $html);
    }

    public function testStatTileCompactsTheValueAndColoursTheDeltaByMeaning(): void
    {
        $html = self::gallery()['tile'];

        $this->assertStringContainsString('<span>Verifications today</span>', $html);
        $this->assertStringContainsString('<data value="12873">12.9K</data>', $html);
        $this->assertStringContainsString('chart-delta is-up is-good', $html);
        $this->assertStringContainsString('+4.2%', $html);
        $this->assertStringContainsString('class="chart-spark stat-trend"', $html);
        $this->assertStringContainsString('class="chart-spark-dot" cx="100%"', $html);

        $bad = Chart::statTile('queue', 37, ['delta' => -3, 'deltaGood' => false, 'deltaSuffix' => '']);
        $this->assertStringContainsString('<span>Queue</span>', $bad, 'labels are sentence case');
        $this->assertStringContainsString('chart-delta is-down is-bad', $bad);
        $this->assertStringContainsString("\u{2212}3", $bad);
        $this->assertStringContainsString('<data value="37">37</data>', $bad);
    }

    public function testStatTileIsTheAppsOneStatFamily(): void
    {
        $html = Chart::statTile('Identity checks waiting', 37, [
            'delta' => 9, 'deltaSuffix' => '', 'deltaGood' => false, 'hint' => 'since yesterday',
            'spark' => [18, 22, 19, 25, 21, 27, 24, 29, 26, 31, 28, 37], 'href' => '/admin/identity',
        ]);

        // One class family with app.css §9: .stat, .stat-label, .stat-figure > .stat-value + .stat-trend, .stat-meta.
        $this->assertStringStartsWith('<div class="stat">', $html);
        $this->assertStringNotContainsString('stat-tile', $html, 'the old second family is gone');
        $this->assertStringContainsString('<div class="stat-label"><a href="/admin/identity">Identity checks waiting</a></div>', $html);
        $this->assertStringContainsString('<div class="stat-figure"><div class="stat-value"><data value="37">37</data></div>', $html);
        $this->assertStringContainsString('<div class="stat-meta"><span class="chart-delta is-up is-bad">', $html);
        $this->assertStringContainsString('<span class="stat-hint">since yesterday</span>', $html);

        // Reading order: label, then the figure, then the delta and hint below it.
        $label = strpos($html, 'stat-label');
        $value = strpos($html, 'stat-value');
        $meta = strpos($html, 'stat-meta');
        $this->assertNotFalse($label);
        $this->assertNotFalse($value);
        $this->assertNotFalse($meta);
        $this->assertLessThan($value, $label);
        $this->assertLessThan($meta, $value);

        // Without a sparkline the value is a direct child; a unit suffix is its own span.
        $plain = Chart::statTile('Median time to verify', 2.4, ['suffix' => ' s']);
        $this->assertStringContainsString('<div class="stat-value"><data value="2.4">2.4</data><span class="stat-unit">s</span></div>', $plain);
        $this->assertStringNotContainsString('stat-figure', $plain);
        // One anatomy: the sub-line is always there (empty here), so every tile in a row reserves its height.
        $this->assertStringEndsWith('</div><div class="stat-meta"></div></div>', $plain);

        // No decorative icon chips: 'icon' is accepted and ignored.
        $withIcon = Chart::statTile('Checks today', 4, ['icon' => 'scan']);
        $this->assertStringNotContainsString('stat-icon', $withIcon);
        $this->assertStringNotContainsString('<svg class="icon', $withIcon);
    }

    public function testStatTileStatesZeroAndAttention(): void
    {
        $this->assertStringStartsWith('<div class="stat is-zero">', Chart::statTile('Disputed tenancies', 0));
        $this->assertStringStartsWith('<div class="stat is-zero">', Chart::statTile('Disputed tenancies', '0'));
        $this->assertStringStartsWith('<div class="stat is-zero">', Chart::statTile('Share', 0.0, ['format' => 'percent']));
        $fullWeight = Chart::statTile('Disputed tenancies', 0, ['zero' => false]);
        $this->assertStringStartsWith('<div class="stat">', $fullWeight, 'a zero can keep full weight');
        $this->assertStringStartsWith('<div class="stat">', Chart::statTile('Open', 'n/a'), 'non-numeric values are never "zero"');

        $this->assertStringStartsWith('<div class="stat is-attention">', Chart::statTile('Identity checks', 3, ['attention' => true]));
        $emptyQueue = Chart::statTile('Identity checks', 0, ['attention' => true]);
        $this->assertStringStartsWith('<div class="stat is-zero">', $emptyQueue, 'an empty queue never demands attention');
        $withClass = Chart::statTile('Identity checks', 3, ['attention' => true, 'class' => 'span-3']);
        $this->assertStringStartsWith('<div class="stat is-attention span-3">', $withClass);
    }

    public function testStackedRowsLabelOnlyTheLargestSegmentByDefault(): void
    {
        $categories = ['Banks and building societies', 'Employers'];
        $series = [
            ['name' => 'Reference', 'values' => [60, 30]],
            ['name' => 'QR scan', 'values' => [30, 50]],
            ['name' => 'Consent code', 'values' => [10, 20]],
        ];
        $largest = Chart::stacked('Lookups', $categories, $series, ['percent' => true, 'orientation' => 'horizontal']);
        preg_match_all('/class="chart-inlabel[^"]*"[^>]*>([^<]+)</', $largest, $m);
        $this->assertSame(['60%', '50%'], $m[1], 'one label per row, on its largest segment');

        $all = Chart::stacked('Lookups', $categories, $series, ['percent' => true, 'orientation' => 'horizontal', 'labels' => 'all']);
        preg_match_all('/class="chart-inlabel[^"]*"[^>]*>([^<]+)</', $all, $m);
        $this->assertContains('30%', $m[1]);
        $this->assertGreaterThan(2, count($m[1]));
    }

    public function testSparklineNeedsTwoPointsAndEndsInTheAccent(): void
    {
        $this->assertSame('', Chart::sparkline([4]));
        $this->assertSame('', Chart::sparkline([]));
        $html = Chart::sparkline([1, 3, 2, 5]);
        $this->assertStringContainsString('aria-hidden="true"', $html);
        $this->assertStringContainsString('class="chart-spark-line"', $html);
        $this->assertStringContainsString('class="chart-spark-dot" cx="100%"', $html);
    }

    public function testHeroShowsTheFullFigure(): void
    {
        $html = self::gallery()['hero'];

        $this->assertStringContainsString('class="chart-hero-value"><data value="12873">12,873</data>', $html);
        $this->assertStringContainsString('<p class="chart-hero-label">Verifications this month</p>', $html);
    }

    public function testMeterClampsExposesTheMeterRoleAndPairsStatusWithAnIcon(): void
    {
        $over = Chart::meter('Capacity', 120, 100);
        $this->assertStringContainsString('role="meter"', $over);
        $this->assertStringContainsString('aria-valuenow="100"', $over);
        $this->assertStringContainsString('class="chart-meter-fill" x="0" y="0" width="100%"', $over);
        $this->assertStringContainsString('chart-meter mk-ink"', $over, 'a plain meter is ink on the neutral track, never a third green');
        $this->assertStringContainsString('chart-meter s2"', Chart::meter('Series meter', 1, 2, ['slot' => 2]));
        $statusAndSlot = Chart::meter('Good', 1, 2, ['status' => 'good', 'slot' => 2]);
        $this->assertStringContainsString('chart-meter st-good"', $statusAndSlot, 'status wins over slot');

        $warning = Chart::meter('Renewals', 64, 1284, ['status' => 'warning', 'statusLabel' => 'Renewals due', 'unit' => 'certificates']);
        $this->assertStringContainsString('chart-meter st-warning', $warning);
        $this->assertStringContainsString('chart-glyph st-warning', $warning);
        $this->assertStringContainsString('<span>Renewals due</span>', $warning);
        $this->assertStringContainsString('64 of 1,284 certificates', $warning);
        $this->assertStringContainsString('aria-valuetext="5%, 64 of 1,284 certificates"', $warning);

        $this->assertStringNotContainsString('chart-meter-fill', Chart::meter('Empty', 0, 10));
    }

    public function testMeterValueTextReplacesThePercentageHeadlineOnly(): void
    {
        $html = Chart::meter('Validity left', 85, 90, ['valueText' => '85 days', 'unit' => 'days']);
        $this->assertStringContainsString('<span class="chart-meter-value">85 days</span>', $html);
        $this->assertStringContainsString('aria-valuetext="94%, 85 of 90 days"', $html, 'the percentage stays for assistive technology');
        $this->assertStringContainsString('<span class="chart-meter-value">94%</span>', Chart::meter('Validity left', 85, 90));
    }

    public function testStatTileSparkPointsSetsHowManyValuesAreDrawn(): void
    {
        $values = range(1, 20);
        $twelve = Chart::statTile('Checks', 20, ['spark' => $values]);
        $fourteen = Chart::statTile('Checks', 20, ['spark' => $values, 'sparkPoints' => 14]);
        // The sparkline path has one command per point: M for the first, L for the rest.
        preg_match('/class="chart-spark-line" d="([^"]+)"/', $twelve, $a);
        preg_match('/class="chart-spark-line" d="([^"]+)"/', $fourteen, $b);
        $this->assertSame(12, preg_match_all('/[ML]/', $a[1]));
        $this->assertSame(14, preg_match_all('/[ML]/', $b[1]));
    }

    public function testAutomaticOrientationGoesHorizontalForLongCategoryNames(): void
    {
        $this->assertStringContainsString('chart--horizontal', Chart::bars('t', ['Awaiting tenant confirmation' => 3, 'Active' => 9]));
        $this->assertStringContainsString('chart--vertical', Chart::bars('t', ['Mon' => 3, 'Tue' => 9, 'Wed' => 4]));
    }

    public function testTextWidthEstimateGrowsWithTheText(): void
    {
        $this->assertGreaterThan(Chart::textWidth('Ended'), Chart::textWidth('Awaiting tenant confirmation'));
        $this->assertGreaterThan(Chart::textWidth('1,284'), Chart::textWidth('1,284', 12, true));
        $this->assertSame(0.0, Chart::textWidth(''));
    }

    public function testAPartialPeriodIsMarkedInTheMarkLegendReadoutTableAndDescription(): void
    {
        $html = Chart::bars('Certificates issued per month', ['Jul' => 6, 'Aug' => 8, 'Sep' => 3], [
            'orientation' => 'vertical',
            'partial' => true,
        ]);
        preg_match_all('/class="chart-mark chart-bar s1( is-partial)?"/', $html, $m);
        $this->assertSame(['', '', ' is-partial'], $m[1], 'only the month still in progress is drawn as partial');
        $this->assertStringContainsString('<span>To date</span>', $html, 'the legend explains the lighter mark');
        $this->assertStringContainsString('data-label="Sep (to date)"', $html, 'the readout says it');
        $this->assertStringContainsString('<th scope="row">Sep (to date)</th>', $html, 'the table says it');
        $this->assertStringContainsString('The last period, Sep, is still in progress (to date).', $html, 'the description says it');
        $this->assertStringNotContainsString('To date', Chart::bars('Per month', ['Jul' => 6, 'Aug' => 8], ['orientation' => 'vertical']));

        $from = Chart::bars('Per week', ['W1' => 1, 'W2' => 2, 'W3' => 3], ['orientation' => 'vertical', 'partialFrom' => 1]);
        $this->assertSame(2, substr_count($from, 'chart-bar s1 is-partial'), "'partialFrom' marks that point and every later one");
    }

    public function testAPartialLineEndsInALighterSegmentAndAHollowRing(): void
    {
        $html = Chart::line('Checks per day', ['22 Sep', '23 Sep', '24 Sep', '25 Sep'], [
            ['name' => 'Checks', 'values' => [9, 12, 10, 1]],
        ], ['partial' => true]);
        $this->assertSame(1, substr_count($html, 'class="chart-line is-partial s1"'));
        $this->assertStringContainsString('class="chart-dot s1 is-partial"', $html);
        $this->assertStringContainsString('data-label="25 Sep (to date)"', $html);
        // The complete run stops at the last complete point; the lighter run joins it from there.
        preg_match('/class="chart-line s1" d="([^"]+)"/', $html, $complete);
        $this->assertSame(3, preg_match_all('/[ML]/', $complete[1]));
    }

    public function testSparklinesAndStatTilesMarkTodaySoFar(): void
    {
        $spark = Chart::sparkline([4, 6, 5, 1], ['partial' => true, 'label' => 'Checks, last 4 days']);
        $this->assertStringContainsString('class="chart-spark-line is-partial"', $spark);
        $this->assertStringContainsString('class="chart-spark-dot is-partial"', $spark);
        $this->assertStringContainsString('aria-label="Checks, last 4 days (to date)"', $spark);

        $tile = Chart::statTile('Checks today', 1, ['spark' => [4, 6, 5, 1], 'partial' => true]);
        $this->assertStringContainsString('chart-spark-dot is-partial', $tile);
        $this->assertStringNotContainsString('is-partial', Chart::statTile('Checks today', 1, ['spark' => [4, 6, 5, 1]]));
    }

    public function testAStackedRowWithOneSegmentPrintsItsValueOnce(): void
    {
        $html = Chart::stacked('Accounts by role', ['Tenants', 'Institution verifiers'], [
            ['name' => 'Active', 'values' => [61, 4]],
            ['name' => 'Deactivated', 'values' => [0, 2]],
        ], ['orientation' => 'horizontal']);
        preg_match_all('/class="chart-inlabel[^"]*"[^>]*>([^<]+)</', $html, $in);
        preg_match_all('/class="chart-cap chart-cap--row"[^>]*>([^<]+)</', $html, $tip);
        $this->assertNotContains('61', $in[1], 'a single-segment row: no in-segment label repeating the total');
        $this->assertSame(['61', '6'], $tip[1], 'every row still states its total at the tip');

        $shares = Chart::stacked('Accounts by role', ['Tenants'], [
            ['name' => 'Active', 'values' => [61]],
            ['name' => 'Deactivated', 'values' => [0]],
        ], ['orientation' => 'horizontal', 'percent' => true]);
        preg_match_all('/class="chart-inlabel[^"]*"[^>]*>([^<]+)</', $shares, $in);
        $this->assertSame(['100%'], $in[1], 'in percent mode the share is still said');
    }

    public function testStackReadoutsFollowTheReadingOrder(): void
    {
        $series = [
            ['name' => 'Active', 'values' => [5, 3]],
            ['name' => 'Deactivated', 'values' => [1, 2]],
        ];
        $rows = Chart::stacked('Accounts', ['Tenants and their guarantors', 'Landlords and agents'], $series, ['orientation' => 'horizontal']);
        $columns = Chart::stacked('Accounts', ['Jan', 'Feb'], $series, ['orientation' => 'vertical']);
        $names = static function (string $html): array {
            preg_match('/<g class="chart-hit"[^>]* data-rows="([^"]+)"/', $html, $m);

            return array_column(json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), true), 'n');
        };
        $this->assertSame(['Active', 'Deactivated', 'Total'], $names($rows), 'a row reads left to right, like its legend');
        $this->assertSame(['Deactivated', 'Active', 'Total'], $names($columns), 'a column reads top-down');
    }

    public function testTheDescriptionSaysTiesAsTies(): void
    {
        $all = Chart::bars('Why requests were rejected', ['Unsigned lease' => 2, 'Name mismatch' => 2, 'Unreadable ID' => 2]);
        $this->assertStringContainsString('All 3 categories at 2.', $all);
        $this->assertStringNotContainsString('Lowest:', $all, 'never the same category named as both highest and lowest');

        $some = Chart::bars('Checks', ['A' => 5, 'B' => 5, 'C' => 1]);
        $this->assertStringContainsString('Highest: A and B, tied at 5. Lowest: C, 1.', $some);

        $many = Chart::bars('Checks', ['A' => 5, 'B' => 5, 'C' => 5, 'D' => 5, 'E' => 1]);
        $this->assertStringContainsString('Highest: 4 categories tied at 5.', $many);
    }

    public function testLongRowLabelsAreShortenedOnlyWhereTheCardIsNarrow(): void
    {
        $long = 'The lease agreement you uploaded is not signed by both parties';
        $html = Chart::bars('Why requests were rejected', [$long => 2, 'Other' => 1], ['orientation' => 'horizontal']);
        preg_match_all('/class="chart-rowlabel chart-tiered ([^"]+)"[^>]*>([^<]+)</', $html, $m, PREG_SET_ORDER);
        $this->assertGreaterThan(1, count($m), 'one variant per distinct truncation');
        $full = array_values(array_filter($m, static fn (array $v): bool => html_entity_decode($v[2]) === $long));
        $this->assertCount(1, $full, 'a wide card shows the whole label');
        $this->assertStringContainsString('lt-w', $full[0][1]);
        $this->assertStringContainsString('aria-label="' . e($long) . ': 2"', $html, 'the hit always carries it in full');
        $this->assertStringContainsString('<text class="chart-rowlabel" x="0"', $html, 'a label that fits every tier is emitted once');
    }

    public function testWeekBucketsAndFullDatesNameThePeriodInTheReadout(): void
    {
        $weeks = Chart::line('Checks per week', ['7 Sep', '14 Sep'], [['name' => 'Checks', 'values' => [3, 4]]], ['xLabel' => 'Week starting']);
        $this->assertStringContainsString('data-label="Week starting 14 Sep"', $weeks);
        $this->assertStringContainsString('<th scope="row">14 Sep</th>', $weeks, 'the table column already names the unit');

        $days = Chart::line('Checks per day', ['21 Sep', '22 Sep'], [['name' => 'Checks', 'values' => [3, 4]]], [
            'tipLabels' => ['Mon 21 Sep', 'Tue 22 Sep'],
        ]);
        $this->assertStringContainsString('data-label="Tue 22 Sep"', $days);
    }

    // ------------------------------------------------------------------ shared scale, bytes, grouped columns

    public function testYMaxSharesOneScaleAcrossCharts(): void
    {
        // Caps mode (no axis): the scale top is max(values, yMax), so 10 of 100 is a tenth of the plot.
        $small = Chart::bars('Failed', ['W1' => 10], ['orientation' => 'vertical', 'yMax' => 100]);
        $this->assertSame(['M-12,200V184A4,4 0 0 1 -8,180H8A4,4 0 0 1 12,184V200Z'], $this->barPaths($small));
        $this->assertStringContainsString('>10</text>', $small, 'the cap still states the value');

        // A value above yMax still fits: the scale grows to it.
        $over = Chart::bars('Checks', ['W1' => 200], ['orientation' => 'vertical', 'yMax' => 100]);
        $this->assertStringStartsWith('M-12,200V4A4,4', $this->barPaths($over)[0]);

        $rows = Chart::bars('Failed', ['Expired certificate' => 25], ['orientation' => 'horizontal', 'yMax' => 100]);
        $this->assertStringContainsString('width="25%" height="16" overflow="hidden"', $rows);

        $stack = Chart::stacked('Failed', ['W1'], [['name' => 'A', 'values' => [5]], ['name' => 'B', 'values' => [5]]], [
            'orientation' => 'vertical', 'yMax' => 100,
        ]);
        preg_match_all('/class="chart-mark chart-seg s\d" d="M-12,(\d+)V/', $stack, $m);
        $this->assertSame(['200', '190'], $m[1], 'each 5 of 100 is a twentieth of the 200px plot');
        $this->assertStringContainsString('A4,4 0 0 1 -8,180H8', $stack, 'the stack tops out at 10 of 100');

        $shares = Chart::stacked('Shares', ['W1'], [['name' => 'A', 'values' => [5]]], [
            'orientation' => 'vertical', 'percent' => true, 'yMax' => 1000,
        ]);
        $this->assertStringContainsString('>100%</text>', $shares, 'percent stacks ignore yMax');
    }

    public function testBytesAreSaidInTheirOwnUnitOnOneLengthScale(): void
    {
        $this->assertSame('0 B', Chart::bytes(0));
        $this->assertSame('512 B', Chart::bytes(512));
        $this->assertSame('1,023 B', Chart::bytes(1023));
        $this->assertSame('1 KB', Chart::bytes(1024));
        $this->assertSame('1.5 KB', Chart::bytes(1536));
        $this->assertSame('150 KB', Chart::bytes(153600));
        $this->assertSame('5.1 MB', Chart::bytes(5.3e6));
        $this->assertSame('1.5 GB', Chart::bytes(1.5 * 1073741824));
        $this->assertSame("\u{2212}2 KB", Chart::bytes(-2048));
        $this->assertSame('256 KB', Chart::bytes(262144, 1024), 'a forced unit, as an axis uses');

        $html = Chart::bars('Storage used', ['Database' => 5.3e6, 'Backups' => 2.1e9, 'Logs' => 250000], [
            'format' => 'bytes', 'orientation' => 'horizontal',
        ]);
        $this->assertStringContainsString('>5.1 MB</text>', $html);
        $this->assertStringContainsString('>2 GB</text>', $html);
        $this->assertStringContainsString('>244 KB</text>', $html, 'every value in its own unit');
        $this->assertStringContainsString('<th scope="row">Logs</th><td>244 KB</td>', $html);
        $this->assertStringContainsString('width="0.25%"', $html, 'the lengths share one scale in bytes: 5.1 MB of 2 GB');

        // An axis in one unit: clean steps of that unit, never 0, 500,000, 1,000,000.
        $columns = Chart::line('Backup size', ['Mon', 'Tue', 'Wed'], [['name' => 'Size', 'values' => [2.1e9, 1.6e9, 1.2e9]]], ['format' => 'bytes']);
        preg_match_all('/<text class="chart-ytick"[^>]*>([^<]+)</', $columns, $ticks);
        $this->assertSame(['0 GB', '0.5 GB', '1 GB', '1.5 GB', '2 GB'], $ticks[1]);
        $this->assertStringContainsString('<data value="3145728">3 MB</data>', Chart::statTile('Outbox', 3145728, ['format' => 'bytes']));
    }

    public function testGroupedColumnsSitSideBySideWithASurfaceGap(): void
    {
        $html = Chart::grouped('Checks by institution type', ['7 Sep', '14 Sep'], [
            ['name' => 'Banks', 'slot' => 1, 'values' => [12, 15]],
            ['name' => 'Employers', 'slot' => 2, 'values' => [8, 9]],
            ['name' => 'Letting agents', 'slot' => 3, 'values' => [4, 6]],
        ], ['id' => 'grp']);

        $this->assertStringStartsWith('<figure class="chart chart--grouped chart--vertical" id="grp"', $html);
        $this->assertSame(1, substr_count($html, '<ul class="chart-legend"'), 'a legend for the series');
        $this->assertStringContainsString('<span>Letting agents</span>', $html);
        $this->assertStringContainsString('chart-ytick', $html, 'grouped columns read against an axis, not a cap on every bar');
        $this->assertStringContainsString('<th scope="col">Banks</th><th scope="col">Employers</th><th scope="col">Letting agents</th>', $html);
        $this->assertStringContainsString('<th scope="row">14 Sep</th><td>15</td><td>9</td><td>6</td>', $html);
        $this->assertStringContainsString('Grouped column chart of 2 categories by Banks, Employers, Letting agents.', $html);
        $this->assertStringContainsString('Highest: Banks in 14 Sep, 15.', $html);
        $this->assertSame(2, substr_count($html, 'class="chart-hit" tabindex="0"'), 'one target per category');
        $this->assertStringNotContainsString('chart-tiered', $html, 'two groups: 24px bars at every width');

        // Eight groups: one set of bars per distinct width tier; touching bars stop exactly the 2px gap apart.
        $weeks = ['3 Aug', '10 Aug', '17 Aug', '24 Aug', '31 Aug', '7 Sep', '14 Sep', '21 Sep'];
        $html = Chart::grouped('Checks by institution type', $weeks, [
            ['name' => 'Banks', 'values' => [212, 224, 231, 219, 240, 251, 247, 262]],
            ['name' => 'Employers', 'values' => [131, 128, 140, 137, 146, 150, 158, 161]],
            ['name' => 'Letting agents', 'values' => [69, 86, 80, 84, 81, 82, 85, 79]],
        ]);
        preg_match_all('/<svg class="chart-col chart-anchor" x="6.25%".*?<\/svg>/', $html, $col);
        preg_match_all('/<g class="chart-tiered ([^"]+)">(.*?)<\/g>/', $col[0][0], $sets, PREG_SET_ORDER);
        $this->assertGreaterThan(1, count($sets), 'wider cards get wider bars');
        foreach ($sets as $set) {
            preg_match_all('/ d="M(-?[\d.]+),200V[^"]*?H?[^"]*?(-?[\d.]+),[\d.]+V200Z"/', $set[2], $edges);
            preg_match_all('/ d="M(-?[\d.]+),200/', $set[2], $lefts);
            $this->assertCount(3, $lefts[1], $set[1]);
            $thickness = 2 * abs((float) $lefts[1][1]);
            $this->assertLessThanOrEqual(Chart::MAX_THICKNESS, $thickness, $set[1]);
            $this->assertEqualsWithDelta($thickness + 2, (float) $lefts[1][1] - (float) $lefts[1][0], 0.01, $set[1] . ': the 2px surface gap');
        }

        $this->expectException(\InvalidArgumentException::class);
        Chart::grouped('t', ['a'], ['1' => [1], '2' => [1], '3' => [1], '4' => [1], '5' => [1]]);
    }

    // ------------------------------------------------------------------ calendar heatmap

    /**
     * @return array<string, int>
     */
    private static function dailyChecks(): array
    {
        $daily = [];
        $end = new \DateTimeImmutable('2026-09-25');
        for ($i = 0; $i < 200; $i++) {
            $day = $end->modify('-' . $i . ' days');
            $daily[$day->format('Y-m-d')] = (int) $day->format('N') >= 6 ? 0 : 1 + ($i * 7) % 23;
        }

        return $daily;
    }

    public function testCalendarDrawsOneSquarePerDayOnTheOrdinalRamp(): void
    {
        $daily = self::dailyChecks();
        $html = Chart::calendar('Checks per day', $daily, ['today' => '2026-09-25', 'unit' => 'checks', 'id' => 'cal']);

        // 26 weeks ending yesterday (Thursday 24 Sep): 25 whole weeks and Monday to Thursday.
        preg_match_all(
            '/<rect class="chart-mark chart-cell ([^"]+)" x="(-?\d+)" y="(\d+)" width="14" height="14" rx="3" data-i="(\d+)"\/>/',
            $html,
            $cells,
            PREG_SET_ORDER,
        );
        $this->assertCount(25 * 7 + 4, $cells);
        $this->assertSame(['-414', '20'], [$cells[0][2], $cells[0][3]], 'the first Monday, top left of a right-anchored grid');
        $this->assertSame(['-14', '68'], [$cells[178][2], $cells[178][3]], 'yesterday: the last week, the Thursday row');
        $classes = array_unique(array_map(static fn (array $c): string => $c[1], $cells));
        sort($classes);
        $this->assertSame(['is-zero', 'ramp-1', 'ramp-2', 'ramp-3', 'ramp-4', 'ramp-5'], $classes, 'zero plus five steps');
        $this->assertStringNotContainsString('is-partial', $html, 'today is not drawn unless asked');

        // Month names, weekday names, the key with each step's lower bound, the takeaway.
        $this->assertMatchesRegularExpression('/<text class="chart-cal-month[^"]*" x="-\d+" y="12">Sep<\/text>/', $html);
        $this->assertStringContainsString('>Mon</text>', $html);
        $this->assertStringContainsString('>Fri</text>', $html);
        $this->assertStringNotContainsString('>Tue</text>', $html);
        preg_match_all(
            '/<li><svg[^>]*><rect class="chart-key-rect ([^"]+)"[^>]*\/><\/svg><span aria-hidden="true">([^<]+)<\/span>'
                . '<span class="chart-sr">([^<]+)</',
            $html,
            $keys,
            PREG_SET_ORDER,
        );
        $this->assertSame(['0', '1', '6', '11', '16', '21+'], array_column($keys, 2));
        $this->assertSame('6 to 10 checks', $keys[2][3]);
        $this->assertSame('21 or more checks', $keys[5][3]);
        $this->assertStringContainsString('<span class="chart-cal-scale-end" aria-hidden="true">Less</span>', $html);
        $this->assertStringContainsString('<dt>Busiest day</dt>', $html);
        $this->assertStringContainsString('<dt>Days with none</dt>', $html);
        $this->assertStringContainsString('<span class="chart-summary-label">checks in 26 weeks</span>', $html);

        // Accessible structure: one image with a takeaway, a grid of targets starting on the latest day.
        $this->assertStringContainsString('role="img" aria-labelledby="cal-t cal-d"', $html);
        $this->assertMatchesRegularExpression(
            '/<desc id="cal-d">Calendar heatmap of checks per day over 26 weeks, 30 Mar 2026 to 24 Sep 2026: [\d,]+ checks in total\. Busiest day: /',
            $html,
        );
        $this->assertStringContainsString('Darker cells mean more: 0, 1 to 5, 6 to 10, 11 to 15, 16 to 20, 21 or more.', $html);
        $this->assertStringContainsString('data-grid="7"', $html);
        $this->assertSame(1, substr_count($html, 'tabindex="0"'), 'one tab stop');
        $this->assertMatchesRegularExpression(
            '/<g class="chart-hit chart-hit-cell" tabindex="0" role="img" aria-label="Thursday 24 September 2026: \d+ checks?" data-i="178"'
                . ' data-label="Thu 24 Sep"/',
            $html,
        );
        $this->assertStringContainsString('aria-label="Sunday 20 September 2026: No checks"', $html);

        // Narrow containers keep the latest weeks: the oldest 13 are tagged, and the figure says its fit.
        $this->assertStringContainsString('cal-fit-26', $html);
        $this->assertSame(13, substr_count($html, '<g class="cal-wk cal-old13">') / 2, 'cells and hits, per hidden week');

        // The table: one row per week with its total, busiest and quietest day.
        $this->assertStringContainsString(
            '<th scope="col">Week</th><th scope="col">Checks</th><th scope="col">Busiest day</th><th scope="col">Quietest day</th>',
            $html,
        );
        $this->assertMatchesRegularExpression('/<th scope="row">21 – 24 Sep<\/th><td>\d+<\/td><td>(Mon|Tue|Wed|Thu) 2\d Sep, \d+<\/td>/', $html);
        $this->assertSame(26, substr_count($html, '<tr><th scope="row">'));

        // Days that tie for busiest: the latest complete one is named (it is inside the weeks a phone still draws),
        // never today's period to date.
        $tie = Chart::calendar('Tie', ['2026-03-30' => 8, '2026-05-25' => 8, '2026-09-21' => 8, '2026-09-22' => 3, '2026-09-25' => 8], [
            'today' => '2026-09-25', 'includeToday' => true, 'unit' => 'checks',
        ]);
        $this->assertStringContainsString('<div><dt>Busiest day</dt><dd>Mon 21 Sep<span>8 checks</span></dd></div>', $tie);
    }

    public function testCalendarMarksTodaySoFarAndSharesAScaleOnRequest(): void
    {
        $html = Chart::calendar('Checks per day', self::dailyChecks(), [
            'today' => '2026-09-25', 'includeToday' => true, 'unit' => 'checks', 'thresholds' => [10, 20, 30, 40], 'weeks' => 4,
        ]);
        $this->assertSame(1, substr_count($html, ' is-partial'), "today's cell only");
        $this->assertStringContainsString('aria-label="Friday 25 September 2026 (to date): ', $html);
        $this->assertStringContainsString('(to date)</th>', $html, 'the running week in the table');
        preg_match_all('/<span aria-hidden="true">([^<]+)<\/span><span class="chart-sr">/', $html, $bounds);
        $this->assertSame(['0', '1', '10', '20', '30', '40+'], $bounds[1], 'the given thresholds');
        $this->assertStringContainsString('cal-fit-13', $html, 'four weeks never drop weeks');
        $this->assertStringNotContainsString('cal-old13', $html);

        // Small counts: every count its own step, and singular units.
        $few = Chart::calendar('Days your certificate was checked', ['2026-09-21' => 1, '2026-09-22' => 3], [
            'today' => '2026-09-25', 'unit' => 'checks', 'weeks' => 13,
        ]);
        preg_match_all('/<span aria-hidden="true">([^<]+)<\/span><span class="chart-sr">([^<]+)</', $few, $small);
        $this->assertSame(['0', '1', '2', '3+'], $small[1]);
        $this->assertStringContainsString('aria-label="Monday 21 September 2026: 1 check"', $few);

        // Nothing at all: the empty state, never an empty grid.
        $empty = Chart::calendar('Checks per day', [], ['today' => '2026-09-25', 'empty' => 'No checks in these weeks.']);
        $this->assertStringContainsString('class="chart-empty"', $empty);
        $this->assertStringContainsString('No checks in these weeks.', $empty);
        $this->assertStringNotContainsString('chart-cal-svg', $empty);
    }

    /**
     * The integrity heartbeat's states (IntegrityHeartbeat::STATES), as Chart::calendar's status mode takes them.
     *
     * @return array<string, array{label: string, status: string, glyph?: string}>
     */
    private static function runStates(): array
    {
        return [
            'clean' => ['label' => 'Clean', 'status' => 'good', 'glyph' => 'check'],
            'pending' => ['label' => 'Anchors pending', 'status' => 'warning', 'glyph' => 'dot'],
            'mismatch' => ['label' => 'Mismatch found', 'status' => 'critical', 'glyph' => 'cross'],
            'error' => ['label' => 'Chain not read', 'status' => 'none'],
        ];
    }

    public function testCalendarStatusModeDrawsEachDayInItsStateWithItsGlyph(): void
    {
        $html = Chart::calendar('Integrity heartbeat', [
            '2026-09-21' => 'clean',
            '2026-09-22' => ['state' => 'mismatch', 'rows' => [['state' => 'mismatch', 'value' => '1 run'], ['state' => 'clean', 'value' => '2 runs'],
                ['text' => 'Last run 14:32, manual']], 'note' => '3 integrity runs.'],
            '2026-09-23' => 'pending',
            '2026-09-24' => 'error',
            '2026-09-10' => 'no-such-state',
            '2026-09-11' => 5,
        ], ['states' => self::runStates(), 'none' => 'No check', 'weeks' => 4, 'today' => '2026-09-25', 'id' => 'hb']);

        // One square per day on the numeric calendar's grid: the state's colour, its glyph drawn on it.
        preg_match_all(
            '/<rect class="chart-mark chart-cell ([^"]+)" x="(-?\d+)" y="(\d+)" width="14" height="14" rx="3" data-i="(\d+)"\/>/',
            $html,
            $cells,
            PREG_SET_ORDER,
        );
        $this->assertCount(3 * 7 + 4, $cells, 'four weeks ending yesterday, Thursday 24 Sep');
        $byIndex = array_column($cells, 1, 4);
        $this->assertSame('st-good', $byIndex[21], 'Mon 21 Sep: clean');
        $this->assertSame('st-critical', $byIndex[22]);
        $this->assertSame('st-warning', $byIndex[23]);
        $this->assertSame('s-other', $byIndex[24], 'the chain not read: the neutral grey, never a status colour');
        $this->assertSame('is-zero', $byIndex[3], 'an unknown state is a day without one');
        $this->assertSame('is-zero', $byIndex[4], 'a count is not a state');
        $this->assertSame(21, count(array_filter($byIndex, static fn (string $c): bool => $c === 'is-zero')));
        // The glyphs, in the ink that contrasts with each fill: a check, a cross, a dot, a dash; colour never works alone.
        $this->assertStringContainsString('<path class="chart-unit-mark is-ink" d="M-10.4 27.3l2.4 2.4 4.5-4.8"/>', $html, 'the check on Monday');
        $cross = '<path class="chart-unit-mark is-paper" d="M-9.5 40.5l5 5M-4.5 40.5l-5 5"/>';
        $this->assertStringContainsString($cross, $html, 'the cross on Tuesday');
        $this->assertStringContainsString('<circle class="chart-unit-dot is-ink"', $html);
        $this->assertMatchesRegularExpression('/<path class="chart-unit-mark is-ink" d="M-\d+ \d+h6"\/>/', $html, 'the dash');
        $this->assertStringNotContainsString('ramp-', $html, 'no magnitude colour in a status calendar');

        // The legend names every state with its days (a state no day has too), then the days without one.
        $this->assertStringContainsString('<ul class="chart-legend" aria-label="Legend: days per state">', $html);
        foreach (['Clean' => 1, 'Anchors pending' => 1, 'Mismatch found' => 1, 'Chain not read' => 1, 'No check' => 21] as $label => $n) {
            $this->assertStringContainsString('<span>' . $label . '</span><span class="chart-legend-count">' . $n . '</span>', $html);
        }
        $this->assertStringNotContainsString('chart-cal-scale', $html, 'no Less … More key');

        // Readouts: the state, or the day's own lines under "date · state"; the note is read out too.
        $this->assertStringContainsString('aria-label="Monday 21 September 2026: Clean."', $html);
        $this->assertStringContainsString('aria-label="Tuesday 22 September 2026: Mismatch found. 3 integrity runs."', $html);
        $this->assertStringContainsString('data-label="Tue 22 Sep · Mismatch found"', $html);
        $this->assertStringContainsString(
            'data-rows="' . e('[{"n":"Mismatch found","v":"1 run","c":"st-critical"},{"n":"Clean","v":"2 runs","c":"st-good"},'
                . '{"n":"Last run 14:32, manual","v":"","c":"","p":1}]') . '"',
            $html,
        );
        $this->assertStringContainsString('aria-label="Sunday 20 September 2026: No check."', $html);
        $this->assertSame(1, substr_count($html, 'tabindex="0"'), 'one tab stop, the latest day');
        $this->assertStringContainsString('data-grid="7"', $html);

        // The description, the default takeaway and summary, the table (every week, its days per state, the days named).
        $this->assertStringContainsString('<desc id="hb-d">Status calendar over 4 weeks, 31 Aug 2026 to 24 Sep 2026: 4 of 25 days have a state. '
            . 'Clean 1 day, Anchors pending 1 day, Mismatch found 1 day, Chain not read 1 day; No check 21 days. Latest: Thursday 24 September '
            . '2026, Chain not read.</desc>', $html);
        $this->assertStringContainsString('<div><dt>Latest</dt><dd>Thu 24 Sep<span>Chain not read</span></dd></div>', $html);
        $this->assertStringContainsString('<div><dt>Days with a record</dt><dd>4<span>of 25</span></dd></div>', $html);
        $this->assertStringContainsString(
            '<span class="chart-summary-value">4</span><span class="chart-summary-label">of 25 days recorded</span>',
            $html,
        );
        $this->assertStringContainsString('<th scope="col">Week</th><th scope="col">Clean</th><th scope="col">Anchors pending</th>'
            . '<th scope="col">Mismatch found</th><th scope="col">Chain not read</th><th scope="col">No check</th><th scope="col">Days</th>', $html);
        $this->assertStringContainsString('<tr><th scope="row">21 – 24 Sep</th><td>1</td><td>1</td><td>1</td><td>1</td><td>0</td>'
            . '<td>Mon 21 Sep: Clean; Tue 22 Sep: Mismatch found; Wed 23 Sep: Anchors pending; Thu 24 Sep: Chain not read</td></tr>', $html);
        $this->assertSame(4, substr_count($html, '<tr><th scope="row">'));
        $this->assertStringContainsString('chart--calendar', $html);
        $this->assertStringContainsString('cal-fit-13 chart-cal-status', $html);
        $this->assertStringNotContainsString('style=', $html);
    }

    public function testCalendarStatusModeTodayFactsAndEmptiness(): void
    {
        // Today so far: its state drawn lighter with its outline and ink glyph, and said "(to date)".
        $html = Chart::calendar('Heartbeat', ['2026-09-25' => 'mismatch', '2026-09-01' => 'clean'], [
            'states' => self::runStates(), 'weeks' => 13, 'today' => '2026-09-25', 'includeToday' => true,
            'facts' => [['label' => 'Last run', 'value' => 'Fri 25 Sep, 08:09', 'sub' => 'Mismatch found, nightly']],
            'summary' => ['value' => 2, 'label' => 'days checked'],
        ]);
        $this->assertStringContainsString('chart-cell st-critical is-partial', $html);
        $this->assertStringContainsString('<path class="chart-unit-mark is-ink"', $html, 'ink on the lighter to-date fill');
        $this->assertStringContainsString('aria-label="Friday 25 September 2026 (to date): Mismatch found."', $html);
        $this->assertStringContainsString('<div><dt>Last run</dt><dd>Fri 25 Sep, 08:09<span>Mismatch found, nightly</span></dd></div>', $html);
        $this->assertStringNotContainsString('<dt>Latest</dt>', $html, 'the caller\'s facts replace the default');
        $this->assertStringContainsString('<span class="chart-summary-label">days checked</span>', $html);
        $this->assertStringContainsString('<span>No record</span>', $html, 'the default label of a day without a state');

        // A span with no state at all is the empty state, never an empty grid.
        $empty = Chart::calendar('Heartbeat', ['2020-01-01' => 'clean'], ['states' => self::runStates(), 'today' => '2026-09-25',
            'empty' => 'No integrity run yet.']);
        $this->assertStringContainsString('class="chart-empty"', $empty);
        $this->assertStringContainsString('No integrity run yet.', $empty);
        $this->assertStringNotContainsString('chart-cal-svg', $empty);

        // Hostile labels are escaped like every other chart text.
        $hostile = Chart::calendar(self::HOSTILE, ['2026-09-21' => 'x'], [
            'states' => ['x' => ['label' => self::HOSTILE, 'status' => 'good']], 'none' => self::HOSTILE, 'today' => '2026-09-25', 'weeks' => 2,
        ]);
        $this->assertStringNotContainsString('<script>', $hostile);
        $this->assertStringNotContainsString('" onmouseover="', $hostile);
    }

    // ------------------------------------------------------------------ unit matrix

    public function testWaffleDrawsOneUnitPerSquareGroupedWithReadoutsAndCounts(): void
    {
        $html = Chart::waffle('Units by tenancy state', [
            [
                'label' => 'Stand 204 Hillside',
                'href' => '/landlord/properties/abc',
                'cells' => ['vacant', 'occupied', 'disputed', 'occupied', 'upcoming'],
            ],
            ['label' => 'Kopje Court', 'cells' => ['occupied', 'mystery']],
        ], [
            'id' => 'units',
            'states' => [
                'occupied' => ['label' => 'Occupied', 'status' => 'good'],
                'upcoming' => ['label' => 'Starting soon', 'status' => 'good', 'glyph' => 'partial'],
                'vacant' => ['label' => 'Vacant', 'status' => 'none'],
                'disputed' => ['label' => 'Disputed', 'status' => 'critical', 'glyph' => 'cross'],
            ],
            'groupLabel' => 'Property',
        ]);

        $this->assertStringStartsWith('<figure class="chart chart--waffle" id="units"', $html);
        preg_match_all('/<rect class="chart-unit ([^"]+)"/', $html, $units);
        // Legend keys (one per state, and Other) plus seven units, sorted in state order within a group.
        $keys = ['st-good', 'is-partial st-good', 'is-hollow s-other', 'st-critical', 's-other'];
        $this->assertSame($keys, array_slice($units[1], 0, 5), 'legend keys');
        $drawn = ['st-good', 'st-good', 'is-partial st-good', 'is-hollow s-other', 'st-critical', 'st-good', 's-other'];
        $this->assertSame($drawn, array_slice($units[1], 5));
        $this->assertStringContainsString('<path class="chart-unit-mark is-paper" d="M', $html, 'a cross on a critical unit');
        $this->assertStringContainsString('<span>Occupied</span><span class="chart-legend-count">3</span>', $html);
        $this->assertStringContainsString('<span>Other</span><span class="chart-legend-count">1</span>', $html);

        // One image for assistive technology, then one target per group with its readout.
        $this->assertStringContainsString('<svg class="chart-sr" role="img" aria-labelledby="units-t units-d"', $html);
        $this->assertStringContainsString('Unit matrix of 2 groups, 7 units: Occupied 3, Starting soon 1, Vacant 1, Disputed 1, Other 1.', $html);
        $this->assertStringContainsString('<div class="chart-waffle" data-hits role="group"', $html);
        $this->assertStringContainsString('aria-label="Stand 204 Hillside: 5 units. Occupied 2, Starting soon 1, Vacant 1, Disputed 1."', $html);
        $this->assertSame(1, substr_count($html, 'tabindex="0"'), 'one tab stop');
        $this->assertStringContainsString('<p class="chart-waffle-label"><a href="/landlord/properties/abc">Stand 204 Hillside</a>', $html);
        $this->assertStringContainsString('<svg class="chart-waffle-svg" width="78" height="14"', $html, 'five units in a row');

        // The table lists every group and state, and links the group.
        $this->assertStringContainsString('<th scope="col">Property</th><th scope="col">Occupied</th>', $html);
        $this->assertStringContainsString(
            '<th scope="row"><a href="/landlord/properties/abc">Stand 204 Hillside</a></th>'
                . '<td>2</td><td>1</td><td>1</td><td>1</td><td>0</td><td>5</td>',
            $html,
        );

        $this->assertStringContainsString('class="chart-empty"', Chart::waffle('Units', [['label' => 'Empty', 'cells' => []]]));
    }

    // ------------------------------------------------------------------ timeline of windows

    public function testTimelineDrawsWindowsAgainstTodayWithWhatEachMeansNow(): void
    {
        $html = Chart::timeline('Access windows', [
            ['label' => 'ZRP-2026-0014', 'start' => '2026-09-10', 'end' => '2026-10-09', 'status' => 'approved', 'href' => '/zrp/requests/a'],
            ['label' => 'ZRP-2026-0009', 'start' => '2026-08-20', 'end' => '2026-09-18', 'status' => 'expired', 'note' => 'Case closed'],
            ['label' => 'ZRP-2026-0019', 'start' => '2026-09-28', 'end' => '2026-10-20', 'status' => 'approved'],
            ['label' => 'ZRP-2026-0011', 'start' => '2026-08-01', 'end' => '2026-09-25', 'status' => 'revoked'],
            ['label' => 'ZRP-2026-0002', 'start' => '2026-08-03', 'end' => '2026-08-30', 'status' => 'closed'],
        ], ['today' => '2026-09-25', 'domain' => 'zrp', 'id' => 'tl']);

        preg_match_all(
            '/<rect class="chart-mark chart-span ([^"]+)" x="([\d.]+)%" y="(\d+)" width="([\d.]+)%" height="16" rx="4"/',
            $html,
            $bars,
            PREG_SET_ORDER,
        );
        $this->assertCount(5, $bars);
        $colours = ['st-good', 's-other', 'st-good is-upcoming', 'st-critical', 's-other'];
        $this->assertSame($colours, array_column($bars, 1), 'colour from the badge map');
        $this->assertSame(['22', '70', '118', '166', '214'], array_column($bars, 3), 'label-over-bar rows, 16px bars');
        // The axis runs Monday 27 Jul to Sunday 25 Oct (91 days); 10 Sep is day 45.
        $this->assertSame('49.45', $bars[0][2]);
        $this->assertSame('32.97', $bars[0][4], '30 days of 91, the end day included');
        preg_match_all('/<text class="chart-cap chart-cap--end" x="8" y="12">([^<]+)</', $html, $ends);
        $this->assertSame(['14 days left', 'Ended 18 Sep', 'Starts in 3 days', 'Ends today', 'Ended 30 Aug'], $ends[1]);
        $this->assertMatchesRegularExpression('/<line class="chart-today" x1="66\.48%"/', $html, 'the Today rule mid-way through day 60 of 91');
        $this->assertStringContainsString('>Today</text>', $html);
        $this->assertStringContainsString('>Sep</text>', $html, 'month ticks on a long axis');

        // Legend: one key per colour, statuses that share a colour share it.
        $this->assertStringContainsString('<span>Approved</span>', $html);
        $this->assertStringContainsString('<span>Expired or closed</span>', $html);
        $this->assertStringContainsString('chart-glyph st-critical', $html);

        // Readout, description and table.
        $this->assertStringContainsString(
            '{&quot;n&quot;:&quot;Window&quot;,&quot;v&quot;:&quot;10 Sep – 9 Oct&quot;,&quot;c&quot;:&quot;&quot;,&quot;p&quot;:1}',
            $html,
        );
        $this->assertStringContainsString(
            'Timeline of 5 windows from 27 Jul 2026 to 25 Oct 2026. Today is 25 Sep. 2 open now; the next to close is ZRP-2026-0011 on 25 Sep'
                . ' (Ends today).',
            $html,
        );
        $this->assertStringContainsString(
            '<th scope="col">Item</th><th scope="col">Starts</th><th scope="col">Ends</th><th scope="col">Status</th><th scope="col">Now</th>'
                . '<th scope="col">Note</th>',
            $html,
        );
        $this->assertStringContainsString(
            '<th scope="row"><a href="/zrp/requests/a">ZRP-2026-0014</a></th><td>10 Sep 2026</td><td>9 Oct 2026</td><td>Approved</td>'
                . '<td>14 days left</td><td>—</td>',
            $html,
        );

        $weeks = Chart::timeline('Short', [
            ['label' => 'A', 'start' => '2026-09-21', 'end' => '2026-09-30', 'status' => 'good', 'statusLabel' => 'Open'],
        ], ['today' => '2026-09-25']);
        $this->assertStringContainsString('>21 Sep</text>', $weeks, 'weekly ticks on a short axis');
        $this->assertStringContainsString('<span>Open</span>', $weeks);
        $this->assertStringContainsString('class="chart-empty"', Chart::timeline('None', [['label' => 'Broken', 'start' => 'soon', 'end' => '']]));

        // A caller's end text is what the bar, the readout and the description all say.
        $told = Chart::timeline('Told', [
            ['label' => 'A', 'start' => '2026-09-21', 'end' => '2026-09-30', 'status' => 'good', 'statusLabel' => 'Open', 'endText' => '4 days left'],
        ], ['today' => '2026-09-25']);
        $this->assertStringContainsString('the next to close is A on 30 Sep (4 days left).', $told);
        $this->assertStringNotContainsString('5 days left', $told);
    }

    public function testTheNewBuildersEscapeEverything(): void
    {
        $x = self::HOSTILE;
        $outputs = [
            Chart::grouped($x, [$x, 'b'], [['name' => $x, 'values' => [1, 2]], ['name' => 'y', 'values' => [2, 1]]], [
                'subtitle' => $x, 'xLabel' => $x,
            ]),
            Chart::calendar($x, ['2026-09-21' => 3], ['today' => '2026-09-25', 'unit' => $x, 'subtitle' => $x, 'xLabel' => $x, 'valueLabel' => $x]),
            Chart::waffle($x, [['label' => $x, 'href' => $x, 'cells' => [$x, 'a']]], [
                'states' => ['a' => ['label' => $x, 'status' => 'good']], 'unit' => $x, 'groupLabel' => $x,
            ]),
            Chart::timeline($x, [[
                'label' => $x, 'start' => '2026-09-01', 'end' => '2026-09-30', 'status' => $x, 'statusLabel' => $x, 'note' => $x,
                'endText' => $x, 'href' => $x,
            ]], ['today' => '2026-09-25', 'xLabel' => $x]),
        ];
        foreach ($outputs as $html) {
            $this->assertStringNotContainsString('<script>', $html);
            $this->assertStringNotContainsString('" onmouseover="', $html);
            $this->assertStringContainsString('&lt;script&gt;', $html);
            $this->assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html);
        }
    }

    /**
     * @return list<string>
     */
    private function barPaths(string $html): array
    {
        preg_match_all('/class="chart-mark chart-bar [a-z0-9-]+" d="([^"]+)"/', $html, $m);

        return $m[1];
    }

    // ------------------------------------------------------------------ analytics builders (TC46, TC51)

    public function testMissingOptionNamesASuppressedValueInsteadOfADash(): void
    {
        $bars = Chart::bars('Household size', ['1 person' => 8, '2 people' => null, '3 people' => 10], [
            'orientation' => 'horizontal',
            'missing' => 'Fewer than 5',
        ]);
        $this->assertStringContainsString('<th scope="row">2 people</th><td>Fewer than 5</td>', $bars);
        $this->assertStringContainsString('>Fewer than 5</text>', $bars, 'the row cap says it too');
        $this->assertStringNotContainsString('data-value="0"', $bars, 'a suppressed cell is never drawn as zero');

        $grouped = Chart::grouped('Moves', ['Q1', 'Q2'], ['In' => [7, null], 'Out' => [6, 9]], ['missing' => 'Fewer than 5']);
        $this->assertStringContainsString('<th scope="row">Q2</th><td>Fewer than 5</td><td>9</td>', $grouped);

        $plain = Chart::bars('Gaps', ['a' => 1, 'b' => null], ['orientation' => 'horizontal']);
        $this->assertStringContainsString('<td>—</td>', $plain, 'without the option a gap is still a dash');
    }

    public function testPyramidDrawsTwoSidesFromTheCentreAndWithholdsATotalThatWouldRevealASuppressedSide(): void
    {
        $html = self::gallery()['pyramid'];
        $this->assertStringContainsString('data-chart="pyramid"', $html);
        $this->assertStringContainsString('<span>Children</span>', $html);
        $this->assertStringContainsString('<span>Others</span>', $html);
        $this->assertStringContainsString('chart-svg--pyramid', $html);
        $this->assertStringContainsString('<th scope="row">25–64</th><td>3</td><td>41</td><td>44</td>', $html);
        $this->assertStringContainsString('<th scope="row">0–14</th><td>19</td><td>Fewer than 5</td><td>Fewer than 5</td>', $html);
        $this->assertStringContainsString('M4000,0H', $html, 'the left side is drawn forward from its tip');
        $this->assertStringContainsString('M-4000,0H', $html, 'the right side is drawn back from its tip');
        $this->assertSame(3, substr_count($html, 'class="chart-hit"'), 'one keyboard target per band');
        $this->assertStringContainsString('not shown (Fewer than 5)', $html, 'the description names the hidden figure');

        $empty = Chart::pyramid('None', ['a'], ['name' => 'L', 'values' => [null]], ['name' => 'R', 'values' => [0]]);
        $this->assertStringContainsString('chart-empty', $empty);
    }

    public function testHeatTableShadesWithinEachColumnAndNeverColoursASuppressedCell(): void
    {
        $html = Chart::heatTable('Areas', [
            ['key' => 'hh', 'label' => 'Households'],
            ['key' => 'rsi', 'label' => 'Index', 'missing' => '–', 'missingLabel' => 'Not enough data'],
            ['key' => 'total', 'label' => 'Total', 'shade' => false],
        ], [
            ['label' => 'A', 'cells' => ['hh' => 100, 'rsi' => 60, 'total' => 5]],
            ['label' => 'B', 'cells' => ['hh' => 10, 'rsi' => null, 'total' => 0]],
            ['label' => 'C', 'cells' => ['hh' => null, 'rsi' => 80, 'total' => 7]],
            ['label' => 'D', 'cells' => ['hh' => 0, 'rsi' => 70, 'total' => 9]],
        ]);
        $this->assertStringContainsString('data-chart="heat"', $html);
        $this->assertStringContainsString('<table class="chart-heat table-keep">', $html);
        $this->assertStringContainsString('<th scope="row">A</th>', $html);
        $swatch = static fn (int $step, int $value): string => '/chart-heat-swatch ramp-' . $step . '"[^>]*><\/span><data value="' . $value . '">/';
        $this->assertMatchesRegularExpression($swatch(5, 100), $html, 'the column maximum is the darkest step');
        $this->assertMatchesRegularExpression($swatch(1, 10), $html, 'the column minimum is the lightest');
        $this->assertMatchesRegularExpression($swatch(1, 60), $html, 'each column has its own scale');
        $this->assertStringContainsString(
            '<td class="chart-heat-cell is-missing"><span aria-hidden="true">&lt;5</span><span class="sr-only">Fewer than 5</span></td>',
            $html,
        );
        $this->assertStringContainsString('<span class="sr-only">Not enough data</span>', $html);
        $this->assertStringContainsString('chart-heat-swatch is-zero', $html, 'a zero is the grid tone');
        $total = '<td class="chart-heat-cell is-total"><data value="9">9</data></td>';
        $this->assertStringContainsString($total, $html, 'an unshaded column has no swatch');
        $this->assertStringContainsString('Fewer than 5: not shown', $html, 'the key explains the suppression');
        $this->assertDoesNotMatchRegularExpression('/is-missing"><span class="chart-heat-swatch/', $html);

        $this->assertStringContainsString('chart-empty', Chart::heatTable('None', [['key' => 'a', 'label' => 'A']], []));
    }

    public function testAnalyticsBuildersEscapeText(): void
    {
        $x = self::HOSTILE;
        foreach (
            [
                Chart::pyramid($x, [$x], ['name' => $x, 'values' => [3]], ['name' => $x, 'values' => [4]], ['subtitle' => $x, 'missing' => $x]),
                Chart::heatTable($x, [['key' => 'a', 'label' => $x, 'missing' => $x]], [
                    ['label' => $x, 'sub' => $x, 'href' => $x, 'cells' => ['a' => null]],
                ], [
                    'rowHeader' => $x,
                ]),
            ] as $html
        ) {
            $this->assertStringNotContainsString('<script>', $html);
            $this->assertStringNotContainsString('" onmouseover="', $html);
        }
    }
}
