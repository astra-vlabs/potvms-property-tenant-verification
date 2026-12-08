<?php
/**
 * Oversight activity report (auditor / platform admin, §5.12, §4.3 Oversight): counts only, no
 * personal record content. Charts for the selected range sit above the report tables; the tables
 * are the record (and carry the CSV export's numbers), the charts are how the range reads.
 *
 * @var array{from: string, to: string, start: string, end: string, days: int} $range
 * @var array{reference: string, generated_at: string} $meta
 * @var list<array{label: string, from: string, to: string, active: bool}> $presets
 * @var array<string, mixed> $charts
 * @var int $verificationTotal
 * @var array<string, int> $verificationByOutcome
 * @var array<string, int> $verificationByInstitutionType
 * @var array<string, int> $verificationByDay
 * @var array<string, int> $publicVerify
 * @var array<string, array<string, int>> $authByDay
 * @var array{logins: int, failed_logins: int, lockouts: int} $authTotals
 * @var array<string, int> $zrpByStatus
 * @var array{issued: int, revoked: int, expired: int} $certificates
 * @var array<string, array<string, int>> $auditAreas
 */

use App\Core\Chart;
use App\Services\Dashboards\InstitutionCheckLabels;

$rangeQuery = ['from' => $range['from'], 'to' => $range['to']];
$headline = $charts['headline'];
$kpis = $charts['kpis'];
$number = static fn (int|float $n): string => Chart::number($n);
$plural = static fn (int $n, string $one, string $many): string => Chart::number($n) . ' ' . ($n === 1 ? $one : $many);
$todaySwitch ??= null;
// With no audit entries in the range, every chart drawn from the audit trail would be empty.
$auditEmpty = $kpis['audit']['value'] === 0;
$calendars = $charts['calendars'];
$auditCalendar = $calendars['audit'];
// The three charts drawn from their own records (not the audit trail), placed by the audit trail's state.
$zrpChart = static fn (): string => Chart::stacked($charts['zrp']['title'], $charts['zrp']['categories'], $charts['zrp']['series'], [
    'subtitle' => $charts['zrp']['subtitle'],
    'xLabel' => $charts['zrp']['xLabel'],
    'tipLabels' => $charts['zrp']['tips'],
    'partial' => $charts['zrp']['partial'],
    'yMax' => $charts['zrp']['yMax'],
    'status' => true,
    'orientation' => 'vertical',
    'height' => 200,
    'summary' => $charts['zrp']['total'] > 0 ? ['value' => Chart::number($charts['zrp']['total']), 'label' => 'submitted'] : null,
    'panel' => true,
    'heading' => 'h2',
    'id' => 'rpt-zrp',
    'empty' => 'No investigative access requests were submitted in this period.',
]);
$institutionsChart = static fn (): string => Chart::bars($charts['institutions']['title'], $charts['institutions']['rows'], [
    'subtitle' => $charts['institutions']['subtitle'],
    'orientation' => 'horizontal',
    'xLabel' => 'Institution',
    'valueLabel' => 'Checks',
    'panel' => true,
    'heading' => 'h2',
    'id' => 'rpt-institutions',
    'empty' => 'No institution ran a check in this period.',
]);
$unverifiedChart = static fn (): string => Chart::stacked($charts['unverified']['title'], $charts['unverified']['categories'], $charts['unverified']['series'], [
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
    'empty' => $verificationTotal > 0
        ? 'Every institutional check in this period verified.'
        : 'No institution ran a check in this period.',
]);
?>
<div class="page-header">
    <div>
        <h1>Activity reports</h1>
        <p class="muted">Aggregate platform activity for oversight. Counts only — no personal record content.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/audit')) ?>">Audit log</a>
        <button type="button" class="btn" data-print>Print</button>
        <a class="btn btn-primary" href="<?= e(url('/audit/reports/export', $rangeQuery)) ?>"><?= icon('download') ?>Export CSV</a>
    </div>
</div>

<?php require __DIR__ . '/../partials/form_errors.php'; ?>

<?php $barPath = '/audit/reports';
require __DIR__ . '/_partials/report_bar.php'; ?>

<p class="ws-rpt-meta">
    Report reference <span class="ref"><?= e($meta['reference']) ?></span> · generated <?= e(format_date($meta['generated_at'], true)) ?>
    · <?= e(format_date($range['from'])) ?> to <?= e(format_date($range['to'])) ?> (<?= e($range['days']) ?> days)
</p>

