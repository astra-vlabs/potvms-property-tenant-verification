<?php
/**
 * Institution verifier: dashboard for the verifier's own institution (FR9, O4).
 *
 * One focal block (the check itself: the same POST /institution/verify form as the verify page),
 * then the institution's own checks as analytics. Every figure comes from
 * InstitutionDashboardService (this institution's verification records only).
 *
 * @var string $level validity|confirmation
 * @var string $institution
 * @var list<array{code: string, label: string, requires_text: int}> $purposes
 * @var int $total
 * @var bool $has_checks
 * @var list<array<string, mixed>> $recent
 * @var array<string, array<string, mixed>> $kpis (when $has_checks)
 * @var array<string, mixed> $calendar (when $has_checks) daily ('Y-m-d' => checks, whole days to yesterday), today, weeks, range, total
 * @var array<string, mixed> $compare (when $has_checks) title, current, previous, range, previous_range: the last 30 whole days and the 30 before
 * @var array<string, mixed> $trend (when $has_checks) range: the last 30 whole days
 * @var array<string, mixed> $weekly (when $has_checks) labels (Mondays), tips ("Week of …"), checks, checks_title, scale_max,
 *                                    series, failed, verified_pct, total, range
 * @var list<array{label: string, value: int}> $purpose_counts (when $has_checks)
 * @var list<array{label: string, value: int}> $method_counts (when $has_checks)
 */

use App\Core\Chart;
use App\Services\Dashboards\InstitutionCheckLabels;
use App\Services\Dashboards\InstitutionDashboardService;

$confirmation = $level === 'confirmation';
$levelText = $confirmation
    ? 'Level 2: certificate validity and, with the customer\'s consent, current residence'
    : 'Level 1: certificate validity, reference and dates';
$feed = array_slice($recent, 0, 6);
$weeks = InstitutionDashboardService::WEEKS;
// The weekly chart's title states its takeaway, as on the administrator's dashboard.
$weeklyTitle = 'Checks that did not verify';
if ($has_checks && $weekly['total'] > 0) {
    $notVerified = (int) $weekly['failed'];
    $weeklyTitle = $notVerified === 0
        ? 'Every check verified'
        : '1 in ' . max(1, (int) round($weekly['total'] / $notVerified)) . ' checks did not verify';
}
?>
<div class="page-header">
    <div>
        <h1>Verification dashboard</h1>
        <p class="muted"><?= e($levelText) ?>.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/institution/verifications')) ?>"><?= icon('clock') ?>Verification history</a>
    </div>
</div>

