<?php
/**
 * The verifier's own institution's verification activity (§5.12). Charts for the selected range,
 * outcome and purpose sit above the report tables; the tables are the record (and carry the CSV
 * export's numbers). Every figure is scoped to the viewer's own institution by ReportService.
 *
 * @var array{name: string, code: string} $institution
 * @var array{from: string, to: string, start: string, end: string, days: int} $range
 * @var array{reference: string, generated_at: string} $meta
 * @var array{outcome: string|null, purpose: string|null} $filters
 * @var list<array{label: string, from: string, to: string, active: bool}> $presets
 * @var array<string, mixed> $charts
 * @var int $total
 * @var array<string, int> $byOutcome
 * @var array<string, int> $byPurpose
 * @var array<string, int> $byLookupType
 * @var array<string, int> $byDay
 * @var array<string, string> $purposes
 * @var list<string> $outcomes
 */

use App\Core\Chart;
use App\Services\Dashboards\InstitutionCheckLabels;

$filterQuery = array_filter(['outcome' => $filters['outcome'], 'purpose' => $filters['purpose']], static fn ($v): bool => $v !== null);
$exportQuery = ['from' => $range['from'], 'to' => $range['to']] + $filterQuery;
$span = format_date($range['from']) . ' to ' . format_date($range['to']);
$headline = $charts['headline'];
$verified = (int) $headline['verified'];
$number = static fn (int|float $n): string => Chart::number($n);
$filtered = (bool) $headline['filtered'];
$calendar = $charts['calendar'];

$barPath = '/institution/reports';
$barKeep = $filterQuery;
$barFields = static function () use ($outcomes, $purposes, $filters): void {
    ?>
    <div class="field">
        <label for="outcome">Outcome</label>
        <select id="outcome" name="outcome">
            <option value="">All outcomes</option>
            <?php foreach ($outcomes as $outcome): ?>
                <option value="<?= e($outcome) ?>"<?= $filters['outcome'] === $outcome ? ' selected' : '' ?>><?= e(InstitutionCheckLabels::OUTCOMES[$outcome] ?? label($outcome)) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="field">
        <label for="purpose">Purpose</label>
        <select id="purpose" name="purpose">
            <option value="">All purposes</option>
            <?php foreach ($purposes as $code => $purposeLabel): ?>
                <option value="<?= e($code) ?>"<?= $filters['purpose'] === $code ? ' selected' : '' ?>><?= e($purposeLabel) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <?php
};
?>
<div class="page-header">
    <div>
        <h1>Verification reports</h1>
        <p class="muted"><?= e($institution['name']) ?> — verification activity of your institution only.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/institution/verifications')) ?>">Verification history</a>
        <button type="button" class="btn" data-print>Print</button>
        <a class="btn btn-primary" href="<?= e(url('/institution/reports/export', $exportQuery)) ?>"><?= icon('download') ?>Export CSV</a>
    </div>
</div>

<?php require __DIR__ . '/../../partials/form_errors.php'; ?>

<?php require __DIR__ . '/../../audit/_partials/report_bar.php'; ?>

<p class="ws-rpt-meta">
    Report reference <span class="ref"><?= e($meta['reference']) ?></span> · generated <?= e(format_date($meta['generated_at'], true)) ?>
    · <?= e(format_date($range['from'])) ?> to <?= e(format_date($range['to'])) ?> (<?= e($range['days']) ?> days)
    <?php if ($filters['outcome'] !== null): ?>· outcome <?= e(InstitutionCheckLabels::OUTCOMES[$filters['outcome']] ?? label($filters['outcome'])) ?><?php endif; ?>
    <?php if ($filters['purpose'] !== null): ?>· purpose <?= e($purposes[$filters['purpose']] ?? label($filters['purpose'])) ?><?php endif; ?>
</p>