<div class="dash ws-rpt">
    <section class="focus-panel span-12 ws-rpt-focus ws-rpt-focus-chart" aria-labelledby="rpt-focus-title">
        <div class="focus-copy">
            <p class="eyebrow">Oversight</p>
            <h2 class="focus-title" id="rpt-focus-title"><?= e($headline['title']) ?></h2>
            <?php if ($headline['lead'] !== ''): ?><p class="focus-lead"><?= e($headline['lead']) ?></p><?php endif; ?>
        </div>
        <div class="focus-media">
            <?= Chart::line($charts['checks']['title'], $charts['checks']['labels'], $charts['checks']['series'], [
                'subtitle' => $charts['checks']['subtitle'],
                'xLabel' => $charts['checks']['xLabel'],
                'tipLabels' => $charts['checks']['tips'],
                'partial' => $charts['checks']['partial'],
                'heading' => 'h3',
                'height' => 184,
                'id' => 'rpt-checks',
                'empty' => 'No institution ran a check in this period.',
            ]) ?>
        </div>
    </section>

    <div class="kpi-row span-12" aria-label="Figures for this period">
        <?= Chart::statTile('Audit events', $kpis['audit']['value'], $kpis['audit']['delta'] + [
            'hint' => $kpis['audit']['hint'],
            'spark' => $kpis['audit']['spark'],
            'partial' => $kpis['audit']['partial'],
        ]) ?>
        <?= Chart::statTile('Denied or failed', $kpis['deniedFailed']['value'], ['hint' => $kpis['deniedFailed']['hint']]) ?>
        <?= Chart::statTile('Public certificate checks', $kpis['public']['value'], ['hint' => $kpis['public']['hint']]) ?>
        <?= Chart::statTile('Failed sign-ins', $kpis['failedLogins']['value'], ['hint' => $kpis['failedLogins']['hint']]) ?>
        <?= Chart::statTile('Certificates issued', $kpis['issued']['value'], ['hint' => $kpis['issued']['hint']]) ?>
    </div>

    <?php /* Day by day: checks and audit events per day over 26 weeks (or the whole range when longer), one
        calendar each on its own scale over the same weeks. The audit trail is drawn only over days it can
        speak for; with too little history (or none in these weeks) it says so instead. */ ?>
    <section class="span-12" aria-labelledby="rpt-cal-title">
        <div class="card ws-rpt-panel ws-rpt-cal<?= $calendars['window']['weeks'] > 26 ? ' ws-rpt-cal-long' : '' ?>">
            <div class="ws-rpt-panel-head">
                <h2 id="rpt-cal-title"><?= e($calendars['title']) ?></h2>
                <p><?= e($calendars['subtitle']) ?></p>
            </div>
            <?= Chart::calendar($calendars['checks']['title'], $calendars['checks']['daily'], [
                'subtitle' => $calendars['checks']['subtitle'],
                'unit' => 'checks',
                'end' => $calendars['window']['to'],
                'weeks' => $calendars['window']['weeks'],
                'includeToday' => $calendars['window']['today'],
                'heading' => 'h3',
                'id' => 'rpt-cal-checks',
                'empty' => 'No institution ran a check in these ' . $calendars['window']['weeks'] . ' weeks.',
            ]) ?>
            <?php if ($auditCalendar['state'] === 'calendar'): ?>
                <?= Chart::calendar($auditCalendar['title'], $auditCalendar['daily'], [
                    'subtitle' => $auditCalendar['subtitle'],
                    'unit' => 'events',
                    'end' => $auditCalendar['window']['to'],
                    'weeks' => $auditCalendar['window']['weeks'],
                    'includeToday' => $auditCalendar['window']['today'],
                    'heading' => 'h3',
                    'id' => 'rpt-cal-audit',
                    'empty' => 'No audit events were recorded in these weeks.',
                ]) ?>
            <?php else: ?>
                <div class="ws-rpt-cal-note" role="group" aria-labelledby="rpt-cal-audit-title">
                    <div class="ws-rpt-cal-note-head">
                        <h3 id="rpt-cal-audit-title"><?= e($auditCalendar['title']) ?></h3>
                        <p><?= e($auditCalendar['subtitle']) ?></p>
                    </div>
                    <?php if ($auditCalendar['state'] === 'sparse'): ?>
                        <div class="empty-state empty-state-compact">
                            <div class="empty-art"><?= illustration('ledger-audit') ?></div>
                            <p><?= e($auditCalendar['note']) ?></p>
                            <dl class="ws-rpt-cal-facts">
                                <div><dt>Events so far</dt><dd><?= e($number($auditCalendar['total'])) ?></dd></div>
                                <div><dt>Days of history</dt><dd><?= e($number($auditCalendar['days'])) ?></dd></div>
                                <?php if ($auditCalendar['busiest'] !== null && $auditCalendar['days'] > 1): ?>
                                    <div><dt>Busiest day</dt><dd><?= e($auditCalendar['busiest']['day']) ?><span><?= e($plural($auditCalendar['busiest']['count'], 'event', 'events')) ?></span></dd></div>
                                <?php endif; ?>
                            </dl>
                        </div>
                    <?php else: ?>
                        <div class="empty-state empty-state-compact">
                            <div class="empty-art"><?= illustration('ledger-audit') ?></div>
                            <p><?= e($auditCalendar['note']) ?><?= $auditEmpty ? ' ' . e('Its charts (events by area, the most frequent actions, refused events and sign-ins) are left out of this report.') : '' ?></p>
                            <?php if ($auditCalendar['firstToday'] && $todaySwitch !== null && !$todaySwitch['active']): ?>
                                <div class="actions">
                                    <a class="btn btn-small" href="<?= e(url('/audit/reports', ['from' => $todaySwitch['from'], 'to' => $todaySwitch['to']])) ?>">Include today so far</a>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </section>

