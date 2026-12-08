<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Server-rendered analytics charts: accessible, CSP-safe inline SVG (docs/design-system.md §3 and "Chart API").
 *
 * Every builder returns an HTML string that a view echoes as-is:
 *
 *   <?= Chart::line('Verifications per day', $days, [['name' => 'Verifications', 'values' => $counts]]) ?>
 *
 * What the output guarantees by construction:
 *   - Text is escaped with e(). Colour is a class (.s1–.s5, .s-other, .st-good…, .ramp-1…) that
 *     public/assets/css/charts.css resolves from tokens. There is never a style="" attribute or a gradient.
 *   - Geometry is SVG attributes only. Horizontal positions are percentages of the plot and vertical ones
 *     are pixels, so a chart reflows with its container while text, strokes, dots and bar thickness keep
 *     their true sizes (lines and areas are drawn in a stretched inner <svg> with non-scaling strokes).
 *   - A chart is a <figure> with a <figcaption>, one <svg role="img"> with <title>/<desc>, a legend when
 *     it has two or more series, and a <details> table view. Tooltips (charts.js) never gate a value.
 *   - Pointer and keyboard targets (≥ 24px, tabindex="0") live in a transparent overlay <svg class="chart-hits">,
 *     so the drawing stays a single image for assistive technology while each data point is reachable.
 */
final class Chart
{
    /** Chart text size in px (charts.css: .chart-svg text); used for layout estimates. */
    public const FONT_SIZE = 12.0;

    /** Bars and columns are never thicker than this (px). */
    public const MAX_THICKNESS = 24;

    /** Rounded data-end radius (px); the baseline end is always square. */
    public const RADIUS = 4;

    /** Surface gap between touching marks (px). */
    public const GAP = 2;

    /** Minimum pointer/keyboard target size (px). */
    public const MIN_HIT = 24;

    /**
     * Minimum container widths (px) of the label tiers: narrow, small, medium, large, wide. charts.css switches
     * tier with container queries at 380, 480, 620 and 760px; labels are thinned so they fit the tier's narrowest width.
     */
    private const TIERS = ['n' => 280, 's' => 380, 'm' => 480, 'l' => 620, 'w' => 760];

    /** Axis charts: top and bottom padding of the plot (px) — charts.css .chart-svg / .chart-svg--caps. */
    private const PAD_TOP = 16;
    private const PAD_TOP_CAPS = 24;
    private const PAD_BOTTOM = 32;

    private const STATUSES = ['good', 'warning', 'serious', 'critical'];

    /** Appended to the label of a period still in progress (tooltip, table, description). */
    private const PARTIAL_NOTE = ' (to date)';

    /**
     * Ink for text or glyphs set inside a filled mark: the higher-contrast of ink (#000) and paper (#fff)
     * against the fill (WCAG, computed for each token in docs/design-system.md §3).
     */
    private const INK_ON = [
        's1' => 'ink', 's2' => 'paper', 's3' => 'ink', 's4' => 'paper', 's5' => 'paper', 's-other' => 'ink',
        'st-good' => 'ink', 'st-warning' => 'ink', 'st-serious' => 'ink', 'st-critical' => 'paper',
        'ramp-1' => 'ink', 'ramp-2' => 'ink', 'ramp-3' => 'ink', 'ramp-4' => 'paper', 'ramp-5' => 'paper',
    ];

    private static int $sequence = 0;

    // ------------------------------------------------------------------ figures (numbers, not plots)

    /**
     * A KPI stat tile in the app's one stat family (.stat, app.css §9). ONE anatomy on every dashboard:
     * the sentence-case label row (with a link arrow only when the tile is a link), the auto-compacted
     * figure (1,284 / 12.9K) with an optional sparkline beside it (the de-emphasis colour, latest point in
     * the accent), then exactly one sub-line (the signed delta pill and a hint), which is always emitted,
     * empty when there is nothing to say, so every tile reserves its height. The delta is coloured by
     * whether that direction is good. There are no decorative icon chips: 'icon' is accepted and ignored.
     *
     *   <div class="stat [is-zero|is-attention]">
     *     <div class="stat-label"><a href="…">Label</a></div>
     *     <div class="stat-figure"><div class="stat-value"><data value="37">37</data></div><svg class="chart-spark stat-trend">…</svg></div>
     *     <div class="stat-meta"><span class="chart-delta is-up is-bad">…</span><span class="stat-hint">since yesterday</span></div>
     *   </div>
     *
     * States: 'zero' is automatic when the value is 0 (muted and lighter: nothing is waiting; pass
     * 'zero' => false to keep a zero at full weight); 'attention' => true makes an ink tile for the one
     * queue that needs action now (ignored while the tile is zero). With 'href' the whole tile is the link.
     * 'sparkPoints' sets how many of the latest spark values are drawn (default 12, 2–31); 'partial' => true
     * marks the latest spark point as a period still in progress (today so far: a hollow end, a lighter
     * last segment). A sparkline is for every tile in a row or for none (app.css hides it in a mixed row).
     *
     * @param array{delta?: int|float|string, deltaGood?: bool, deltaSuffix?: string, spark?: list<int|float|null>,
     *     sparkPoints?: int, partial?: bool, hint?: string, icon?: string, href?: string, format?: string,
     *     suffix?: string, zero?: bool, attention?: bool, class?: string} $opts
     */
    public static function statTile(string $label, int|float|string $value, array $opts = []): string
    {
        $suffix = (string) ($opts['suffix'] ?? '');
        $display = self::figureValue($value, ['suffix' => ''] + $opts, true)
            . (trim($suffix) !== '' ? '<span class="stat-unit">' . e(trim($suffix)) . '</span>' : '');
        $label = self::sentenceCase($label);
        $href = isset($opts['href']) ? (string) $opts['href'] : '';

        $zero = array_key_exists('zero', $opts)
            ? (bool) $opts['zero']
            : is_numeric($value) && abs((float) $value) < 1e-12;
        $state = $zero ? ' is-zero' : (!empty($opts['attention']) ? ' is-attention' : '');

        $head = '<div class="stat-label">'
            . ($href !== '' ? '<a href="' . e($href) . '">' . e($label) . '</a>' : '<span>' . e($label) . '</span>')
            . '</div>';

        $figure = '<div class="stat-value">' . $display . '</div>';
        if (isset($opts['spark']) && is_array($opts['spark'])) {
            $points = max(2, min(31, (int) ($opts['sparkPoints'] ?? 12)));
            $spark = self::sparkline(array_slice(array_values($opts['spark']), -$points), [
                'class' => 'stat-trend',
                'partial' => !empty($opts['partial']),
            ]);
            if ($spark !== '') {
                $figure = '<div class="stat-figure">' . $figure . $spark . '</div>';
            }
        }

        // The one sub-line: always present (empty when there is nothing to say), so tiles share a height.
        $delta = self::delta($opts);
        $hint = isset($opts['hint']) ? (string) $opts['hint'] : '';
        $meta = '<div class="stat-meta">' . $delta
            . ($hint !== '' ? '<span class="stat-hint">' . e($hint) . '</span>' : '') . '</div>';

        return '<div class="' . self::classes('stat' . $state, $opts) . '">'
            . $head
            . $figure
            . $meta
            . '</div>';
    }

    /**
     * The one hero figure a view leads with (≥ 48px, Manrope, proportional figures).
     *
     * @param array{suffix?: string, delta?: int|float|string, deltaGood?: bool, deltaSuffix?: string,
     *     format?: string, class?: string} $opts
     */
    public static function hero(string $label, int|float|string $value, string $sub = '', array $opts = []): string
    {
        $suffix = (string) ($opts['suffix'] ?? '');
        $display = self::figureValue($value, ['suffix' => ''] + $opts, false);
        $delta = self::delta($opts);

        return '<div class="' . self::classes('chart-hero', $opts) . '">'
            . '<p class="chart-hero-label">' . e(self::sentenceCase($label)) . '</p>'
            . '<p class="chart-hero-value">' . $display
            . ($suffix !== '' ? '<span class="chart-hero-unit">' . e($suffix) . '</span>' : '') . '</p>'
            . ($sub !== '' || $delta !== ''
                ? '<p class="chart-hero-sub">' . $delta . ($sub !== '' ? '<span>' . e($sub) . '</span>' : '') . '</p>'
                : '')
            . '</div>';
    }

    /**
     * A meter: a ratio against a limit. A plain meter is ink on a neutral track (--chart-track), so it never
     * adds a third green beside status colours. With 'status' the fill carries severity on a lighter track of
     * its own hue (and a status icon + label appear, so colour never works alone); 'slot' => 1–5 draws it in a
     * categorical series colour when the meter IS a series. 'valueText' replaces the percentage headline
     * when the quantity itself reads better ("85 days", "4.0 / 5"); the percentage stays in aria-valuetext.
     *
     * @param array{status?: string, statusLabel?: string, slot?: int|string, unit?: string, hint?: string,
     *     valueText?: string, id?: string, decimals?: int, class?: string} $opts
     */
    public static function meter(string $label, int|float $value, int|float $max, array $opts = []): string
    {
        $id = self::id($opts, 'meter');
        $max = max(0, $max);
        $ratio = $max > 0 ? min(1.0, max(0.0, $value / $max)) : 0.0;
        $status = self::status($opts['status'] ?? null);
        $class = match (true) {
            $status !== null => 'st-' . $status,
            isset($opts['slot']) => self::markClass(['slot' => $opts['slot']], 0, false),
            default => 'mk-ink',
        };
        $percent = self::number($ratio * 100, (int) ($opts['decimals'] ?? ($ratio * 100 < 10 && $ratio > 0 ? 1 : 0))) . '%';
        $unit = isset($opts['unit']) ? ' ' . (string) $opts['unit'] : '';
        $of = self::number($value, self::allWhole([$value]) ? 0 : 1) . ' of ' . self::number($max, self::allWhole([$max]) ? 0 : 1) . $unit;
        $hint = isset($opts['hint']) ? (string) $opts['hint'] : $of;
        $headline = isset($opts['valueText']) && (string) $opts['valueText'] !== '' ? (string) $opts['valueText'] : $percent;

        $statusHtml = '';
        if ($status !== null) {
            $statusLabel = (string) ($opts['statusLabel'] ?? ucfirst($status));
            $statusHtml = '<span class="chart-status">' . self::glyph($status) . '<span>' . e($statusLabel) . '</span></span>';
        }

        return '<div class="' . self::classes('chart-meter ' . $class, $opts) . '" role="meter" id="' . e($id) . '"'
            . ' aria-labelledby="' . e($id) . '-label" aria-valuemin="0" aria-valuemax="' . e(self::f($max)) . '"'
            . ' aria-valuenow="' . e(self::f(min(max($value, 0), $max))) . '" aria-valuetext="' . e($percent . ', ' . $of) . '">'
            . '<div class="chart-meter-head"><span class="chart-meter-label" id="' . e($id) . '-label">' . e(self::sentenceCase($label)) . '</span>'
            . '<span class="chart-meter-value">' . e($headline) . '</span></div>'
            . '<svg class="chart-meter-svg" height="8" aria-hidden="true" focusable="false">'
            . '<rect class="chart-meter-track" x="0" y="0" width="100%" height="8" rx="4"/>'
            . ($ratio > 0 ? '<rect class="chart-meter-fill" x="0" y="0" width="' . self::f($ratio * 100) . '%" height="8" rx="4"/>' : '')
            . '</svg>'
            . '<div class="chart-meter-foot"><span>' . e($hint) . '</span>' . $statusHtml . '</div>'
            . '</div>';
    }

    /**
     * An inline sparkline: the trend in the de-emphasis colour, the latest point in the accent.
     * Decorative (aria-hidden) unless opts 'label' names it. 'partial' => true (or 'partialFrom' => index)
     * marks the latest point(s) as a period still in progress: a lighter last segment and a hollow end.
     *
     * @param list<int|float|null> $values
     * @param array{label?: string, height?: int, class?: string, partial?: bool, partialFrom?: int} $opts
     */
    public static function sparkline(array $values, array $opts = []): string
    {
        $values = array_values(array_map(static fn ($v): int|float|null => is_numeric($v) ? $v + 0 : null, $values));
        $numbers = array_values(array_filter($values, static fn ($v): bool => $v !== null));
        if (count($numbers) < 2) {
            return '';
        }
        $height = max(12, (int) ($opts['height'] ?? 28));
        $lo = (float) min($numbers);
        $hi = (float) max($numbers);
        $n = count($values);
        $y = static fn (float $v): float => $hi > $lo ? 2 + ($hi - $v) / ($hi - $lo) * ($height - 4) : $height / 2;
        $x = static fn (int $i): float => $n === 1 ? 500 : $i / ($n - 1) * 1000;
        $partial = self::partialFrom($opts, $n);
        [$complete, $inProgress] = self::splitPartial($values, $partial);
        $lines = '<path class="chart-spark-line" d="' . self::pathFor($complete, $x, $y)['line'] . '" vector-effect="non-scaling-stroke"/>';
        if ($inProgress !== null) {
            $lines .= '<path class="chart-spark-line is-partial" d="' . self::pathFor($inProgress, $x, $y)['line']
                . '" vector-effect="non-scaling-stroke"/>';
        }

        $lastIndex = array_key_last(array_filter($values, static fn ($v): bool => $v !== null));
        $lastX = $n === 1 ? 50 : $lastIndex / ($n - 1) * 100;
        $a11y = isset($opts['label'])
            ? 'role="img" aria-label="' . e((string) $opts['label'] . ($partial !== null ? self::PARTIAL_NOTE : '')) . '"'
            : 'aria-hidden="true"';

        return '<svg class="' . self::classes('chart-spark', $opts) . '" height="' . ($height + 8) . '" ' . $a11y . ' focusable="false">'
            . '<svg class="chart-spark-plot" x="0" y="0" width="100%" height="' . $height . '" viewBox="0 0 1000 ' . $height
            . '" preserveAspectRatio="none" overflow="visible">' . $lines . '</svg>'
            . '<circle class="chart-spark-dot' . ($partial !== null && $lastIndex >= $partial ? ' is-partial' : '') . '" cx="'
            . self::f($lastX) . '%" cy="' . self::f($y((float) $values[$lastIndex])) . '" r="4"/>'
            . '</svg>';
    }

    // ------------------------------------------------------------------ charts

    /**
     * Trend over time: 1–4 series of 2px lines. A single series gets a 10% wash; every series ends in a dot
     * with a surface ring and (when the ends do not collide) a direct label.
     *
     * @param list<string> $labels  x positions, e.g. dates ("12 Sep")
     * @param array<int|string, mixed> $series  [['name' => …, 'values' => [...], 'slot' => 1–5|'other'], …]
     *                                          or ['Name' => [...], …]
     * @param array<string, mixed> $opts  subtitle, height, format (number|percent|compact), suffix, decimals,
     *                                    yMin, yMax, area, xLabel, tipLabels, partial, partialFrom, empty, summary,
     *                                    heading, panel, id, class
     */
    public static function line(string $title, array $labels, array $series, array $opts = []): string
    {
        $id = self::id($opts, 'chart');
        $missing = self::missing($opts);
        $labels = array_values(array_map('strval', $labels));
        $n = count($labels);
        $rows = self::normaliseSeries($series, $n, false);
        if (count($rows) > 4) {
            throw new \InvalidArgumentException('A line chart carries at most four series: facet or fold the rest.');
        }
        $values = self::collect($rows);
        if ($n === 0 || $values === []) {
            return self::emptyFigure($id, 'line', $title, $opts);
        }
        $partial = self::partialFrom($opts, $n);
        [$tipLabels, $tableLabels] = self::pointLabels($labels, $opts, $partial);

        $fmt = self::formatter($opts, $values);
        $integer = self::allWhole($values) || ($opts['format'] ?? '') === 'compact';
        $lo = isset($opts['yMin']) ? (float) $opts['yMin'] : min(0.0, (float) min($values));
        $hi = isset($opts['yMax']) ? (float) $opts['yMax'] : max(0.0, (float) max($values));
        $ticks = self::axisTicks($lo, $hi, $integer, $opts);
        $tickFmt = self::tickFormatter($opts, $ticks);
        $tlo = (float) $ticks[0];
        $thi = (float) $ticks[count($ticks) - 1];
        $plotH = self::plotHeight($opts, 200);
        $y = static fn (float $v): float => $plotH - ($v - $tlo) / (($thi - $tlo) ?: 1) * $plotH;
        $xs = [];
        for ($i = 0; $i < $n; $i++) {
            $xs[] = $n === 1 ? 50.0 : $i / ($n - 1) * 100;
        }

        $single = count($rows) === 1;
        $area = (bool) ($opts['area'] ?? $single);

        // Direct labels at the line ends: the value for one series, the name for several — dropped when two
        // ends would collide (the legend and the tooltip carry identity then; labels are never stacked).
        $ends = [];
        foreach ($rows as $row) {
            $last = $row['values'][$n - 1];
            if ($last !== null) {
                $ends[] = [
                    'y' => $y((float) $last),
                    'text' => $single ? $fmt($last) : $row['name'],
                    'class' => $single ? 'chart-end' : 'chart-end chart-end-name',
                ];
            }
        }
        if (!$single) {
            $ys = array_column($ends, 'y');
            sort($ys);
            for ($i = 1; $i < count($ys); $i++) {
                if ($ys[$i] - $ys[$i - 1] < 16) {
                    $ends = [];
                    break;
                }
            }
        }
        $endWidth = 0.0;
        foreach ($ends as $end) {
            $endWidth = max($endWidth, self::textWidth($end['text'], self::FONT_SIZE, true));
        }

        $tickWidth = max(array_map(static fn ($t): float => self::textWidth($tickFmt($t)), $ticks));
        $pl = self::step8($tickWidth + 12, 12);
        $pr = $ends !== [] ? self::step8($endWidth + 20, 20) : 8;
        $height = self::PAD_TOP + $plotH + self::PAD_BOTTOM;
        $svgClass = 'chart-svg pl-' . ($pl / 8) . ' pr-' . ($pr / 8) . (!$single && $ends !== [] ? ' has-end-names' : '');

        // Marks.
        $plot = '';
        foreach ($rows as $row) {
            $paths = self::pathFor($row['values'], static fn (int $i): float => $xs[$i] * 10, $y, $plotH);
            if ($area && $paths['area'] !== '') {
                $plot .= '<path class="chart-area ' . $row['class'] . '" d="' . $paths['area'] . '"/>';
            }
        }
        foreach ($rows as $row) {
            // A partial (to-date) period is drawn as a lighter last segment, so a month-to-date value never
            // reads as a real drop.
            [$complete, $inProgress] = self::splitPartial($row['values'], $partial);
            $paths = self::pathFor($complete, static fn (int $i): float => $xs[$i] * 10, $y, $plotH);
            if ($paths['line'] !== '') {
                $plot .= '<path class="chart-line ' . $row['class'] . '" d="' . $paths['line'] . '" vector-effect="non-scaling-stroke"'
                    . ' data-label="' . e($row['name']) . '"/>';
            }
            if ($inProgress !== null) {
                $partialPath = self::pathFor($inProgress, static fn (int $i): float => $xs[$i] * 10, $y, $plotH)['line'];
                if ($partialPath !== '') {
                    $plot .= '<path class="chart-line is-partial ' . $row['class'] . '" d="' . $partialPath
                        . '" vector-effect="non-scaling-stroke" data-label="' . e($row['name'] . self::PARTIAL_NOTE) . '"/>';
                }
            }
        }
        $dots = '';
        foreach ($rows as $row) {
            foreach (self::isolatedPoints($row['values']) as $i) {
                $dots .= '<circle class="chart-dot chart-dot--sm ' . $row['class'] . ($partial !== null && $i >= $partial ? ' is-partial' : '')
                    . '" cx="' . self::f($xs[$i]) . '%" cy="' . self::f($y((float) $row['values'][$i])) . '" r="4"/>';
            }
            $lastIndex = self::lastIndex($row['values']);
            if ($lastIndex !== null) {
                $v = $row['values'][$lastIndex];
                $dots .= '<circle class="chart-dot ' . $row['class'] . ($partial !== null && $lastIndex >= $partial ? ' is-partial' : '')
                    . '" cx="' . self::f($xs[$lastIndex]) . '%" cy="' . self::f($y((float) $v)) . '" r="5" data-label="'
                    . e($tipLabels[$lastIndex]) . '" data-value="' . e($fmt($v)) . '" data-tip="' . e($row['name'] . ': ' . $fmt($v)) . '"/>';
            }
        }
        $endLabels = '';
        foreach ($ends as $end) {
            $endLabels .= '<text class="' . $end['class'] . '" x="12" y="' . self::f($end['y'] + 4) . '">' . e($end['text']) . '</text>';
        }

        $svg = self::svgOpen($id, $svgClass, $height, $title, self::describeLine($labels, $rows, $fmt) . self::describePartial($labels, $partial))
            . self::grid($ticks, $y, $tickFmt, true)
            . '<g class="chart-reveal"><svg class="chart-plot" x="0" y="0" width="100%" height="' . $plotH . '" viewBox="0 0 1000 '
            . $plotH . '" preserveAspectRatio="none" overflow="visible">' . $plot . '</svg></g>'
            . '<g class="chart-dots">' . $dots . '</g>'
            . ($endLabels !== ''
                ? '<svg class="chart-ends" x="100%" y="0" width="1" height="' . $plotH . '" overflow="visible">' . $endLabels . '</svg>'
                : '')
            . self::xAxis($labels, $xs, $plotH + 22, $pl, $pr, true)
            . '</svg>';

        // Overlay: one band per x position (the crosshair finds the X), with a readout of every series.
        $hits = '';
        for ($i = 0; $i < $n; $i++) {
            $left = $i === 0 ? 0.0 : ($xs[$i - 1] + $xs[$i]) / 2;
            $right = $i === $n - 1 ? 100.0 : ($xs[$i] + $xs[$i + 1]) / 2;
            $readout = [];
            $hoverDots = '';
            foreach ($rows as $row) {
                $v = $row['values'][$i];
                $readout[] = ['n' => $row['name'], 'v' => $v === null ? $missing : $fmt($v), 'c' => $row['class']];
                if ($v !== null) {
                    $hoverDots .= '<circle class="chart-hover-dot ' . $row['class'] . '" cx="' . self::f($xs[$i]) . '%" cy="'
                        . self::f($y((float) $v)) . '" r="5"/>';
                }
            }
            $inner = '<rect class="chart-hit-area" x="' . self::f($left) . '%" y="' . -self::PAD_TOP . '" width="' . self::f($right - $left)
                . '%" height="' . $height . '" rx="8"/>'
                . '<line class="chart-crosshair" x1="' . self::f($xs[$i]) . '%" x2="' . self::f($xs[$i]) . '%" y1="0" y2="' . $plotH . '"/>'
                . $hoverDots;
            $hits .= self::hit($i, $tipLabels[$i], $readout, $single, $inner);
        }

        $keys = array_map(static fn (array $r): array => ['name' => $r['name'], 'class' => $r['class']], $rows);
        $legend = $single && $partial === null ? '' : self::legend($single ? [] : $keys, 'line', $partial !== null);
        $table = self::table($title, array_merge([(string) ($opts['xLabel'] ?? 'Period')], array_column($rows, 'name')), array_map(
            static fn (int $i): array => array_merge([$tableLabels[$i]], array_map(
                static fn (array $r): string => $r['values'][$i] === null ? $missing : $fmt($r['values'][$i]),
                $rows,
            )),
            range(0, $n - 1),
        ));

        return self::figure($id, 'line', $title, $opts, $legend, $svg . self::hitLayer($svgClass, $height, $title, $hits), $table);
    }

