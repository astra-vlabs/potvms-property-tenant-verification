<?php
/**
 * Management summary (platform admin, §5.12): volumes, turnaround, rejection reasons, outcomes.
 * Charts for the selected range sit above the report tables; the tables are the record (and carry
 * the CSV export's numbers), the charts are how the range reads at a glance.
 *
 * @var array{from: string, to: string, start: string, end: string, days: int} $range
 * @var array{reference: string, generated_at: string} $meta
 * @var list<array{label: string, from: string, to: string, active: bool}> $presets
 * @var array<string, mixed> $charts
 * @var array<string, int> $registrations
 * @var int $registrationsTotal
 * @var array<string, int> $properties
 * @var array<string, int> $tenanciesCreated
 * @var int $tenanciesCreatedTotal
 * @var array<string, int> $tenanciesCurrent
 * @var array<string, int> $requests
 * @var int $requestsTotal
 * @var array{issued: int, revoked: int, expired: int} $certificates
 * @var array{count: int, average_hours: float|null, median_hours: float|null, max_hours: float|null} $turnaround
 * @var array<string, int> $rejectionReasons
 * @var array<string, int> $verificationByOutcome
 */

use App\Core\Chart;
use App\Services\Dashboards\InstitutionCheckLabels;

$rangeQuery = ['from' => $range['from'], 'to' => $range['to']];
$headline = $charts['headline'];
$kpis = $charts['kpis'];
$pipeline = $charts['pipeline'];
$standing = $charts['standing'];
$rejections = $charts['rejections'];
$unverified = $charts['unverified'];
// A count table (label or status pill, count) for the report tables below the charts. $words names the
// pills where the domain has its own vocabulary (verification outcomes: InstitutionCheckLabels::OUTCOMES).
$counts = static function (array $map, string $heading, string $empty, ?string $domain = null, array $words = []): void {
    if ($map === []) {
        echo '<p class="empty">' . e($empty) . '</p>';

        return;
    }
    echo '<div class="table-wrap"><table class="table table-scroll"><thead><tr><th scope="col">' . e($heading)
        . '</th><th scope="col" class="text-right">Count</th></tr></thead><tbody>';
    foreach ($map as $key => $count) {
        $name = $domain !== null ? status_badge($domain, (string) $key, $words[(string) $key] ?? null) : e((string) $key);
        echo '<tr><td>' . $name . '</td><td class="text-right">' . e(Chart::number((int) $count)) . '</td></tr>';
    }
    echo '</tbody></table></div>';
};
?>
<div class="page-header">
    <div>
        <h1>Management reports</h1>
        <p class="muted">Volumes, certificate turnaround, rejection reasons and verification outcomes across the platform.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/audit/reports')) ?>">Activity reports</a>
        <button type="button" class="btn" data-print>Print</button>
        <a class="btn btn-primary" href="<?= e(url('/admin/reports/export', $rangeQuery)) ?>"><?= icon('download') ?>Export CSV</a>
    </div>
</div>

<?php require __DIR__ . '/../../partials/form_errors.php'; ?>

<?php $barPath = '/admin/reports';
require __DIR__ . '/../../audit/_partials/report_bar.php'; ?>

<p class="ws-rpt-meta">
    Report reference <span class="ref"><?= e($meta['reference']) ?></span> · generated <?= e(format_date($meta['generated_at'], true)) ?>
    · <?= e(format_date($range['from'])) ?> to <?= e(format_date($range['to'])) ?> (<?= e($range['days']) ?> days)
</p>