<?php if ($auditEmpty && $auditCalendar['state'] === 'empty'): ?>
    <?php /* The band above already says the audit trail has nothing in these weeks (so nothing in this range):
        the three charts drawn from other records share one row. */ ?>
    <section class="span-4"><?= $zrpChart() ?></section>
    <section class="span-4"><?= $institutionsChart() ?></section>
    <section class="span-4"><?= $unverifiedChart() ?></section>
<?php elseif ($auditEmpty): ?>
    <section class="span-6">
        <?php /* Every audit-derived chart (events by area, top actions, refused events, sign-ins) would be
            empty: one notice says so instead of four empty panels. */ ?>
        <div class="card ws-rpt-panel" role="group" aria-labelledby="rpt-audit-none-title">
            <div class="ws-rpt-panel-head">
                <h2 id="rpt-audit-none-title"><?= e($charts['auditNone']['title']) ?></h2>
                <p><?= e($charts['auditNone']['subtitle']) ?></p>
            </div>
            <div class="empty-state empty-state-compact">
                <div class="empty-art"><?= illustration('empty-chart') ?></div>
                <p>The audit trail has nothing in this period, so its charts are left out. Checks, certificates and investigative access requests are counted from their own records.</p>
                <div class="actions">
                    <?php if ($todaySwitch !== null && !$todaySwitch['active']): ?>
                        <a class="btn btn-small" href="<?= e(url('/audit/reports', ['from' => $todaySwitch['from'], 'to' => $todaySwitch['to']])) ?>">Include today so far</a>
                    <?php endif; ?>
                    <a class="btn btn-small" href="<?= e(url('/audit')) ?>">Open the audit log</a>
                </div>
            </div>
        </div>
    </section>
    <section class="span-6"><?= $zrpChart() ?></section>
    <section class="span-6"><?= $institutionsChart() ?></section>
    <section class="span-6"><?= $unverifiedChart() ?></section>