    /**
     * Magnitude by category: one series of bars in slot 1 (or 'slot'), ≤ 24px thick, 4px rounded data-end,
     * square baseline, value at the tip. 'emphasis' => index highlights one bar and greys the rest.
     * Orientation is automatic (horizontal when category names are long or many) unless forced.
     *
     * @param array<int|string, mixed> $rows  [['label' => …, 'value' => …], …] or ['Label' => value, …]
     * @param array<string, mixed> $opts  subtitle, orientation (auto|vertical|horizontal), emphasis, slot, format,
     *                                    suffix, decimals, height, xLabel, tipLabels, partial, partialFrom, valueLabel,
     *                                    empty, summary, heading, panel, id; tickLabels (vertical only: what the x-axis
     *                                    prints under each bar, '' for none, e.g. a day name at each midnight of an
     *                                    hourly series, while the labels still name every bar for the readout)
     */
    public static function bars(string $title, array $rows, array $opts = []): string
    {
        $id = self::id($opts, 'chart');
        $missing = self::missing($opts);
        $items = self::normaliseRows($rows);
        $values = array_values(array_filter(array_column($items, 'value'), static fn ($v): bool => $v !== null));
        if ($items === [] || $values === []) {
            return self::emptyFigure($id, 'bars', $title, $opts);
        }
        $labels = array_column($items, 'label');
        $orientation = (string) ($opts['orientation'] ?? 'auto');
        if ($orientation !== 'vertical' && $orientation !== 'horizontal') {
            $orientation = self::fitsVertically($labels) ? 'vertical' : 'horizontal';
        }
        $fmt = self::formatter($opts, $values);
        $slot = self::markClass(['slot' => $opts['slot'] ?? 1], 0, false);
        $emphasis = isset($opts['emphasis']) ? (int) $opts['emphasis'] : null;
        $partial = self::partialFrom($opts, count($items));
        [$tipLabels, $tableLabels] = self::pointLabels($labels, $opts, $partial);
        $classes = [];
        foreach ($items as $i => $item) {
            $classes[] = $emphasis === null || $emphasis === $i ? $slot : 's-other';
        }

        $body = $orientation === 'horizontal'
            ? self::horizontalBars($id, $title, $items, $classes, $fmt, $emphasis, $tipLabels, $partial, self::yMax($opts), self::missing($opts))
            : self::verticalBars($id, $title, $items, $classes, $fmt, $emphasis, $opts, $tipLabels, $partial);

        $table = self::table($title, [(string) ($opts['xLabel'] ?? 'Category'), (string) ($opts['valueLabel'] ?? 'Value')], array_map(
            static fn (array $item, string $label): array => [$label, $item['value'] === null ? $missing : $fmt($item['value'])],
            $items,
            $tableLabels,
        ));
        $legend = $partial !== null ? self::legend([], 'rect', true) : '';

        return self::figure($id, 'bars', $title, ['orientation' => $orientation] + $opts, $legend, $body, $table);
    }

    /**
     * Part-to-whole / outcome breakdowns: stacked bars with a 2px surface gap between segments and a legend.
     * 'status' => true colours each series by its 'status' (good|warning|serious|critical) with icons in the
     * legend; 'percent' => true shows each stack as shares of 100%. In horizontal rows only the LARGEST segment
     * of each row carries a direct label (never a number on every segment), and only where it fits;
     * 'labels' => 'all' labels every segment that fits. The legend, tooltip and table carry the rest.
     *
     * @param list<string> $categories
     * @param array<int|string, mixed> $series  [['name' => …, 'values' => [...], 'slot' => …|'status' => …], …]
     * @param array<string, mixed> $opts  subtitle, status, percent, orientation (auto|vertical|horizontal), labels
     *                                    (largest|all), format, suffix, decimals, height, xLabel, empty, summary,
     *                                    heading, panel, id
     */
    public static function stacked(string $title, array $categories, array $series, array $opts = []): string
    {
        $id = self::id($opts, 'chart');
        $categories = array_values(array_map('strval', $categories));
        $n = count($categories);
        $status = !empty($opts['status']);
        $rows = self::normaliseSeries($series, $n, $status);
        if (count($rows) > 6) {
            throw new \InvalidArgumentException('A stacked chart carries at most six series: fold the tail into "Other".');
        }
        $totals = [];
        for ($i = 0; $i < $n; $i++) {
            $totals[$i] = 0.0;
            foreach ($rows as $row) {
                $totals[$i] += max(0.0, (float) ($row['values'][$i] ?? 0));
            }
        }
        if ($n === 0 || $rows === [] || array_sum($totals) <= 0) {
            return self::emptyFigure($id, 'stacked', $title, $opts);
        }

        $fmt = self::formatter($opts, array_merge(self::collect($rows), $totals));
        $percent = !empty($opts['percent']);
        $orientation = (string) ($opts['orientation'] ?? 'auto');
        if ($orientation !== 'vertical' && $orientation !== 'horizontal') {
            $orientation = self::fitsVertically($categories) ? 'vertical' : 'horizontal';
        }
        $share = static fn (float $v, float $total): string => self::number($total > 0 ? $v / $total * 100 : 0, 0) . '%';
        $partial = self::partialFrom($opts, $n);
        [$tipLabels, $tableLabels] = self::pointLabels($categories, $opts, $partial);
        $ctx = ['tips' => $tipLabels, 'partial' => $partial, 'yMax' => $percent ? 0.0 : self::yMax($opts)];

        $body = $orientation === 'horizontal'
            ? self::horizontalStacks($id, $title, $categories, $rows, $totals, $fmt, $share, $percent, ($opts['labels'] ?? '') === 'all', $ctx)
            : self::verticalStacks($id, $title, $categories, $rows, $totals, $fmt, $share, $percent, $opts, $ctx);

        $legend = self::legend(
            array_map(static fn (array $r): array => ['name' => $r['name'], 'class' => $r['class']], $rows),
            $status ? 'status' : 'rect',
            $partial !== null,
        );
        $table = self::table(
            $title,
            array_merge([(string) ($opts['xLabel'] ?? 'Category')], array_column($rows, 'name'), ['Total']),
            array_map(static fn (int $i): array => array_merge(
                [$tableLabels[$i]],
                array_map(static fn (array $r): string => $r['values'][$i] === null ? '—' : $fmt($r['values'][$i]), $rows),
                [$fmt($totals[$i])],
            ), range(0, $n - 1)),
        );

        return self::figure($id, 'stacked', $title, ['orientation' => $orientation] + $opts, $legend, $body, $table);
    }

    /**
     * Grouped (side-by-side) columns: 2–4 series per category, each bar ≤ 24px with a 4px rounded data-end,
     * touching bars of one group separated by the 2px surface gap, a legend and a y-axis (values live in the
     * readout and the table; a cap on every bar would be a number on every point). Use it to compare a few
     * series category by category (submitted, approved and rejected per week); use stacked() when the series
     * add up to a whole. Colour follows the entity: pass a fixed 'slot' per series when a filter can remove one;
     * 'status' => true colours each series by its 'status' instead (with glyphs in the legend).
     *
     * @param list<string> $categories
     * @param array<int|string, mixed> $series  [['name' => …, 'values' => [...], 'slot' => 1–5|'other'|'status' => …], …]
     * @param array<string, mixed> $opts  subtitle, status, format (number|percent|compact|bytes), suffix, decimals,
     *                                    height, yMax, xLabel, tipLabels, partial, partialFrom, empty, summary,
     *                                    heading, panel, id, class
     */
    public static function grouped(string $title, array $categories, array $series, array $opts = []): string
    {
        $id = self::id($opts, 'chart');
        $missing = self::missing($opts);
        $categories = array_values(array_map('strval', $categories));
        $n = count($categories);
        $status = !empty($opts['status']);
        $rows = self::normaliseSeries($series, $n, $status);
        if (count($rows) > 4) {
            throw new \InvalidArgumentException('Grouped columns carry at most four series: stack, facet or fold the rest.');
        }
        $values = self::collect($rows);
        if ($n === 0 || $rows === [] || $values === [] || max(array_map(static fn ($v): float => abs((float) $v), $values)) <= 0) {
            return self::emptyFigure($id, 'grouped', $title, $opts);
        }
        $k = count($rows);
        $partial = self::partialFrom($opts, $n);
        [$tipLabels, $tableLabels] = self::pointLabels($categories, $opts, $partial);
        $fmt = self::formatter($opts, $values);
        $integer = self::allWhole($values) || ($opts['format'] ?? '') === 'compact';
        $ticks = self::axisTicks(min(0.0, (float) min($values)), max(0.0, (float) max($values), self::yMax($opts)), $integer, $opts);
        $tickFmt = self::tickFormatter($opts, $ticks);
        $lo = (float) $ticks[0];
        $hi = (float) $ticks[count($ticks) - 1];
        $plotH = self::plotHeight($opts, 200);
        $y = static fn (float $v): float => $plotH - ($v - $lo) / (($hi - $lo) ?: 1) * $plotH;
        $zero = $y(0.0);

        $pl = self::step8(max(array_map(static fn ($t): float => self::textWidth($tickFmt($t)), $ticks)) + 12, 12);
        $pr = self::step8(max(8.0, self::textWidth($categories[$n - 1]) / 2 - (self::TIERS['n'] - 16) / $n / 2), 20);
        // A group fills at most 80% of its band, gaps included. Bars are sized per width tier and emitted once
        // per distinct thickness, each set tagged with the tiers it fits (lt-n … lt-w, as row labels are), so a
        // wide card gets 24px bars and a phone thin ones, never touching the next group.
        $variants = [];
        foreach (self::TIERS as $tier => $container) {
            $band = ($container - $pl - $pr) / $n;
            $variants[(int) max(4, min(self::MAX_THICKNESS, floor(($band * 0.8 - ($k - 1) * self::GAP) / $k)))][] = 'lt-' . $tier;
        }
        $height = self::PAD_TOP + $plotH + self::PAD_BOTTOM;
        $svgClass = 'chart-svg pl-' . ($pl / 8) . ' pr-' . ($pr / 8);

        $xs = [];
        $marks = '';
        for ($i = 0; $i < $n; $i++) {
            $xs[$i] = ($i + 0.5) / $n * 100;
            $bars = '';
            foreach ($variants as $thickness => $tiers) {
                $set = '';
                foreach ($rows as $j => $row) {
                    $v = $row['values'][$i];
                    if ($v === null || abs($y((float) $v) - $zero) < 0.5) {
                        continue;
                    }
                    $offset = ($j - ($k - 1) / 2) * ($thickness + self::GAP);
                    $set .= '<path class="chart-mark chart-bar ' . $row['class'] . ($partial !== null && $i >= $partial ? ' is-partial' : '')
                        . '" d="' . self::columnPath($thickness, $zero, $y((float) $v), true, $offset) . '"'
                        . self::markData($i, $row['name'], $fmt($v), $tipLabels[$i] . ' · ' . $row['name'] . ': ' . $fmt($v)) . '/>';
                }
                $bars .= count($variants) > 1 ? '<g class="chart-tiered ' . implode(' ', $tiers) . '">' . $set . '</g>' : $set;
            }
            $marks .= '<svg class="chart-col chart-anchor" x="' . self::f($xs[$i]) . '%" y="0" width="1" height="' . $plotH
                . '" overflow="visible" data-i="' . $i . '">' . $bars . '</svg>';
        }

        $describe = self::describeGrouped($categories, $rows, $fmt) . self::describePartial($categories, $partial);
        $svg = self::svgOpen($id, $svgClass, $height, $title, $describe)
            . self::grid($ticks, $y, $tickFmt, true)
            . '<g class="chart-rise">' . $marks . '</g>'
            . self::xAxis($categories, $xs, $plotH + 22, $pl, $pr, false)
            . '</svg>';

        $hits = '';
        for ($i = 0; $i < $n; $i++) {
            $readout = array_map(static fn (array $r): array => [
                'n' => $r['name'],
                'v' => $r['values'][$i] === null ? $missing : $fmt($r['values'][$i]),
                'c' => $r['class'],
            ], $rows);
            $inner = '<rect class="chart-hit-area" x="' . self::f($i / $n * 100) . '%" y="' . -self::PAD_TOP . '" width="'
                . self::f(100 / $n) . '%" height="' . $height . '" rx="8"/>';
            $hits .= self::hit($i, $tipLabels[$i], $readout, false, $inner);
        }

        $legend = self::legend(
            array_map(static fn (array $r): array => ['name' => $r['name'], 'class' => $r['class']], $rows),
            $status ? 'status' : 'rect',
            $partial !== null,
        );
        $table = self::table(
            $title,
            array_merge([(string) ($opts['xLabel'] ?? 'Category')], array_column($rows, 'name')),
            array_map(static fn (int $i): array => array_merge(
                [$tableLabels[$i]],
                array_map(static fn (array $r): string => $r['values'][$i] === null ? $missing : $fmt($r['values'][$i]), $rows),
            ), range(0, $n - 1)),
        );

        $body = $svg . self::hitLayer($svgClass, $height, $title, $hits);

        return self::figure($id, 'grouped', $title, ['orientation' => 'vertical'] + $opts, $legend, $body, $table);
    }

    /**
     * A calendar heatmap: one square per day (Monday to Sunday down, weeks across), the latest week on the
     * right, coloured in five quantised steps of the validated ordinal green ramp (--ramp-1…5; a day with
     * none is the grid hairline tone), month names on top, Mon / Wed / Fri on the left, a "Less … More"
     * key with each step's lower bound, and a takeaway beside it (busiest day, daily average, days with
     * none). Cells are 14px on a 16px pitch (the 2px surface gap) at every width: a container too narrow for
     * every week shows the latest 26 (39- and 53-week calendars), then the latest 13 (phones); the table
     * view always lists every week.
     *
     * Status mode: with 'states', each day carries a categorical STATE instead of a count (an integrity run's
     * outcome: clean, anchors pending, mismatch found), drawn in the reserved status colours with the state's
     * glyph on the square, a legend in place of the "Less … More" key, and its own takeaway (statusCalendar()).
     * The numeric mode is untouched by it.
     *
     * @param array<string, mixed> $daily  'Y-m-d' => count (a missing day is 0); in status mode 'Y-m-d' => state
     *                                     key, or ['state' => key, 'rows' => […], 'note' => '…'] (statusCalendar())
     * @param array<string, mixed> $opts  end (Y-m-d, default yesterday), includeToday (end today, today's cell
     *                                    drawn as a period still in progress), today (Y-m-d, default the clock),
     *                                    weeks (1–53, default 26), unit ('checks') and unitOne ('check'),
     *                                    thresholds (lower bounds of steps 2–5, to share a scale), valueLabel,
     *                                    xLabel, subtitle, summary (array, or false for none), empty, heading,
     *                                    panel, id, class; status mode: states, none, facts, recordedLabel
     */
    public static function calendar(string $title, array $daily, array $opts = []): string
    {
        if (isset($opts['states']) && is_array($opts['states'])) {
            return self::statusCalendar($title, $daily, $opts);
        }
        $id = self::id($opts, 'chart');
        [$today, $includeToday, $end, $weeks, $start] = self::calendarSpan($opts);
        $unit = trim((string) ($opts['unit'] ?? ''));
        $unitOne = trim((string) ($opts['unitOne'] ?? (str_ends_with($unit, 's') ? substr($unit, 0, -1) : $unit)));
        $say = static fn (int|float $v, bool $none = false): string => $none && abs((float) $v) < 1e-9 && $unit !== ''
            ? 'No ' . $unit
            : self::number($v, self::allWhole([$v]) ? 0 : 1) . ($unit !== '' ? ' ' . (abs((float) $v - 1) < 1e-9 ? $unitOne : $unit) : '');

        $days = [];
        for ($d = $start, $i = 0; $d <= $end; $d = $d->modify('+1 day'), $i++) {
            $raw = $daily[$d->format('Y-m-d')] ?? null;
            $days[] = [
                'date' => $d,
                'value' => is_numeric($raw) ? max(0, $raw + 0) : 0,
                'col' => intdiv($i, 7),
                'row' => $i % 7,
                'partial' => $includeToday && $d->format('Y-m-d') === $today->format('Y-m-d'),
            ];
        }
        $values = array_column($days, 'value');
        $total = array_sum($values);
        if ($days === [] || $total <= 0) {
            return self::emptyFigure($id, 'calendar', $title, $opts);
        }
        $max = max($values);
        $bounds = self::calendarBounds($max, $opts['thresholds'] ?? null);
        $step = static function (int|float $v) use ($bounds): int {
            if ($v <= 0) {
                return 0;
            }
            $s = 1;
            foreach ($bounds as $k => $bound) {
                if ($v >= $bound) {
                    $s = $k + 2;
                }
            }

            return $s;
        };
        $whole = self::allWhole(array_merge($values, $bounds));
        $ranges = self::calendarRanges($bounds, $whole);

        // Geometry: 14px cells on a 16px pitch, right-anchored so a narrow container keeps the latest weeks.
        $frame = self::calendarFrame($start, $end, $weeks);
        $cell = $frame['cell'];
        $pitch = $frame['pitch'];
        $top = $frame['top'];
        $colX = $frame['colX'];
        $colClass = $frame['colClass'];

        $cells = '';
        $hits = '';
        $lastIndex = count($days) - 1;
        // The busiest day; of days that tie, the latest complete one (the most recent is the one a reader acts
        // on, and it is inside the latest weeks that a narrow container still draws).
        $busiest = 0;
        foreach ($days as $i => $day) {
            if ($day['value'] > $days[$busiest]['value'] || ($day['value'] == $days[$busiest]['value'] && !$day['partial'])) {
                $busiest = $i;
            }
        }
        $byCol = [];
        foreach ($days as $i => $day) {
            $byCol[$day['col']][] = $i;
        }
        foreach ($byCol as $col => $indices) {
            $colCells = '';
            $colHits = '';
            foreach ($indices as $i) {
                $day = $days[$i];
                $s = $step($day['value']);
                $class = $s === 0 ? 'is-zero' : 'ramp-' . $s;
                $short = $day['date']->format('D j M') . ($day['partial'] ? self::PARTIAL_NOTE : '');
                $long = $day['date']->format('l j F Y') . ($day['partial'] ? self::PARTIAL_NOTE : '');
                $value = $say($day['value'], true);
                $x = $colX((int) $col);
                $y = $top + $day['row'] * $pitch;
                // A calendar has up to 371 days: a cell carries only its index (the hover emphasis), and its hit the
                // readout (charts.js keys the tooltip with the cell's step colour).
                $colCells .= '<rect class="chart-mark chart-cell ' . $class . ($day['partial'] ? ' is-partial' : '') . '" x="' . $x . '" y="' . $y
                    . '" width="' . $cell . '" height="' . $cell . '" rx="3" data-i="' . $i . '"/>';
                $colHits .= '<g class="chart-hit chart-hit-cell" tabindex="' . ($i === $lastIndex ? '0' : '-1') . '" role="img" aria-label="'
                    . e($long . ': ' . $value) . '" data-i="' . $i . '" data-label="' . e($short) . '" data-value="' . e($value)
                    . '" data-tip="' . e($short . ' · ' . $value) . '"><rect class="chart-hit-area" x="' . ($x - 1) . '" y="' . ($y - 1)
                    . '" width="' . $pitch . '" height="' . $pitch . '" rx="4"/></g>';
            }
            $cls = $colClass((int) $col);
            $cells .= '<g class="cal-wk' . $cls . '">' . $colCells . '</g>';
            $hits .= '<g class="cal-wk' . $cls . '">' . $colHits . '</g>';
        }

        $complete = array_values(array_filter($days, static fn (array $d): bool => !$d['partial']));
        $average = $complete !== [] ? array_sum(array_column($complete, 'value')) / count($complete) : 0;
        $none = count(array_filter($values, static fn ($v): bool => $v <= 0));
        $rangeText = $start->format('j M Y') . ' to ' . $end->format('j M Y') . ($includeToday ? self::PARTIAL_NOTE : '');
        $busiestDay = $days[$busiest];
        $describe = 'Calendar heatmap of ' . ($unit !== '' ? $unit : 'values') . ' per day over ' . $weeks . ' ' . ($weeks === 1 ? 'week' : 'weeks')
            . ', ' . $rangeText . ': ' . $say($total) . ' in total. Busiest day: ' . $busiestDay['date']->format('l j F Y') . ', '
            . $say($busiestDay['value']) . '. ' . $none . ' of ' . count($days) . ' days had none. Darker cells mean more: '
            . implode(', ', array_column($ranges, 'say')) . '.';

        [$svg, $hitLayer] = self::calendarSvgs($id, $title, $describe, $frame, $cells, $hits);

        $keys = '';
        foreach ($ranges as $range) {
            $keys .= '<li><svg class="chart-key" viewBox="0 0 12 12" aria-hidden="true" focusable="false"><rect class="chart-key-rect '
                . $range['class'] . '" x="0" y="0" width="12" height="12" rx="2.5"/></svg><span aria-hidden="true">' . e($range['from'])
                . '</span><span class="chart-sr">' . e($range['say'] . ($unit !== '' ? ' ' . $unit : '')) . '</span></li>';
        }
        $scale = '<div class="chart-cal-scale"><span class="chart-cal-scale-end" aria-hidden="true">Less</span>'
            . '<ul class="chart-cal-keys" aria-label="' . e('Colour scale' . ($unit !== '' ? ', ' . $unit . ' per day' : '')) . '">' . $keys . '</ul>'
            . '<span class="chart-cal-scale-end" aria-hidden="true">More</span></div>';
        $facts = '<dl class="chart-cal-facts">'
            . '<div><dt>Busiest day</dt><dd>' . e($busiestDay['date']->format('D j M'))
            . '<span>' . e($say($busiestDay['value'])) . '</span></dd></div>'
            . '<div><dt>Daily average</dt><dd>' . e(self::number($average, $average < 10 && !self::allWhole([$average]) ? 1 : 0)) . '</dd></div>'
            . '<div><dt>Days with none</dt><dd>' . e(self::number($none)) . '<span>of ' . e(self::number(count($days))) . '</span></dd></div>'
            . '</dl>';
        $body = '<div class="chart-cal"><div class="chart-cal-main"><div class="chart-cal-plot">' . $svg . $hitLayer . '</div>' . $scale . '</div>'
            . $facts . '</div>';

        // Table view: one row per week, with its busiest and quietest day.
        $tableRows = [];
        foreach ($byCol as $indices) {
            $first = $days[$indices[0]]['date'];
            $last = $days[$indices[count($indices) - 1]]['date'];
            $weekValues = array_map(static fn (int $i): int|float => $days[$i]['value'], $indices);
            $hiI = $indices[(int) array_search(max($weekValues), $weekValues, true)];
            $loI = $indices[(int) array_search(min($weekValues), $weekValues, true)];
            $partialWeek = $includeToday && $days[$indices[count($indices) - 1]]['partial'];
            $tableRows[] = [
                self::dayRange($first, $last) . ($partialWeek ? self::PARTIAL_NOTE : ''),
                self::number(array_sum($weekValues), $whole ? 0 : 1),
                $days[$hiI]['date']->format('D j M') . ', ' . self::number($days[$hiI]['value'], $whole ? 0 : 1),
                $days[$loI]['date']->format('D j M') . ', ' . self::number($days[$loI]['value'], $whole ? 0 : 1),
            ];
        }
        $table = self::table($title, [
            (string) ($opts['xLabel'] ?? 'Week'),
            (string) ($opts['valueLabel'] ?? ($unit !== '' ? ucfirst($unit) : 'Total')),
            'Busiest day',
            'Quietest day',
        ], $tableRows);

        if (!array_key_exists('summary', $opts)) {
            $opts['summary'] = [
                'value' => $total,
                'label' => ($unit !== '' ? $unit . ' in ' : 'in ') . $weeks . ' ' . ($weeks === 1 ? 'week' : 'weeks'),
            ];
        } elseif ($opts['summary'] === false) {
            unset($opts['summary']);
        }
        $opts['class'] = trim('cal-fit-' . $frame['fit'] . ' ' . (string) ($opts['class'] ?? ''));

        return self::figure($id, 'calendar', $title, ['orientation' => null] + $opts, '', $body, $table);
    }