<div class="dash ws-rpt">
    <section class="focus-panel span-12 ws-rpt-focus" aria-labelledby="rpt-focus-title">
        <div class="focus-copy">
            <p class="eyebrow">Management summary</p>
            <p class="focus-figure ws-rpt-figure"><data value="<?= e($headline['issued']) ?>"><?= e(Chart::number($headline['issued'])) ?></data></p>
            <h2 class="focus-title ws-rpt-focus-sub" id="rpt-focus-title"><?= e($headline['sentence']) ?></h2>
            <p class="focus-lead"><?= e($headline['lead']) ?></p>
        </div>
        <div class="focus-media ws-rpt-focus-art"><?= illustration('step-issue-certificate') ?></div>
    </section>

    <div class="kpi-row span-12" aria-label="Figures for this period">
        <?= Chart::statTile('Requests submitted', $kpis['requests']['value'], $kpis['requests']['delta'] + ['hint' => $kpis['requests']['hint']]) ?>
        <?= Chart::statTile('Requests decided', $kpis['decided']['value'], ['hint' => $kpis['decided']['hint']]) ?>
        <?= Chart::statTile('Median turnaround', $headline['median'] === null ? '—' : $kpis['turnaround']['value'], [
            'suffix' => $kpis['turnaround']['suffix'],
            'hint' => $kpis['turnaround']['hint'],
            'zero' => $headline['median'] === null,
        ]) ?>
        <?= Chart::statTile('New accounts', $kpis['accounts']['value'], $kpis['accounts']['delta'] + ['hint' => $kpis['accounts']['hint']]) ?>
    </div>

    <section class="span-8">
        <?php /* Requests and certificates side by side per whole period, on one scale: the pace of the pipeline. */ ?>
        <?= Chart::grouped($pipeline['title'], $pipeline['labels'], $pipeline['series'], [
            'subtitle' => $pipeline['subtitle'],
            'xLabel' => $pipeline['xLabel'],
            'tipLabels' => $pipeline['tips'],
            'partial' => $pipeline['partial'],
            'height' => 200,
            'panel' => true,
            'heading' => 'h2',
            'id' => 'rpt-pipeline',
            'empty' => 'No certificate requests were submitted and no certificates were issued in this period.',
        ]) ?>
    </section>
    <section class="span-4">
        <?= Chart::bars($charts['turnaround']['title'], $charts['turnaround']['rows'], [
            'subtitle' => $charts['turnaround']['subtitle'],
            'orientation' => 'horizontal',
            'xLabel' => 'Time to decision',
            'valueLabel' => 'Requests',
            'summary' => $charts['turnaround']['summary'],
            'panel' => true,
            'heading' => 'h2',
            'id' => 'rpt-turnaround',
            'empty' => 'No certificate requests were decided in this period.',
        ]) ?>
    </section>

    <section class="span-12">
        <div class="card ws-rpt-panel" role="group" aria-labelledby="rpt-standing-title">
            <div class="ws-rpt-panel-head">
                <h2 id="rpt-standing-title"><?= e($standing['title']) ?></h2>
                <p><?= e($standing['subtitle']) ?></p>
            </div>
            <?php if ($standing['rows'] === []): ?>
                <div class="empty-state empty-state-compact">
                    <div class="empty-art"><?= illustration('empty-chart') ?></div>
                    <p>Nothing was registered, created or requested in this period.</p>
                </div>
            <?php else: ?>
                <div class="meter-list ws-rpt-standing">
                    <?php foreach ($standing['rows'] as $row): ?>
                        <?= Chart::meter($row['label'], $row['open'], $row['created'], ['valueText' => $row['valueText'], 'hint' => $row['hint']]) ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <section class="span-6 ws-rpt-stack">
        <?php /* Two short panels share one column beside the outcome mix, so neither is a tall, mostly empty card. */ ?>
        <div class="card ws-rpt-panel" role="group" aria-labelledby="rpt-rejections-title">
            <div class="ws-rpt-panel-head">
                <h2 id="rpt-rejections-title"><?= e($rejections['title']) ?></h2>
                <p><?= e($rejections['subtitle']) ?></p>
            </div>
            <?php if ($rejections['rows'] === []): ?>
                <div class="empty-state empty-state-compact">
                    <div class="empty-art"><?= illustration('empty-chart') ?></div>
                    <p>No certificate requests were rejected in this period.</p>
                </div>
            <?php elseif ($rejections['list']): ?>
                <ol class="ws-rpt-reasons">
                    <?php foreach ($rejections['rows'] as $reason): ?>
                        <li>
                            <span class="ws-rpt-reason-text"><?= e($reason['label']) ?></span>
                            <span class="ws-rpt-reason-count"><?= e($reason['countText']) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ol>
            <?php else: ?>
                <div class="meter-list">
                    <?php foreach ($rejections['rows'] as $reason): ?>
                        <?= Chart::meter($reason['label'], $reason['value'], $rejections['total'], [
                            'valueText' => Chart::number($reason['value']),
                            'hint' => $reason['share'],
                        ]) ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
        <?php if ($charts['roles']['list'] && $charts['roles']['rows'] !== []): ?>
            <div class="card ws-rpt-panel" role="group" aria-labelledby="rpt-roles-title">
                <div class="ws-rpt-panel-head">
                    <h2 id="rpt-roles-title"><?= e($charts['roles']['title']) ?></h2>
                    <p><?= e($charts['roles']['subtitle']) ?></p>
                </div>
                <ol class="ws-rpt-reasons">
                    <?php foreach ($charts['roles']['rows'] as $role): ?>
                        <li>
                            <span class="ws-rpt-reason-text"><?= e($role['label']) ?></span>
                            <span class="ws-rpt-reason-count"><?= e($role['countText']) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ol>
            </div>
        <?php else: ?>
            <?= Chart::bars($charts['roles']['title'], $charts['roles']['rows'], [
                'subtitle' => $charts['roles']['subtitle'],
                'orientation' => 'horizontal',
                'xLabel' => 'Role',
                'valueLabel' => 'Accounts',
                'panel' => true,
                'heading' => 'h2',
                'id' => 'rpt-roles',
                'empty' => 'No accounts were created in this period.',
            ]) ?>
        <?php endif; ?>
    </section>
    <section class="span-6">
        <?= Chart::stacked($unverified['title'], $unverified['categories'], $unverified['series'], [
            'subtitle' => $unverified['subtitle'],
            'status' => true,
            'orientation' => 'horizontal',
            'labels' => 'all',
            'xLabel' => 'Checks',
            'summary' => $unverified['summary'],
            'panel' => true,
            'heading' => 'h2',
            'id' => 'rpt-unverified',
            'empty' => $unverified['summary'] === null
                ? 'No institution ran a check in this period.'
                : 'Every institutional check in this period verified.',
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
    <section class="card span-12">
        <h3>Certificate request turnaround</h3>
        <p class="muted small">From submission to final decision (approved or rejected), for requests decided in this period.</p>
        <?php /* One row of four figures: a list that wraps on a phone instead of a table that scrolls. */ ?>
        <dl class="ws-rpt-figures">
            <div><dt>Requests decided</dt><dd><?= e(Chart::number($turnaround['count'])) ?></dd></div>
            <div><dt>Average</dt><dd><?= e($charts['turnaroundCells']['average']) ?></dd></div>
            <div><dt>Median</dt><dd><?= e($charts['turnaroundCells']['median']) ?></dd></div>
            <div><dt>Longest</dt><dd><?= e($charts['turnaroundCells']['longest']) ?></dd></div>
        </dl>
    </section>

    <section class="card span-4">
        <h3>Certificate requests by status</h3>
        <?php $counts($requests, 'Status', 'No certificate requests in this period.', 'request'); ?>
    </section>
    <section class="card span-4">
        <h3>Certificates</h3>
        <?php $counts(['Issued' => $certificates['issued'], 'Revoked' => $certificates['revoked'], 'Expired' => $certificates['expired']], 'Event', ''); ?>
    </section>
    <section class="card span-4">
        <h3>Rejection reasons</h3>
        <?php if ($rejectionReasons === []): ?>
            <p class="empty">No rejected requests in this period.</p>
        <?php else: ?>
            <div class="table-wrap"><table class="table table-scroll">
                <thead><tr><th scope="col">Reason</th><th scope="col" class="text-right">Count</th></tr></thead>
                <tbody>
                <?php foreach ($rejectionReasons as $reason => $count): ?>
                    <tr>
                        <td><?= (string) $reason === '' ? '<span class="muted">No reason recorded</span>' : e((string) $reason) ?></td>
                        <td class="text-right"><?= e(Chart::number((int) $count)) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    </section>

    <section class="card span-4">
        <h3>Verification outcomes</h3>
        <?php $counts($verificationByOutcome, 'Outcome', 'No institutional verifications in this period.', 'outcome', InstitutionCheckLabels::OUTCOMES); ?>
    </section>
    <section class="card span-4">
        <h3>New accounts by role</h3>
        <?php $counts($charts['registrationRows'], 'Role', 'No accounts created in this period.'); ?>
    </section>
    <section class="card span-4">
        <h3>Properties registered</h3>
        <?php $counts($properties, 'Endorsement', 'No properties registered in this period.', 'endorsement'); ?>
    </section>

    <section class="card span-6">
        <h3>Tenancies created, by status today</h3>
        <?php $counts($tenanciesCreated, 'Status', 'No tenancies created in this period.', 'tenancy'); ?>
    </section>
    <section class="card span-6">
        <h3>All tenancies, by status today</h3>
        <?php $counts($tenanciesCurrent, 'Status', 'No tenancies recorded.', 'tenancy'); ?>
    </section>
</div>
