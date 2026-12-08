<?php
/**
 * A bank's area insights (new-upgrade/ANALYTICS-IMPLEMENTATION-PLAN.md §4 "Bank"): residential stability by
 * area, proof-of-residence coverage, tenure, household size and composition (platform-wide, de-identified,
 * suppressed below k), and the bank's own certificate checks. No per-borrower figure of any kind.
 *
 * @var array{rsi: int|float|null, band: string, households: int|null, areas: int, scored: int} $focus
 * @var list<array<string, mixed>> $kpis
 * @var array{text: string, components: array<string, string>, weights: array<string, float>} $formula
 * @var array<string, mixed> $location  the "By location" section (LocationBreakdown)
 * @var array<string, mixed> $filter
 * @var list<array{label: string, value: int|float|null}> $rsi_bars
 * @var array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>} $tenure
 * @var array{rows: list<array{label: string, value: int|float|null}>, total: int|null} $size
 * @var array{rows: list<array{label: string, value: int|float|null}>, total: int|null} $composition
 * @var array{labels: list<string>, tips: list<string>, verified: list<int>, other: list<int>} $checks
 * @var array{date: string, computed_at: string}|null $snapshot
 * @var array{label: string, level: string, filtered: bool, query: array<string, string>} $scope
 * @var list<array{key: string, topic: string, needs: string, source: string}> $gaps
 * @var array{what: string, why: string, instead: string} $declined
 * @var int $suppressed
 * @var int $k
 */

use App\Core\Chart;
use App\Services\Analytics\SuppressionPolicy;

$pageTitle = 'Area insights';
$pageLead = 'Residential stability by area, from verified POTVMS records. Never a figure about a borrower.';
$exportPath = '/institution/insights/export';
$basePath = '/institution/insights';
$nouns = $location['noun'];
$areaWord = $nouns[0];
$plural = static fn (int $n, string $one, string $many): string => $n . ' ' . ($n === 1 ? $one : $many);
require __DIR__ . '/_header.php';
?>

<?php if ($snapshot === null): ?>
    <div class="empty-state">
        <div class="empty-art"><?= illustration('empty-chart') ?></div>
        <p>No analytics snapshot has been computed yet. Figures appear after the nightly analytics job has run.</p>
    </div>
<?php else: ?>
<div class="dash ws-an">
    <section class="focus-panel span-12 ws-an-focus" aria-labelledby="an-focus-title">
        <div class="focus-copy">
            <p class="eyebrow">Residential Stability Index · <?= e($scope['label']) ?></p>
            <?php if ($focus['rsi'] !== null): ?>
                <p class="focus-figure ws-an-figure"><data value="<?= e($focus['rsi']) ?>"><?= e($focus['rsi']) ?></data><span class="ws-an-figure-unit">/ 100</span></p>
                <h2 class="focus-title ws-an-focus-title" id="an-focus-title"><?= e($focus['band']) ?> residential stability</h2>
            <?php else: ?>
                <h2 class="focus-title" id="an-focus-title">Not enough data to score <?= e($scope['label']) ?> yet</h2>
            <?php endif; ?>
            <p class="focus-lead">
                <?= $focus['households'] !== null ? e(Chart::number($focus['households'])) . ' verified households'
                    : ($focus['households_reason'] === 'secondary' ? 'Verified households (count hidden to protect a smaller area)' : 'Fewer than 5 verified households') ?>
                across <?= e($plural($focus['areas'], $nouns[0], $nouns[1])) ?>;
                <?= e($focus['scored']) ?> of them have enough data for an index. Smaller areas are not scored, so no household can be singled out.
            </p>
            <div class="actions">
                <a class="btn btn-small" href="#stability-index">How the index is calculated</a>
            </div>
        </div>
        <div class="focus-media ws-an-focus-media">
            <?= Chart::bars('Stability index by ' . $areaWord, $rsi_bars, [
                'subtitle' => 'Largest first; every ' . $areaWord . ' is compared under By location',
                'orientation' => 'horizontal',
                'yMax' => 100,
                'missing' => 'Not enough data',
                'xLabel' => ucfirst($areaWord),
                'valueLabel' => 'Index (0–100)',
                'id' => 'an-rsi-bars',
                'empty' => 'No area has enough data for an index yet.',
            ]) ?>
        </div>
    </section>

    <?php require __DIR__ . '/_kpis.php'; ?>

    <?php require __DIR__ . '/_locations.php'; ?>

    <section class="span-12">
        <?= Chart::heatTable('How long tenancies have lasted', $tenure['columns'], $tenure['rows'], [
            'subtitle' => 'Current tenancies by ' . $areaWord . ' and length so far',
            'rowHeader' => ucfirst($areaWord),
            'panel' => true,
            'heading' => 'h2',
            'id' => 'an-tenure',
            'empty' => 'No current tenancies yet.',
        ]) ?>
    </section>
    <section class="span-6">
        <?= Chart::bars('Household size', $size['rows'], [
            'subtitle' => 'Verified households, ' . $scope['label'],
            'orientation' => 'vertical',
            'missing' => SuppressionPolicy::LABEL,
            'xLabel' => 'Size',
            'valueLabel' => 'Households',
            'height' => 144,
            'summary' => $size['total'] !== null ? ['value' => $size['total'], 'label' => 'households'] : null,
            'panel' => true,
            'heading' => 'h2',
            'id' => 'an-size',
            'empty' => 'No group of 5 or more households to show.',
        ]) ?>
    </section>
    <section class="span-6">
        <?= Chart::bars('Household composition', $composition['rows'], [
            'subtitle' => 'Who lives with the head of household',
            'orientation' => 'horizontal',
            'missing' => SuppressionPolicy::LABEL,
            'xLabel' => 'Composition',
            'valueLabel' => 'Households',
            'panel' => true,
            'heading' => 'h2',
            'id' => 'an-composition',
            'empty' => 'No group of 5 or more households to show.',
        ]) ?>
    </section>

    <section class="span-8">
        <?= Chart::stacked('Your certificate checks by month', $checks['labels'], [
            ['name' => 'Verified', 'status' => chart_status('outcome', 'verified_current'), 'values' => $checks['verified']],
            ['name' => 'No match or not confirmed', 'status' => chart_status('outcome', 'no_match'), 'values' => $checks['other']],
        ], [
            'subtitle' => 'Your institution\'s own checks, last 12 months',
            'status' => true,
            'orientation' => 'vertical',
            'tipLabels' => $checks['tips'],
            'partial' => true,
            'xLabel' => 'Month',
            'panel' => true,
            'heading' => 'h2',
            'id' => 'an-checks',
            'empty' => 'Your institution has made no certificate checks in the last 12 months.',
        ]) ?>
    </section>
    <?php $formulaClass = 'span-4';
    require __DIR__ . '/_formula.php'; ?>

    <?php $privacyClass = 'span-4';
    require __DIR__ . '/_privacy.php'; ?>

    <?php $gapsClass = 'span-8';
    require __DIR__ . '/_gaps.php'; ?>
</div>
<?php endif; ?>
