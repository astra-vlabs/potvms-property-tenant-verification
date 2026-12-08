<?php
/**
 * "By location" (TC56, TC58): the role's key measures across the areas one level below the selected location (or,
 * at a ward or locality, across its city's other wards or localities), built by LocationBreakdown:
 *  - ranked bars of one measure (chips choose which),
 *  - each area against the area above it (differences in points or units),
 *  - a location × measure heat table whose rows drill down,
 *  - a quarterly trend of one flow for the largest areas.
 * Every figure was suppressed before it got here: "<5" is fewer than 5, "hidden" protects a smaller group from
 * subtraction (coordinated across the hierarchy), "–" is nothing to measure. No maps: POTVMS holds no ward
 * boundaries or coordinates (category B). Included, not rendered alone.
 *
 * @var array<string, mixed> $location
 * @var string $basePath
 * @var string|null $locationNote  what the areas' figures are (default: all records in the area)
 */

use App\Core\Chart;

$loc = $location;
$link = static fn (array $query): string => url($basePath, $query) . '#by-location';
$fmt = static function (int|float $v, string $format): string {
    return match ($format) {
        'percent' => Chart::number(round((float) $v)) . '%',
        'months' => Chart::number((float) $v, 1) . ' mo',
        'decimal' => Chart::number((float) $v, 1),
        default => Chart::number($v),
    };
};
$delta = static function (float $d, string $format): string {
    $sign = $d > 0 ? '+' : ($d < 0 ? '−' : '±');
    $a = abs($d);

    return $sign . match ($format) {
        'percent' => Chart::number(round($a)) . ' pts',
        'months' => Chart::number($a, 1) . ' mo',
        'decimal' => Chart::number($a, 1),
        default => Chart::number(round($a)),
    };
};
$why = static fn (?string $reason): array => match ($reason) {
    'secondary' => ['hidden', 'Hidden to protect a smaller group'],
    'missing' => ['–', 'Not enough data'],
    'none' => ['–', 'Nothing to measure'],
    default => ['<5', 'Fewer than 5'],
};
$nouns = $loc['noun'];
$parentLabel = $loc['parent']['label'];
$heading = match ($loc['mode']) {
    'children' => ucfirst($nouns[1]) . ($loc['parent']['level'] === 'platform' ? '' : ' of ' . $parentLabel),
    'siblings' => ucfirst($nouns[1]) . ' of ' . $parentLabel,
    default => 'By location',
};
$rankFormat = $loc['rank']['format'];
$locationNote ??= 'Each area\'s figures cover every verified record there, not one institution\'s.';
?>
<section class="card span-12 ws-an-locs" id="by-location" aria-labelledby="an-loc-title">
    <div class="section-head ws-an-locs-head">
        <div>
            <p class="eyebrow eyebrow-plain">By location</p>
            <h2 id="an-loc-title"><?= e($heading) ?></h2>
            <p class="muted mb-0">
                <?php if ($loc['mode'] === 'siblings'): ?>
                    The selected <?= e($nouns[0]) ?> beside the other <?= e($nouns[1]) ?> of <?= e($parentLabel) ?>.
                <?php elseif ($loc['mode'] === 'children'): ?>
                    <?= e($loc['count']) ?> <?= e($loc['count'] === 1 ? $nouns[0] : $nouns[1]) ?> compared with <?= e($loc['parent']['level'] === 'platform' ? 'all areas' : $parentLabel) ?>. Open one to see every chart for it.
                <?php endif; ?>
                <?= e($locationNote) ?>
            </p>
        </div>
        <?php if ($loc['partitions'] !== []): ?>
            <nav class="chip-group" aria-label="Compare by">
                <?php foreach ($loc['partitions'] as $p): ?>
                    <a class="chip<?= $p['current'] ? ' is-active' : '' ?>" href="<?= e($link($p['query'])) ?>"<?= $p['current'] ? ' aria-current="true"' : '' ?>><?= e($p['label']) ?></a>
                <?php endforeach; ?>
            </nav>
        <?php endif; ?>
    </div>

    <?php if ($loc['mode'] === 'none' || $loc['count'] === 0): ?>
        <div class="empty-state empty-state-compact">
            <div class="empty-art"><?= illustration('empty-chart') ?></div>
            <p>There is no smaller area to compare here yet. Areas appear once properties record their city, locality or ward.</p>
        </div>
    <?php else: ?>
        <div class="ws-an-locs-grid<?= count($loc['compare']['columns']) > 3 ? ' is-stacked' : '' ?>">
            <div class="ws-an-locs-rank">
                <nav class="chip-group ws-an-locs-chips" aria-label="Rank areas by">
                    <?php foreach ($loc['rank']['options'] as $o): ?>
                        <a class="chip<?= $o['current'] ? ' is-active' : '' ?>" href="<?= e($link($o['query'])) ?>"<?= $o['current'] ? ' aria-current="true"' : '' ?>><?= e($o['label']) ?></a>
                    <?php endforeach; ?>
                </nav>
                <?php [$pv, $pr] = $loc['rank']['parent']; ?>
                <?= Chart::bars($loc['rank']['label'], $loc['rank']['rows'], [
                    'subtitle' => ($loc['parent']['level'] === 'platform' ? 'All areas' : $parentLabel) . ': '
                        . ($pv === null ? $why($pr)[1] : $fmt($pv, $rankFormat))
                        . ($loc['rank']['more'] > 0 ? ' · the top ' . count($loc['rank']['rows']) . ' shown' : '')
                        . ($loc['rank']['not_shown'] > 0 ? ' · ' . $loc['rank']['not_shown'] . ' not shown (small or protected groups)' : ''),
                    'orientation' => 'horizontal',
                    'format' => $rankFormat === 'percent' ? 'percent' : 'number',
                    'decimals' => in_array($rankFormat, ['months', 'decimal'], true) ? 1 : 0,
                    'suffix' => $rankFormat === 'months' ? ' mo' : '',
                    'emphasis' => $loc['rank']['emphasis'],
                    'missing' => 'Not shown',
                    'xLabel' => ucfirst($nouns[0]),
                    'valueLabel' => $loc['rank']['label'],
                    'heading' => 'h3',
                    'id' => 'an-loc-rank',
                    'empty' => 'No area has a figure that can be shown for this measure.',
                ]) ?>
            </div>

            <div class="ws-an-locs-compare">
                <h3 class="ws-an-locs-sub">Compared with <?= e($loc['parent']['level'] === 'platform' ? 'all areas' : $parentLabel) ?></h3>
                <div class="table-wrap">
                    <table class="table table-keep ws-an-loc-table">
                        <thead>
                        <tr>
                            <th scope="col"><?= e(ucfirst($nouns[0])) ?></th>
                            <?php foreach ($loc['compare']['columns'] as $c): ?>
                                <th scope="col" class="text-right"><?= e($c['label']) ?></th>
                            <?php endforeach; ?>
                        </tr>
                        </thead>
                        <tbody>
                        <tr class="ws-an-loc-parent">
                            <th scope="row"><?= e($loc['parent']['level'] === 'platform' ? 'All areas' : 'All of ' . $parentLabel) ?></th>
                            <?php foreach ($loc['compare']['columns'] as $c): ?>
                                <?php [$v, $r] = $loc['compare']['parent']['cells'][$c['key']]; ?>
                                <td class="text-right">
                                    <?php if ($v === null): ?>
                                        <?php [$short, $long] = $why($r); ?>
                                        <span class="ws-an-loc-none" title="<?= e($long) ?>"><span aria-hidden="true"><?= e($short) ?></span><span class="sr-only"><?= e($long) ?></span></span>
                                    <?php else: ?>
                                        <?= e($fmt($v, $c['format'])) ?>
                                    <?php endif; ?>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                        <?php foreach ($loc['compare']['rows'] as $row): ?>
                            <tr<?= $row['selected'] ? ' class="is-current"' : '' ?>>
                                <th scope="row"><a href="<?= e($link($row['query'])) ?>"<?= $row['selected'] ? ' aria-current="true"' : '' ?>><?= e($row['label']) ?></a></th>
                                <?php foreach ($loc['compare']['columns'] as $c): ?>
                                    <?php $cell = $row['cells'][$c['key']]; ?>
                                    <td class="text-right">
                                        <?php if ($cell['value'] === null): ?>
                                            <?php [$short, $long] = $why($cell['reason']); ?>
                                            <span class="ws-an-loc-none" title="<?= e($long) ?>"><span aria-hidden="true"><?= e($short) ?></span><span class="sr-only"><?= e($long) ?></span></span>
                                        <?php else: ?>
                                            <span class="ws-an-loc-value"><?= e($fmt($cell['value'], $c['format'])) ?></span>
                                            <?php if ($cell['delta'] !== null): ?>
                                                <span class="ws-an-loc-delta<?= $cell['delta'] > 0 ? ' is-up' : ($cell['delta'] < 0 ? ' is-down' : '') ?>"><?= e($delta((float) $cell['delta'], $c['format'])) ?></span>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php $deltas = array_filter(array_column($loc['compare']['columns'], 'delta'), static fn ($d): bool => $d !== false) !== []
                    || array_filter($loc['compare']['columns'], static fn (array $c): bool => !array_key_exists('delta', $c)) !== []; ?>
                <p class="ws-an-note"><?= icon('info') ?><span><?= $deltas ? 'Differences are against the first row. ' : '' ?>"&lt;5" is fewer than 5; "hidden" is a
                    figure held back so a smaller group cannot be worked out by subtracting it from the total; "–" is nothing to measure.</span></p>
            </div>
        </div>
    <?php endif; ?>
