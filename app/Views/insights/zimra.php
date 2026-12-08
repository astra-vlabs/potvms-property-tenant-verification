<?php
/**
 * ZIMRA's rental market insights (new-upgrade/ANALYTICS-IMPLEMENTATION-PLAN.md §4 "ZIMRA"): registered
 * properties and lettable spaces by area and type, rented spaces, landlord entities by portfolio size and
 * tenancy starts and ends (market activity). Property and unit data only: no tenant, household, resident or
 * tenure figure is read for this page (InsightsService::ZIMRA_METRICS), and no tax or valuation figure exists.
 *
 * @var array{occupancy: float|null, properties: int|null, spaces: int|null, occupied: int|null} $focus
 * @var list<array<string, mixed>> $kpis
 * @var array<string, mixed> $location  the "By location" section (LocationBreakdown)
 * @var array<string, mixed> $filter
 * @var array{rows: list<array{label: string, value: int|float|null}>, total: int|null} $portfolio
 * @var array{labels: list<string>, tips: list<string>, in: list<int|null>, out: list<int|null>} $market  by quarter
 * @var list<array{label: string, value: int|null}> $occupied_rows
 * @var array{date: string, computed_at: string}|null $snapshot
 * @var array{label: string, level: string, filtered: bool, query: array<string, string>} $scope
 * @var list<array{key: string, topic: string, needs: string, source: string}> $gaps
 * @var array{what: string, why: string, instead: string} $declined
 * @var int $suppressed
 * @var int $k
 */

use App\Core\Chart;
use App\Services\Analytics\SuppressionPolicy;

$pageTitle = 'Rental market insights';
$pageLead = 'Registered rental properties, lettable spaces and market activity by area. Property data only: no tenant or household figures.';
$exportPath = '/institution/insights/export';
$basePath = '/institution/insights';
$areaWord = $location['noun'][0];
$locationNote = 'Each area counts every registered property there, from every landlord.';
// A hidden figure says which kind of hidden it is (fewer than 5, or held back to protect a smaller area).
$number = static fn (int|float|null $v, ?string $why = null): string => $v === null
    ? ($why === 'secondary' ? 'an undisclosed number of' : 'fewer than 5') : Chart::number($v);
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
            <p class="eyebrow">Rented spaces · <?= e($scope['label']) ?></p>
            <?php if ($focus['occupancy'] !== null): ?>
                <p class="focus-figure ws-an-figure"><data value="<?= e($focus['occupancy']) ?>"><?= e(Chart::number(round($focus['occupancy']))) ?></data><span class="ws-an-figure-unit">%</span></p>
                <h2 class="focus-title ws-an-focus-title" id="an-focus-title">of lettable spaces are rented today</h2>
            <?php else: ?>
                <h2 class="focus-title" id="an-focus-title">Too few spaces to show a rate for <?= e($scope['label']) ?></h2>
            <?php endif; ?>
            <p class="focus-lead">
                <?= e(ucfirst($number($focus['properties'], $kpis[0]['reason']))) ?> registered properties with <?= e($number($focus['spaces'], $kpis[1]['reason'])) ?> lettable spaces;
                <?= e($number($focus['occupied'], $kpis[2]['reason'])) ?> have a tenancy lived in today. A space is a unit of a multi-occupancy property, or a whole property.
            </p>
        </div>
        <div class="focus-media ws-an-focus-media">
            <?= Chart::bars('Rented spaces by ' . $areaWord, $occupied_rows, [
                'subtitle' => 'Largest first; every ' . $areaWord . ' is compared under By location',
                'orientation' => 'horizontal',
                'missing' => SuppressionPolicy::LABEL,
                'xLabel' => ucfirst($areaWord),
                'valueLabel' => 'Rented spaces',
                'id' => 'an-occupied',
                'empty' => 'No rented spaces yet.',
            ]) ?>
        </div>
    </section>

    <?php require __DIR__ . '/_kpis.php'; ?>

    <?php require __DIR__ . '/_locations.php'; ?>

    <section class="span-8">
        <?= Chart::grouped('Tenancies started and ended', $market['labels'], [
            ['name' => 'Started', 'slot' => 1, 'values' => $market['in']],
            ['name' => 'Ended', 'slot' => 2, 'values' => $market['out']],
        ], [
            'subtitle' => 'Market activity by quarter, ' . $scope['label'] . ' (a quarter under 5 is not shown)',
            'tipLabels' => $market['tips'],
            'partial' => true,
            'missing' => SuppressionPolicy::LABEL,
            'xLabel' => 'Quarter',
            'panel' => true,
            'heading' => 'h2',
            'id' => 'an-market',
            'empty' => 'No quarter can be shown: each had fewer than 5 tenancies starting or ending, or is hidden to protect a smaller area.',
        ]) ?>
    </section>
    <section class="span-4">
        <?= Chart::bars('Landlord entities by portfolio size', $portfolio['rows'], [
            'subtitle' => 'Agencies and individual landlords, ' . $scope['label'],
            'orientation' => 'horizontal',
            'missing' => SuppressionPolicy::LABEL,
            'xLabel' => 'Portfolio',
            'valueLabel' => 'Landlord entities',
            'panel' => true,
            'heading' => 'h2',
            'id' => 'an-portfolio',
            'empty' => 'Fewer than 5 landlord entities: not shown.',
        ]) ?>
    </section>

    <?php $privacyClass = 'span-4';
    $privacyScope = 'Properties, spaces and landlord entities only: no tenant, household, name or address appears here or in the export.';
    require __DIR__ . '/_privacy.php'; ?>

    <?php $gapsClass = 'span-8';
    require __DIR__ . '/_gaps.php'; ?>
</div>
<?php endif; ?>