<div class="dash ws-rpt">
    <section class="focus-panel span-12 ws-rpt-focus ws-rpt-focus-chart<?= $calendar !== null && $total > 0
        ? ' ws-rpt-focus-cal' . ($calendar['window']['weeks'] > 26 ? ' ws-rpt-focus-cal-wide' : '') : '' ?>" aria-labelledby="rpt-focus-title">
        <div class="focus-copy">
            <p class="eyebrow"><?= e($institution['code']) ?> verification activity</p>
            <h2 class="focus-title" id="rpt-focus-title"><?= e($headline['title']) ?></h2>
            <?php if ($total > 0): ?><p class="focus-lead"><?= e($headline['lead']) ?></p><?php endif; ?>
            <?php if ($total === 0): ?>
                <div class="actions">
                    <?php if ($filtered): ?>
                        <a class="btn btn-primary" href="<?= e(url('/institution/reports', ['from' => $range['from'], 'to' => $range['to']])) ?>">Show every outcome and purpose</a>
                    <?php else: ?>
                        <a class="btn btn-primary" href="<?= e(url('/institution/verify')) ?>">Verify a certificate <?= icon('arrow-right') ?></a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
        <div class="focus-media">
            <?php if ($total === 0): ?>
                <?= illustration('empty-chart', ['class' => 'ws-rpt-focus-empty']) ?>
            <?php elseif ($calendar !== null): ?>
                <?php /* Eight weeks or more: every day of the range as a calendar (a daily line of 60 to 366
                    points is a comb), whole weeks only, from the same scoped and filtered counts. */ ?>
                <?= Chart::calendar($calendar['title'], $calendar['daily'], [
                    'subtitle' => $calendar['subtitle'],
                    'unit' => 'checks',
                    'end' => $calendar['window']['to'],
                    'weeks' => $calendar['window']['weeks'],
                    'includeToday' => $calendar['window']['today'],
                    'heading' => 'h3',
                    'id' => 'rpt-cal',
                    'empty' => 'No checks in the whole weeks of this range.',
                ]) ?>
            <?php else: ?>
                <?= Chart::line($charts['checks']['title'], $charts['checks']['labels'], $charts['checks']['series'], [
                    'subtitle' => $charts['checks']['subtitle'],
                    'xLabel' => $charts['checks']['xLabel'],
                    'tipLabels' => $charts['checks']['tips'],
                    'partial' => $charts['checks']['partial'],
                    'heading' => 'h3',
                    'height' => 184,
                    'id' => 'rpt-checks',
                ]) ?>
            <?php endif; ?>
        </div>
    </section>

    <div class="kpi-row span-12" aria-label="Figures for this period">
        <?= Chart::statTile('Checks', $total, $headline['delta'] + [
            'hint' => $headline['sub'],
            'spark' => $charts['checks']['series'] !== [] ? $charts['checks']['series'][0]['values'] : null,
            'partial' => $charts['checks']['partial'],
        ]) ?>
        <?= Chart::statTile('Verified', $verified, ['hint' => $headline['verifiedShare'] !== null ? $headline['verifiedShare'] . ' of checks, current or past residence' : 'Current or past residence']) ?>
        <?= Chart::statTile('Did not verify', $total - $verified, ['hint' => 'No match, not verified, or certificate expired or revoked']) ?>
        <?php if ($calendar !== null && $total > 0): ?>
            <?php /* The calendar above names the busiest day; the week is what it does not say. */ ?>
            <?= Chart::statTile('Busiest week', $calendar['busiestWeek'] !== null ? $calendar['busiestWeek']['count'] : 0, [
                'hint' => $calendar['busiestWeek'] !== null
                    ? $calendar['busiestWeek']['label'] . ($calendar['weeklyAverageText'] !== null ? ' · ' . $calendar['weeklyAverageText'] . ' a week on average' : '')
                    : 'No checks in the whole weeks of this range',
                'zero' => $calendar['busiestWeek'] === null,
            ]) ?>
        <?php else: ?>
            <?= Chart::statTile('Busiest day', $headline['busiest'] !== null ? $headline['busiest']['count'] : 0, [
                'hint' => $headline['busiest'] !== null
                    ? $headline['busiest']['day'] . ' · ' . $number($headline['average']) . ' a day on average'
                    : 'No checks in this period',
                'zero' => $headline['busiest'] === null,
            ]) ?>
        <?php endif; ?>
    </div>

    <section class="span-6">
        <?= Chart::stacked($charts['unverified']['title'], $charts['unverified']['categories'], $charts['unverified']['series'], [
            'subtitle' => $charts['unverified']['subtitle'],
            'xLabel' => $charts['unverified']['xLabel'],
            'tipLabels' => $charts['unverified']['tips'],
            'partial' => $charts['unverified']['partial'],
            'yMax' => $charts['unverified']['yMax'],
            'status' => true,
            'orientation' => 'vertical',
            'height' => 200,
            'summary' => $charts['unverified']['summary'],
            'panel' => true,
            'heading' => 'h2',
            'id' => 'rpt-unverified',
            'empty' => $total > 0 ? 'Every check in this period verified.' : 'No checks match these filters in this period.',
        ]) ?>
    </section>
    <section class="span-6">
        <?= Chart::bars($charts['weekdayTitle'], $charts['weekdays'], [
            'subtitle' => $charts['weekdaySubtitle'],
            'orientation' => 'vertical',
            'height' => 200,
            'decimals' => 1,
            'xLabel' => 'Day of the week',
            'valueLabel' => 'Average checks a day',
            'emphasis' => $charts['busiestWeekday'],
            'panel' => true,
            'heading' => 'h2',
            'id' => 'rpt-weekdays',
            'empty' => 'No checks match these filters in this period.',
        ]) ?>
    </section>

    <section class="span-6">
        <?= Chart::bars($charts['purposeTitle'], $charts['purposes'], [
            'subtitle' => 'Checks by purpose, ' . $span,
            'orientation' => 'horizontal',
            'xLabel' => 'Purpose',
            'valueLabel' => 'Checks',
            'panel' => true,
            'heading' => 'h2',
            'id' => 'rpt-purposes',
            'empty' => 'No checks match these filters in this period.',
        ]) ?>
    </section>
    <section class="span-6">
        <?= Chart::bars($charts['lookupTitle'], $charts['lookups'], [
            'subtitle' => 'Checks by lookup method, ' . $span,
            'orientation' => 'horizontal',
            'xLabel' => 'Lookup method',
            'valueLabel' => 'Checks',
            'panel' => true,
            'heading' => 'h2',
            'id' => 'rpt-lookups',
            'empty' => 'No checks match these filters in this period.',
        ]) ?>
    </section>
