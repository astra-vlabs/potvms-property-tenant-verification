<?php
/**
 * A ZRP supervisor's area insights (new-upgrade/ANALYTICS-IMPLEMENTATION-PLAN.md §4 "ZRP"): registered residents
 * and households by area, moves in and out by month, member turnover, and the station's own investigative-access
 * requests. No crime data exists here (category B) and no person can be looked up here (category C): the only
 * person-level path is the supervised investigative access request.
 *
 * @var array{residents: int|null, households: int|null, in: int|null, out: int|null} $focus
 * @var list<array<string, mixed>> $kpis
 * @var list<array{label: string, value: int|null}> $resident_rows
 * @var array<string, mixed> $location  the "By location" section (LocationBreakdown)
 * @var array<string, mixed> $filter
 * @var array{labels: list<string>, tips: list<string>, in: list<int|null>, out: list<int|null>} $moves
 * @var array{labels: list<string>, tips: list<string>, approved: list<int>, pending: list<int>, refused: list<int>} $access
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
$pageLead = 'Registered residents and residential turnover by area. Counts only: no person can be found from this page.';
$exportPath = '/zrp/insights/export';
$basePath = '/zrp/insights';
$areaWord = $location['noun'][0];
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
            <p class="eyebrow">Registered residents · <?= e($scope['label']) ?></p>
            <?php if ($focus['residents'] !== null): ?>
                <p class="focus-figure ws-an-figure"><data value="<?= e($focus['residents']) ?>"><?= e(Chart::number($focus['residents'])) ?></data></p>
                <h2 class="focus-title ws-an-focus-title" id="an-focus-title">residents in <?= e($number($focus['households'], $kpis[0]['reason'])) ?> verified households</h2>
            <?php else: ?>
                <h2 class="focus-title" id="an-focus-title"><?= $kpis[1]['reason'] === 'secondary'
                    ? 'Resident figures for ' . e($scope['label']) . ' are held back to protect a smaller area'
                    : 'Fewer than 5 households are registered in ' . e($scope['label']) . ' yet' ?></h2>
            <?php endif; ?>
            <p class="focus-lead">In the last 12 months <?= e($number($focus['in'], $kpis[2]['reason'])) ?> tenancies started and <?= e($number($focus['out'], $kpis[3]['reason'])) ?> ended.
                To look at one person's residence, an officer files an investigative access request for your approval.</p>
            <div class="actions">
                <a class="btn btn-small" href="<?= e(url('/zrp/review')) ?>">Pending requests <?= icon('arrow-right') ?></a>
            </div>
        </div>
        <div class="focus-media ws-an-focus-media">
            <?= Chart::bars('Residents by ' . $areaWord, $resident_rows, [
                'subtitle' => 'Largest first; every ' . $areaWord . ' is compared under By location',
                'orientation' => 'horizontal',
                'missing' => SuppressionPolicy::LABEL,
                'xLabel' => ucfirst($areaWord),
                'valueLabel' => 'Residents',
                'id' => 'an-residents',
                'empty' => 'No verified households yet.',
            ]) ?>
        </div>
    </section>

    <?php require __DIR__ . '/_kpis.php'; ?>

    <section class="span-12">
        <?= Chart::grouped('Moves in and out by quarter', $moves['labels'], [
            ['name' => 'Tenancies started', 'slot' => 1, 'values' => $moves['in']],
            ['name' => 'Tenancies ended', 'slot' => 2, 'values' => $moves['out']],
        ], [
            'subtitle' => $scope['label'] . ', last 12 months (a quarter under 5 is not shown)',
            'tipLabels' => $moves['tips'],
            'partial' => true,
            'missing' => SuppressionPolicy::LABEL,
            'xLabel' => 'Quarter',
            'panel' => true,
            'heading' => 'h2',
            'id' => 'an-moves',
            'empty' => 'No quarter can be shown: each had fewer than 5 moves, or is hidden to protect a smaller area.',
        ]) ?>
    </section>

    <?php require __DIR__ . '/_locations.php'; ?>

    <section class="span-8">
        <?= Chart::stacked('Your station\'s investigative access requests', $access['labels'], [
            ['name' => 'Approved', 'status' => chart_status('zrp', 'approved'), 'values' => $access['approved']],
            ['name' => 'Pending', 'status' => chart_status('zrp', 'pending'), 'values' => $access['pending']],
            ['name' => 'Denied or revoked', 'status' => chart_status('zrp', 'denied'), 'values' => $access['refused']],
        ], [
            'subtitle' => 'By month submitted, where each stands now',
            'status' => true,
            'orientation' => 'vertical',
            'tipLabels' => $access['tips'],
            'partial' => true,
            'xLabel' => 'Month',
            'panel' => true,
            'heading' => 'h2',
            'id' => 'an-access',
            'empty' => 'Your station has submitted no investigative access requests in the last 12 months.',
        ]) ?>
    </section>
    <?php $privacyClass = 'span-4';
    $privacyScope = 'Areas only: no resident, household, name or address appears here or in the export.';
    require __DIR__ . '/_privacy.php'; ?>

    <?php require __DIR__ . '/_gaps.php'; ?>
</div>
<?php endif; ?>
