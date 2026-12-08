<?php
/**
 * A council's population insights (new-upgrade/ANALYTICS-IMPLEMENTATION-PLAN.md §4 "Council"): households and
 * registered residents of its jurisdiction city by ward and locality, age bands (from members' dates of birth,
 * never the dates themselves), dependency ratio, composition, growth and the endorsement pipeline. Service
 * gaps are shown as not captured (category B).
 *
 * @var bool $configured
 * @var array{residents: int|null, households: int|null, size: float|null, localities: int, wards: int} $focus
 * @var list<array<string, mixed>> $kpis
 * @var array{bands: list<string>, child: list<int|null>, other: list<int|null>, unknown: int|null, recorded: int|null} $pyramid
 * @var array{rows: list<array{label: string, value: int|float|null}>, total: int|null} $composition
 * @var array{rows: list<array{label: string, value: int|float|null}>, total: int|null} $size
 * @var array<string, mixed> $location  the "By location" section (LocationBreakdown): wards or localities of the city
 * @var array<string, mixed> $filter
 * @var array{labels: list<string>, tips: list<string>, values: list<int|null>} $growth  by quarter
 * @var array{rows: list<array{label: string, value: int|float|null}>, total: int|null} $endorsement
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

$pageTitle = 'Population insights';
$pageLead = $configured
    ? 'Households and registered residents of ' . $scope['label'] . ', by ward and locality. Counts only: small groups are never shown.'
    : 'Households and registered residents of your council\'s city.';
$exportPath = '/council/insights/export';
$basePath = '/council/insights';
$locationNote = 'Each ward or locality counts every verified household living there. A ward with fewer than 5 households is combined into "Other wards".';
// A hidden figure says which kind of hidden it is (fewer than 5, or held back to protect a smaller area).
$number = static fn (int|float|null $v, ?string $why = null): string => $v === null
    ? ($why === 'secondary' ? 'an undisclosed number of' : 'fewer than 5') : Chart::number($v);
require __DIR__ . '/_header.php';
?>

<?php if (!$configured): ?>
    <div class="empty-state">
        <div class="empty-art"><?= illustration('empty-search') ?></div>
        <p>Your council has no jurisdiction city on record yet, so there is nothing to show. A platform administrator sets it on the council's institution record.</p>
    </div>
<?php elseif ($snapshot === null): ?>
    <div class="empty-state">
        <div class="empty-art"><?= illustration('empty-chart') ?></div>
        <p>No analytics snapshot has been computed yet. Figures appear after the nightly analytics job has run.</p>
    </div>
<?php else: ?>
<div class="dash ws-an">
    <section class="focus-panel span-12 ws-an-focus" aria-labelledby="an-focus-title">
        <div class="focus-copy">
            <p class="eyebrow">Registered residents · <?= e($scope['label']) ?></p>
            <?php if ($focus['residents'] !== null): ?>
                <p class="focus-figure ws-an-figure"><data value="<?= e($focus['residents']) ?>"><?= e(Chart::number($focus['residents'])) ?></data></p>
                <h2 class="focus-title ws-an-focus-title" id="an-focus-title">people in <?= e($number($focus['households'], $kpis[0]['reason'])) ?> verified households</h2>
            <?php else: ?>
                <h2 class="focus-title" id="an-focus-title"><?= $kpis[1]['reason'] === 'secondary'
                    ? 'Resident figures for ' . e($scope['label']) . ' are held back to protect a smaller area'
                    : 'Fewer than 5 households are registered in ' . e($scope['label']) . ' yet' ?></h2>
            <?php endif; ?>
            <p class="focus-lead">
                <?php if ($focus['size'] !== null): ?>An average of <?= e(Chart::number($focus['size'], 1)) ?> people per household, <?php endif; ?>
                <?php if (in_array($scope['level'], ['ward', 'locality'], true)): ?>
                    in this <?= e($scope['level']) ?>, one of the city's <?= e($focus['wards']) ?> ward groups and <?= e($focus['localities']) ?> localities.
                <?php else: ?>
                    across <?= e($focus['localities']) ?> localities and <?= e($focus['wards']) ?> ward groups.
                <?php endif; ?>
                These are the people heads of household
                registered on POTVMS, not a census: anyone not in a verified household is not counted.
            </p>
        </div>
        <div class="focus-media ws-an-focus-media">
            <?= Chart::bars('Household composition', $composition['rows'], [
                'subtitle' => 'Who lives with the head of household',
                'orientation' => 'horizontal',
                'missing' => SuppressionPolicy::LABEL,
                'xLabel' => 'Composition',
                'valueLabel' => 'Households',
                'id' => 'an-composition',
                'empty' => 'No group of 5 or more households to show.',
            ]) ?>
        </div>
    </section>

    <?php require __DIR__ . '/_kpis.php'; ?>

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
        <p class="ws-an-note"><?= icon('info') ?><span>Age not recorded for <?= e($number($pyramid['unknown'])) ?> residents: heads of household
            (POTVMS does not ask their date of birth) and members registered without one.</span></p>
    </section>
    <section class="span-4">
        <?= Chart::bars('Household size', $size['rows'], [
            'subtitle' => 'People per verified household',
            'orientation' => 'horizontal',
            'missing' => SuppressionPolicy::LABEL,
            'xLabel' => 'Size',
            'valueLabel' => 'Households',
            'panel' => true,
            'heading' => 'h2',
            'id' => 'an-size',
            'empty' => 'No group of 5 or more households to show.',
        ]) ?>
    </section>

    <?php require __DIR__ . '/_locations.php'; ?>

    <section class="span-8">
        <?= Chart::bars('New households registered', array_map(
            static fn (string $label, ?int $value): array => ['label' => $label, 'value' => $value],
            $growth['labels'],
            $growth['values'],
        ), [
            'subtitle' => 'By quarter of registration, last 12 months',
            'orientation' => 'vertical',
            'tipLabels' => $growth['tips'],
            'partial' => true,
            'missing' => SuppressionPolicy::LABEL,
            'xLabel' => 'Quarter',
            'valueLabel' => 'Households',
            'height' => 160,
            'panel' => true,
            'heading' => 'h2',
            'id' => 'an-growth',
            'empty' => 'No quarter can be shown: each had fewer than 5 new households, or is hidden to protect a smaller area.',
        ]) ?>
    </section>
    <section class="span-4">
        <?= Chart::bars('Properties by endorsement', $endorsement['rows'], [
            'subtitle' => 'Registered properties in ' . $scope['label'],
            'orientation' => 'horizontal',
            'missing' => SuppressionPolicy::LABEL,
            'xLabel' => 'Endorsement',
            'valueLabel' => 'Properties',
            'panel' => true,
            'heading' => 'h2',
            'id' => 'an-endorsement',
            'empty' => 'Fewer than 5 registered properties: not shown.',
        ]) ?>
        <p class="ws-an-note"><?= icon('arrow-right') ?><span><a href="<?= e(url('/council')) ?>">Open the endorsement queue</a></span></p>
    </section>

    <?php $privacyClass = 'span-4';
    $privacyScope = 'Wards, localities and bands only: no household, resident, name or address appears here or in the export.';
    require __DIR__ . '/_privacy.php'; ?>
    <?php $gapsClass = 'span-8';
    require __DIR__ . '/_gaps.php'; ?>
</div>
<?php endif; ?>
