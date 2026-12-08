<?php
/**
 * The landlord's insights (new-upgrade/ANALYTICS-IMPLEMENTATION-PLAN.md §4 "Landlord"): occupancy trend, tenure,
 * move-outs and disputes of the landlord's own tenancies; tenants' household composition as suppressed
 * aggregates; and each city the portfolio is in, compared with that city. No tenant is scored (category C).
 *
 * @var string $retrieved_at
 * @var array{spaces: int, occupied: int, percent: float|null} $occupancy
 * @var list<array<string, mixed>> $kpis
 * @var array{labels: list<string>, tips: list<string>, values: list<int>, spaces: int} $trend
 * @var list<array{label: string, value: int}> $tenure
 * @var array{labels: list<string>, tips: list<string>, out: list<int>, disputed: list<int>} $churn
 * @var array{count: int|null, composition: array<string, mixed>, size: array<string, mixed>, dependants: array<string, mixed>,
 *     exits: int|null, joins: int|null} $households
 * @var array<string, mixed> $location  the "By location" section: own figures per area beside all landlords' (LocationBreakdown)
 * @var array{label: string, level: string, filtered: bool, query: array<string, string>} $scope
 * @var array<string, mixed> $filter
 * @var array{date: string, computed_at: string}|null $snapshot
 * @var list<array{key: string, topic: string, needs: string, source: string}> $gaps
 * @var array{what: string, why: string, instead: string} $declined
 * @var int $suppressed
 * @var int $k
 */

use App\Core\Chart;
use App\Services\Analytics\SuppressionPolicy;

$pageTitle = 'Insights';
$pageLead = 'How your portfolio is lived in, and how it compares with each city. Figures about tenants\' households are totals only.';
$exportPath = '/landlord/insights/export';
$basePath = '/landlord/insights';
$locationNote = 'Your figures are your own tenancies; the "area" columns are every landlord in that area, from the nightly snapshot.';
$where = $scope['filtered'] ? $scope['label'] : 'Your portfolio';
$number = static fn (int|float|null $v, int $d = 0): string => $v === null ? 'fewer than 5' : Chart::number($v, $d);
$tenancyCount = (int) $kpis[1]['value'];
$meanTenure = $kpis[2]['value'];
require __DIR__ . '/_header.php';
?>