</section>

<?php if ($loc['mode'] !== 'none' && $loc['count'] > 0): ?>
    <section class="span-12">
        <?= Chart::heatTable(ucfirst($nouns[1]) . ' at a glance', $loc['heat']['columns'], array_map(static fn (array $r): array => [
            'label' => $r['label'],
            'href' => $link($r['query']),
            'current' => $r['selected'],
            'cells' => $r['cells'],
            'notes' => $r['notes'],
        ], $loc['heat']['rows']), [
            'subtitle' => 'Each measure shaded within its own column. Open an area for every chart on this page for it.',
            'rowHeader' => ucfirst($nouns[0]),
            'panel' => true,
            'heading' => 'h2',
            'id' => 'an-loc-heat',
            'empty' => 'No area to show.',
        ]) ?>
    </section>

    <section class="span-12 ws-an-locs-trend">
        <?php if ($loc['trend']['options'] !== []): ?>
            <nav class="chip-group ws-an-locs-chips" aria-label="Trend of">
                <?php foreach ($loc['trend']['options'] as $o): ?>
                    <a class="chip<?= $o['current'] ? ' is-active' : '' ?>" href="<?= e(url($basePath, $o['query']) . '#an-loc-trend') ?>"<?= $o['current'] ? ' aria-current="true"' : '' ?>><?= e($o['label']) ?></a>
                <?php endforeach; ?>
            </nav>
        <?php endif; ?>
        <?= Chart::line($loc['trend']['label'] . ' by quarter', $loc['trend']['labels'], $loc['trend']['series'] === [] ? [] : array_map(
            static fn (array $s): array => ['name' => $s['name'], 'values' => $s['values']],
            $loc['trend']['series'],
        ), [
            'subtitle' => 'The ' . (count($loc['trend']['series']) === 1 ? 'largest ' . $nouns[0] : count($loc['trend']['series']) . ' largest ' . $nouns[1])
                . ', last 12 months; a quarter that would describe fewer than 5 is not shown',
            'tipLabels' => $loc['trend']['tips'],
            'partial' => true,
            'missing' => 'Not shown',
            'yMin' => 0,
            'xLabel' => 'Quarter',
            'panel' => true,
            'heading' => 'h2',
            'id' => 'an-loc-trend',
            'empty' => 'No area has enough activity to chart by quarter.',
        ]) ?>
        <p class="ws-an-note"><?= icon('eye-off') ?><span>No maps: POTVMS holds no ward boundaries, stand coordinates or area sizes, so areas are compared
            by name, never drawn (see "Not captured by POTVMS").</span></p>
    </section>
<?php endif; ?>