<div class="dash">
    <section class="focus-panel focus-panel-ink span-12 ws-inst-focus" aria-labelledby="check-title">
        <div class="focus-copy">
            <p class="eyebrow">Check a certificate</p>
            <h2 class="focus-title" id="check-title">Is this proof of residence genuine?</h2>
            <p class="focus-lead">Type the reference printed on the certificate, or paste the link its QR code opens. The answer takes seconds.</p>

            <form method="post" action="<?= e(url('/institution/verify')) ?>" class="ws-inst-check" novalidate autocomplete="off">
                <?= csrf_field() ?>
                <div class="field ws-inst-check-ref">
                    <label for="check-certificate">Certificate reference or QR link <span class="req" aria-hidden="true">*</span></label>
                    <input id="check-certificate" name="certificate" type="text" required maxlength="300" spellcheck="false"
                           placeholder="POR-2026-XXXXXX">
                </div>
                <div class="form-row">
                    <div class="field">
                        <label for="check-purpose">Purpose of this check <span class="req" aria-hidden="true">*</span></label>
                        <select id="check-purpose" name="purpose_code" required>
                            <option value="">Choose a purpose…</option>
                            <?php foreach ($purposes as $purpose): ?>
                                <option value="<?= e($purpose['code']) ?>"><?= e($purpose['label']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label for="check-purpose-text">Stated purpose</label>
                        <input id="check-purpose-text" name="purpose_text" type="text" maxlength="255">
                        <span class="hint">Required when the purpose is "Other".</span>
                    </div>
                </div>
                <?php if ($confirmation): ?>
                    <details class="details-flush ws-inst-consent">
                        <summary>Confirm current residence (optional)</summary>
                        <p class="small">Enter the customer's national ID and the consent code they created in POTVMS. Leave both empty for a validity check only. Each consent code works once.</p>
                        <div class="form-row">
                            <div class="field">
                                <label for="check-national-id">Customer's national ID</label>
                                <input id="check-national-id" name="national_id" type="text" maxlength="40" spellcheck="false" placeholder="63-123456 A 42">
                            </div>
                            <div class="field">
                                <label for="check-consent-code">Consent code</label>
                                <input id="check-consent-code" name="consent_code" type="text" maxlength="20" spellcheck="false" placeholder="ABCD-EFGH">
                            </div>
                        </div>
                    </details>
                <?php endif; ?>
                <div class="actions">
                    <button type="submit" class="btn btn-primary btn-large">Check certificate <?= icon('arrow-right') ?></button>
                </div>
                <p class="ws-inst-check-note">Every check is recorded with your name, institution, purpose and time, including checks that find nothing.</p>
            </form>
        </div>
        <div class="focus-media"><?= illustration('step-verify-scan') ?></div>
    </section>

    <?php if (!$has_checks): ?>
        <section class="card span-12" aria-labelledby="no-checks-title">
            <div class="section-head"><div><h2 id="no-checks-title">Your institution's checks</h2></div></div>
            <div class="empty-state empty-state-compact">
                <div class="empty-art"><?= illustration('empty-chart') ?></div>
                <p>No checks yet. After your institution's first check, its daily trend, outcomes and purposes appear here.</p>
            </div>
        </section>
    <?php else: ?>
        <div class="kpi-row span-12">
            <?= Chart::statTile('Checks today', $kpis['today']['value'], [
                'spark' => $kpis['today']['spark'],
                'sparkPoints' => InstitutionDashboardService::SPARK_DAYS,
                'hint' => 'since midnight',
                'icon' => 'scan',
            ]) ?>
            <?= Chart::statTile('Checks this month', $kpis['month']['value'], array_filter([
                // A change of zero is said in words, never as a "0" pill.
                'delta' => $kpis['month']['delta'] !== 0 ? $kpis['month']['delta'] : null,
                'hint' => ($kpis['month']['delta'] === 0 ? 'level with ' : 'vs ') . $kpis['month']['period'],
                'icon' => 'calendar',
            ], static fn ($v): bool => $v !== null)) ?>
            <?= Chart::statTile('Verified, last 30 days', $kpis['verified']['value'] ?? '—', array_filter([
                'format' => 'percent',
                'delta' => $kpis['verified']['delta'] !== 0 ? $kpis['verified']['delta'] : null,
                'deltaSuffix' => ' pts',
                'deltaGood' => $kpis['verified']['delta'] !== null ? $kpis['verified']['delta'] > 0 : null,
                'hint' => 'of ' . Chart::number($kpis['verified']['total']) . ' checks' . ($kpis['verified']['delta'] === 0 ? ', level' : ''),
                'icon' => 'check-circle',
                'zero' => false,
            ], static fn ($v): bool => $v !== null)) ?>
            <?= Chart::statTile('Checked by QR scan', $kpis['qr']['value'] ?? '—', [
                'format' => 'percent',
                'hint' => Chart::number($kpis['qr']['count']) . ' of ' . Chart::number($kpis['qr']['total']) . ', last 30 days',
                'icon' => 'qr',
                'zero' => false,
            ]) ?>
        </div>

        <?php // The signature: every check, day by day, and beside it the one change worth a headline, drawn as the two periods it compares. ?>
        <section class="card span-12 ws-inst-days" aria-label="Every check, day by day">
            <div class="ws-inst-days-cal">
                <?= Chart::calendar('Every check, day by day', $calendar['daily'], [
                    'weeks' => $calendar['weeks'],
                    'today' => $calendar['today'],
                    'unit' => 'checks',
                    'subtitle' => 'Your institution\'s checks per day, ' . $calendar['range'],
                    'valueLabel' => 'Checks',
                    'heading' => 'h2',
                    'id' => 'inst-calendar',
                    'empty' => 'No checks in the last ' . $calendar['weeks'] . ' weeks.',
                ]) ?>
            </div>
            <div class="ws-inst-days-compare">
                <?php // Two zeros are no comparison: the calm empty state, never two empty bars on an axis. ?>
                <?= Chart::bars($compare['title'], $compare['current'] + $compare['previous'] === 0 ? [] : [
                    ['label' => 'Last 30 days, ' . $compare['range'], 'value' => $compare['current']],
                    ['label' => 'Previous 30 days, ' . $compare['previous_range'], 'value' => $compare['previous']],
                ], [
                    'orientation' => 'horizontal',
                    'emphasis' => 0,
                    'subtitle' => 'Whole days, up to yesterday',
                    'xLabel' => 'Period',
                    'valueLabel' => 'Checks',
                    'heading' => 'h2',
                    'id' => 'inst-compare',
                    'empty' => 'No checks in the last 60 days.',
                ]) ?>
            </div>
        </section>

        <?php // One scale for both weekly charts ('yMax' = the busiest week): a check that did not verify is as tall as a check beside it. ?>
        <section class="span-6" aria-label="Checks per week">
            <?= Chart::bars($weekly['checks_title'], $weekly['total'] === 0 ? [] : array_map(
                static fn (string $week, int $n): array => ['label' => $week, 'value' => $n],
                $weekly['labels'],
                $weekly['checks'],
            ), [
                'orientation' => 'vertical',
                'subtitle' => 'Per week, Monday to Sunday, ' . $weekly['range'],
                'summary' => ['value' => $weekly['total'], 'label' => 'checks in ' . $weeks . ' weeks'],
                'tipLabels' => $weekly['tips'],
                'xLabel' => 'Week',
                'valueLabel' => 'Checks',
                'yMax' => $weekly['scale_max'],
                'height' => 200,
                'panel' => true,
                'heading' => 'h2',
                'id' => 'inst-trend',
                'empty' => 'No checks in the last ' . $weeks . ' complete weeks.',
            ]) ?>
        </section>

        <section class="span-6" aria-label="Checks that did not verify, by week">
            <?php
            $weeklySeries = [];
            foreach (InstitutionCheckLabels::NOT_VERIFIED as $outcome => [$name, $status]) {
                $weeklySeries[] = [
                    'name' => $outcome === 'no_match' && $confirmation ? InstitutionCheckLabels::NOT_CONFIRMED : $name,
                    'status' => $status,
                    'values' => $weekly['series'][$outcome],
                ];
            }
            ?>
            <?= Chart::stacked($weeklyTitle, $weekly['labels'], $weeklySeries, [
                'status' => true,
                'orientation' => 'vertical',
                'subtitle' => 'Per week, on the same scale as all checks, ' . $weekly['range'],
                'summary' => $weekly['verified_pct'] !== null
                    ? ['value' => $weekly['verified_pct'] . '%', 'label' => 'verified in ' . $weeks . ' weeks']
                    : null,
                'tipLabels' => $weekly['tips'],
                'xLabel' => 'Week',
                'yMax' => $weekly['scale_max'],
                'height' => 200,
                'panel' => true,
                'heading' => 'h2',
                'id' => 'inst-weekly',
                'empty' => $weekly['total'] > 0
                    ? 'Every check in the last ' . $weeks . ' weeks verified.'
                    : 'No checks in the last ' . $weeks . ' weeks.',
            ]) ?>
        </section>

        <section class="card span-8 ws-inst-recent" aria-labelledby="recent-checks">
            <div class="section-head">
                <div><h2 id="recent-checks">Recent checks</h2></div>
                <a class="section-link" href="<?= e(url('/institution/verifications')) ?>">History <?= icon('arrow-right') ?></a>
            </div>
            <ol class="activity-feed mb-0">
                <?php foreach ($feed as $item): ?>
                    <li>
                        <span class="feed-icon<?= $item['tone'] !== '' ? ' ' . e($item['tone']) : '' ?>"><?= icon($item['icon']) ?></span>
                        <p class="feed-text">
                            <strong class="ref"><?= e($item['certificate_reference'] ?? 'No certificate matched') ?></strong>
                            <?= status_badge('outcome', $item['outcome'], $item['outcome_text']) ?>
                            <span class="ws-inst-feed-meta"><span class="ref"><?= e($item['reference']) ?></span> · <?= e($item['purpose_label']) ?> · <?= e($item['requester_name']) ?></span>
                        </p>
                        <time class="feed-time" datetime="<?= e(str_replace(' ', 'T', $item['created_at'])) ?>"><?= e($item['ago']) ?></time>
                    </li>
                <?php endforeach; ?>
            </ol>
        </section>

        <section class="card span-4 ws-inst-mix" aria-labelledby="mix-title">
            <div class="section-head">
                <div>
                    <h2 id="mix-title">Why and how you check</h2>
                    <p class="muted">Last 30 days, <?= e($trend['range']) ?></p>
                </div>
            </div>
            <?= Chart::bars('Checks by purpose', $purpose_counts, [
                'orientation' => 'horizontal',
                'xLabel' => 'Purpose',
                'valueLabel' => 'Checks',
                'heading' => 'h3',
                'id' => 'inst-purpose',
                'empty' => 'No checks in the last 30 days.',
            ]) ?>
            <?php if ($method_counts !== []): ?>
                <?= Chart::bars('How the certificate was found', $method_counts, [
                    'orientation' => 'horizontal',
                    'xLabel' => 'Method',
                    'valueLabel' => 'Checks',
                    'heading' => 'h3',
                    'id' => 'inst-method',
                ]) ?>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</div>