<div class="dash ws-an">
    <section class="focus-panel span-12 ws-an-focus" aria-labelledby="an-focus-title">
        <div class="focus-copy">
            <p class="eyebrow"><?= e($scope['filtered'] ? 'Your properties in ' . $scope['label'] : 'Your portfolio') ?> today</p>
            <?php if ($occupancy['percent'] !== null): ?>
                <p class="focus-figure ws-an-figure"><data value="<?= e($occupancy['percent']) ?>"><?= e(Chart::number(round($occupancy['percent']))) ?></data><span class="ws-an-figure-unit">%</span></p>
                <h2 class="focus-title ws-an-focus-title" id="an-focus-title">of your lettable spaces are lived in</h2>
                <p class="focus-lead">
                    <?= e($occupancy['occupied']) ?> of <?= e($occupancy['spaces']) ?> spaces have a tenant living there.
                    <?php if ($meanTenure !== null): ?>Your <?= e($tenancyCount) ?> current tenants have stayed <?= e(Chart::number((float) $meanTenure, 1)) ?> months on average.<?php endif; ?>
                </p>
            <?php else: ?>
                <h2 class="focus-title" id="an-focus-title">No lettable spaces yet</h2>
                <p class="focus-lead">Register a property to see how it is lived in.</p>
                <div class="actions"><a class="btn btn-primary" href="<?= e(url('/landlord/properties/new')) ?>">Register a property</a></div>
            <?php endif; ?>
        </div>
        <div class="focus-media ws-an-focus-media">
            <?= Chart::bars('How long current tenants have stayed', $tenure, [
                'orientation' => 'horizontal',
                'xLabel' => 'Tenure',
                'valueLabel' => 'Tenancies',
                'id' => 'an-tenure',
                'empty' => 'No current tenancies yet.',
            ]) ?>
        </div>
    </section>

    <?php require __DIR__ . '/_kpis.php'; ?>

    <section class="span-8">
        <?= Chart::line('Tenancies lived in at each month end', $trend['labels'], [
            ['name' => 'Tenancies lived in', 'values' => $trend['values']],
        ], [
            'subtitle' => $where . ', last 12 months (' . $trend['spaces'] . ' lettable spaces today)',
            'tipLabels' => $trend['tips'],
            'partial' => true,
            'yMin' => 0,
            'xLabel' => 'Month',
            'panel' => true,
            'heading' => 'h2',
            'id' => 'an-trend',
            'empty' => 'No tenancies yet.',
        ]) ?>
    </section>
    <section class="span-4">
        <?= Chart::grouped('Move-outs and disputes', $churn['labels'], [
            ['name' => 'Move-outs', 'slot' => 1, 'values' => $churn['out']],
            ['name' => 'Disputes raised', 'slot' => 4, 'values' => $churn['disputed']],
        ], [
            'subtitle' => 'By month, last 12 months',
            'tipLabels' => $churn['tips'],
            'partial' => true,
            'xLabel' => 'Month',
            'panel' => true,
            'heading' => 'h2',
            'id' => 'an-churn',
            'empty' => 'No move-outs or disputes in the last 12 months.',
        ]) ?>
    </section>

    <section class="card span-12 ws-an-households" aria-labelledby="an-households">
        <div class="section-head">
            <div>
                <h2 id="an-households">Your tenants' households</h2>
                <p class="muted">Verified households living in your current tenancies, as totals. Fewer than <?= e($k) ?> in any group is never shown,
                    so no figure here describes one family.</p>
            </div>
            <p class="ws-an-count"><?= $households['count'] === null
                ? (($households['count_reason'] ?? 'primary') === 'secondary' ? 'Hidden' : 'Fewer than ' . e($k))
                : e($households['count']) ?> <span>households</span></p>
        </div>
        <div class="ws-an-trio">
            <?= Chart::bars('Composition', $households['composition']['rows'], [
                'orientation' => 'horizontal',
                'missing' => SuppressionPolicy::LABEL,
                'xLabel' => 'Composition',
                'valueLabel' => 'Households',
                'heading' => 'h3',
                'id' => 'an-hh-composition',
                'empty' => 'Fewer than ' . $k . ' households: not shown.',
            ]) ?>
            <?= Chart::bars('Size', $households['size']['rows'], [
                'orientation' => 'horizontal',
                'missing' => SuppressionPolicy::LABEL,
                'xLabel' => 'Size',
                'valueLabel' => 'Households',
                'heading' => 'h3',
                'id' => 'an-hh-size',
                'empty' => 'Fewer than ' . $k . ' households: not shown.',
            ]) ?>
            <?= Chart::bars('Children and dependants', $households['dependants']['rows'], [
                'orientation' => 'horizontal',
                'missing' => SuppressionPolicy::LABEL,
                'xLabel' => 'Children and dependants',
                'valueLabel' => 'Households',
                'heading' => 'h3',
                'id' => 'an-hh-dependants',
                'empty' => 'Fewer than ' . $k . ' households: not shown.',
            ]) ?>
        </div>
        <p class="ws-an-note"><?= icon('users') ?><span>In the last 12 months <?= e($number($households['joins'])) ?> members joined these households and
            <?= e($number($households['exits'])) ?> left.</span></p>
    </section>

    <?php require __DIR__ . '/_locations.php'; ?>

    <?php $privacyClass = 'span-4';
    $privacyScope = 'Your own tenancies, and your tenants\' households only as totals: no member\'s name, age or identity number appears here.';
    require __DIR__ . '/_privacy.php'; ?>

    <?php $gapsClass = 'span-8';
    require __DIR__ . '/_gaps.php'; ?>
</div>