<?php else: ?>
    <section class="span-8">
        <?= Chart::line($charts['audit']['title'], $charts['audit']['labels'], $charts['audit']['series'], [
            'subtitle' => $charts['audit']['subtitle'],
            'xLabel' => $charts['audit']['xLabel'],
            'tipLabels' => $charts['audit']['tips'],
            'partial' => $charts['audit']['partial'],
            'summary' => $kpis['audit']['value'] > 0 ? ['value' => $number($kpis['audit']['value']), 'label' => 'events'] : null,
            'panel' => true,
            'heading' => 'h2',
            'id' => 'rpt-audit',
            'empty' => 'No audit events were recorded in this period.',
        ]) ?>
    </section>
    <section class="span-4">
        <?= Chart::bars($charts['actions']['title'], $charts['actions']['rows'], [
            'subtitle' => $charts['actions']['subtitle'],
            'orientation' => 'horizontal',
            'xLabel' => 'Action',
            'valueLabel' => 'Entries',
            'panel' => true,
            'heading' => 'h2',
            'id' => 'rpt-actions',
            'empty' => 'No audit events were recorded in this period.',
        ]) ?>
    </section>

    <section class="span-6">
        <?= Chart::stacked($charts['notSucceeded']['title'], $charts['notSucceeded']['categories'], $charts['notSucceeded']['series'], [
            'subtitle' => $charts['notSucceeded']['subtitle'],
            'xLabel' => $charts['notSucceeded']['xLabel'],
            'tipLabels' => $charts['notSucceeded']['tips'],
            'partial' => $charts['notSucceeded']['partial'],
            'yMax' => $charts['notSucceeded']['yMax'],
            'status' => true,
            'orientation' => 'vertical',
            'height' => 200,
            'summary' => $charts['notSucceeded']['summary'],
            'panel' => true,
            'heading' => 'h2',
            'id' => 'rpt-not-succeeded',
            'empty' => $kpis['audit']['value'] > 0
                ? 'Every audit event in this period succeeded.'
                : 'No audit events were recorded in this period.',
        ]) ?>
    </section>
    <section class="span-6"><?= $zrpChart() ?></section>
    <section class="span-6"><?= $institutionsChart() ?></section>
    <section class="span-6"><?= $unverifiedChart() ?></section>

    <section class="span-12">
        <?= Chart::line($charts['auth']['title'], $charts['auth']['labels'], $charts['auth']['series'], [
            'subtitle' => $charts['auth']['subtitle'],
            'xLabel' => $charts['auth']['xLabel'],
            'tipLabels' => $charts['auth']['tips'],
            'partial' => $charts['auth']['partial'],
            'summary' => $charts['auth']['summary'],
            'panel' => true,
            'heading' => 'h2',
            'id' => 'rpt-auth',
            'height' => 200,
            'empty' => 'No sign-in activity in this period.',
        ]) ?>
    </section>
<?php endif; ?>
</div>

<div class="section-head section-head-lg ws-rpt-tables-head">
    <div>
        <h2 id="rpt-tables">Report tables</h2>
        <p class="muted">The figures behind the charts, as recorded. The CSV export carries the same numbers.</p>
    </div>
</div>

