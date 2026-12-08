<?php
/**
 * Platform analytics for administrators and oversight auditors (new-upgrade/ANALYTICS-IMPLEMENTATION-PLAN.md §4
 * "Admin / auditor"): every area aggregate, data completeness, the age structure, the analytics access log, and
 * everything the platform does not capture or declines to build. Suppressed exactly like the other dashboards.
 *
 * @var array{rsi: int|float|null, band: string, areas: int, cities: int, wards: int} $focus
 * @var list<array<string, mixed>> $kpis
 * @var array{text: string, components: array<string, string>, weights: array<string, float>} $formula
 * @var list<array{label: string, value: int|null, max: int, unit: string}> $completeness
 * @var array<string, mixed> $location  the "By location" section (LocationBreakdown), with data completeness per area
 * @var array<string, mixed> $filter
 * @var array{bands: list<string>, child: list<int|null>, other: list<int|null>, unknown: int|null} $pyramid
 * @var array{daily: array<string, int>, since: string, log: list<array<string, mixed>>} $access
 * @var array<string, array{what: string, why: string, instead: string}> $declined_all
 * @var bool $can_refresh
 * @var string|null $base_path  /admin/analytics, or /audit/analytics for an auditor
 * @var array{date: string, computed_at: string}|null $snapshot
 * @var array{label: string, level: string, filtered: bool, query: array<string, string>} $scope
 * @var list<array{key: string, topic: string, needs: string, source: string}> $gaps
 * @var array{what: string, why: string, instead: string} $declined
 * @var int $suppressed
 * @var int $k
 */

use App\Core\Chart;
use App\Services\Analytics\HouseholdDemographics;
use App\Services\Analytics\SuppressionPolicy;

$pageTitle = 'Analytics';
$pageLead = 'Every area aggregate the insight dashboards show, how complete the records behind them are, and who opened them.';
$basePath = $base_path ?? '/admin/analytics';
$exportPath = $basePath . '/export';
$locationNote = 'Ward recorded and age recorded measure how complete the records are in each area.';
$dashboards = ['bank' => 'Bank', 'zimra' => 'ZIMRA', 'council' => 'Council', 'zrp' => 'ZRP', 'platform' => 'Platform', 'landlord' => 'Landlord'];
$roles = ['platform_admin' => 'Platform administrator', 'landlord' => 'Landlord', 'institution.verifier' => 'Verifier',
    'institution.endorser' => 'Council endorser', 'institution.supervisor' => 'ZRP supervisor', 'institution.auditor' => 'Auditor', 'system' => 'Scheduled job'];
$actions = ['analytics.view' => 'Viewed', 'analytics.export' => 'Exported CSV', 'analytics.refresh' => 'Snapshot computed'];
require __DIR__ . '/_header.php';
?>