    /**
     * The calendar's status mode (calendar() with 'states'): one 14px square per day in the colour of its STATE,
     * with the state's glyph drawn on it so colour never works alone, on the numeric calendar's grid (the same
     * geometry, narrow-container fits, targets and keyboard grid). A day without a state is the grid tone, as a
     * day with none. The legend (every state with its number of days, then the days without one) takes the place
     * of the "Less … More" key, above the grid like every chart's legend; the takeaway beside the grid is the
     * latest day with a state and how many days have one ('facts' replaces it); the table lists every week with
     * its days per state and the days that have one.
     *
     * 'states' maps each state key, in legend order, to its 'label', a chart 'status' (good, warning, serious,
     * critical, or none for the neutral grey; pass chart_status() so a state wears its pill's colour) and a
     * 'glyph' drawn on its square: check, cross, dot, dash or solid (by default check for good, cross for
     * critical, dash for none, dot otherwise). Status colours are reserved: the states must MEAN good or bad.
     *
     * A day is a state key, or ['state' => key, 'rows' => …, 'note' => …] where rows are the readout's lines:
     * ['state' => key, 'value' => '1 run'] (keyed in that state's colour) or ['text' => 'Last run 14:32'] (a
     * plain fact); the note is added to the day's accessible label. An unknown key counts as no state.
     *
     * @param array<string, mixed> $daily
     * @param array<string, mixed> $opts  states, none (the label of a day without a state, default "No record"),
     *                                    facts (list of ['label' => …, 'value' => …, 'sub' => …]), recordedLabel
     *                                    (the default fact's label), and the calendar's options
     */
    private static function statusCalendar(string $title, array $daily, array $opts): string
    {
        $id = self::id($opts, 'chart');
        [$today, $includeToday, $end, $weeks, $start] = self::calendarSpan($opts);
        $states = [];
        foreach ((array) $opts['states'] as $key => $state) {
            $state = is_array($state) ? $state : ['label' => (string) $state];
            $status = (string) ($state['status'] ?? 'none');
            $glyph = (string) ($state['glyph'] ?? match ($status) {
                'good' => 'check',
                'critical' => 'cross',
                'none' => 'dash',
                default => 'dot',
            });
            $states[(string) $key] = [
                'label' => (string) ($state['label'] ?? self::humanise((string) $key)),
                'class' => self::status($status) !== null ? 'st-' . $status : 's-other',
                'glyph' => in_array($glyph, ['solid', 'check', 'cross', 'dot', 'dash'], true) ? $glyph : 'solid',
            ];
        }
        $noneLabel = (string) ($opts['none'] ?? 'No record');

        $days = [];
        for ($d = $start, $i = 0; $d <= $end; $d = $d->modify('+1 day'), $i++) {
            $raw = $daily[$d->format('Y-m-d')] ?? null;
            $key = is_array($raw) ? (string) ($raw['state'] ?? '') : (is_string($raw) ? $raw : '');
            $days[] = [
                'date' => $d,
                'state' => isset($states[$key]) ? $key : null,
                'rows' => is_array($raw) && is_array($raw['rows'] ?? null) ? $raw['rows'] : [],
                'note' => is_array($raw) ? trim((string) ($raw['note'] ?? '')) : '',
                'col' => intdiv($i, 7),
                'row' => $i % 7,
                'partial' => $includeToday && $d->format('Y-m-d') === $today->format('Y-m-d'),
            ];
        }
        $recorded = array_values(array_filter($days, static fn (array $day): bool => $day['state'] !== null));
        if ($recorded === []) {
            return self::emptyFigure($id, 'calendar', $title, $opts);
        }
        $counts = array_fill_keys(array_keys($states), 0);
        foreach ($recorded as $day) {
            $counts[$day['state']]++;
        }
        $noneCount = count($days) - count($recorded);
        $sayDays = static fn (int $n): string => self::number($n) . ' ' . ($n === 1 ? 'day' : 'days');

        $frame = self::calendarFrame($start, $end, $weeks);
        $pitch = $frame['pitch'];
        $colX = $frame['colX'];
        $colClass = $frame['colClass'];
        $lastIndex = count($days) - 1;
        $byCol = [];
        foreach ($days as $i => $day) {
            $byCol[$day['col']][] = $i;
        }
        $cells = '';
        $hits = '';
        foreach ($byCol as $col => $indices) {
            $colCells = '';
            $colHits = '';
            foreach ($indices as $i) {
                $day = $days[$i];
                $state = $day['state'] !== null ? $states[$day['state']] : null;
                $label = $state['label'] ?? $noneLabel;
                $short = $day['date']->format('D j M') . ($day['partial'] ? self::PARTIAL_NOTE : '');
                $long = $day['date']->format('l j F Y') . ($day['partial'] ? self::PARTIAL_NOTE : '');
                $x = $colX((int) $col);
                $y = $frame['top'] + $day['row'] * $pitch;
                $colCells .= $state !== null
                    ? self::statusCell($state, $x, $y, $i, $day['partial'])
                    : '<rect class="chart-mark chart-cell is-zero' . ($day['partial'] ? ' is-partial' : '') . '" x="' . $x . '" y="' . $y
                        . '" width="' . $frame['cell'] . '" height="' . $frame['cell'] . '" rx="3" data-i="' . $i . '"/>';
                // The readout: the day's lines when the caller gave them (under a "date · state" head), else the state.
                $readout = [];
                foreach ($day['rows'] as $row) {
                    if (is_array($row) && isset($row['state']) && isset($states[(string) $row['state']])) {
                        $rowState = $states[(string) $row['state']];
                        $readout[] = ['n' => $rowState['label'], 'v' => (string) ($row['value'] ?? ''), 'c' => $rowState['class']];
                    } elseif (is_array($row) && isset($row['text'])) {
                        $readout[] = ['n' => (string) $row['text'], 'v' => (string) ($row['value'] ?? ''), 'c' => '', 'p' => 1];
                    }
                }
                $aria = $long . ': ' . $label . '.' . ($day['note'] !== '' ? ' ' . $day['note'] : '');
                $colHits .= '<g class="chart-hit chart-hit-cell" tabindex="' . ($i === $lastIndex ? '0' : '-1') . '" role="img" aria-label="'
                    . e($aria) . '" data-i="' . $i . '" data-label="' . e($readout !== [] ? $short . ' · ' . $label : $short) . '" data-value="'
                    . e($label) . '" data-tip="' . e($short . ' · ' . $label) . '"'
                    . ($readout !== []
                        ? ' data-rows="' . e((string) json_encode($readout, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '"'
                        : '')
                    . '><rect class="chart-hit-area" x="' . ($x - 1) . '" y="' . ($y - 1) . '" width="' . $pitch . '" height="' . $pitch
                    . '" rx="4"/></g>';
            }
            $cls = $colClass((int) $col);
            $cells .= '<g class="cal-wk' . $cls . '">' . $colCells . '</g>';
            $hits .= '<g class="cal-wk' . $cls . '">' . $colHits . '</g>';
        }

        $latest = $recorded[count($recorded) - 1];
        $latestLabel = $states[$latest['state']]['label'];
        $rangeText = $start->format('j M Y') . ' to ' . $end->format('j M Y') . ($includeToday ? self::PARTIAL_NOTE : '');
        $breakdown = [];
        foreach ($states as $key => $state) {
            $breakdown[] = $state['label'] . ' ' . $sayDays($counts[$key]);
        }
        $describe = 'Status calendar over ' . $weeks . ' ' . ($weeks === 1 ? 'week' : 'weeks') . ', ' . $rangeText . ': '
            . self::number(count($recorded)) . ' of ' . self::number(count($days)) . ' days have a state. ' . implode(', ', $breakdown)
            . '; ' . $noneLabel . ' ' . $sayDays($noneCount) . '. Latest: ' . $latest['date']->format('l j F Y')
            . ($latest['partial'] ? self::PARTIAL_NOTE : '') . ', ' . $latestLabel . '.';

        [$svg, $hitLayer] = self::calendarSvgs($id, $title, $describe, $frame, $cells, $hits);

        // Legend: every state with its days (a state no day has is still named: the reader learns the scale).
        $legendItems = '';
        foreach ($states as $key => $state) {
            $legendItems .= '<li class="chart-legend-item"><svg class="chart-key chart-key--unit" viewBox="0 0 14 14" aria-hidden="true"'
                . ' focusable="false">' . self::unitMark($state, 0, 0, 14) . '</svg><span>' . e($state['label']) . '</span>'
                . '<span class="chart-legend-count">' . e(self::number($counts[$key])) . '</span></li>';
        }
        $legendItems .= '<li class="chart-legend-item"><svg class="chart-key chart-key--unit" viewBox="0 0 14 14" aria-hidden="true"'
            . ' focusable="false"><rect class="chart-key-rect is-zero" x="0" y="0" width="14" height="14" rx="3"/></svg><span>'
            . e($noneLabel) . '</span><span class="chart-legend-count">' . e(self::number($noneCount)) . '</span></li>';
        $legend = '<ul class="chart-legend" aria-label="Legend: days per state">' . $legendItems . '</ul>';

        $facts = [];
        if (isset($opts['facts']) && is_array($opts['facts'])) {
            foreach ($opts['facts'] as $fact) {
                if (is_array($fact) && isset($fact['label'])) {
                    $facts[] = [(string) $fact['label'], (string) ($fact['value'] ?? ''), (string) ($fact['sub'] ?? '')];
                }
            }
        } else {
            $facts = [
                ['Latest', $latest['date']->format('D j M'), $latestLabel],
                [(string) ($opts['recordedLabel'] ?? 'Days with a record'), self::number(count($recorded)), 'of ' . self::number(count($days))],
            ];
        }
        $factsHtml = '';
        foreach ($facts as [$factLabel, $factValue, $factSub]) {
            $factsHtml .= '<div><dt>' . e($factLabel) . '</dt><dd>' . e($factValue) . ($factSub !== '' ? '<span>' . e($factSub) . '</span>' : '')
                . '</dd></div>';
        }
        $body = '<div class="chart-cal"><div class="chart-cal-main"><div class="chart-cal-plot">' . $svg . $hitLayer . '</div></div>'
            . ($factsHtml !== '' ? '<dl class="chart-cal-facts">' . $factsHtml . '</dl>' : '') . '</div>';

        // Table view: one row per week, its days per state, and the days that have one.
        $tableRows = [];
        foreach ($byCol as $indices) {
            $first = $days[$indices[0]]['date'];
            $last = $days[$indices[count($indices) - 1]]['date'];
            $partialWeek = $includeToday && $days[$indices[count($indices) - 1]]['partial'];
            $weekCounts = array_fill_keys(array_keys($states), 0);
            $weekNone = 0;
            $named = [];
            foreach ($indices as $i) {
                $key = $days[$i]['state'];
                if ($key === null) {
                    $weekNone++;
                    continue;
                }
                $weekCounts[$key]++;
                $named[] = $days[$i]['date']->format('D j M') . ($days[$i]['partial'] ? self::PARTIAL_NOTE : '') . ': ' . $states[$key]['label'];
            }
            $tableRows[] = array_merge(
                [self::dayRange($first, $last) . ($partialWeek ? self::PARTIAL_NOTE : '')],
                array_map(static fn (int $n): string => self::number($n), array_values($weekCounts)),
                [self::number($weekNone), $named === [] ? '—' : implode('; ', $named)],
            );
        }
        $table = self::table($title, array_merge(
            [(string) ($opts['xLabel'] ?? 'Week')],
            array_column($states, 'label'),
            [$noneLabel, 'Days'],
        ), $tableRows);

        if (!array_key_exists('summary', $opts)) {
            $opts['summary'] = ['value' => count($recorded), 'label' => 'of ' . self::number(count($days)) . ' days recorded'];
        } elseif ($opts['summary'] === false) {
            unset($opts['summary']);
        }
        $opts['class'] = trim('cal-fit-' . $frame['fit'] . ' chart-cal-status ' . (string) ($opts['class'] ?? ''));

        return self::figure($id, 'calendar', $title, ['orientation' => null] + $opts, $legend, $body, $table);
    }

    /**
     * A unit matrix (waffle): one 14px rounded square per unit, units grouped under small labels (a property
     * and its units), each unit coloured by its state. 'states' maps each state to its label and colour, in
     * legend and drawing order: ['occupied' => ['label' => 'Occupied', 'status' => 'good'], 'vacant' =>
     * ['label' => 'Vacant', 'slot' => 'other', 'glyph' => 'hollow'], …]. 'status' takes a chart status (good,
     * warning, serious, critical, or none for the neutral grey: pass chart_status() so a state wears its pill's
     * colour); 'slot' a categorical slot (1–5 or 'other'). 'glyph' marks the unit itself so colour never works
     * alone: solid (default), hollow (an outline), partial (lighter fill and outline, like a period to date),
     * check, cross, dot or dash. A state missing from the map is counted as "Other".
     *
     * Groups flow and wrap with the container; each group is one focusable target whose readout lists its
     * states, and a group 'href' makes its label a link. The legend carries every state's count.
     *
     * @param list<array{label: string, href?: string|null, cells: list<string>}> $groups
     * @param array<string, mixed> $opts  states, columns (units per row, default 10), sort (default true: units
     *                                    in state order), unit ('units') and unitOne, groupLabel (the table's first
     *                                    heading), subtitle, summary, empty, heading, panel, id, class
     */
    public static function waffle(string $title, array $groups, array $opts = []): string
    {
        $id = self::id($opts, 'chart');
        $states = [];
        foreach ((array) ($opts['states'] ?? []) as $key => $state) {
            $state = is_array($state) ? $state : ['label' => (string) $state];
            $status = isset($state['status']) ? (string) $state['status'] : null;
            $class = $status !== null
                ? ($status === 'none' ? 's-other' : (self::status($status) !== null ? 'st-' . $status : 's-other'))
                : self::markClass(['slot' => $state['slot'] ?? 'other'], 0, false);
            $glyph = (string) ($state['glyph'] ?? ($status === 'none' ? 'hollow' : 'solid'));
            $states[(string) $key] = [
                'label' => (string) ($state['label'] ?? self::humanise((string) $key)),
                'class' => $class,
                'glyph' => in_array($glyph, ['solid', 'hollow', 'partial', 'check', 'cross', 'dot', 'dash'], true) ? $glyph : 'solid',
            ];
        }
        $states['_other'] = ['label' => 'Other', 'class' => 's-other', 'glyph' => 'dash'];
        $order = array_flip(array_keys($states));
        $unit = trim((string) ($opts['unit'] ?? 'units'));
        $unitOne = trim((string) ($opts['unitOne'] ?? (str_ends_with($unit, 's') ? substr($unit, 0, -1) : $unit)));
        $columns = max(1, min(40, (int) ($opts['columns'] ?? 10)));
        $sort = !array_key_exists('sort', $opts) || (bool) $opts['sort'];

        $clean = [];
        $counts = array_fill_keys(array_keys($states), 0);
        foreach ($groups as $group) {
            if (!is_array($group)) {
                continue;
            }
            $cells = [];
            foreach ((array) ($group['cells'] ?? []) as $cellState) {
                $key = isset($states[(string) $cellState]) && (string) $cellState !== '_other' ? (string) $cellState : '_other';
                $cells[] = $key;
                $counts[$key]++;
            }
            if ($sort) {
                usort($cells, static fn (string $a, string $b): int => $order[$a] <=> $order[$b]);
            }
            $clean[] = [
                'label' => (string) ($group['label'] ?? ''),
                'href' => isset($group['href']) ? (string) $group['href'] : '',
                'cells' => $cells,
            ];
        }
        $totalUnits = array_sum($counts);
        if ($clean === [] || $totalUnits === 0) {
            return self::emptyFigure($id, 'waffle', $title, $opts);
        }
        $used = array_filter($counts, static fn (int $c, string $key): bool => $c > 0 || $key !== '_other', ARRAY_FILTER_USE_BOTH);
        $say = static fn (int $v): string => self::number($v) . ' ' . ($v === 1 ? $unitOne : $unit);

        $out = '';
        foreach ($clean as $g => $group) {
            $n = count($group['cells']);
            $readout = [];
            $parts = [];
            foreach ($used as $key => $unused) {
                $c = count(array_keys($group['cells'], $key, true));
                if ($c > 0) {
                    $readout[] = ['n' => $states[$key]['label'], 'v' => self::number($c), 'c' => $states[$key]['class']];
                    $parts[] = $states[$key]['label'] . ' ' . self::number($c);
                }
            }
            $readout[] = ['n' => 'Total', 'v' => $say($n), 'c' => ''];
            $aria = $group['label'] . ': ' . $say($n) . ($parts !== [] ? '. ' . implode(', ', $parts) . '.' : '.');
            $label = $group['href'] !== ''
                ? '<a href="' . e($group['href']) . '">' . e($group['label']) . '</a>'
                : '<span>' . e($group['label']) . '</span>';
            $units = '';
            foreach ($group['cells'] as $u => $key) {
                $units .= self::unitMark($states[$key], ($u % $columns) * 16, intdiv($u, $columns) * 16, 14);
            }
            $cols = min(max(1, $n), $columns);
            $rowsN = max(1, (int) ceil($n / $columns));
            $drawing = $n > 0
                ? '<svg class="chart-waffle-svg" width="' . ($cols * 16 - 2) . '" height="' . ($rowsN * 16 - 2) . '" aria-hidden="true"'
                    . ' focusable="false">' . $units . '</svg>'
                : '<span class="chart-waffle-none">No ' . e($unit) . '</span>';
            $out .= '<div class="chart-waffle-group"><p class="chart-waffle-label">' . $label
                . '<span class="chart-waffle-count" aria-hidden="true">' . e(self::number($n)) . '</span></p>'
                . '<div class="chart-hit chart-waffle-hit" tabindex="' . ($g === 0 ? '0' : '-1') . '" role="img" aria-label="' . e($aria) . '"'
                . ' data-i="' . $g . '" data-label="' . e($group['label']) . '" data-value="' . e($say($n)) . '" data-tip="' . e($aria) . '"'
                . ' data-anchor="top" data-rows="' . e((string) json_encode($readout, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '">'
                . $drawing . '</div></div>';
        }

        $legendItems = '';
        foreach ($used as $key => $count) {
            $legendItems .= '<li class="chart-legend-item">'
                . '<svg class="chart-key chart-key--unit" viewBox="0 0 14 14" aria-hidden="true" focusable="false">'
                . self::unitMark($states[$key], 0, 0, 14) . '</svg><span>' . e($states[$key]['label']) . '</span>'
                . '<span class="chart-legend-count">' . e(self::number($count)) . '</span></li>';
        }
        $legend = '<ul class="chart-legend" aria-label="Legend">' . $legendItems . '</ul>';

        $largest = 0;
        foreach ($clean as $g => $group) {
            if (count($group['cells']) > count($clean[$largest]['cells'])) {
                $largest = $g;
            }
        }
        $describe = 'Unit matrix of ' . count($clean) . ' ' . (count($clean) === 1 ? 'group' : 'groups') . ', ' . $say($totalUnits) . ': '
            . implode(', ', array_map(
                static fn (string $key): string => $states[$key]['label'] . ' ' . self::number($counts[$key]),
                array_keys($used),
            ))
            . '. Most ' . $unit . ': ' . $clean[$largest]['label'] . ', ' . self::number(count($clean[$largest]['cells'])) . '.';
        $body = '<svg class="chart-sr" role="img" aria-labelledby="' . e($id) . '-t ' . e($id) . '-d" focusable="false">'
            . '<title id="' . e($id) . '-t">' . e($title) . '</title><desc id="' . e($id) . '-d">' . e($describe) . '</desc></svg>'
            . '<div class="chart-waffle" data-hits role="group" aria-label="' . e($title . ': groups') . '">' . $out . '</div>';

        $tableRows = [];
        $links = [];
        foreach ($clean as $g => $group) {
            $row = [$group['label']];
            foreach ($used as $key => $unused) {
                $row[] = self::number(count(array_keys($group['cells'], $key, true)));
            }
            $row[] = self::number(count($group['cells']));
            $tableRows[] = $row;
            $links[$g] = $group['href'];
        }
        $table = self::table(
            $title,
            array_merge(
                [(string) ($opts['groupLabel'] ?? 'Group')],
                array_map(static fn (string $key): string => $states[$key]['label'], array_keys($used)),
                ['Total'],
            ),
            $tableRows,
            $links,
        );

        return self::figure($id, 'waffle', $title, ['orientation' => null] + $opts, $legend, $body, $table);
    }

    /**
     * A timeline of windows (Gantt): one bar per row from its start to its end day (≤ 24px, 4px rounded ends)
     * on a shared date axis, coloured by status, a "Today" rule, and at each bar's end what it means now
     * ("12 days left", "Starts in 3 days", "Ended 3 Sep"). Rows read label-over-bar, so long references and
     * names get the full width. Colour: a row's 'status' is a chart status (good, warning, serious, critical,
     * none) with 'statusLabel' for the legend, or pass opts 'domain' and the record status ('approved') and
     * chart_status() derives the colour from the badge map while label() names it. Rows that share a colour
     * share one legend key ("Expired or closed").
     *
     * @param list<array{label: string, start: string, end: string, status?: string, statusLabel?: string,
     *     href?: string|null, note?: string|null, endText?: string|null}> $rows
     * @param array<string, mixed> $opts  from, to (Y-m-d; default the rows' span and today, whole weeks), today
     *                                    (Y-m-d, default the clock), domain, xLabel (the table's first heading),
     *                                    subtitle, summary, empty, heading, panel, id, class
     */
    public static function timeline(string $title, array $rows, array $opts = []): string
    {
        $id = self::id($opts, 'chart');
        $today = self::dateOpt($opts['today'] ?? null) ?? new \DateTimeImmutable('today');
        $domain = isset($opts['domain']) ? (string) $opts['domain'] : null;
        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $start = self::dateOpt($row['start'] ?? null);
            $end = self::dateOpt($row['end'] ?? null);
            if ($start === null || $end === null) {
                continue;
            }
            if ($end < $start) {
                [$start, $end] = [$end, $start];
            }
            $raw = isset($row['status']) ? (string) $row['status'] : 'none';
            $chartStatus = $domain !== null && function_exists('chart_status') ? chart_status($domain, $raw) : $raw;
            $class = $chartStatus === 'none' || self::status($chartStatus) === null ? 's-other' : 'st-' . $chartStatus;
            $items[] = [
                'label' => (string) ($row['label'] ?? ''),
                'start' => $start,
                'end' => $end,
                'class' => $class,
                'statusLabel' => (string) ($row['statusLabel'] ?? self::humanise($raw)),
                'href' => isset($row['href']) ? (string) $row['href'] : '',
                'note' => isset($row['note']) ? trim((string) $row['note']) : '',
                'endText' => isset($row['endText']) && trim((string) $row['endText']) !== '' ? (string) $row['endText'] : null,
            ];
        }
        if ($items === []) {
            return self::emptyFigure($id, 'timeline', $title, $opts);
        }

        // The axis: the given range, or the rows' span and today, widened to whole weeks (Monday to Sunday).
        $from = self::dateOpt($opts['from'] ?? null);
        $to = self::dateOpt($opts['to'] ?? null);
        if ($from === null || $to === null) {
            $lo = min(array_merge(array_column($items, 'start'), [$today]));
            $hi = max(array_merge(array_column($items, 'end'), [$today]));
            $from ??= $lo->modify('-' . ((int) $lo->format('N') - 1) . ' days');
            $to ??= $hi->modify('+' . (7 - (int) $hi->format('N')) . ' days');
        }
        if ($to < $from) {
            [$from, $to] = [$to, $from];
        }
        $span = max(1, (int) $from->diff($to)->days + 1);
        $pct = static fn (\DateTimeImmutable $d): float => max(0.0, min(100.0, ((int) $from->diff($d)->format('%r%a')) / $span * 100));

        // Ticks: Mondays on a short axis, the 1st of each month on a long one.
        $tickDates = [];
        if ($span <= 70) {
            for ($d = $from->modify('-' . ((int) $from->format('N') - 1) . ' days'); $d <= $to; $d = $d->modify('+7 days')) {
                if ($d >= $from) {
                    $tickDates[] = $d;
                }
            }
        } else {
            for ($d = $from->modify('first day of this month'); $d <= $to; $d = $d->modify('first day of next month')) {
                if ($d >= $from) {
                    $tickDates[] = $d;
                }
            }
        }
        $tickLabels = array_map(static fn (\DateTimeImmutable $d): string => $span <= 70 ? $d->format('j M') : $d->format('M'), $tickDates);
        $tickXs = array_map($pct, $tickDates);

        $status = static function (array $item) use ($today): array {
            $days = (int) $today->diff($item['end'])->format('%r%a');
            $untilStart = (int) $today->diff($item['start'])->format('%r%a');
            if ($untilStart > 0) {
                return ['upcoming', 'Starts in ' . $untilStart . ' ' . ($untilStart === 1 ? 'day' : 'days')];
            }
            if ($days < 0) {
                return ['past', 'Ended ' . $item['end']->format('j M')];
            }

            return ['open', $days === 0 ? 'Ends today' : $days . ' ' . ($days === 1 ? 'day' : 'days') . ' left'];
        };

        $n = count($items);
        $pitch = 48;
        $thickness = 16;
        $barTop = 22;
        $plotH = $n * $pitch - 8;
        $ends = array_map(static fn (array $item): string => $item['endText'] ?? $status($item)[1], $items);
        $pr = self::step8(max(array_map(static fn (string $t): float => self::textWidth($t, self::FONT_SIZE, true), $ends)) + 12, 20);
        // The box holds its 24px top inset (the Today label) and a 32px bottom inset that carries the date axis,
        // as the other charts do; before, the axis hung below the box and "View as table" crowded it.
        $height = self::PAD_TOP_CAPS + $plotH + self::PAD_BOTTOM;
        $svgClass = 'chart-svg chart-svg--timeline pl-0 pr-' . ($pr / 8);

        $grid = '';
        foreach ($tickXs as $x) {
            $grid .= '<line class="chart-gridline" x1="' . self::f($x) . '%" x2="' . self::f($x) . '%" y1="0" y2="' . $plotH . '"/>';
        }
        $todayX = $today >= $from && $today <= $to ? $pct($today) + 0.5 / $span * 100 : null;
        $rule = $todayX !== null
            ? '<line class="chart-today" x1="' . self::f($todayX) . '%" x2="' . self::f($todayX) . '%" y1="-8" y2="' . $plotH . '"/>'
                . '<text class="chart-today-label" x="' . self::f($todayX) . '%" y="-12" text-anchor="middle">Today</text>'
            : '';

        $labels = '';
        $bars = '';
        $caps = '';
        foreach ($items as $i => $item) {
            $top = $i * $pitch;
            $x0 = $pct($item['start']);
            $x1 = $pct($item['end']->modify('+1 day'));
            $w = max(0.0, $x1 - $x0);
            $labels .= self::rowLabel($item['label'], $top + 15);
            $window = self::dayRange($item['start'], $item['end']);
            [$state] = $status($item);
            $bars .= '<rect class="chart-mark chart-span ' . $item['class'] . ($state === 'upcoming' ? ' is-upcoming' : '')
                . '" x="' . self::f($x0) . '%" y="'
                . ($top + $barTop) . '" width="' . self::f($w) . '%" height="' . $thickness . '" rx="' . self::RADIUS . '"'
                . self::markData($i, $item['label'], $ends[$i], $item['label'] . ' · ' . $window . ' · ' . $ends[$i]) . '/>';
            $caps .= '<svg class="chart-rowcap" x="' . self::f($x0 + $w) . '%" y="' . ($top + $barTop) . '" width="1" height="' . $thickness
                . '" overflow="visible" data-i="' . $i . '"><text class="chart-cap chart-cap--end" x="8" y="12">' . e($ends[$i]) . '</text></svg>';
        }
        $anchors = '';
        foreach ($items as $i => $item) {
            $anchors .= '<svg class="chart-hbar chart-anchor" x="0" y="' . ($i * $pitch + $barTop) . '" width="100%" height="' . $thickness
                . '" overflow="visible" data-i="' . $i . '"></svg>';
        }

        $open = array_values(array_filter($items, static fn (array $item): bool => $status($item)[0] === 'open'));
        usort($open, static fn (array $a, array $b): int => $a['end'] <=> $b['end']);
        // The next to close is described in the caller's end text when given, as its bar and readout say it.
        $describe = 'Timeline of ' . $n . ' ' . ($n === 1 ? 'window' : 'windows') . ' from ' . $from->format('j M Y') . ' to ' . $to->format('j M Y')
            . ($todayX !== null ? '. Today is ' . $today->format('j M') : '') . '. ' . count($open) . ' open now'
            . ($open !== []
                ? '; the next to close is ' . $open[0]['label'] . ' on ' . $open[0]['end']->format('j M')
                    . ' (' . ($open[0]['endText'] ?? $status($open[0])[1]) . ')'
                : '') . '.';
        $svg = self::svgOpen($id, $svgClass, $height, $title, $describe)
            . '<g class="chart-grid">' . $grid . '</g>'
            . '<g class="chart-reveal">' . $bars . '</g>'
            . $rule . $anchors . $labels . $caps
            . self::startAxis($tickLabels, $tickXs, $plotH + 20, $pr)
            . '</svg>';

        $hits = '';
        foreach ($items as $i => $item) {
            $readout = [
                ['n' => 'Window', 'v' => self::dayRange($item['start'], $item['end']), 'c' => '', 'p' => 1],
                ['n' => $item['statusLabel'], 'v' => $ends[$i], 'c' => $item['class']],
            ];
            if ($item['note'] !== '') {
                $readout[] = ['n' => 'Note', 'v' => $item['note'], 'c' => '', 'p' => 1];
            }
            $inner = '<rect class="chart-hit-area" x="-8" y="' . ($i * $pitch - 4) . '" width="100%" height="' . $pitch . '" rx="8"/>';
            $hits .= self::hit($i, $item['label'], $readout, false, $inner);
        }

        $keys = [];
        foreach ($items as $item) {
            $keys[$item['class']][$item['statusLabel']] = true;
        }
        $legendItems = [];
        foreach ($keys as $class => $names) {
            $list = array_keys($names);
            $last = array_pop($list);
            $legendItems[] = ['name' => $list === [] ? $last : implode(', ', $list) . ' or ' . strtolower($last), 'class' => $class];
        }
        $legend = self::legend($legendItems, 'status');
        $hasNotes = array_filter(array_column($items, 'note'), static fn (string $note): bool => $note !== '') !== [];
        $table = self::table(
            $title,
            array_merge([(string) ($opts['xLabel'] ?? 'Item'), 'Starts', 'Ends', 'Status', 'Now'], $hasNotes ? ['Note'] : []),
            array_map(static fn (array $item, string $end): array => array_merge(
                [$item['label'], $item['start']->format('j M Y'), $item['end']->format('j M Y'), $item['statusLabel'], $end],
                $hasNotes ? [$item['note'] !== '' ? $item['note'] : '—'] : [],
            ), $items, $ends),
            array_column($items, 'href'),
        );

        $body = $svg . self::hitLayer($svgClass, $height, $title, $hits);

        return self::figure($id, 'timeline', $title, ['orientation' => null] + $opts, $legend, $body, $table);
    }

    // ------------------------------------------------------------------ analytics: age pyramid and heat table

    /**
     * A population-pyramid-style chart: one row per band (pass the oldest first, so the youngest sit at the
     * base), a LEFT series growing leftwards from the centre and a RIGHT series growing rightwards, on one scale.
     * POTVMS captures no gender, so the two sides are groups the caller names (e.g. the head's children, and
     * everyone else with a recorded age). The band label sits over the centre of its row; each side's value at
     * its bar's tip; a null value (a suppressed cell) reads 'missing' ("Fewer than 5") beside the centre and draws
     * no bar. Two series in slots 1 and 2 (the validated all-pairs pair). Every row is one keyboard/pointer
     * target whose readout gives both sides and their total (the total is withheld while a side is suppressed,
     * since it would reveal it); the table view repeats every figure.
     *
     * @param list<string> $bands  row labels, top to bottom
     * @param array{name: string, values: list<int|float|null>, slot?: int} $left
     * @param array{name: string, values: list<int|float|null>, slot?: int} $right
     * @param array<string, mixed> $opts  subtitle, format, suffix, decimals, missing, xLabel, empty, summary, heading, panel,
     *                                    id, class
     */
    public static function pyramid(string $title, array $bands, array $left, array $right, array $opts = []): string
    {
        $id = self::id($opts, 'chart');
        $missing = self::missing($opts);
        $bands = array_values(array_map('strval', $bands));
        $n = count($bands);
        $sides = [
            ['name' => (string) $left['name'], 'values' => array_pad(array_values($left['values']), $n, null), 'dir' => -1,
                'class' => self::markClass(['slot' => $left['slot'] ?? 1], 0, false)],
            ['name' => (string) $right['name'], 'values' => array_pad(array_values($right['values']), $n, null), 'dir' => 1,
                'class' => self::markClass(['slot' => $right['slot'] ?? 2], 1, false)],
        ];
        $known = array_values(array_filter(
            array_merge($sides[0]['values'], $sides[1]['values']),
            static fn ($v): bool => $v !== null,
        ));
        if ($n === 0 || $known === [] || max(array_map('floatval', $known)) <= 0) {
            return self::emptyFigure($id, 'pyramid', $title, $opts);
        }
        $fmt = self::formatter($opts, $known);
        $max = max(array_map('floatval', $known));
        $text = static fn ($v): string => $v === null ? $missing : $fmt($v);
        $valueWidth = 0.0;
        foreach ($sides as $side) {
            foreach ($side['values'] as $v) {
                $valueWidth = max($valueWidth, self::textWidth($text($v), 14, true));
            }
        }
        $pad = self::step8($valueWidth + 12, 20);
        $pitch = 48;
        $thickness = 16;
        $barTop = 22;
        $height = $n * $pitch - 8;
        $svgClass = 'chart-svg chart-svg--rows chart-svg--pyramid pl-' . ($pad / 8) . ' pr-' . ($pad / 8);

        $marks = '';
        $labels = '';
        $totals = [];
        for ($i = 0; $i < $n; $i++) {
            $top = $i * $pitch;
            $labels .= '<text class="chart-rowlabel chart-pyr-band" x="50%" y="' . ($top + 15) . '" text-anchor="middle">' . e($bands[$i]) . '</text>'
                . '<line class="chart-baseline" x1="50%" x2="50%" y1="' . ($top + $barTop - 2) . '" y2="' . ($top + $barTop + $thickness + 2) . '"/>';
            $total = 0.0;
            foreach ($sides as $side) {
                $v = $side['values'][$i];
                $total = $v === null || $total === null ? null : $total + (float) $v;
                $width = $v === null ? 0.0 : max(0.0, (float) $v) / $max * 50;
                $tip = 50 + $side['dir'] * $width;
                if ($width > 0) {
                    $tipText = $bands[$i] . ' · ' . $side['name'] . ': ' . $fmt((float) $v);
                    $data = self::markData($i, $side['name'], $fmt((float) $v), $tipText);
                    $path = '<svg x="' . ($side['dir'] < 0 ? '0' : '100%') . '" y="0" width="1" height="' . $thickness . '" overflow="visible">'
                        . '<path class="chart-mark chart-bar ' . $side['class'] . '" d="'
                        . ($side['dir'] < 0 ? self::tipPathLeft($thickness) : self::tipPath($thickness)) . '"' . $data . '/></svg>';
                    $marks .= '<svg class="chart-hbar chart-anchor" x="' . self::f($side['dir'] < 0 ? $tip : 50.0) . '%" y="' . ($top + $barTop)
                        . '" width="' . self::f($width) . '%" height="' . $thickness . '" overflow="hidden" data-i="' . $i . '">' . $path . '</svg>';
                }
                $labels .= '<svg class="chart-rowcap" x="' . self::f($tip) . '%" y="' . ($top + $barTop) . '" width="1" height="' . $thickness
                    . '" overflow="visible" data-i="' . $i . '"><text class="chart-cap chart-cap--row' . ($v === null ? ' is-muted' : '') . '" x="'
                    . ($side['dir'] * 8) . '" y="12" text-anchor="' . ($side['dir'] < 0 ? 'end' : 'start') . '">' . e($text($v)) . '</text></svg>';
            }
            $totals[$i] = $total;
        }

        $describe = 'Population pyramid of ' . $n . ' ' . ($n === 1 ? 'band' : 'bands') . '.';
        foreach ($sides as $side) {
            $shown = array_filter($side['values'], static fn ($v): bool => $v !== null);
            if ($shown !== []) {
                $largest = array_keys($shown, max($shown))[0];
                $describe .= ' ' . $side['name'] . ': largest in ' . $bands[$largest] . ', ' . $fmt($shown[$largest]) . '.';
            }
            $hidden = $n - count($shown);
            if ($hidden > 0) {
                $describe .= ' ' . $hidden . ' ' . $side['name'] . ' ' . ($hidden === 1 ? 'figure is' : 'figures are')
                    . ' not shown (' . $missing . ').';
            }
        }
        $svg = self::svgOpen($id, $svgClass, $height, $title, $describe)
            . '<g class="chart-grow">' . $marks . '</g>' . $labels . '</svg>';

        $hits = '';
        for ($i = 0; $i < $n; $i++) {
            $readout = [];
            foreach ($sides as $side) {
                $readout[] = ['n' => $side['name'], 'v' => $text($side['values'][$i]), 'c' => $side['class']];
            }
            $readout[] = ['n' => 'Total', 'v' => $totals[$i] === null ? $missing : $fmt($totals[$i]), 'c' => ''];
            $inner = '<rect class="chart-hit-area" x="-8" y="' . ($i * $pitch - 4) . '" width="100%" height="' . $pitch . '" rx="8"/>';
            $hits .= self::hit($i, $bands[$i], $readout, false, $inner);
        }

        $legend = self::legend(array_map(static fn (array $s): array => ['name' => $s['name'], 'class' => $s['class']], $sides), 'rect');
        $table = self::table(
            $title,
            [(string) ($opts['xLabel'] ?? 'Band'), $sides[0]['name'], $sides[1]['name'], 'Total'],
            array_map(static fn (int $i): array => [
                $bands[$i],
                $text($sides[0]['values'][$i]),
                $text($sides[1]['values'][$i]),
                $totals[$i] === null ? $missing : $fmt($totals[$i]),
            ], range(0, $n - 1)),
        );

        $body = $svg . self::hitLayer($svgClass, $height, $title, $hits);

        return self::figure($id, 'pyramid', $title, ['orientation' => null] + $opts, $legend, $body, $table);
    }

    /**
     * A heat table: areas (rows) by measures (columns). Each figure is printed in ink beside a 12px swatch in one
     * of five quantised steps of the ordinal green ramp, scaled WITHIN ITS COLUMN (so households and a percentage
     * never share a scale). The swatch, not a filled cell, carries the colour, so a table of areas stays mostly
     * black and white (design-system §1) and every figure keeps full contrast. A zero's swatch is the grid tone;
     * a null is a suppressed cell with no swatch and the column's 'missing' text ("<5" by default, read out in
     * full as "Fewer than 5"), so a suppressed cell never carries a colour. It is an HTML table, so it is its own accessible view: row and
     * column headers, a caption, the full figure in every cell; the key names the steps and the suppression.
     *
     * @param list<array{key: string, label: string, format?: string, decimals?: int, suffix?: string, missing?: string,
     *     missingLabel?: string, shade?: bool}> $columns  format: number (default) or percent
     * @param list<array{label: string, sub?: string, href?: string, current?: bool, cells: array<string, int|float|null>,
     *     notes?: array<string, string>}> $rows  notes: why a null cell is empty when it is not "fewer than 5":
     *     'secondary' (hidden to protect a smaller group: "hidden"), 'missing' (not enough data: "–"), 'none' ("–")
     * @param array<string, mixed> $opts  subtitle, rowHeader (the first column's heading, default "Area"), keyNote, empty,
     *                                    summary, heading, panel, id, class
     */
    public static function heatTable(string $title, array $columns, array $rows, array $opts = []): string
    {
        $id = self::id($opts, 'chart');
        if ($columns === [] || $rows === []) {
            return self::emptyFigure($id, 'heat', $title, $opts);
        }
        $scales = [];
        foreach ($columns as $column) {
            $values = [];
            foreach ($rows as $row) {
                $v = $row['cells'][$column['key']] ?? null;
                if ($v !== null && (float) $v > 0) {
                    $values[] = (float) $v;
                }
            }
            $scales[$column['key']] = $values === [] ? null : [min($values), max($values)];
        }

        $thead = '<th scope="col">' . e((string) ($opts['rowHeader'] ?? 'Area')) . '</th>';
        foreach ($columns as $column) {
            $thead .= '<th scope="col" class="text-right">' . e($column['label']) . '</th>';
        }
        $tbody = '';
        $suppressed = false;
        $withheld = false;
        foreach ($rows as $row) {
            $label = e($row['label']);
            if (($row['href'] ?? '') !== '') {
                $current = !empty($row['current']) ? ' aria-current="true"' : '';
                $label = '<a href="' . e((string) $row['href']) . '"' . $current . '>' . $label . '</a>';
            }
            $tbody .= '<tr' . (!empty($row['current']) ? ' class="is-current"' : '') . '><th scope="row">' . $label
                . (($row['sub'] ?? '') !== '' ? '<span class="chart-heat-sub">' . e((string) $row['sub']) . '</span>' : '') . '</th>';
            foreach ($columns as $column) {
                $v = $row['cells'][$column['key']] ?? null;
                $note = $row['notes'][$column['key']] ?? null;
                if ($v === null && $note === 'secondary') {
                    $withheld = true;
                    $tbody .= '<td class="chart-heat-cell is-missing is-withheld"><span aria-hidden="true">hidden</span>'
                        . '<span class="sr-only">Hidden to protect a smaller group</span></td>';
                    continue;
                }
                if ($v === null && ($note === 'missing' || $note === 'none')) {
                    $long = $note === 'missing' ? 'Not enough data' : 'None';
                    $tbody .= '<td class="chart-heat-cell is-missing"><span aria-hidden="true">–</span>'
                        . '<span class="sr-only">' . $long . '</span></td>';
                    continue;
                }
                if ($v === null) {
                    $suppressed = $suppressed || !isset($column['missing']);
                    $short = (string) ($column['missing'] ?? '<5');
                    $long = (string) ($column['missingLabel'] ?? ($column['missing'] ?? 'Fewer than 5'));
                    $tbody .= '<td class="chart-heat-cell is-missing"><span aria-hidden="true">' . e($short) . '</span>'
                        . '<span class="sr-only">' . e($long) . '</span></td>';
                    continue;
                }
                $decimals = (int) ($column['decimals'] ?? (abs((float) $v - round((float) $v)) < 1e-9 ? 0 : 1));
                $shown = self::number((float) $v, $decimals) . (($column['format'] ?? '') === 'percent' ? '%' : '')
                    . (string) ($column['suffix'] ?? '');
                $step = 0;
                $scale = $scales[$column['key']];
                if (($column['shade'] ?? true) && $scale !== null && (float) $v > 0) {
                    [$lo, $hi] = $scale;
                    $step = $hi - $lo < 1e-9 ? 3 : 1 + (int) min(4, floor(((float) $v - $lo) / ($hi - $lo) * 5));
                }
                $swatch = match (true) {
                    !($column['shade'] ?? true) => '',
                    $step > 0 => '<span class="chart-heat-swatch ramp-' . $step . '" aria-hidden="true"></span>',
                    default => '<span class="chart-heat-swatch is-zero" aria-hidden="true"></span>',
                };
                $tbody .= '<td class="chart-heat-cell' . (($column['shade'] ?? true) ? '' : ' is-total') . '">' . $swatch
                    . '<data value="' . e((string) $v) . '">' . e($shown) . '</data></td>';
            }
            $tbody .= '</tr>';
        }

        $steps = '';
        for ($s = 1; $s <= 5; $s++) {
            $steps .= '<rect class="chart-heat-step ramp-' . $s . '" x="' . (($s - 1) * 14) . '" y="0" width="12" height="12" rx="3"/>';
        }
        $key = '<ul class="chart-legend chart-heat-key" aria-label="Legend">'
            . '<li class="chart-legend-item"><span>Less</span><svg class="chart-heat-steps" viewBox="0 0 68 12" aria-hidden="true" focusable="false">'
            . $steps . '</svg><span>More</span><span class="chart-heat-keynote">'
            . e((string) ($opts['keyNote'] ?? 'within each column')) . '</span></li>'
            . ($suppressed
                ? '<li class="chart-legend-item"><span class="chart-heat-missing" aria-hidden="true">&lt;5</span>'
                    . '<span>Fewer than 5: not shown</span></li>'
                : '')
            . ($withheld
                ? '<li class="chart-legend-item"><span class="chart-heat-missing" aria-hidden="true">hidden</span>'
                    . '<span>Hidden so a smaller group cannot be worked out from the totals</span></li>'
                : '')
            . '</ul>';
        $body = '<div class="table-wrap chart-heat-wrap"><table class="chart-heat table-keep">'
            . '<caption class="chart-sr">' . e($title) . '</caption>'
            . '<thead><tr>' . $thead . '</tr></thead><tbody>' . $tbody . '</tbody></table></div>';

        return self::figure($id, 'heat', $title, ['orientation' => null] + $opts, $key, $body, '');
    }

    // ------------------------------------------------------------------ number formatting & scales

    /**
     * A number with thousands separators and a true minus sign: 1284 → "1,284", -3.5 → "−3.5".
     * Trailing zero decimals are dropped (87.0 → "87").
     */
    public static function number(int|float $value, int $decimals = 0): string
    {
        $text = number_format(abs((float) $value), max(0, $decimals), '.', ',');
        if (str_contains($text, '.')) {
            $text = rtrim(rtrim($text, '0'), '.');
        }
        $zero = trim(str_replace([',', '.', '0'], '', $text)) === '';

        return ($value < 0 && !$zero ? "\u{2212}" : '') . $text;
    }

    /**
     * Auto-compacted figure for tiles and compact axes: 1,284 / 12.9K / 128K / 4.2M / 1.1B.
     */
    public static function compact(int|float $value): string
    {
        $abs = abs((float) $value);
        if ($abs < 10000) {
            return self::number($value, self::allWhole([$value]) ? 0 : 1);
        }
        $units = [[1e9, 'B'], [1e6, 'M'], [1e3, 'K']];
        foreach ($units as $index => [$divisor, $suffix]) {
            if ($abs < $divisor) {
                continue;
            }
            $scaled = $abs / $divisor;
            $decimals = $scaled < 100 ? 1 : 0;
            $rounded = round($scaled, $decimals);
            if ($rounded >= 1000 && $index > 0) {
                [$divisor, $suffix] = $units[$index - 1];
                $rounded = round($abs / $divisor, 1);
                $decimals = 1;
            }
            $text = number_format($rounded, $decimals, '.', '');
            if (str_contains($text, '.')) {
                $text = rtrim(rtrim($text, '0'), '.');
            }

            return ($value < 0 ? "\u{2212}" : '') . $text . $suffix;
        }

        return self::number($value);
    }

    /**
     * A size in bytes, each value in its own unit on one length scale (binary steps of 1,024):
     * 512 → "512 B", 1536 → "1.5 KB", 10485760 → "10 MB". Below 10 of a unit one decimal is kept (a trailing
     * zero dropped); from 10 up, whole units. $unit (1, 1024, 1024², …) forces one unit, as an axis does, so
     * its ticks read "0 KB, 250 KB, 500 KB" rather than mixing units.
     */
    public static function bytes(int|float $value, ?int $unit = null): string
    {
        $names = [1 => 'B', 1024 => 'KB', 1048576 => 'MB', 1073741824 => 'GB', 1099511627776 => 'TB'];
        $abs = abs((float) $value);
        $unit = $unit !== null && isset($names[$unit]) ? $unit : self::bytesUnit($abs);
        $scaled = $abs / $unit;
        $decimals = $unit > 1 && $scaled < 10 ? 1 : 0;
        $text = self::number($scaled, $decimals);

        return ($value < 0 && $text !== '0' ? "\u{2212}" : '') . $text . ' ' . $names[$unit];
    }

    /**
     * The binary unit (1, 1024, 1024², …) a size is said in: the largest one the value reaches.
     */
    private static function bytesUnit(float $bytes): int
    {
        $unit = 1;
        foreach ([1024, 1048576, 1073741824, 1099511627776] as $step) {
            if ($bytes >= $step) {
                $unit = $step;
            }
        }

        return $unit;
    }

    /**
     * Axis ticks: clean steps (ticks()), or for the 'bytes' format clean steps of the axis's own unit
     * (0, 250 KB, 500 KB …), so a byte axis never reads 0, 500,000, 1,000,000.
     *
     * @param array<string, mixed> $opts
     * @return list<int|float>
     */
    private static function axisTicks(float $lo, float $hi, bool $integer, array $opts): array
    {
        if (($opts['format'] ?? '') !== 'bytes') {
            return self::ticks($lo, $hi, 4, $integer);
        }
        $unit = self::bytesUnit(max(abs($lo), abs($hi)));

        return array_map(
            static fn (int|float $t): int|float => $t * $unit,
            self::ticks($lo / $unit, $hi / $unit, 4, $unit === 1 && $integer),
        );
    }

    /**
     * The shared top of a value scale ('yMax'): a floor for the scale's top, so small multiples, or a
     * low-volume stack beside a busy one, share one scale. Values above it still fit: the scale grows to them.
     *
     * @param array<string, mixed> $opts
     */
    private static function yMax(array $opts): float
    {
        return isset($opts['yMax']) && is_numeric($opts['yMax']) ? max(0.0, (float) $opts['yMax']) : 0.0;
    }

    /**
     * Clean axis ticks covering [min, max]: steps of 1, 2, 2.5 or 5 × 10ⁿ (integer steps only when $integer),
     * e.g. (0, 128) → 0, 50, 100, 150 and (0, 10) → 0, 5, 10.
     *
     * @return list<int|float>
     */
    public static function ticks(float $min, float $max, int $target = 4, bool $integer = false): array
    {
        if ($max < $min) {
            [$min, $max] = [$max, $min];
        }
        if ($max - $min <= 0) {
            $max = $min + ($integer ? $target : 1);
        }
        $raw = ($max - $min) / max(1, $target);
        $magnitude = 10 ** floor(log10($raw));
        $step = 10 * $magnitude;
        foreach ([1, 2, 2.5, 5, 10] as $multiple) {
            $candidate = $multiple * $magnitude;
            if ($raw / $magnitude > $multiple + 1e-9) {
                continue;
            }
            if ($integer && abs($candidate - round($candidate)) > 1e-9) {
                continue;
            }
            $step = $candidate;
            break;
        }
        if ($integer) {
            $step = max(1.0, round($step));
        }
        $lo = floor($min / $step + 1e-9) * $step;
        $hi = ceil($max / $step - 1e-9) * $step;
        $ticks = [];
        for ($t = $lo; $t <= $hi + $step / 2; $t += $step) {
            $clean = round($t, 10);
            $ticks[] = abs($clean - round($clean)) < 1e-9 ? (int) round($clean) : $clean;
        }

        return $ticks;
    }

    /**
     * Estimated rendered width (px) of a string in Manrope, used to decide whether labels fit.
     * Deliberately generous: a label that "fits" here fits on screen.
     */
    public static function textWidth(string $text, float $size = self::FONT_SIZE, bool $bold = false): float
    {
        $em = 0.0;
        foreach (mb_str_split($text) as $char) {
            $em += match (true) {
                $char === ' ' => 0.28,
                str_contains("il.,:;'|!Ijft()[]", $char) => 0.32,
                ctype_digit($char) => 0.6,
                str_contains('mwMW@%', $char) => 0.9,
                $char !== strtolower($char) => 0.7,
                default => 0.57,
            };
        }

        return $em * $size * ($bold ? 1.06 : 1.0);
    }

    // ------------------------------------------------------------------ bar and stack bodies

    /**
     * @param list<array{label: string, value: int|float|null}> $items
     * @param list<string> $classes
     * @param array<string, mixed> $opts
     * @param list<string> $tipLabels  the readout label of each bar (period prefix, "(to date)")
     */
    private static function verticalBars(
        string $id,
        string $title,
        array $items,
        array $classes,
        \Closure $fmt,
        ?int $emphasis,
        array $opts,
        array $tipLabels,
        ?int $partial,
    ): string {
        $n = count($items);
        $values = array_map(static fn (array $item): float => (float) ($item['value'] ?? 0), $items);
        $labels = array_column($items, 'label');
        $given = isset($opts['tickLabels']) && is_array($opts['tickLabels']) ? array_values($opts['tickLabels']) : [];
        $axis = count($given) === $n ? array_map(static fn (mixed $t): string => is_scalar($t) ? (string) $t : '', $given) : $labels;
        $minV = min(0.0, min($values));
        $maxV = max(0.0, max($values), self::yMax($opts));
        $capWidth = max(array_map(static fn (float $v): float => self::textWidth($fmt($v), self::FONT_SIZE, true), $values));
        $capsFit = $n <= 12 && $capWidth + 6 <= (self::TIERS['n'] - 16) / $n;
        $plotH = self::plotHeight($opts, 200);

        if ($capsFit) {
            $ticks = [];
            $lo = $minV;
            $hi = $maxV > $minV ? $maxV : $minV + 1;
            $tickFmt = $fmt;
        } else {
            $ticks = self::axisTicks($minV, $maxV, self::allWhole($values) || ($opts['format'] ?? '') === 'compact', $opts);
            $lo = (float) $ticks[0];
            $hi = (float) $ticks[count($ticks) - 1];
            $tickFmt = self::tickFormatter($opts, $ticks);
        }
        $y = static fn (float $v): float => $plotH - ($v - $lo) / (($hi - $lo) ?: 1) * $plotH;
        $zero = $y(0.0);

        $pl = $ticks !== []
            ? self::step8(max(array_map(static fn ($t): float => self::textWidth($tickFmt($t)), $ticks)) + 12, 12)
            : self::step8(max(0.0, self::textWidth($axis[0]) / 2 - (self::TIERS['n'] - 16) / $n / 2), 12);
        $pr = self::step8(max(8.0, self::textWidth($axis[$n - 1]) / 2 - (self::TIERS['n'] - 16) / $n / 2), 20);
        $band = (self::TIERS['n'] - $pl - $pr) / $n;
        $thickness = (int) max(6, min(self::MAX_THICKNESS, floor($band * 0.6)));
        $top = $capsFit ? self::PAD_TOP_CAPS : self::PAD_TOP;
        $height = $top + $plotH + self::PAD_BOTTOM;
        $svgClass = 'chart-svg' . ($capsFit ? ' chart-svg--caps' : '') . ' pl-' . ($pl / 8) . ' pr-' . ($pr / 8);

        $xs = [];
        $marks = '';
        for ($i = 0; $i < $n; $i++) {
            $xs[$i] = ($i + 0.5) / $n * 100;
            $v = $items[$i]['value'];
            $mark = '';
            if ($v !== null && abs($y((float) $v) - $zero) >= 0.5) {
                $mark = '<path class="chart-mark chart-bar ' . $classes[$i] . ($partial !== null && $i >= $partial ? ' is-partial' : '')
                    . '" d="' . self::columnPath($thickness, $zero, $y((float) $v), true)
                    . '"' . self::markData($i, $tipLabels[$i], $fmt($v), $tipLabels[$i] . ': ' . $fmt($v)) . '/>';
            }
            $cap = '';
            if ($v !== null && ($capsFit || $emphasis === $i)) {
                $capY = $v >= 0 ? $y((float) $v) - 8 : $y((float) $v) + 18;
                $muted = $emphasis !== null && $emphasis !== $i;
                $cap = '<text class="chart-cap' . ($muted ? ' is-muted' : '') . '" x="0" y="' . self::f($capY) . '" text-anchor="middle">'
                    . e($fmt($v)) . '</text>';
            }
            $marks .= '<svg class="chart-col chart-anchor" x="' . self::f($xs[$i]) . '%" y="0" width="1" height="' . $plotH
                . '" overflow="visible" data-i="' . $i . '">' . $mark . $cap . '</svg>';
        }

        $describe = self::describeCategories('Bar chart', $labels, $values, $fmt) . self::describePartial($labels, $partial);
        $svg = self::svgOpen($id, $svgClass, $height, $title, $describe)
            . ($ticks !== [] ? self::grid($ticks, $y, $tickFmt, true) : self::baseline($zero))
            . '<g class="chart-rise">' . $marks . '</g>'
            . self::xAxis($axis, $xs, $plotH + 22, $pl, $pr, false)
            . '</svg>';

        $hits = '';
        for ($i = 0; $i < $n; $i++) {
            $v = $items[$i]['value'];
            $readout = [['n' => $tipLabels[$i], 'v' => $v === null ? self::missing($opts) : $fmt($v), 'c' => $classes[$i]]];
            $inner = '<rect class="chart-hit-area" x="' . self::f($i / $n * 100) . '%" y="' . -$top . '" width="' . self::f(100 / $n)
                . '%" height="' . $height . '" rx="8"/>';
            $hits .= self::hit($i, $tipLabels[$i], $readout, true, $inner);
        }

        return $svg . self::hitLayer($svgClass, $height, $title, $hits);
    }

    /**
     * Horizontal bars as label-over-bar rows: long category names get the full width, the value sits at the tip.
     * The value text at the tip (.chart-rowcap, data-i) is also where the keyboard tooltip points.
     *
     * @param list<array{label: string, value: int|float|null}> $items
     * @param list<string> $classes
     * @param list<string> $tipLabels  the readout label of each bar (period prefix, "(to date)")
     * @param float $yMax  a shared scale top ('yMax'): bars are drawn against max(values, yMax)
     * @param string $missing  what a null value reads ('missing', default "—"), e.g. "Fewer than 5"
     */
    private static function horizontalBars(
        string $id,
        string $title,
        array $items,
        array $classes,
        \Closure $fmt,
        ?int $emphasis,
        array $tipLabels,
        ?int $partial,
        float $yMax = 0.0,
        string $missing = '—',
    ): string {
        $n = count($items);
        $pitch = 48;
        $thickness = 16;
        $barTop = 22;
        $values = array_map(static fn (array $item): float => max(0.0, (float) ($item['value'] ?? 0)), $items);
        $max = max(max($values), $yMax);
        $valueWidth = max(array_map(static fn (array $item): float => self::textWidth(
            $item['value'] === null ? $missing : $fmt($item['value']),
            14,
            true,
        ), $items));
        $pr = self::step8($valueWidth + 12, 20);
        $height = $n * $pitch - 8;
        $svgClass = 'chart-svg chart-svg--rows pl-0 pr-' . ($pr / 8);

        $rows = '';
        $marks = '';
        for ($i = 0; $i < $n; $i++) {
            $top = $i * $pitch;
            $v = $items[$i]['value'];
            $width = $max > 0 && $v !== null ? max(0.0, (float) $v) / $max * 100 : 0.0;
            $rows .= self::rowLabel($items[$i]['label'], $top + 15);
            $muted = $emphasis !== null && $emphasis !== $i;
            $mark = $width > 0
                ? '<svg x="100%" y="0" width="1" height="' . $thickness . '" overflow="visible"><path class="chart-mark chart-bar ' . $classes[$i]
                    . ($partial !== null && $i >= $partial ? ' is-partial' : '') . '" d="' . self::tipPath($thickness) . '"'
                    . self::markData($i, $tipLabels[$i], $fmt((float) $v), $tipLabels[$i] . ': ' . $fmt((float) $v)) . '/></svg>'
                : '';
            $marks .= '<svg class="chart-hbar chart-anchor" x="0" y="' . ($top + $barTop) . '" width="' . self::f($width) . '%" height="' . $thickness
                . '" overflow="hidden" data-i="' . $i . '">' . $mark . '</svg>';
            $rows .= '<svg class="chart-rowcap" x="' . self::f($width) . '%" y="' . ($top + $barTop) . '" width="1" height="' . $thickness
                . '" overflow="visible" data-i="' . $i . '">'
                . '<text class="chart-cap chart-cap--row' . ($muted ? ' is-muted' : '') . '" x="' . ($width > 0 ? 8 : 0) . '" y="12">'
                . e($v === null ? $missing : $fmt($v)) . '</text></svg>';
        }

        $describe = self::describeCategories('Bar chart', array_column($items, 'label'), $values, $fmt)
            . self::describePartial(array_column($items, 'label'), $partial);
        $svg = self::svgOpen($id, $svgClass, $height, $title, $describe)
            . '<g class="chart-grow">' . $marks . '</g>' . $rows . '</svg>';

        $hits = '';
        for ($i = 0; $i < $n; $i++) {
            $v = $items[$i]['value'];
            $readout = [['n' => $tipLabels[$i], 'v' => $v === null ? $missing : $fmt($v), 'c' => $classes[$i]]];
            $inner = '<rect class="chart-hit-area" x="-8" y="' . ($i * $pitch - 4) . '" width="100%" height="' . $pitch . '" rx="8"/>';
            $hits .= self::hit($i, $tipLabels[$i], $readout, true, $inner);
        }

        return $svg . self::hitLayer($svgClass, $height, $title, $hits);
    }

    /**
     * A row label over a horizontal bar or stack. A label too long for the narrowest width tier is emitted once
     * per distinct truncation, each tagged with the tiers it fits (lt-n … lt-w, charts.css), so a wide card shows
     * the whole label and only a narrow one shortens it. The hit's aria-label and the tooltip carry it in full.
     */
    private static function rowLabel(string $label, int $y): string
    {
        $variants = [];
        foreach (self::TIERS as $tier => $container) {
            $variants[self::truncate($label, $container - 8, 14)][] = 'lt-' . $tier;
        }
        if (count($variants) === 1) {
            return '<text class="chart-rowlabel" x="0" y="' . $y . '">' . e((string) array_key_first($variants)) . '</text>';
        }
        $out = '';
        foreach ($variants as $text => $tiers) {
            $out .= '<text class="chart-rowlabel chart-tiered ' . implode(' ', $tiers) . '" x="0" y="' . $y . '">' . e((string) $text) . '</text>';
        }

        return $out;
    }

    /**
     * @param list<string> $categories
     * @param list<array{name: string, values: list<int|float|null>, class: string}> $rows
     * @param array<int, float> $totals
     * @param array<string, mixed> $opts
     * @param array{tips: list<string>, partial: int|null, yMax?: float} $ctx  readout labels, first partial index, shared scale top
     */
    private static function verticalStacks(
        string $id,
        string $title,
        array $categories,
        array $rows,
        array $totals,
        \Closure $fmt,
        \Closure $share,
        bool $percent,
        array $opts,
        array $ctx,
    ): string {
        ['tips' => $tipLabels, 'partial' => $partial] = $ctx;
        $n = count($categories);
        $plotH = self::plotHeight($opts, 200);
        $maxTotal = max(max($totals), $ctx['yMax'] ?? 0.0);
        $capWidth = max(array_map(static fn (float $t): float => self::textWidth($fmt($t), self::FONT_SIZE, true), $totals));
        $capsFit = !$percent && $n <= 12 && $capWidth + 6 <= (self::TIERS['n'] - 16) / $n;

        if ($percent) {
            $ticks = [0, 25, 50, 75, 100];
            $tickFmt = static fn ($t): string => self::number($t) . '%';
            $hi = 100.0;
        } elseif ($capsFit) {
            $ticks = [];
            $tickFmt = $fmt;
            $hi = $maxTotal;
        } else {
            $ticks = self::axisTicks(0, $maxTotal, self::allWhole($totals), $opts);
            $tickFmt = self::tickFormatter($opts, $ticks);
            $hi = (float) $ticks[count($ticks) - 1];
        }
        $y = static fn (float $v): float => $plotH - $v / ($hi ?: 1) * $plotH;

        $pl = $ticks !== []
            ? self::step8(max(array_map(static fn ($t): float => self::textWidth($tickFmt($t)), $ticks)) + 12, 12)
            : self::step8(max(0.0, self::textWidth($categories[0]) / 2 - (self::TIERS['n'] - 16) / $n / 2), 12);
        $pr = self::step8(max(8.0, self::textWidth($categories[$n - 1]) / 2 - (self::TIERS['n'] - 16) / $n / 2), 20);
        $band = (self::TIERS['n'] - $pl - $pr) / $n;
        $thickness = (int) max(6, min(self::MAX_THICKNESS, floor($band * 0.6)));
        $top = $capsFit ? self::PAD_TOP_CAPS : self::PAD_TOP;
        $height = $top + $plotH + self::PAD_BOTTOM;
        $svgClass = 'chart-svg' . ($capsFit ? ' chart-svg--caps' : '') . ' pl-' . ($pl / 8) . ' pr-' . ($pr / 8);

        $xs = [];
        $marks = '';
        for ($i = 0; $i < $n; $i++) {
            $xs[$i] = ($i + 0.5) / $n * 100;
            $scale = $percent ? ($totals[$i] > 0 ? 100 / $totals[$i] : 0) : 1;
            $topIndex = null;
            foreach ($rows as $k => $row) {
                if ((float) ($row['values'][$i] ?? 0) > 0) {
                    $topIndex = $k;
                }
            }
            $cumulative = 0.0;
            $segments = '';
            foreach ($rows as $k => $row) {
                $v = max(0.0, (float) ($row['values'][$i] ?? 0));
                if ($v <= 0) {
                    continue;
                }
                $y0 = $y($cumulative * $scale);
                $cumulative += $v;
                $y1 = $y($cumulative * $scale);
                $isTop = $k === $topIndex;
                $tip = $isTop ? $y1 : $y1 + self::GAP;
                if ($y0 - $tip < 0.5) {
                    continue;
                }
                $segments .= '<path class="chart-mark chart-seg ' . $row['class'] . ($partial !== null && $i >= $partial ? ' is-partial' : '')
                    . '" d="' . self::columnPath($thickness, $y0, $tip, $isTop) . '"'
                    . self::markData($i, $row['name'], $fmt($v), $tipLabels[$i] . ' · ' . $row['name'] . ': ' . $fmt($v)) . '/>';
            }
            $cap = $capsFit
                ? '<text class="chart-cap" x="0" y="' . self::f($y($totals[$i]) - 8) . '" text-anchor="middle">' . e($fmt($totals[$i])) . '</text>'
                : '';
            $marks .= '<svg class="chart-col chart-anchor" x="' . self::f($xs[$i]) . '%" y="0" width="1" height="' . $plotH
                . '" overflow="visible" data-i="' . $i . '">' . $segments . $cap . '</svg>';
        }

        $describe = self::describeStacks($categories, $rows, $totals, $fmt) . self::describePartial($categories, $partial);
        $svg = self::svgOpen($id, $svgClass, $height, $title, $describe)
            . ($ticks !== [] ? self::grid($ticks, $y, $tickFmt, true) : self::baseline($plotH))
            . '<g class="chart-rise">' . $marks . '</g>'
            . self::xAxis($categories, $xs, $plotH + 22, $pl, $pr, false)
            . '</svg>';

        $hits = '';
        for ($i = 0; $i < $n; $i++) {
            $inner = '<rect class="chart-hit-area" x="' . self::f($i / $n * 100) . '%" y="' . -$top . '" width="' . self::f(100 / $n)
                . '%" height="' . $height . '" rx="8"/>';
            // Top-down, as the column reads: the top segment first, then down to the baseline.
            $readout = self::stackReadout($rows, $i, $totals[$i], $fmt, $share, $percent, true);
            $hits .= self::hit($i, $tipLabels[$i], $readout, false, $inner);
        }

        return $svg . self::hitLayer($svgClass, $height, $title, $hits);
    }

    /**
     * @param list<string> $categories
     * @param list<array{name: string, values: list<int|float|null>, class: string}> $rows
     * @param array<int, float> $totals
     * @param array{tips: list<string>, partial: int|null, yMax?: float} $ctx  readout labels, first partial index, shared scale top
     */
    private static function horizontalStacks(
        string $id,
        string $title,
        array $categories,
        array $rows,
        array $totals,
        \Closure $fmt,
        \Closure $share,
        bool $percent,
        bool $allLabels,
        array $ctx,
    ): string {
        ['tips' => $tipLabels, 'partial' => $partial] = $ctx;
        $n = count($categories);
        $pitch = 56;
        $thickness = 24;
        $barTop = 22;
        $maxTotal = max(max($totals), $ctx['yMax'] ?? 0.0);
        $tipText = static fn (int $i): string => $fmt($totals[$i]);
        $tipWidth = max(array_map(static fn (int $i): float => self::textWidth($tipText($i), 14, true), range(0, $n - 1)));
        $pr = self::step8($tipWidth + 12, 20);
        $height = $n * $pitch - 8;
        $svgClass = 'chart-svg chart-svg--rows pl-0 pr-' . ($pr / 8);

        $marks = '';
        $text = '';
        for ($i = 0; $i < $n; $i++) {
            $top = $i * $pitch;
            $scale = $percent ? ($totals[$i] > 0 ? 100 / $totals[$i] : 0) : ($maxTotal > 0 ? 100 / $maxTotal : 0);
            $text .= self::rowLabel($categories[$i], $top + 15);
            $last = null;
            $largest = null;
            foreach ($rows as $k => $row) {
                $v = (float) ($row['values'][$i] ?? 0);
                if ($v > 0) {
                    $last = $k;
                    if ($largest === null || $v > (float) ($rows[$largest]['values'][$i] ?? 0)) {
                        $largest = $k;
                    }
                }
            }
            // A row with a single non-zero segment prints its value once, at the tip: an in-segment label
            // would only repeat the total (unless the row is shown as shares of 100%).
            $single = $largest !== null && abs((float) ($rows[$largest]['values'][$i] ?? 0) - $totals[$i]) < 1e-9;
            $partialRow = $partial !== null && $i >= $partial ? ' is-partial' : '';
            $start = 0.0;
            $segments = '';
            $gaps = '';
            $labels = '';
            $first = true;
            foreach ($rows as $k => $row) {
                $v = max(0.0, (float) ($row['values'][$i] ?? 0));
                if ($v <= 0) {
                    continue;
                }
                $width = $v * $scale;
                $data = self::markData($i, $row['name'], $fmt($v), $tipLabels[$i] . ' · ' . $row['name'] . ': ' . $fmt($v));
                if ($k === $last) {
                    $segments .= '<svg x="' . self::f($start) . '%" y="0" width="' . self::f($width) . '%" height="' . $thickness
                        . '" overflow="hidden"><svg x="100%" y="0" width="1" height="' . $thickness . '" overflow="visible">'
                        . '<path class="chart-mark chart-seg ' . $row['class'] . $partialRow . '" d="' . self::tipPath($thickness) . '"'
                        . $data . '/></svg></svg>';
                } else {
                    $segments .= '<rect class="chart-mark chart-seg ' . $row['class'] . $partialRow . '" x="' . self::f($start) . '%" y="0" width="'
                        . self::f($width) . '%" height="' . $thickness . '"' . $data . '/>';
                }
                if (!$first) {
                    $gaps .= '<svg x="' . self::f($start) . '%" y="0" width="1" height="' . $thickness . '" overflow="visible">'
                        . '<rect class="chart-gap" x="-1" y="0" width="' . self::GAP . '" height="' . $thickness . '"/></svg>';
                }
                $label = $percent ? $share($v, $totals[$i]) : $fmt($v);
                $tiers = ($allLabels || $k === $largest) && ($percent || !$single) ? self::fitTiers($label, $width, 12, 0, $pr) : [];
                if ($tiers !== []) {
                    $labels .= '<svg x="' . self::f($start + $width / 2) . '%" y="0" width="1" height="' . $thickness . '" overflow="visible">'
                        . '<text class="chart-inlabel is-' . (self::INK_ON[$row['class']] ?? 'ink') . ' ' . implode(' ', $tiers)
                        . '" x="0" y="16" text-anchor="middle">' . e($label) . '</text></svg>';
                }
                $start += $width;
                $first = false;
            }
            $marks .= '<svg class="chart-hstack chart-anchor" x="0" y="' . ($top + $barTop) . '" width="100%" height="' . $thickness
                . '" overflow="visible" data-i="' . $i . '">' . $segments . $gaps . $labels . '</svg>';
            $text .= '<svg class="chart-rowcap" x="' . self::f($start) . '%" y="' . ($top + $barTop) . '" width="1" height="' . $thickness
                . '" overflow="visible" data-i="' . $i . '"><text class="chart-cap chart-cap--row" x="8" y="16">' . e($tipText($i)) . '</text></svg>';
        }

        $describe = self::describeStacks($categories, $rows, $totals, $fmt) . self::describePartial($categories, $partial);
        $svg = self::svgOpen($id, $svgClass, $height, $title, $describe)
            . '<g class="chart-grow">' . $marks . '</g>' . $text . '</svg>';

        $hits = '';
        for ($i = 0; $i < $n; $i++) {
            $inner = '<rect class="chart-hit-area" x="-8" y="' . ($i * $pitch - 4) . '" width="100%" height="' . $pitch . '" rx="8"/>';
            // Left to right, as the row reads (and as the legend lists the series).
            $readout = self::stackReadout($rows, $i, $totals[$i], $fmt, $share, $percent, false);
            $hits .= self::hit($i, $tipLabels[$i], $readout, false, $inner);
        }

        return $svg . self::hitLayer($svgClass, $height, $title, $hits);
    }

    // ------------------------------------------------------------------ shared pieces

    /**
     * @param array<string, mixed> $opts
     */
    private static function figure(string $id, string $kind, string $title, array $opts, string $legend, string $body, string $table): string
    {
        $subtitle = (string) ($opts['subtitle'] ?? '');
        $heading = in_array($opts['heading'] ?? null, ['h2', 'h3', 'h4'], true) ? (string) $opts['heading'] : 'span';
        $classes = 'chart chart--' . $kind
            . (isset($opts['orientation']) && $kind !== 'line' ? ' chart--' . $opts['orientation'] : '')
            . (!empty($opts['panel']) ? ' chart--panel' : '');

        $summary = '';
        if (isset($opts['summary']) && is_array($opts['summary'])) {
            $value = $opts['summary']['value'] ?? '';
            $text = (string) $value;
            if (is_numeric($value)) {
                $number = $value + 0;
                $text = abs($number) >= 1e6 ? self::compact($number) : self::number($number, self::allWhole([$number]) ? 0 : 1);
            }
            $summary = '<span class="chart-summary"><span class="chart-summary-value">' . e($text) . '</span>'
                . (isset($opts['summary']['label']) ? '<span class="chart-summary-label">' . e((string) $opts['summary']['label']) . '</span>' : '')
                . '</span>';
        }

        return '<figure class="' . self::classes($classes, $opts) . '" id="' . e($id) . '" data-chart="' . e($kind) . '">'
            . '<figcaption class="chart-head"><span class="chart-heading">'
            . '<' . $heading . ' class="chart-title">' . e($title) . '</' . $heading . '>'
            . ($subtitle !== '' ? '<span class="chart-sub">' . e($subtitle) . '</span>' : '')
            . '</span>' . $summary . '</figcaption>'
            . $legend
            . '<div class="chart-body">' . $body . '</div>'
            . $table
            . '</figure>';
    }

    /**
     * @param array<string, mixed> $opts
     */
    private static function emptyFigure(string $id, string $kind, string $title, array $opts): string
    {
        $message = (string) ($opts['empty'] ?? 'No data for this period yet.');
        $body = '<div class="chart-empty">' . self::emptyArt() . '<p class="chart-empty-text">' . e($message) . '</p></div>';

        return self::figure($id, $kind, $title, ['orientation' => null] + $opts + ['class' => ''], '', $body, '');
    }

    /**
     * The shared empty-chart illustration when it exists (app/Views/illustrations/empty-chart.php),
     * otherwise a quiet inline axis drawing.
     */
    private static function emptyArt(): string
    {
        $file = dirname(__DIR__) . '/Views/illustrations/empty-chart.php';
        if (is_file($file) && function_exists('illustration')) {
            try {
                return illustration('empty-chart', ['class' => 'chart-empty-art', 'animate' => false]);
            } catch (\Throwable) {
                // Not bootstrapped (e.g. a unit test): fall through to the inline drawing.
            }
        }

        return '<svg class="chart-empty-art chart-empty-fallback" viewBox="0 0 120 72" aria-hidden="true" focusable="false">'
            . '<path class="chart-empty-axis" d="M12 8V60H108"/>'
            . '<path class="chart-empty-line" d="M20 48H36L48 40H64L76 44H92L100 36"/>'
            . '<circle class="chart-empty-dot" cx="100" cy="36" r="4"/></svg>';
    }

    /**
     * What a null value reads in readouts, row caps and the table view: 'missing' (e.g. "Fewer than 5" for a
     * suppressed analytics cell), or "—" for a plain gap.
     *
     * @param array<string, mixed> $opts
     */
    private static function missing(array $opts): string
    {
        return isset($opts['missing']) && is_string($opts['missing']) && $opts['missing'] !== '' ? $opts['missing'] : '—';
    }

    private static function svgOpen(string $id, string $class, int $height, string $title, string $description): string
    {
        return '<svg class="' . $class . '" height="' . $height . '" role="img" aria-labelledby="' . e($id) . '-t ' . e($id) . '-d"'
            . ' focusable="false">'
            . '<title id="' . e($id) . '-t">' . e($title) . '</title>'
            . '<desc id="' . e($id) . '-d">' . e($description) . '</desc>';
    }

    private static function hitLayer(string $class, int $height, string $title, string $hits): string
    {
        return '<svg class="' . $class . ' chart-hits" height="' . $height . '" role="group" aria-label="' . e($title . ': data points') . '">'
            . $hits . '</svg>';
    }

    /**
     * One keyboard/pointer target. The readout rows feed the tooltip (charts.js inserts them with textContent);
     * a row with 'p' => 1 is a plain fact (no key, no total rule).
     *
     * @param list<array{n: string, v: string, c: string, p?: int}> $readout
     */
    private static function hit(int $index, string $label, array $readout, bool $single, string $inner): string
    {
        $value = $single ? ($readout[0]['v'] ?? '') : '';
        $aria = $single
            ? $label . ': ' . $value
            : $label . ': ' . implode(', ', array_map(static fn (array $r): string => $r['n'] . ' ' . $r['v'], $readout));
        $tip = $single ? $label . ': ' . $value : $label;

        return '<g class="chart-hit" tabindex="0" role="img" aria-label="' . e($aria) . '"'
            . ' data-i="' . $index . '" data-label="' . e($label) . '" data-value="' . e($value) . '" data-tip="' . e($tip) . '"'
            . ' data-rows="' . e((string) json_encode($readout, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '">'
            . $inner . '</g>';
    }

    private static function markData(int $index, string $label, string $value, string $tip): string
    {
        return ' data-i="' . $index . '" data-label="' . e($label) . '" data-value="' . e($value) . '" data-tip="' . e($tip) . '"';
    }

    /**
     * The multi-series readout of one stack, in reading order: top-down for a column ($topDown), left to right
     * for a horizontal row; the total last.
     *
     * @param list<array{name: string, values: list<int|float|null>, class: string}> $rows
     * @return list<array{n: string, v: string, c: string}>
     */
    private static function stackReadout(
        array $rows,
        int $i,
        float $total,
        \Closure $fmt,
        \Closure $share,
        bool $percent,
        bool $topDown,
    ): array {
        $readout = [];
        foreach ($topDown ? array_reverse($rows) : $rows as $row) {
            $v = $row['values'][$i];
            $readout[] = [
                'n' => $row['name'],
                'v' => $v === null ? '—' : ($percent ? $share((float) $v, $total) . ' (' . $fmt($v) . ')' : $fmt($v)),
                'c' => $row['class'],
            ];
        }
        $readout[] = ['n' => 'Total', 'v' => $fmt($total), 'c' => ''];

        return $readout;
    }

    /**
     * Gridlines (solid 1px hairlines) and y tick labels; the zero line is the stronger baseline.
     *
     * @param list<int|float> $ticks
     */
    private static function grid(array $ticks, \Closure $y, \Closure $tickFmt, bool $labels): string
    {
        $lines = '';
        $text = '';
        foreach ($ticks as $tick) {
            $py = self::crisp($y((float) $tick));
            $class = abs((float) $tick) < 1e-9 ? 'chart-baseline' : 'chart-gridline';
            $lines .= '<line class="' . $class . '" x1="0" x2="100%" y1="' . $py . '" y2="' . $py . '"/>';
            if ($labels) {
                $text .= '<text class="chart-ytick" x="-12" y="' . self::f($y((float) $tick) + 4) . '" text-anchor="end">'
                    . e($tickFmt($tick)) . '</text>';
            }
        }

        return '<g class="chart-grid">' . $lines . '</g>' . ($text !== '' ? '<g class="chart-yaxis">' . $text . '</g>' : '');
    }

    private static function baseline(float $y): string
    {
        $py = self::crisp($y);

        return '<g class="chart-grid"><line class="chart-baseline" x1="0" x2="100%" y1="' . $py . '" y2="' . $py . '"/></g>';
    }

    /**
     * X-axis labels, thinned per width tier so they never collide. Each label carries the classes of the tiers
     * at which it is shown (xt-n … xt-w); charts.css picks the tier with a container query. Thinning is
     * anchored on the last label so the latest period is always named. An empty label is no tick at all: only the
     * named positions are thinned (sparse ticks, e.g. a day name at each midnight of an hourly series).
     *
     * @param list<string> $labels
     * @param list<float> $xs  positions in % of the plot width
     */
    private static function xAxis(array $labels, array $xs, float $y, int $pl, int $pr, bool $edges): string
    {
        $n = count($labels);
        $named = array_keys(array_filter($labels, static fn (string $label): bool => $label !== ''));
        $sparse = count($named) < $n;
        $widths = array_map(static fn (int $i): float => self::textWidth($labels[$i]), $named);
        $namedXs = array_map(static fn (int $i): float => $xs[$i], $named);
        $shown = [];
        foreach (self::TIERS as $tier => $container) {
            $plot = max(40.0, $container - $pl - $pr);
            $step = $named === [] ? 1 : self::labelStep($widths, $namedXs, $plot, $edges && !$sparse, $pl, $pr);
            for ($k = count($named) - 1; $k >= 0; $k -= $step) {
                $shown[$named[$k]][] = 'xt-' . $tier;
            }
        }
        ksort($shown);
        $out = '';
        foreach ($shown as $i => $tiers) {
            $anchor = $edges && $n > 1 && $i === 0 ? 'start' : ($edges && $n > 1 && $i === $n - 1 ? 'end' : 'middle');
            $out .= '<text class="chart-xtick ' . implode(' ', $tiers) . '" x="' . self::f($xs[$i]) . '%" y="' . self::f($y)
                . '" text-anchor="' . $anchor . '">' . e($labels[$i]) . '</text>';
        }

        return '<g class="chart-xaxis">' . $out . '</g>';
    }

    /**
     * Smallest label step at which no two labels are closer than 12px on a plot $plot px wide.
     *
     * @param list<float> $widths
     * @param list<float> $xs
     */
    private static function labelStep(array $widths, array $xs, float $plot, bool $edges, int $pl, int $pr): int
    {
        $n = count($widths);
        for ($step = 1; $step < $n; $step++) {
            $previousRight = null;
            $fits = true;
            for ($i = ($n - 1) % $step; $i < $n; $i += $step) {
                $x = $xs[$i] / 100 * $plot;
                $w = $widths[$i];
                [$left, $right] = $edges && $i === 0 ? [$x, $x + $w] : ($edges && $i === $n - 1 ? [$x - $w, $x] : [$x - $w / 2, $x + $w / 2]);
                if ($left < -$pl - 4 || $right > $plot + $pr + 4 || ($previousRight !== null && $left - $previousRight < 12)) {
                    $fits = false;
                    break;
                }
                $previousRight = $right;
            }
            if ($fits) {
                return $step;
            }
        }

        return max(1, $n);
    }

    /**
     * The width tiers (lt-n … lt-w) at which a label fits inside a segment $widthPct % of the plot wide.
     *
     * @return list<string>
     */
    private static function fitTiers(string $label, float $widthPct, float $size, int $pl, int $pr): array
    {
        $need = self::textWidth($label, $size, true) + 12;
        $tiers = [];
        foreach (self::TIERS as $tier => $container) {
            if ($widthPct / 100 * ($container - $pl - $pr) >= $need) {
                $tiers[] = 'lt-' . $tier;
            }
        }

        return $tiers;
    }

    /**
     * Legend: line keys for lines, rounded squares for bars and stacks, status glyphs for status series.
     * With $partial, a last key explains the lighter, outlined mark of a period still in progress ("To date").
     *
     * @param list<array{name: string, class: string}> $items
     */
    private static function legend(array $items, string $key, bool $partial = false): string
    {
        $out = '';
        if ($partial) {
            $items[] = ['name' => 'To date', 'class' => 'is-partial'];
        }
        foreach ($items as $item) {
            $status = str_starts_with($item['class'], 'st-') ? substr($item['class'], 3) : null;
            $swatch = match (true) {
                $item['class'] === 'is-partial' && $key === 'line' => '<svg class="chart-key chart-key--partial" viewBox="0 0 12 12"'
                    . ' aria-hidden="true" focusable="false"><circle class="chart-key-dot is-partial" cx="6" cy="6" r="4"/></svg>',
                $item['class'] === 'is-partial' => '<svg class="chart-key chart-key--partial" viewBox="0 0 12 12"'
                    . ' aria-hidden="true" focusable="false">'
                    . '<rect class="chart-key-rect is-partial" x="1" y="1" width="10" height="10" rx="3"/></svg>',
                $key === 'status' && $status !== null => self::glyph($status),
                $key === 'line' => '<svg class="chart-key chart-key--line" viewBox="0 0 16 12" aria-hidden="true" focusable="false">'
                    . '<line class="chart-key-line ' . $item['class'] . '" x1="2" y1="6" x2="14" y2="6"/></svg>',
                default => '<svg class="chart-key" viewBox="0 0 12 12" aria-hidden="true" focusable="false">'
                    . '<rect class="chart-key-rect ' . $item['class'] . '" x="1" y="1" width="10" height="10" rx="3"/></svg>',
            };
            $out .= '<li class="chart-legend-item">' . $swatch . '<span>' . e($item['name']) . '</span></li>';
        }

        return '<ul class="chart-legend" aria-label="Legend">' . $out . '</ul>';
    }

    /**
     * A status glyph: shape and colour together (check / triangle / diamond / cross), never colour alone.
     */
    private static function glyph(string $status): string
    {
        $ink = self::INK_ON['st-' . $status] ?? 'ink';
        $shape = match ($status) {
            'good' => '<circle class="chart-glyph st-good" cx="8" cy="8" r="7"/>'
                . '<path class="chart-glyph-mark is-' . $ink . '" d="M4.9 8.3 7 10.3 11.1 5.9"/>',
            'warning' => '<path class="chart-glyph st-warning" d="M8 1.9 14.6 13.6H1.4Z"/>'
                . '<path class="chart-glyph-mark is-' . $ink . '" d="M8 6.2V9.4M8 11.6V11.7"/>',
            'serious' => '<rect class="chart-glyph st-serious" x="3" y="3" width="10" height="10" rx="1.5" transform="rotate(45 8 8)"/>'
                . '<path class="chart-glyph-mark is-' . $ink . '" d="M8 4.9V8.4M8 10.8V10.9"/>',
            default => '<circle class="chart-glyph st-critical" cx="8" cy="8" r="7"/>'
                . '<path class="chart-glyph-mark is-' . $ink . '" d="M5.6 5.6 10.4 10.4M10.4 5.6 5.6 10.4"/>',
        };

        return '<svg class="chart-key chart-key--status" viewBox="0 0 16 16" aria-hidden="true" focusable="false">' . $shape . '</svg>';
    }

    /**
     * The table view: the WCAG twin of every chart, collapsed by default.
     *
     * @param list<string> $head
     * @param list<list<string>> $rows  first cell is the row header
     * @param array<int, string|null> $links  an optional href per row: its header becomes a link
     */
    private static function table(string $title, array $head, array $rows, array $links = []): string
    {
        $thead = '';
        foreach ($head as $cell) {
            $thead .= '<th scope="col">' . e($cell) . '</th>';
        }
        $tbody = '';
        foreach ($rows as $r => $row) {
            $header = e(array_shift($row));
            $href = (string) ($links[$r] ?? '');
            $tbody .= '<tr><th scope="row">' . ($href !== '' ? '<a href="' . e($href) . '">' . $header . '</a>' : $header) . '</th>';
            foreach ($row as $cell) {
                $tbody .= '<td>' . e($cell) . '</td>';
            }
            $tbody .= '</tr>';
        }

        return '<details class="chart-table"><summary>View as table</summary><div class="chart-table-wrap"><table>'
            . '<caption class="chart-sr">' . e($title) . '</caption>'
            . '<thead><tr>' . $thead . '</tr></thead><tbody>' . $tbody . '</tbody></table></div></details>';
    }

    /**
     * A column mark centred on x = $offset (0: the band centre): square at the baseline $base, rounded (4px) at
     * the data end $tip when $round. Works both ways: a tip above the baseline rounds the top, below it rounds
     * the bottom.
     */
    private static function columnPath(int $thickness, float $base, float $tip, bool $round, float $offset = 0.0): string
    {
        $half = $thickness / 2;
        $left = $offset - $half;
        $right = $offset + $half;
        $h = abs($base - $tip);
        $r = $round ? min((float) self::RADIUS, $half, $h) : 0.0;
        $dir = $tip < $base ? 1 : -1;
        if ($r <= 0) {
            return 'M' . self::f($left) . ',' . self::f($base) . 'V' . self::f($tip) . 'H' . self::f($right) . 'V' . self::f($base) . 'Z';
        }
        $sweep = $dir === 1 ? 1 : 0;

        return 'M' . self::f($left) . ',' . self::f($base)
            . 'V' . self::f($tip + $dir * $r)
            . 'A' . self::f($r) . ',' . self::f($r) . ' 0 0 ' . $sweep . ' ' . self::f($left + $r) . ',' . self::f($tip)
            . 'H' . self::f($right - $r)
            . 'A' . self::f($r) . ',' . self::f($r) . ' 0 0 ' . $sweep . ' ' . self::f($right) . ',' . self::f($tip + $dir * $r)
            . 'V' . self::f($base) . 'Z';
    }

    /**
     * The mirror of tipPath(): a bar drawn forward from its tip at x = 0 (rounded there) to the right, clipped
     * square at the baseline by its percentage-wide <svg> (the left side of a pyramid).
     */
    private static function tipPathLeft(int $thickness): string
    {
        $r = min((float) self::RADIUS, $thickness / 2);

        return 'M4000,0H' . self::f($r) . 'A' . self::f($r) . ',' . self::f($r) . ' 0 0 0 0,' . self::f($r)
            . 'V' . self::f($thickness - $r) . 'A' . self::f($r) . ',' . self::f($r) . ' 0 0 0 ' . self::f($r) . ',' . $thickness . 'H4000Z';
    }

    /**
     * A horizontal bar drawn back from its tip at x = 0: rounded data-end, and a body that runs far left so
     * the enclosing percentage-wide <svg> clips it square at the baseline.
     */
    private static function tipPath(int $thickness): string
    {
        $r = min((float) self::RADIUS, $thickness / 2);

        return 'M-4000,0H' . self::f(-$r) . 'A' . self::f($r) . ',' . self::f($r) . ' 0 0 1 0,' . self::f($r)
            . 'V' . self::f($thickness - $r) . 'A' . self::f($r) . ',' . self::f($r) . ' 0 0 1 ' . self::f(-$r) . ',' . $thickness . 'H-4000Z';
    }

    /**
     * Line and area paths for a series; nulls break the line.
     *
     * @param list<int|float|null> $values
     * @return array{line: string, area: string}
     */
    private static function pathFor(array $values, \Closure $x, \Closure $y, ?float $base = null): array
    {
        $line = '';
        $area = '';
        $run = [];
        $flush = static function () use (&$run, &$line, &$area, $base): void {
            if (count($run) >= 2) {
                $points = implode('L', array_map(static fn (array $p): string => self::f($p[0]) . ',' . self::f($p[1]), $run));
                $line .= 'M' . $points;
                if ($base !== null) {
                    $area .= 'M' . self::f($run[0][0]) . ',' . self::f($base) . 'L' . $points . 'L' . self::f($run[count($run) - 1][0]) . ','
                        . self::f($base) . 'Z';
                }
            }
            $run = [];
        };
        foreach ($values as $i => $v) {
            if ($v === null) {
                $flush();
                continue;
            }
            $run[] = [$x($i), $y((float) $v)];
        }
        $flush();

        return ['line' => $line, 'area' => $area];
    }

    /**
     * Indices of points with no neighbour on either side (drawn as dots, since a one-point path is invisible).
     *
     * @param list<int|float|null> $values
     * @return list<int>
     */
    private static function isolatedPoints(array $values): array
    {
        $out = [];
        $last = self::lastIndex($values);
        foreach ($values as $i => $v) {
            if ($v !== null && ($values[$i - 1] ?? null) === null && ($values[$i + 1] ?? null) === null && $i !== $last) {
                $out[] = $i;
            }
        }

        return $out;
    }

    /**
     * @param list<int|float|null> $values
     */
    private static function lastIndex(array $values): ?int
    {
        for ($i = count($values) - 1; $i >= 0; $i--) {
            if ($values[$i] !== null) {
                return $i;
            }
        }

        return null;
    }

    /**
     * @param list<string> $labels
     * @param list<array{name: string, values: list<int|float|null>, class: string}> $rows
     */
    private static function describeLine(array $labels, array $rows, \Closure $fmt): string
    {
        $n = count($labels);
        $span = $n > 1 ? ' from ' . $labels[0] . ' to ' . $labels[$n - 1] : '';
        $parts = ['Line chart of ' . $n . ' ' . ($n === 1 ? 'point' : 'points') . $span . '.'];
        foreach ($rows as $row) {
            $present = array_filter($row['values'], static fn ($v): bool => $v !== null);
            if ($present === []) {
                continue;
            }
            $maxIndex = array_search(max($present), $present, true);
            $minIndex = array_search(min($present), $present, true);
            $last = self::lastIndex($row['values']);
            $parts[] = $row['name'] . ': latest ' . $fmt($row['values'][$last]) . ', highest ' . $fmt($present[$maxIndex])
                . ' (' . $labels[$maxIndex] . '), lowest ' . $fmt($present[$minIndex]) . ' (' . $labels[$minIndex] . ').';
        }

        return implode(' ', $parts);
    }

    /**
     * The screen-reader summary of a category chart. Ties are said as ties: "All 3 categories at 2." when every
     * value is equal, and "Highest: A and B, tied at 5." (or "4 categories tied at 5.") when several share an extreme.
     *
     * @param list<string> $labels
     * @param list<float> $values
     */
    private static function describeCategories(string $kind, array $labels, array $values, \Closure $fmt): string
    {
        $n = count($labels);
        $head = $kind . ' of ' . $n . ' ' . ($n === 1 ? 'category' : 'categories') . '.';
        $max = max($values);
        $min = min($values);
        if ($n === 1) {
            return $head . ' ' . $labels[0] . ', ' . $fmt($values[0]) . '.';
        }
        if (abs($max - $min) < 1e-9) {
            return $head . ' All ' . $n . ' categories at ' . $fmt($max) . '.';
        }
        $extreme = static function (float $target) use ($labels, $values, $fmt): string {
            $names = [];
            foreach ($values as $i => $v) {
                if (abs($v - $target) < 1e-9) {
                    $names[] = $labels[$i];
                }
            }
            if (count($names) === 1) {
                return $names[0] . ', ' . $fmt($target);
            }
            if (count($names) <= 3) {
                $last = array_pop($names);

                return implode(', ', $names) . ' and ' . $last . ', tied at ' . $fmt($target);
            }

            return count($names) . ' categories tied at ' . $fmt($target);
        };

        return $head . ' Highest: ' . $extreme($max) . '. Lowest: ' . $extreme($min) . '.';
    }

    /**
     * The index from which points are a period still in progress (month, week or day to date): 'partial' => true
     * marks the last point, 'partialFrom' => i marks point i and every later one. Null when nothing is partial.
     *
     * @param array<string, mixed> $opts
     */
    private static function partialFrom(array $opts, int $n): ?int
    {
        if ($n <= 0) {
            return null;
        }
        if (isset($opts['partialFrom']) && is_numeric($opts['partialFrom'])) {
            $from = (int) $opts['partialFrom'];

            return $from >= 0 && $from < $n ? $from : null;
        }

        return !empty($opts['partial']) ? $n - 1 : null;
    }

    /**
     * A series split at the partial index: the complete run (the partial points blanked) and the in-progress run
     * (starting at the last complete point, so the lighter segment joins the line), or null when nothing is partial.
     *
     * @param list<int|float|null> $values
     * @return array{0: list<int|float|null>, 1: list<int|float|null>|null}
     */
    private static function splitPartial(array $values, ?int $partial): array
    {
        if ($partial === null) {
            return [$values, null];
        }
        $complete = [];
        $inProgress = [];
        foreach ($values as $i => $v) {
            $complete[] = $i < $partial ? $v : null;
            $inProgress[] = $i >= $partial - 1 ? $v : null;
        }

        return [$complete, $inProgress];
    }

    /**
     * The label of each point as the tooltip reads it and as the table prints it. A tooltip names the period
     * ("Week starting 7 Sep" when xLabel is a week unit) unless 'tipLabels' gives full labels ("Tue 22 Sep");
     * a partial period gets "(to date)" in both.
     *
     * @param list<string> $labels
     * @param array<string, mixed> $opts
     * @return array{0: list<string>, 1: list<string>}
     */
    private static function pointLabels(array $labels, array $opts, ?int $partial): array
    {
        $given = isset($opts['tipLabels']) && is_array($opts['tipLabels']) ? array_values($opts['tipLabels']) : [];
        $xLabel = trim((string) ($opts['xLabel'] ?? ''));
        $prefix = preg_match('/^(week|\d+\s+weeks)\b/i', $xLabel) === 1 ? $xLabel . ' ' : '';
        $tips = [];
        $table = [];
        foreach ($labels as $i => $label) {
            $full = isset($given[$i]) && is_scalar($given[$i]) && trim((string) $given[$i]) !== '' ? (string) $given[$i] : null;
            $note = $partial !== null && $i >= $partial ? self::PARTIAL_NOTE : '';
            $tips[] = ($full ?? $prefix . $label) . $note;
            $table[] = ($full ?? $label) . $note;
        }

        return [$tips, $table];
    }

    /**
     * @param list<string> $labels
     */
    private static function describePartial(array $labels, ?int $partial): string
    {
        if ($partial === null || !isset($labels[$partial])) {
            return '';
        }

        return $partial === count($labels) - 1
            ? ' The last period, ' . $labels[$partial] . ', is still in progress (to date).'
            : ' Periods from ' . $labels[$partial] . ' on are still in progress (to date).';
    }

    /**
     * @param list<string> $categories
     * @param list<array{name: string, values: list<int|float|null>, class: string}> $rows
     * @param array<int, float> $totals
     */
    private static function describeStacks(array $categories, array $rows, array $totals, \Closure $fmt): string
    {
        $maxIndex = (int) array_search(max($totals), $totals, true);
        $sums = array_map(static fn (array $r): float => array_sum(array_map(static fn ($v): float => max(0.0, (float) $v), $r['values'])), $rows);

        return 'Stacked bar chart of ' . count($categories) . ' categories by ' . implode(', ', array_column($rows, 'name')) . '. '
            . 'Overall: ' . implode(', ', array_map(static fn (array $r, float $s): string => $r['name'] . ' ' . $fmt($s), $rows, $sums)) . '. '
            . 'Largest total: ' . $categories[$maxIndex] . ', ' . $fmt($totals[$maxIndex]) . '.';
    }

    // ------------------------------------------------------------------ calendar, waffle and timeline pieces

    /**
     * A date option (a DateTimeInterface, or a 'Y-m-d' or date-time string) as midnight of that day, or null.
     */
    private static function dateOpt(mixed $value): ?\DateTimeImmutable
    {
        if ($value instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($value)->setTime(0, 0);
        }
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}/', $value) !== 1) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($value, 0, 10));

        return $date !== false && $date->format('Y-m-d') === substr($value, 0, 10) ? $date : null;
    }

    /**
     * A span of days as the reports write it: "14 – 20 Sep", "31 Aug – 6 Sep", "28 Dec 2025 – 3 Jan 2026",
     * or "24 Sep" for one day.
     */
    private static function dayRange(\DateTimeImmutable $from, \DateTimeImmutable $to): string
    {
        if ($from->format('Y-m-d') === $to->format('Y-m-d')) {
            return $from->format('j M');
        }
        if ($from->format('Y') !== $to->format('Y')) {
            return $from->format('j M Y') . " \u{2013} " . $to->format('j M Y');
        }

        return ($from->format('M') === $to->format('M') ? $from->format('j') : $from->format('j M')) . " \u{2013} " . $to->format('j M');
    }

    /**
     * The lower bounds of the calendar's steps 2–5 (step 1 is anything above zero below the first bound):
     * the caller's 'thresholds' (increasing numbers, to share a scale between calendars), or the largest clean
     * step s with 4s below the busiest day (whole counts: 1–5, 6–10, 11–15, 16–20, 21 or more). With five
     * or fewer at most, every count is its own step.
     *
     * @return list<int|float>
     */
    private static function calendarBounds(int|float $max, mixed $given): array
    {
        if (is_array($given)) {
            $bounds = [];
            $previous = 0.0;
            foreach (array_slice(array_values($given), 0, 4) as $bound) {
                if (is_numeric($bound) && (float) $bound > $previous) {
                    $bounds[] = $bound + 0;
                    $previous = (float) $bound;
                }
            }
            if ($bounds !== []) {
                return $bounds;
            }
        }
        $whole = self::allWhole([$max]);
        if ($whole && $max <= 5) {
            return array_values(array_filter([2, 3, 4, 5], static fn (int $b): bool => $b <= $max));
        }
        $step = $whole ? 1 : 0.01;
        for ($magnitude = $whole ? 1 : 0.01; $magnitude <= $max; $magnitude *= 10) {
            foreach ([1, 2, 2.5, 5] as $multiple) {
                $candidate = $multiple * $magnitude;
                if (($whole && abs($candidate - round($candidate)) > 1e-9) || 4 * $candidate >= $max) {
                    continue;
                }
                $step = max($step, $candidate);
            }
        }

        return array_map(
            static fn (int $k): int|float => $whole ? (int) round($k * $step + 1) : round($k * $step, 4),
            [1, 2, 3, 4],
        );
    }

    /**
     * The calendar key: zero and one entry per step, each with its colour class, its lower bound (the visible
     * label) and its range in words ("6 to 10", "21 or more").
     *
     * @param list<int|float> $bounds
     * @return list<array{class: string, from: string, say: string}>
     */
    private static function calendarRanges(array $bounds, bool $whole): array
    {
        $num = static fn (int|float $v): string => self::number($v, $whole ? 0 : 2);
        $ranges = [['class' => 'is-zero', 'from' => '0', 'say' => '0']];
        $lower = $whole ? 1 : null;
        foreach (array_merge($bounds, [null]) as $k => $next) {
            $from = $lower === null ? ($whole ? '1' : "\u{2009}>0") : $num($lower);
            if ($next === null) {
                $say = $lower === null ? 'more than 0' : $num($lower) . ' or more';
                $label = $from . (count($bounds) > 0 ? '+' : '');
            } elseif ($whole) {
                $say = (float) $next - 1 <= (float) $lower ? $num($lower) : $num($lower) . ' to ' . $num($next - 1);
                $label = $from;
            } else {
                $say = ($lower === null ? 'under ' : $num($lower) . ' to under ') . $num($next);
                $label = $from;
            }
            $ranges[] = ['class' => 'ramp-' . ($k + 1), 'from' => $label, 'say' => $say];
            $lower = $next;
        }

        return $ranges;
    }

    /**
     * The calendar's span: today, whether today is drawn (as a period to date), the last day, the number of weeks
     * and the Monday the first week starts on.
     *
     * @param array<string, mixed> $opts
     * @return array{0: \DateTimeImmutable, 1: bool, 2: \DateTimeImmutable, 3: int, 4: \DateTimeImmutable}
     */
    private static function calendarSpan(array $opts): array
    {
        $today = self::dateOpt($opts['today'] ?? null) ?? new \DateTimeImmutable('today');
        $includeToday = !empty($opts['includeToday']);
        $end = self::dateOpt($opts['end'] ?? null) ?? ($includeToday ? $today : $today->modify('-1 day'));
        $weeks = max(1, min(53, (int) ($opts['weeks'] ?? 26)));
        $start = $end->modify('-' . ((int) $end->format('N') - 1) . ' days')->modify('-' . ($weeks - 1) . ' weeks');

        return [$today, $includeToday, $end, $weeks, $start];
    }

    /**
     * The calendar's grid, shared by both modes: 14px cells on a 16px pitch (the 2px surface gap), right-anchored
     * so a narrow container keeps the latest weeks; each week's classes for the narrow fits (cal-old13/26); month
     * names on top at the week holding the 1st (the first week: its own month), never two within 2 weeks, plus the
     * first week left showing in a narrow fit; Mon / Wed / Fri on the left.
     *
     * @return array{cell: int, pitch: int, top: int, width: int, height: int, fit: int, colX: \Closure(int): int,
     *     colClass: \Closure(int): string, months: string, weekdays: string}
     */
    private static function calendarFrame(\DateTimeImmutable $start, \DateTimeImmutable $end, int $weeks): array
    {
        $cell = 14;
        $pitch = $cell + self::GAP;
        $left = 32;
        $top = 20;
        $width = $left + $weeks * $pitch - self::GAP;
        $height = $top + 7 * $pitch - self::GAP;
        $fit = $weeks <= 13 ? 13 : ($weeks <= 26 ? 26 : ($weeks <= 39 ? 39 : 53));
        $colClass = static function (int $col) use ($weeks): string {
            $fromEnd = $weeks - 1 - $col;

            return ($fromEnd >= 13 ? ' cal-old13' : '') . ($fromEnd >= 26 ? ' cal-old26' : '');
        };
        $colX = static fn (int $col): int => -($weeks - $col) * $pitch + self::GAP;

        // Month names: at the week holding the 1st (the first week: its own month), never two within 2 weeks.
        $labelAt = [];
        for ($c = 0; $c < $weeks; $c++) {
            $monday = $start->modify('+' . ($c * 7) . ' days');
            $sunday = $monday->modify('+6 days');
            $first = (int) $sunday->format('j') <= 7 ? $sunday->modify('first day of this month') : null;
            if ($c === 0) {
                $labelAt[$c] = $first ?? $monday;
            } elseif ($first !== null) {
                $labelAt[$c] = $first;
            }
        }
        $spansYears = $start->format('Y') !== $end->format('Y');
        $monthText = static fn (\DateTimeImmutable $d): string => $spansYears && $d->format('n') === '1' ? $d->format('M Y') : $d->format('M');
        $shown = [];
        foreach ($labelAt as $c => $date) {
            $next = null;
            foreach (array_keys($labelAt) as $later) {
                if ($later > $c) {
                    $next = $later;
                    break;
                }
            }
            if ($c === 0 && $next !== null && $next - $c < 3) {
                continue;
            }
            $shown[$c] = [$monthText($date), $colClass($c)];
        }
        // In the narrow modes the first visible week names its month when no label sits there.
        foreach ([13 => 'cal-only13', 26 => 'cal-only26'] as $visible => $only) {
            $c = $weeks - $visible;
            if ($c <= 0 || $fit <= $visible || isset($shown[$c])) {
                continue;
            }
            $near = false;
            foreach (array_keys($shown) as $at) {
                if ($at > $c && $at - $c < 3) {
                    $near = true;
                }
            }
            if (!$near) {
                $shown[-$c - 1] = [$monthText($start->modify('+' . ($c * 7) . ' days')), ' ' . $only, $c];
            }
        }
        $months = '';
        foreach ($shown as $key => $label) {
            $c = $label[2] ?? $key;
            $months .= '<text class="chart-cal-month' . $label[1] . '" x="' . $colX((int) $c) . '" y="12">' . e($label[0]) . '</text>';
        }

        $weekdays = '';
        foreach ([0 => 'Mon', 2 => 'Wed', 4 => 'Fri'] as $row => $name) {
            $weekdays .= '<text class="chart-cal-day" x="0" y="' . ($top + $row * $pitch + 11) . '">' . $name . '</text>';
        }

        return [
            'cell' => $cell,
            'pitch' => $pitch,
            'top' => $top,
            'width' => $width,
            'height' => $height,
            'fit' => $fit,
            'colX' => $colX,
            'colClass' => $colClass,
            'months' => $months,
            'weekdays' => $weekdays,
        ];
    }

    /**
     * The calendar's drawing (one image: weekdays, months and the cells) and its overlay of day targets (a
     * 7-row keyboard grid), both right-anchored inside the fixed-size frame.
     *
     * @param array<string, mixed> $frame calendarFrame()
     * @return array{0: string, 1: string}
     */
    private static function calendarSvgs(string $id, string $title, string $describe, array $frame, string $cells, string $hits): array
    {
        $height = (int) $frame['height'];
        $svgAttrs = ' width="' . (int) $frame['width'] . '" height="' . $height . '"';
        $svg = '<svg class="chart-cal-svg"' . $svgAttrs . ' role="img" aria-labelledby="' . e($id) . '-t ' . e($id) . '-d" focusable="false">'
            . '<title id="' . e($id) . '-t">' . e($title) . '</title><desc id="' . e($id) . '-d">' . e($describe) . '</desc>'
            . '<g class="chart-cal-days">' . $frame['weekdays'] . '</g>'
            . '<svg x="100%" y="0" width="1" height="' . $height . '" overflow="visible">'
            . '<g class="chart-cal-months">' . $frame['months'] . '</g><g class="chart-reveal">' . $cells . '</g></svg></svg>';
        $hitLayer = '<svg class="chart-cal-svg chart-hits"' . $svgAttrs . ' role="group" aria-label="' . e($title . ': days') . '"'
            . ' data-grid="7" focusable="false"><svg x="100%" y="0" width="1" height="' . $height . '" overflow="visible">' . $hits . '</svg></svg>';

        return [$svg, $hitLayer];
    }

    /**
     * One day of a status calendar: its square in the state's colour (a lighter step with its outline while the
     * day is still running) and the state's glyph on it.
     *
     * @param array{class: string, glyph: string} $state
     */
    private static function statusCell(array $state, int $x, int $y, int $i, bool $partial): string
    {
        return '<rect class="chart-mark chart-cell ' . $state['class'] . ($partial ? ' is-partial' : '') . '" x="' . $x . '" y="' . $y
            . '" width="14" height="14" rx="3" data-i="' . $i . '"/>'
            . self::unitGlyph($state['glyph'], $partial ? 'ink' : (self::INK_ON[$state['class']] ?? 'ink'), $x, $y, 14);
    }

    /**
     * One unit of a waffle at (x, y): a rounded square in its state's colour, with the state's glyph so colour
     * never works alone (hollow and partial are drawn inset, so their outline stays inside the 2px gap).
     *
     * @param array{class: string, glyph: string} $state
     */
    private static function unitMark(array $state, int $x, int $y, int $size): string
    {
        $class = $state['class'];
        $glyph = $state['glyph'];
        if ($glyph === 'hollow' || $glyph === 'partial') {
            return '<rect class="chart-unit is-' . $glyph . ' ' . $class . '" x="' . self::f($x + 0.75) . '" y="' . self::f($y + 0.75)
                . '" width="' . self::f($size - 1.5) . '" height="' . self::f($size - 1.5) . '" rx="2.5"/>';
        }

        return '<rect class="chart-unit ' . $class . '" x="' . $x . '" y="' . $y . '" width="' . $size . '" height="' . $size . '" rx="3"/>'
            . self::unitGlyph($glyph, self::INK_ON[$class] ?? 'ink', $x, $y, $size);
    }

    /**
     * The glyph drawn on a unit or a status day at (x, y) in ink or paper (whichever contrasts with the fill):
     * check, cross, dot, dash; nothing for solid (and the inset hollow and partial units).
     */
    private static function unitGlyph(string $glyph, string $ink, int|float $x, int|float $y, int $size): string
    {
        return match ($glyph) {
            'check' => '<path class="chart-unit-mark is-' . $ink . '" d="M' . self::f($x + 3.6) . ' ' . self::f($y + 7.3) . 'l2.4 2.4 4.5-4.8"/>',
            'cross' => '<path class="chart-unit-mark is-' . $ink . '" d="M' . self::f($x + 4.5) . ' ' . self::f($y + 4.5) . 'l5 5M'
                . self::f($x + 9.5) . ' ' . self::f($y + 4.5) . 'l-5 5"/>',
            'dot' => '<circle class="chart-unit-dot is-' . $ink . '" cx="' . self::f($x + $size / 2) . '" cy="' . self::f($y + $size / 2)
                . '" r="2"/>',
            'dash' => '<path class="chart-unit-mark is-' . $ink . '" d="M' . self::f($x + 4) . ' ' . self::f($y + $size / 2) . 'h6"/>',
            default => '',
        };
    }

    /**
     * @param list<string> $categories
     * @param list<array{name: string, values: list<int|float|null>, class: string}> $rows
     */
    private static function describeGrouped(array $categories, array $rows, \Closure $fmt): string
    {
        $best = null;
        foreach ($rows as $row) {
            foreach ($row['values'] as $i => $v) {
                if ($v !== null && ($best === null || $v > $best[2])) {
                    $best = [$row['name'], $categories[$i], $v];
                }
            }
        }
        $sums = array_map(
            static fn (array $r): string => $r['name'] . ' ' . $fmt(array_sum(array_map(static fn ($v): float => (float) $v, $r['values']))),
            $rows,
        );

        return 'Grouped column chart of ' . count($categories) . ' ' . (count($categories) === 1 ? 'category' : 'categories') . ' by '
            . implode(', ', array_column($rows, 'name')) . '. Overall: ' . implode(', ', $sums) . '.'
            . ($best !== null ? ' Highest: ' . $best[0] . ' in ' . $best[1] . ', ' . $fmt($best[2]) . '.' : '');
    }

    /**
     * A status or state code as words ("under_review" → "Under review"), through the app's label() helper
     * when it is loaded.
     */
    private static function humanise(string $code): string
    {
        return function_exists('label') ? label($code) : ucfirst(str_replace('_', ' ', $code));
    }

    /**
     * Date labels under a timeline, each starting at its tick (a month or week reads from its first day),
     * thinned per width tier from the first so they never collide or run past the plot.
     *
     * @param list<string> $labels
     * @param list<float> $xs  positions in % of the plot width
     */
    private static function startAxis(array $labels, array $xs, float $y, int $pr): string
    {
        $n = count($labels);
        $shown = [];
        foreach (self::TIERS as $tier => $container) {
            $plot = max(40.0, $container - $pr);
            for ($step = 1; $step <= max(1, $n); $step++) {
                $fits = true;
                $previousRight = null;
                for ($i = 0; $i < $n; $i += $step) {
                    $left = $xs[$i] / 100 * $plot + 4;
                    $right = $left + self::textWidth($labels[$i]);
                    if ($right > $plot + $pr || ($previousRight !== null && $left - $previousRight < 12)) {
                        $fits = false;
                        break;
                    }
                    $previousRight = $right;
                }
                if ($fits) {
                    for ($i = 0; $i < $n; $i += $step) {
                        $shown[$i][] = 'xt-' . $tier;
                    }
                    break;
                }
            }
        }
        ksort($shown);
        $out = '';
        foreach ($shown as $i => $tiers) {
            $out .= '<svg x="' . self::f($xs[$i]) . '%" y="0" width="1" height="1" overflow="visible"><text class="chart-xtick '
                . implode(' ', $tiers) . '" x="4" y="' . self::f($y) . '">' . e($labels[$i]) . '</text></svg>';
        }

        return '<g class="chart-xaxis">' . $out . '</g>';
    }

    // ------------------------------------------------------------------ small helpers

    /**
     * @param array<int|string, mixed> $series
     * @return list<array{name: string, values: list<int|float|null>, class: string}>
     */
    private static function normaliseSeries(array $series, int $length, bool $status): array
    {
        $out = [];
        $index = 0;
        foreach ($series as $key => $item) {
            if (is_array($item) && array_key_exists('values', $item)) {
                $name = (string) ($item['name'] ?? (is_string($key) ? $key : 'Series ' . ($index + 1)));
                $values = is_array($item['values']) ? array_values($item['values']) : [];
                $meta = $item;
            } else {
                $name = is_string($key) ? $key : 'Series ' . ($index + 1);
                $values = is_array($item) ? array_values($item) : [];
                $meta = [];
            }
            $clean = [];
            for ($i = 0; $i < $length; $i++) {
                $v = $values[$i] ?? null;
                $clean[] = is_int($v) || is_float($v) || (is_string($v) && is_numeric($v)) ? $v + 0 : null;
            }
            $out[] = ['name' => $name, 'values' => $clean, 'class' => self::markClass($meta, $index, $status)];
            $index++;
        }

        return $out;
    }

    /**
     * @param array<int|string, mixed> $rows
     * @return list<array{label: string, value: int|float|null}>
     */
    private static function normaliseRows(array $rows): array
    {
        $out = [];
        foreach ($rows as $key => $row) {
            if (is_array($row)) {
                $label = (string) ($row['label'] ?? $key);
                $v = $row['value'] ?? null;
            } else {
                $label = (string) $key;
                $v = $row;
            }
            $out[] = ['label' => $label, 'value' => is_int($v) || is_float($v) || (is_string($v) && is_numeric($v)) ? $v + 0 : null];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $meta
     */
    private static function markClass(array $meta, int $index, bool $status): string
    {
        if ($status) {
            $s = self::status($meta['status'] ?? null);

            return $s !== null ? 'st-' . $s : 's-other';
        }
        $slot = $meta['slot'] ?? $index + 1;
        if ($slot === 'other') {
            return 's-other';
        }
        $slot = (int) $slot;

        return $slot >= 1 && $slot <= 5 ? 's' . $slot : 's-other';
    }

    private static function status(mixed $status): ?string
    {
        return is_string($status) && in_array($status, self::STATUSES, true) ? $status : null;
    }

    /**
     * @param list<array{name: string, values: list<int|float|null>, class: string}> $rows
     * @return list<int|float>
     */
    private static function collect(array $rows): array
    {
        $values = [];
        foreach ($rows as $row) {
            foreach ($row['values'] as $v) {
                if ($v !== null) {
                    $values[] = $v;
                }
            }
        }

        return $values;
    }

    /**
     * @param list<int|float> $values
     */
    private static function allWhole(array $values): bool
    {
        foreach ($values as $v) {
            if (abs((float) $v - round((float) $v)) > 1e-9) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $opts
     * @param list<int|float> $values
     * @return \Closure(int|float): string
     */
    private static function formatter(array $opts, array $values): \Closure
    {
        $format = (string) ($opts['format'] ?? 'number');
        $suffix = (string) ($opts['suffix'] ?? '');
        $decimals = isset($opts['decimals']) ? (int) $opts['decimals'] : (self::allWhole($values) ? 0 : 1);

        return match ($format) {
            'percent' => static fn (int|float $v): string => self::number($v, $decimals) . '%' . $suffix,
            'compact' => static fn (int|float $v): string => self::compact($v) . $suffix,
            'bytes' => static fn (int|float $v): string => self::bytes($v) . $suffix,
            default => static fn (int|float $v): string => self::number($v, $decimals) . $suffix,
        };
    }

    /**
     * @param array<string, mixed> $opts
     * @param list<int|float> $ticks
     * @return \Closure(int|float): string
     */
    private static function tickFormatter(array $opts, array $ticks): \Closure
    {
        $decimals = 0;
        foreach ($ticks as $tick) {
            $text = rtrim(rtrim(number_format((float) $tick, 6, '.', ''), '0'), '.');
            $decimals = max($decimals, str_contains($text, '.') ? strlen($text) - strpos($text, '.') - 1 : 0);
        }
        $format = (string) ($opts['format'] ?? 'number');
        $unit = $format === 'bytes' ? self::bytesUnit(max(array_map(static fn ($t): float => abs((float) $t), $ticks ?: [0]))) : 1;

        return match ($format) {
            'percent' => static fn (int|float $v): string => self::number($v, $decimals) . '%',
            'compact' => static fn (int|float $v): string => self::compact($v),
            'bytes' => static fn (int|float $v): string => self::bytes($v, $unit),
            default => static fn (int|float $v): string => self::number($v, $decimals),
        };
    }

    /**
     * @param array<string, mixed> $opts
     */
    private static function figureValue(int|float|string $value, array $opts, bool $compact): string
    {
        if (!is_numeric($value)) {
            return e((string) $value);
        }
        $number = $value + 0;
        $format = (string) ($opts['format'] ?? 'number');
        $suffix = (string) ($opts['suffix'] ?? '');
        $text = match (true) {
            $format === 'percent' => self::number($number, self::allWhole([$number]) ? 0 : 1) . '%',
            $format === 'bytes' => self::bytes($number),
            $compact || abs($number) >= 1e6 => self::compact($number),
            default => self::number($number, self::allWhole([$number]) ? 0 : 1),
        };

        return '<data value="' . e((string) $number) . '">' . e($text . $suffix) . '</data>';
    }

    /**
     * A signed delta pill; green when this direction is good, red when bad, neutral when unknown.
     *
     * @param array<string, mixed> $opts
     */
    private static function delta(array $opts): string
    {
        if (!isset($opts['delta']) || $opts['delta'] === '') {
            return '';
        }
        $delta = $opts['delta'];
        if (is_numeric($delta)) {
            $number = $delta + 0;
            $direction = $number > 0 ? 'up' : ($number < 0 ? 'down' : 'flat');
            $text = ($number > 0 ? '+' : '') . self::number($number, self::allWhole([$number]) ? 0 : 1) . (string) ($opts['deltaSuffix'] ?? '%');
        } else {
            $text = (string) $delta;
            $first = mb_substr(ltrim($text), 0, 1);
            $direction = $first === '+' ? 'up' : ($first === '-' || $first === "\u{2212}" ? 'down' : 'flat');
        }
        $tone = array_key_exists('deltaGood', $opts) ? ((bool) $opts['deltaGood'] ? ' is-good' : ' is-bad') : '';
        $arrow = match ($direction) {
            'up' => '<svg class="chart-delta-arrow" viewBox="0 0 10 10" aria-hidden="true" focusable="false"><path d="M5 1.5 8.8 7.5H1.2Z"/></svg>',
            'down' => '<svg class="chart-delta-arrow" viewBox="0 0 10 10" aria-hidden="true" focusable="false"><path d="M5 8.5 1.2 2.5H8.8Z"/></svg>',
            default => '',
        };

        return '<span class="chart-delta is-' . $direction . $tone . '">' . $arrow . '<span>' . e($text) . '</span></span>';
    }

    /**
     * @param list<string> $labels
     */
    private static function fitsVertically(array $labels): bool
    {
        $n = count($labels);
        if ($n === 0 || $n > 12) {
            return false;
        }
        $band = (self::TIERS['n'] - 16) / $n;
        foreach ($labels as $label) {
            if (self::textWidth($label) + 8 > $band || self::textWidth($label) > 88) {
                return false;
            }
        }

        return true;
    }

    private static function truncate(string $text, float $maxWidth, float $size): string
    {
        if (self::textWidth($text, $size) <= $maxWidth) {
            return $text;
        }
        $chars = mb_str_split($text);
        while ($chars !== [] && self::textWidth(implode('', $chars) . "\u{2026}", $size) > $maxWidth) {
            array_pop($chars);
        }

        return rtrim(implode('', $chars)) . "\u{2026}";
    }

    private static function sentenceCase(string $text): string
    {
        $text = trim($text);

        return $text === '' ? '' : mb_strtoupper(mb_substr($text, 0, 1)) . mb_substr($text, 1);
    }

    /**
     * @param array<string, mixed> $opts
     */
    private static function plotHeight(array $opts, int $default): int
    {
        $height = (int) ($opts['height'] ?? $default);

        return max(80, min(480, (int) (round($height / 8) * 8)));
    }

    /**
     * @param array<string, mixed> $opts
     */
    private static function id(array $opts, string $prefix): string
    {
        $given = isset($opts['id']) ? (string) preg_replace('/[^a-z0-9-]/', '', strtolower((string) $opts['id'])) : '';

        return $given !== '' ? $given : $prefix . '-' . (++self::$sequence);
    }

    /**
     * @param array<string, mixed> $opts
     */
    private static function classes(string $base, array $opts): string
    {
        $extra = isset($opts['class']) ? trim((string) preg_replace('/[^a-z0-9 _-]/i', '', (string) $opts['class'])) : '';

        return e($extra !== '' ? $base . ' ' . $extra : $base);
    }

    /**
     * Round up to the 8px grid, as a multiple of 8 capped at $maxSteps × 8.
     */
    private static function step8(float $px, int $maxSteps): int
    {
        return (int) min($maxSteps * 8, max(0, (int) ceil($px / 8) * 8));
    }

    /**
     * A 1px line on a pixel boundary renders crisp.
     */
    private static function crisp(float $y): string
    {
        return self::f(floor($y) + 0.5);
    }

    /**
     * An SVG coordinate: at most two decimals, no trailing zeros, never "-0".
     */
    private static function f(float|int $value): string
    {
        $text = rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');

        return $text === '-0' || $text === '' ? '0' : $text;
    }
}