<div class="dash ws-rpt-tables" aria-labelledby="rpt-tables">
    <section class="card span-4">
        <h3>Verification outcomes</h3>
        <p class="muted small">Institutional verifications: <?= e($number($verificationTotal)) ?></p>
        <?php if ($verificationByOutcome === []): ?>
            <p class="empty">No verifications in this period.</p>
        <?php else: ?>
            <div class="table-wrap"><table class="table table-scroll">
                <thead><tr><th scope="col">Outcome</th><th scope="col" class="text-right">Count</th></tr></thead>
                <tbody>
                <?php foreach ($verificationByOutcome as $outcome => $count): ?>
                    <tr><td><?= status_badge('outcome', (string) $outcome, InstitutionCheckLabels::OUTCOMES[(string) $outcome] ?? null) ?></td><td class="text-right"><?= e($number($count)) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    </section>

    <section class="card span-4">
        <h3>Verifications by institution type</h3>
        <?php if ($verificationByInstitutionType === []): ?>
            <p class="empty">No verifications in this period.</p>
        <?php else: ?>
            <div class="table-wrap"><table class="table table-scroll">
                <thead><tr><th scope="col">Institution type</th><th scope="col" class="text-right">Count</th></tr></thead>
                <tbody>
                <?php foreach ($verificationByInstitutionType as $type => $count): ?>
                    <tr><td><?= e($charts['institutionTypeLabels'][(string) $type] ?? label((string) $type)) ?></td><td class="text-right"><?= e($number($count)) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    </section>

    <section class="card span-4">
        <h3>Certificates</h3>
        <div class="table-wrap"><table class="table table-scroll">
            <thead><tr><th scope="col">Event</th><th scope="col" class="text-right">Count</th></tr></thead>
            <tbody>
                <tr><td>Issued</td><td class="text-right"><?= e($number($certificates['issued'])) ?></td></tr>
                <tr><td>Revoked</td><td class="text-right"><?= e($number($certificates['revoked'])) ?></td></tr>
                <tr><td>Expired</td><td class="text-right"><?= e($number($certificates['expired'])) ?></td></tr>
            </tbody>
        </table></div>
        <h3 class="mt-1">Public verify lookups</h3>
        <?php if ($publicVerify === []): ?>
            <p class="empty">None in this period.</p>
        <?php else: ?>
            <div class="table-wrap"><table class="table table-scroll">
                <thead><tr><th scope="col">Outcome</th><th scope="col" class="text-right">Count</th></tr></thead>
                <tbody>
                <?php foreach ($publicVerify as $outcome => $count): ?>
                    <tr><td><?= status_badge('audit', (string) $outcome) ?></td><td class="text-right"><?= e($number($count)) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    </section>

    <section class="card span-4">
        <h3>ZRP investigative access requests</h3>
        <?php if ($zrpByStatus === []): ?>
            <p class="empty">No requests submitted in this period.</p>
        <?php else: ?>
            <div class="table-wrap"><table class="table table-scroll">
                <thead><tr><th scope="col">Status</th><th scope="col" class="text-right">Requests</th></tr></thead>
                <tbody>
                <?php foreach ($zrpByStatus as $status => $count): ?>
                    <tr><td><?= status_badge('zrp', (string) $status) ?></td><td class="text-right"><?= e($number($count)) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    </section>

    <section class="card span-8">
        <h3>Audit events by area</h3>
        <?php if ($auditAreas === []): ?>
            <p class="empty">No audit events in this period.</p>
        <?php else: ?>
            <div class="table-wrap"><table class="table table-scroll">
                <thead><tr>
                    <th scope="col">Area</th><th scope="col" class="text-right">Total</th>
                    <th scope="col" class="text-right">Denied</th><th scope="col" class="text-right">Failed</th>
                    <th scope="col" class="text-right">No match</th>
                </tr></thead>
                <tbody>
                <?php foreach ($auditAreas as $area => $counts): ?>
                    <tr>
                        <td><?= e($charts['areaLabels'][(string) $area] ?? label((string) $area)) ?> <code class="muted small"><?= e((string) $area) ?></code></td>
                        <td class="text-right"><?= e($number($counts['total'])) ?></td>
                        <td class="text-right"><?= e($number($counts['denied'])) ?></td>
                        <td class="text-right"><?= e($number($counts['failed'])) ?></td>
                        <td class="text-right"><?= e($number($counts['no_match'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    </section>

    <section class="card span-6 ws-rpt-long-card">
        <?php if ($authByDay === []): ?>
            <h3>Sign-in activity per day</h3>
            <p class="empty">No sign-in activity in this period.</p>
        <?php else: ?>
            <details class="ws-rpt-long"<?= count($authByDay) <= 14 ? ' open' : '' ?>>
                <summary>
                    <h3>Sign-in activity per day</h3>
                    <span class="ws-rpt-long-count"><?= e($plural($authTotals['logins'], 'sign-in', 'sign-ins')) ?> · <?= e($number($authTotals['failed_logins'])) ?> failed ·
                        <?= e($plural($authTotals['lockouts'], 'lockout', 'lockouts')) ?> · <?= e($plural(count($authByDay), 'day', 'days')) ?></span>
                </summary>
                <div class="table-wrap"><table class="table table-scroll">
                    <thead><tr>
                        <th scope="col">Day</th><th scope="col" class="text-right">Sign-ins</th>
                        <th scope="col" class="text-right">Failed</th><th scope="col" class="text-right">Lockouts</th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($authByDay as $day => $counts): ?>
                        <tr>
                            <td class="nowrap"><?= e(format_date((string) $day)) ?></td>
                            <td class="text-right"><?= e($number($counts['auth.login'] ?? 0)) ?></td>
                            <td class="text-right"><?= e($number($counts['auth.login_failed'] ?? 0)) ?></td>
                            <td class="text-right"><?= e($number($counts['auth.lockout'] ?? 0)) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
            </details>
        <?php endif; ?>
    </section>

    <section class="card span-6 ws-rpt-long-card">
        <?php if ($verificationByDay === []): ?>
            <h3>Verifications per day</h3>
            <p class="empty">No verifications in this period.</p>
        <?php else: ?>
            <details class="ws-rpt-long"<?= count($verificationByDay) <= 14 ? ' open' : '' ?>>
                <summary>
                    <h3>Verifications per day</h3>
                    <span class="ws-rpt-long-count"><?= e($plural(count($verificationByDay), 'day', 'days')) ?> with checks</span>
                </summary>
                <div class="table-wrap"><table class="table table-scroll">
                    <thead><tr><th scope="col">Day</th><th scope="col" class="text-right">Verifications</th></tr></thead>
                    <tbody>
                    <?php foreach ($verificationByDay as $day => $count): ?>
                        <tr><td class="nowrap"><?= e(format_date((string) $day)) ?></td><td class="text-right"><?= e($number($count)) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
            </details>
        <?php endif; ?>
    </section>
</div>