<div class="dash ws-an">
    <section class="focus-panel span-12 ws-an-focus" aria-labelledby="an-focus-title">
        <div class="focus-copy">
            <p class="eyebrow">Residential Stability Index · <?= e($scope['label']) ?></p>
            <?php if ($snapshot === null): ?>
                <h2 class="focus-title" id="an-focus-title">No analytics snapshot yet</h2>
                <p class="focus-lead">The analytics-refresh job computes one every night. Every insight dashboard is empty until it has run.</p>
            <?php else: ?>
                <?php if ($focus['rsi'] !== null): ?>
                    <p class="focus-figure ws-an-figure"><data value="<?= e($focus['rsi']) ?>"><?= e($focus['rsi']) ?></data><span class="ws-an-figure-unit">/ 100</span></p>
                    <h2 class="focus-title ws-an-focus-title" id="an-focus-title"><?= e($focus['band']) ?> residential stability</h2>
                <?php else: ?>
                    <h2 class="focus-title" id="an-focus-title">Not enough data to score <?= e($scope['label']) ?></h2>
                <?php endif; ?>
                <p class="focus-lead">
                    Snapshot of <?= e(format_date($snapshot['date'])) ?> over <?= e($focus['cities']) ?> <?= $focus['cities'] === 1 ? 'city' : 'cities' ?><?= $focus['wards'] > 0 ? ' and ' . e($focus['wards']) . ' ward ' . ($focus['wards'] === 1 ? 'group' : 'groups') : '' ?>.
                    <?= $suppressed === 0 ? 'No figure on this page is hidden.' : e($suppressed) . ' small-group figures on this page are hidden.' ?>
                </p>
            <?php endif; ?>
            <div class="actions">
                <?php if ($can_refresh): ?>
                    <form method="post" action="<?= e(url('/admin/analytics/refresh')) ?>" class="ws-an-inline-form">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-primary btn-small"><?= icon('refresh') ?>Recompute today's snapshot</button>
                    </form>
                <?php endif; ?>
                <a class="btn btn-small" href="#stability-index">How the index is calculated</a>
            </div>
        </div>
        <div class="focus-media ws-an-focus-media">
            <div class="ws-an-completeness">
                <p class="ws-an-completeness-title">How complete the records are</p>
                <?php if ($completeness === []): ?>
                    <p class="muted small mb-0">Nothing to measure yet.</p>
                <?php else: ?>
                    <div class="meter-list">
                        <?php foreach ($completeness as $c): ?>
                            <?php if ($c['value'] === null): ?>
                                <p class="muted small mb-0"><?= e($c['label']) ?>: <?= e(SuppressionPolicy::LABEL) ?></p>
                            <?php else: ?>
                                <?= Chart::meter($c['label'], $c['value'], max(1, $c['max']), ['unit' => $c['unit']]) ?>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </section>

    <?php if ($snapshot !== null): ?>
        <?php require __DIR__ . '/_kpis.php'; ?>

        <?php require __DIR__ . '/_locations.php'; ?>

        <section class="span-8">
            <?= Chart::pyramid('Age bands by relationship to the head', $pyramid['bands'], [
                'name' => HouseholdDemographics::AGE_GROUPS['child'], 'slot' => 1, 'values' => $pyramid['child'],
            ], [
                'name' => HouseholdDemographics::AGE_GROUPS['other'], 'slot' => 2, 'values' => $pyramid['other'],
            ], [
                'subtitle' => 'Members with a recorded date of birth, reduced to a band. POTVMS records no gender.',
                'missing' => SuppressionPolicy::LABEL,
                'xLabel' => 'Age band',
                'panel' => true,
                'heading' => 'h2',
                'id' => 'an-pyramid',
                'empty' => 'Too few recorded ages to show.',
            ]) ?>
            <p class="ws-an-note"><?= icon('info') ?><span>Age not recorded for <?= e($pyramid['unknown'] === null ? 'fewer than 5' : Chart::number($pyramid['unknown'])) ?>
                residents: heads of household (POTVMS does not ask their date of birth) and members registered without one.</span></p>
        </section>
        <?php $formulaClass = 'span-4';
        require __DIR__ . '/_formula.php'; ?>
    <?php endif; ?>

    <section class="span-12">
        <?= Chart::calendar('Analytics views and exports per day', $access['daily'], [
            'weeks' => 13,
            'includeToday' => true,
            'unit' => 'views',
            'unitOne' => 'view',
            'subtitle' => 'Every insight page opened or exported, last 13 weeks',
            'panel' => true,
            'heading' => 'h2',
            'id' => 'an-access-cal',
        ]) ?>
    </section>

    <section class="card span-12 ws-an-log" aria-labelledby="an-log">
        <div class="section-head">
            <div>
                <h2 id="an-log">Analytics access log</h2>
                <p class="muted">The latest views, exports and snapshot runs, newest first. The audit log keeps every entry; none holds a figure.</p>
            </div>
            <a class="section-link" href="<?= e(url('/audit', ['action' => 'analytics.view'])) ?>">Open the audit log <?= icon('arrow-right') ?></a>
        </div>
        <?php if ($access['log'] === []): ?>
            <div class="empty-state empty-state-compact">
                <div class="empty-art"><?= illustration('ledger-audit') ?></div>
                <p>No analytics page has been opened yet.</p>
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                    <tr>
                        <th scope="col">When</th>
                        <th scope="col">Who</th>
                        <th scope="col">Dashboard</th>
                        <th scope="col">What</th>
                        <th scope="col" class="text-right">Hidden figures</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($access['log'] as $row): ?>
                        <tr>
                            <td><?= e(format_date((string) $row['created_at'], true)) ?></td>
                            <td><?= e($row['actor_name'] ?? 'System') ?>
                                <span class="ws-admin-cell-sub"><?= e($roles[$row['actor_role'] ?? 'system'] ?? label($row['actor_role'])) ?><?= $row['institution_name'] !== null ? ' · ' . e($row['institution_name']) : '' ?></span></td>
                            <td><?= e($dashboards[$row['dashboard'] ?? ''] ?? '—') ?></td>
                            <td><?= e($actions[$row['action']] ?? $row['action']) ?><?= $row['rows'] !== null && $row['action'] !== 'analytics.refresh' ? ' · ' . e($row['rows']) . ' rows' : '' ?><?= !empty($row['filtered']) ? ' · one location' : '' ?></td>
                            <td class="text-right"><?= $row['suppressed_cells'] === null ? '—' : e($row['suppressed_cells']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <?php $gapsClass = 'span-12';
    require __DIR__ . '/_gaps.php'; ?>

    <section class="card span-8 ws-an-declined-all" aria-labelledby="an-declined-all">
        <div class="section-head">
            <div>
                <h2 id="an-declined-all">Declined on every dashboard</h2>
                <p class="muted">Person-level profiling the analytics plan refuses, and the lawful path that exists instead.</p>
            </div>
        </div>
        <ul class="ws-an-declined-list">
            <?php foreach ($declined_all as $key => $d): ?>
                <li>
                    <p class="ws-an-gap-topic"><?= e($dashboards[$key] ?? label($key)) ?>: <?= e($d['what']) ?></p>
                    <p class="ws-an-gap-needs"><?= e($d['why']) ?></p>
                    <p class="ws-an-gap-source"><span>Instead</span> <?= e($d['instead']) ?></p>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>
    <?php $privacyClass = 'span-4';
    require __DIR__ . '/_privacy.php'; ?>
</div>