</div>

<div class="section-head section-head-lg ws-rpt-tables-head">
    <div>
        <h2 id="rpt-tables">Report tables</h2>
        <p class="muted">The figures behind the charts, as recorded. The CSV export carries the same numbers.</p>
    </div>
</div>

<div class="dash ws-rpt-tables" aria-labelledby="rpt-tables">
    <section class="card span-4">
        <h3>By outcome</h3>
        <p class="muted small">Verifications: <?= e($number($total)) ?></p>
        <?php if ($byOutcome === []): ?>
            <p class="empty">No verifications match.</p>
        <?php else: ?>
            <div class="table-wrap"><table class="table table-scroll">
                <thead><tr><th scope="col">Outcome</th><th scope="col" class="text-right">Count</th></tr></thead>
                <tbody>
                <?php foreach ($byOutcome as $outcome => $count): ?>
                    <tr><td><?= status_badge('outcome', (string) $outcome, InstitutionCheckLabels::OUTCOMES[(string) $outcome] ?? null) ?></td><td class="text-right"><?= e($number($count)) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    </section>

    <section class="card span-4">
        <h3>By purpose</h3>
        <?php if ($byPurpose === []): ?>
            <p class="empty">No verifications match.</p>
        <?php else: ?>
            <div class="table-wrap"><table class="table table-scroll">
                <thead><tr><th scope="col">Purpose</th><th scope="col" class="text-right">Count</th></tr></thead>
                <tbody>
                <?php foreach ($byPurpose as $code => $count): ?>
                    <tr><td><?= e($purposes[$code] ?? label((string) $code)) ?></td><td class="text-right"><?= e($number($count)) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    </section>

    <section class="card span-4">
        <h3>By lookup method</h3>
        <?php if ($byLookupType === []): ?>
            <p class="empty">No verifications match.</p>
        <?php else: ?>
            <div class="table-wrap"><table class="table table-scroll">
                <thead><tr><th scope="col">Lookup method</th><th scope="col" class="text-right">Count</th></tr></thead>
                <tbody>
                <?php foreach ($byLookupType as $type => $count): ?>
                    <tr><td><?= e($charts['lookupLabels'][(string) $type] ?? label((string) $type)) ?></td><td class="text-right"><?= e($number($count)) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    </section>

    <section class="card span-6">
        <h3>By day of the week</h3>
        <p class="muted small">Checks on each day of the week and the average a day. Whole days only<?= $charts['includesToday'] ? ' (today is still running and is left out)' : '' ?>.</p>
        <?php if ($total === 0): ?>
            <p class="empty">No verifications match.</p>
        <?php else: ?>
            <div class="table-wrap"><table class="table table-scroll">
                <thead><tr>
                    <th scope="col">Day</th><th scope="col" class="text-right">Days</th>
                    <th scope="col" class="text-right">Checks</th><th scope="col" class="text-right">Average</th>
                </tr></thead>
                <tbody>
                <?php foreach ($charts['weekdayRows'] as $weekday): ?>
                    <tr>
                        <td><?= e($weekday['day']) ?></td>
                        <td class="text-right"><?= e($number($weekday['days'])) ?></td>
                        <td class="text-right"><?= e($number($weekday['checks'])) ?></td>
                        <td class="text-right"><?= $weekday['average'] === null ? '—' : e(Chart::number($weekday['average'], 1)) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    </section>

    <section class="card span-6 ws-rpt-long-card">
        <?php if ($byDay === []): ?>
            <h3>Per day</h3>
            <p class="empty">No verifications match.</p>
        <?php else: ?>
            <details class="ws-rpt-long"<?= count($byDay) <= 14 ? ' open' : '' ?>>
                <summary>
                    <h3>Per day</h3>
                    <span class="ws-rpt-long-count"><?= e($number(count($byDay))) ?> <?= count($byDay) === 1 ? 'day' : 'days' ?> with checks</span>
                </summary>
                <div class="table-wrap"><table class="table table-scroll">
                    <thead><tr><th scope="col">Day</th><th scope="col" class="text-right">Verifications</th></tr></thead>
                    <tbody>
                    <?php foreach ($byDay as $day => $count): ?>
                        <tr><td class="nowrap"><?= e(format_date((string) $day)) ?></td><td class="text-right"><?= e($number($count)) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
            </details>
        <?php endif; ?>
    </section>
</div>
