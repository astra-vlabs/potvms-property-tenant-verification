<?php
/**
 * Design gallery — analytics (rendered inside /_design). Realistic POTVMS figures drawn with App\Core\Chart:
 * the hero figure, KPI stat tiles, trend lines, status-coloured outcome stacks, category bars, meters, and the
 * signature visuals: the calendar heatmap, the unit matrix, the timeline of windows, grouped columns, a shared
 * scale ('yMax') and sizes in bytes. Sample data only: this view never reads the database.
 */

use App\Core\Chart;

$days = [
    '27 Aug', '28 Aug', '29 Aug', '30 Aug', '31 Aug', '1 Sep', '2 Sep', '3 Sep', '4 Sep', '5 Sep',
    '6 Sep', '7 Sep', '8 Sep', '9 Sep', '10 Sep', '11 Sep', '12 Sep', '13 Sep', '14 Sep', '15 Sep',
    '16 Sep', '17 Sep', '18 Sep', '19 Sep', '20 Sep', '21 Sep', '22 Sep', '23 Sep', '24 Sep', '25 Sep',
];
$daily = [
    419, 412, 204, 123, 480, 437, 421, 452, 426, 209, 130, 473, 463, 493, 449,
    459, 225, 154, 532, 483, 526, 465, 525, 224, 144, 521, 499, 539, 496, 528,
];
$weeks = ['3 Aug', '10 Aug', '17 Aug', '24 Aug', '31 Aug', '7 Sep', '14 Sep', '21 Sep'];
$quarterWeeks = ['6 Jul', '13 Jul', '20 Jul', '27 Jul', '3 Aug', '10 Aug', '17 Aug', '24 Aug', '31 Aug', '7 Sep', '14 Sep', '21 Sep'];
$months = ['Oct', 'Nov', 'Dec', 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep'];
$issued = [842, 876, 790, 951, 1003, 1068, 1112, 1087, 1154, 1198, 1231, 1043];
// Outcomes by week: verified checks dominate, so the stack shows only the checks that did NOT verify
// (a giant saturated "good" block would drown the part worth reading); the verified share is the summary.
$verifiedWeekly = [1912, 1987, 2046, 2011, 2130, 2204, 2251, 2318];
$expiredWeekly = [164, 171, 158, 176, 162, 149, 141, 133];
$noMatchWeekly = [142, 138, 151, 129, 134, 127, 118, 112];
$revokedWeekly = [38, 41, 36, 44, 39, 35, 33, 31];
$lastWeek = count($weeks) - 1;
$verifiedShare = $verifiedWeekly[$lastWeek]
    / ($verifiedWeekly[$lastWeek] + $expiredWeekly[$lastWeek] + $noMatchWeekly[$lastWeek] + $revokedWeekly[$lastWeek]) * 100;
?>
<section class="ds-section" id="charts" aria-labelledby="ds-charts">
<h2 id="ds-charts">Charts</h2>
<p class="ds-intro">Server-rendered SVG with a validated palette, thin marks and hairline grids. Every chart reads
    without JavaScript, has a table view, and answers hover and keyboard focus alike. Status colours sit in the flag
    families (brand-hue green, deep gold, vermilion, deep red); plain meters are ink, so a panel never shows two
    different greens.</p>
<div class="chart-gallery">
    <div class="chart-gallery-grid">
        <div class="chart-gallery-panel cg-hero">
            <?= Chart::hero('Verifications, last 30 days', array_sum($daily), 'Across 38 institutions, 96% answered at first check', [
                'delta' => 8.2,
                'deltaGood' => true,
            ]) ?>
            <?= Chart::sparkline($daily, ['height' => 64, 'class' => 'cg-hero-spark', 'label' => 'Daily verifications over the last 30 days, rising from 419 to 528']) ?>
        </div>

        <div class="cg-tiles">
            <?= Chart::statTile('Verifications today', 528, [
                'delta' => 6.5,
                'deltaGood' => true,
                'hint' => 'so far today, vs last Friday',
                'spark' => [437, 421, 452, 426, 473, 463, 493, 449, 459, 532, 483, 528],
                'partial' => true,
            ]) ?>
            <?= Chart::statTile('Certificates issued', array_sum($issued), [
                'delta' => 4.3,
                'deltaGood' => true,
                'hint' => 'in the last 12 months',
                'spark' => $issued,
                'partial' => true,
            ]) ?>
            <?= Chart::statTile('Median time to verify', 2.4, [
                'suffix' => ' s',
                'delta' => -0.2,
                'deltaSuffix' => ' s',
                'deltaGood' => true,
                'hint' => 'vs last week',
                'spark' => [3.1, 3.0, 2.9, 3.0, 2.8, 2.7, 2.7, 2.6, 2.6, 2.5, 2.5, 2.4],
            ]) ?>
            <?= Chart::statTile('Identity checks waiting', 37, [
                'delta' => 9,
                'deltaSuffix' => '',
                'deltaGood' => false,
                'hint' => 'since yesterday',
                'spark' => [18, 22, 19, 25, 21, 27, 24, 29, 26, 31, 28, 37],
            ]) ?>
        </div>

        <div class="cg-wide">
            <?= Chart::line('Verifications per day', $days, [['name' => 'Verifications', 'values' => $daily]], [
                'subtitle' => 'Last 30 days, all institutions',
                'summary' => ['value' => array_sum($daily), 'label' => 'in 30 days'],
                'xLabel' => 'Day',
                'height' => 240,
                'panel' => true,
                'heading' => 'h3',
            ]) ?>
        </div>

        <div class="cg-half">
            <?= Chart::stacked('Checks that did not verify, by week', $weeks, [
                // Colours come from the badges (chart_status): expired is a gold pill, revoked a red one, and
                // "no match or not confirmed" a neutral grey one, so it is the de-emphasis grey here too.
                ['name' => 'Certificate expired', 'status' => chart_status('outcome', 'certificate_expired'), 'values' => $expiredWeekly],
                ['name' => 'No match or not confirmed', 'status' => chart_status('outcome', 'no_match'), 'values' => $noMatchWeekly],
                ['name' => 'Certificate revoked', 'status' => chart_status('outcome', 'certificate_revoked'), 'values' => $revokedWeekly],
            ], [
                'subtitle' => 'Week starting, all institutions',
                'status' => true,
                'orientation' => 'vertical',
                'xLabel' => 'Week starting',
                'summary' => ['value' => Chart::number($verifiedShare) . '%', 'label' => 'verified, latest week'],
                'panel' => true,
                'heading' => 'h3',
            ]) ?>
        </div>

        <div class="cg-half">
            <?= Chart::bars('Tenancies by status', [
                'Active' => 1842,
                'Ended' => 1106,
                'Awaiting tenant confirmation' => 214,
                'Draft' => 96,
                'Terminated' => 58,
                'Disputed' => 37,
                'Rejected' => 21,
            ], [
                'subtitle' => 'All managed properties, today',
                'xLabel' => 'Status',
                'valueLabel' => 'Tenancies',
                'panel' => true,
                'heading' => 'h3',
            ]) ?>
        </div>

        <div class="cg-major">
            <?= Chart::line('Verifications by institution type', $quarterWeeks, [
                ['name' => 'Banks', 'values' => [812, 834, 851, 842, 877, 903, 921, 915, 948, 972, 990, 1012]],
                ['name' => 'Employers', 'values' => [522, 530, 541, 566, 559, 584, 602, 611, 633, 640, 652, 671]],
                ['name' => 'Letting agents', 'values' => [311, 322, 318, 336, 349, 352, 371, 368, 384, 399, 405, 421]],
            ], [
                'subtitle' => 'Weekly, last 12 weeks',
                'xLabel' => 'Week starting',
                'panel' => true,
                'heading' => 'h3',
            ]) ?>
        </div>

        <div class="chart-gallery-panel cg-minor cg-meters">
            <h3 class="chart-title">Service levels</h3>
            <div class="meter-list mb-0">
                <?= Chart::meter('Occupancy across managed units', 412, 474, ['unit' => 'units']) ?>
                <?= Chart::meter('Identity checks inside the 48-hour target', 181, 188, ['status' => 'good', 'statusLabel' => 'On target']) ?>
                <?= Chart::meter('Daily verification capacity used', 528, 600, ['status' => 'serious', 'statusLabel' => 'Near capacity', 'unit' => 'checks']) ?>
                <?= Chart::meter('Certificates expiring within 30 days', 64, 1284, ['status' => 'warning', 'statusLabel' => 'Renewals due', 'unit' => 'certificates']) ?>
            </div>
        </div>

        <div class="cg-half">
            <?= Chart::bars('Certificates issued per month', array_combine($months, $issued), [
                'subtitle' => 'October 2025 to September 2026 (September to date)',
                'orientation' => 'vertical',
                'partial' => true,
                'xLabel' => 'Month',
                'valueLabel' => 'Certificates',
                'panel' => true,
                'heading' => 'h3',
            ]) ?>
        </div>

        <div class="cg-half">
            <?= Chart::stacked('How institutions look up certificates', [
                'Banks and building societies', 'Employers', 'Letting agents', 'Government departments',
            ], [
                ['name' => 'Certificate reference', 'values' => [2104, 1122, 608, 402]],
                ['name' => 'QR scan', 'values' => [1486, 1305, 1144, 211]],
                ['name' => 'Consent code', 'values' => [612, 247, 156, 318]],
            ], [
                'subtitle' => 'Share of lookups by method, last 90 days',
                'percent' => true,
                'xLabel' => 'Institution type',
                'panel' => true,
                'heading' => 'h3',
            ]) ?>
        </div>

        <?php
        // Signature visuals (docs/design-system.md §7): the calendar heatmap, the unit matrix, the timeline of
        // windows and grouped columns, with dates relative to today so the gallery always reads as current.
        $galleryToday = new DateTimeImmutable('today');
        $checksDaily = [];
        for ($i = 0; $i < 7 * 27; $i++) {
            $day = $galleryToday->modify('-' . $i . ' days');
            $weekend = (int) $day->format('N') >= 6;
            $wave = (int) round(3 * sin($i / 9));
            $jitter = ($i * 7919) % 7;
            $checksDaily[$day->format('Y-m-d')] = max(0, ($weekend ? -1 : 12) + $wave + $jitter - ($weekend ? 2 : 0));
        }
        $checksDaily[$galleryToday->format('Y-m-d')] = 6;
        $tenantChecks = [];
        foreach ([2, 3, 9, 10, 16, 23, 24, 31, 37, 44, 45, 51, 58, 65, 66, 72, 79, 86] as $k => $ago) {
            $tenantChecks[$galleryToday->modify('-' . $ago . ' days')->format('Y-m-d')] = $k % 5 === 0 ? 3 : ($k % 3 === 0 ? 2 : 1);
        }
        $portfolio = [
            ['label' => 'Stand 204 Hillside', 'href' => '#charts', 'cells' => array_merge(array_fill(0, 7, 'occupied'), ['upcoming', 'vacant', 'vacant'])],
            ['label' => '12 Fife Avenue, Avenues', 'href' => '#charts', 'cells' => array_merge(array_fill(0, 14, 'occupied'), ['disputed', 'upcoming', 'vacant', 'vacant'])],
            ['label' => 'Kopje Court', 'href' => '#charts', 'cells' => array_merge(array_fill(0, 21, 'occupied'), ['vacant', 'vacant', 'vacant', 'upcoming', 'upcoming', 'disputed'])],
            ['label' => '3 Selous Mews', 'href' => '#charts', 'cells' => ['occupied', 'occupied', 'vacant']],
            ['label' => 'Cottage, 9 Mazowe Road', 'href' => '#charts', 'cells' => ['occupied']],
        ];
        $unitStates = [
            'occupied' => ['label' => 'Occupied', 'status' => chart_status('tenancy', 'active')],
            'upcoming' => ['label' => 'Tenancy starting soon', 'status' => chart_status('tenancy', 'active'), 'glyph' => 'partial'],
            'vacant' => ['label' => 'Vacant', 'status' => 'none', 'glyph' => 'hollow'],
            'disputed' => ['label' => 'Disputed', 'status' => chart_status('tenancy', 'disputed'), 'glyph' => 'cross'],
        ];
        $windowDay = static fn (int $days): string => $galleryToday->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
        $windows = [
            ['label' => 'ZRP-2026-0014 · Harare Central', 'start' => $windowDay(-16), 'end' => $windowDay(13), 'status' => 'approved'],
            ['label' => 'ZRP-2026-0017 · Avondale', 'start' => $windowDay(-5), 'end' => $windowDay(2), 'status' => 'approved'],
            ['label' => 'ZRP-2026-0019 · Mbare', 'start' => $windowDay(3), 'end' => $windowDay(24), 'status' => 'approved', 'note' => 'Approved; access opens on the start date'],
            ['label' => 'ZRP-2026-0011 · Borrowdale', 'start' => $windowDay(-30), 'end' => $windowDay(-12), 'status' => 'revoked', 'note' => 'Revoked early by the supervisor'],
            ['label' => 'ZRP-2026-0009 · Harare Central', 'start' => $windowDay(-44), 'end' => $windowDay(-15), 'status' => 'expired'],
        ];
        $weeksShort = ['3 Aug', '10 Aug', '17 Aug', '24 Aug', '31 Aug', '7 Sep', '14 Sep', '21 Sep'];
        $verifiedWeeklyShared = [412, 438, 451, 440, 467, 483, 490, 502];
        $failedWeeklyShared = [38, 41, 33, 45, 36, 31, 29, 34];
        $sharedTop = max(max($verifiedWeeklyShared), max($failedWeeklyShared));
        ?>
        <div class="cg-wide">
            <?= Chart::calendar('Certificate checks per day', $checksDaily, [
                'subtitle' => 'Last 26 weeks, all institutions (today so far)',
                'unit' => 'checks',
                'includeToday' => true,
                'panel' => true,
                'heading' => 'h3',
            ]) ?>
        </div>

        <div class="cg-major">
            <?= Chart::waffle('Units by tenancy state', $portfolio, [
                'subtitle' => 'Every managed unit, one square each',
                'states' => $unitStates,
                'groupLabel' => 'Property',
                'summary' => ['value' => '82%', 'label' => 'of units occupied'],
                'panel' => true,
                'heading' => 'h3',
            ]) ?>
        </div>

        <div class="cg-minor">
            <?= Chart::calendar('Days your certificate was checked', $tenantChecks, [
                'subtitle' => 'Last 13 weeks',
                'unit' => 'checks',
                'weeks' => 13,
                'panel' => true,
                'heading' => 'h3',
            ]) ?>
        </div>

        <div class="cg-wide">
            <?= Chart::timeline('Investigative access windows', $windows, [
                'subtitle' => 'Approved grants, by the days they are open',
                'domain' => 'zrp',
                'xLabel' => 'Request',
                'panel' => true,
                'heading' => 'h3',
            ]) ?>
        </div>

        <?php /* Analytics (new-upgrade/ANALYTICS-IMPLEMENTATION-PLAN.md): the age pyramid and the heat table, with
            a suppressed cell ("Fewer than 5") in each. */ ?>
        <div class="cg-half">
            <?= Chart::pyramid('Age bands by relationship to the head', ['65 and over', '25–64', '15–24', '0–14'], [
                'name' => 'Children of the head', 'slot' => 1, 'values' => [0, 0, 13, 33],
            ], [
                'name' => 'Spouses, extended family and dependants', 'slot' => 2, 'values' => [null, 41, 6, 0],
            ], [
                'subtitle' => 'Members with a recorded date of birth, reduced to a band',
                'missing' => 'Fewer than 5',
                'xLabel' => 'Age band',
                'panel' => true,
                'heading' => 'h3',
            ]) ?>
        </div>
        <div class="cg-half">
            <?= Chart::heatTable('Stability by city', [
                ['key' => 'households', 'label' => 'Households'],
                ['key' => 'rsi', 'label' => 'Stability index', 'missing' => '–', 'missingLabel' => 'Not enough data'],
                ['key' => 'proof', 'label' => 'Current proof', 'format' => 'percent', 'decimals' => 0],
            ], [
                ['label' => 'Harare', 'sub' => 'Harare Metropolitan', 'cells' => ['households' => 32, 'rsi' => 57, 'proof' => 59]],
                ['label' => 'Bulawayo', 'sub' => 'Bulawayo Metropolitan', 'cells' => ['households' => 8, 'rsi' => 61, 'proof' => null]],
                ['label' => 'Mutare', 'sub' => 'Manicaland', 'cells' => ['households' => null, 'rsi' => null, 'proof' => null]],
            ], [
                'subtitle' => 'Each measure shaded within its own column',
                'rowHeader' => 'City',
                'panel' => true,
                'heading' => 'h3',
            ]) ?>
        </div>

        <?php
        // The calendar's status mode (the integrity heartbeat, /admin/chain): a state per day, never a count.
        $heartbeatStates = array_map(
            static fn (array $s): array => ['label' => $s[0], 'status' => $s[1], 'glyph' => $s[2]],
            App\Services\Chain\IntegrityHeartbeat::STATES,
        );
        $heartbeatDays = [];
        for ($i = 0; $i < 7 * 13; $i++) {
            if ($i % 11 === 5) {
                continue;
            }
            $heartbeatDays[$galleryToday->modify('-' . $i . ' days')->format('Y-m-d')] = match (true) {
                $i === 23 => ['state' => 'mismatch', 'rows' => [['state' => 'mismatch', 'value' => '1 run'], ['state' => 'clean', 'value' => '1 run'],
                    ['text' => 'Last run 15:10, manual']], 'note' => '2 integrity runs: 1 mismatch found, 1 clean.'],
                $i === 40 => 'error',
                $i % 9 === 2 => 'pending',
                default => 'clean',
            };
        }
        ?>
        <div class="cg-wide">
            <?= Chart::calendar('One mismatch in 13 weeks of nightly checks', $heartbeatDays, [
                'subtitle' => 'Chart::calendar status mode: the integrity heartbeat (sample runs)',
                'states' => $heartbeatStates,
                'none' => 'No check',
                'weeks' => 13,
                'includeToday' => true,
                'panel' => true,
                'heading' => 'h3',
            ]) ?>
        </div>

        <div class="cg-half">
            <?= Chart::grouped('Checks by institution type', $weeksShort, [
                ['name' => 'Banks', 'slot' => 1, 'values' => [212, 224, 231, 219, 240, 251, 247, 262]],
                ['name' => 'Employers', 'slot' => 2, 'values' => [131, 128, 140, 137, 146, 150, 158, 161]],
                ['name' => 'Letting agents', 'slot' => 3, 'values' => [69, 86, 80, 84, 81, 82, 85, 79]],
            ], [
                'subtitle' => 'Week starting, last 8 weeks (this week to date)',
                'xLabel' => 'Week starting',
                'partial' => true,
                'panel' => true,
                'heading' => 'h3',
            ]) ?>
        </div>

        <div class="cg-half">
            <?= Chart::bars('Storage used', [
                'Identity documents' => 2254857830,
                'Backups (encrypted)' => 6871947674,
                'Lease documents' => 775946240,
                'Database' => 192937984,
                'Audit log archive' => 100663296,
                'Mail outbox' => 3355443,
            ], [
                'subtitle' => 'Each size in its own unit, bars on one scale',
                'format' => 'bytes',
                'orientation' => 'horizontal',
                'xLabel' => 'Area',
                'valueLabel' => 'Size',
                'panel' => true,
                'heading' => 'h3',
            ]) ?>
        </div>

        <div class="cg-half">
            <?= Chart::bars('Checks that verified, per week', array_combine($weeksShort, $verifiedWeeklyShared), [
                'subtitle' => 'Shares its scale with the chart beside it',
                'orientation' => 'vertical',
                'yMax' => $sharedTop,
                'xLabel' => 'Week starting',
                'panel' => true,
                'heading' => 'h3',
            ]) ?>
        </div>

        <div class="cg-half">
            <?= Chart::bars('Checks that did not verify, per week', array_combine($weeksShort, $failedWeeklyShared), [
                'subtitle' => 'Same scale: small next to the checks that verified',
                'orientation' => 'vertical',
                'yMax' => $sharedTop,
                'slot' => 'other',
                'xLabel' => 'Week starting',
                'panel' => true,
                'heading' => 'h3',
            ]) ?>
        </div>

        <div class="cg-half">
            <?= Chart::line('Rating disputes this week', [], [], [
                'subtitle' => 'Opened and resolved, by day',
                'empty' => 'No rating disputes this week. New disputes appear here as they are raised.',
                'panel' => true,
                'heading' => 'h3',
            ]) ?>
        </div>

        <div class="chart-gallery-panel cg-half cg-palette">
            <h3 class="chart-title">Palette</h3>
            <p class="chart-sub">Validated for colour-vision deficiency on white: fixed order, never cycled. Status colours always travel with an icon and a label; plain meters are ink on a neutral track.</p>
            <ul class="cg-swatches" aria-label="Categorical series colours">
                <?php foreach (['s1' => 'Series 1', 's2' => 'Series 2', 's3' => 'Series 3', 's4' => 'Series 4', 's5' => 'Series 5', 's-other' => 'Other'] as $class => $name): ?>
                    <li><svg class="cg-swatch" viewBox="0 0 40 24" aria-hidden="true" focusable="false"><rect class="chart-key-rect <?= e($class) ?>" x="0" y="0" width="40" height="24" rx="6"/></svg><span><?= e($name) ?></span></li>
                <?php endforeach; ?>
            </ul>
            <ul class="cg-swatches" aria-label="Status colours">
                <?php foreach (['good' => 'Good', 'warning' => 'Warning', 'serious' => 'Serious', 'critical' => 'Critical'] as $status => $name): ?>
                    <li><svg class="cg-swatch" viewBox="0 0 40 24" aria-hidden="true" focusable="false"><rect class="chart-key-rect st-<?= e($status) ?>" x="0" y="0" width="40" height="24" rx="6"/></svg><span><?= e($name) ?></span></li>
                <?php endforeach; ?>
            </ul>
            <ul class="cg-swatches cg-ramp" aria-label="Ordinal green ramp, light to dark">
                <?php for ($step = 1; $step <= 5; $step++): ?>
                    <li><svg class="cg-swatch" viewBox="0 0 40 24" aria-hidden="true" focusable="false"><rect class="chart-key-rect ramp-<?= $step ?>" x="0" y="0" width="40" height="24" rx="6"/></svg><span>Step <?= $step ?></span></li>
                <?php endfor; ?>
            </ul>
        </div>
    </div>
</div>
</section>
