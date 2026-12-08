<?php
/**
 * One frame of the attestation network's drawing (included by index.php twice): the drawing itself, one role="img"
 * SVG, and over it the layer of node targets (charts.js readouts and arrow-key roving; each an <a> to the record for
 * the administrator). 'wide' is the layout as computed; 'tall' is the same layout transposed for a phone.
 *
 * @var string $frame wide | tall
 * @var int $width
 * @var int $height
 * @var list<array<string, mixed>> $nodes
 * @var list<array<string, mixed>> $edges
 * @var array<string, array{0: string, 1: string, 2: string}> $types
 * @var string $title
 * @var string $desc
 * @var bool $names
 * @var callable $glyph
 * @var callable $readout
 * @var callable $f1
 * @var callable $plural
 * @var array<string, string> $kindWords
 */
$tall = $frame === 'tall';
[$vw, $vh] = $tall ? [$height, $width] : [$width, $height];
$px = static fn (array $n): float => (float) ($tall ? $n['y'] : $n['x']);
$py = static fn (array $n): float => (float) ($tall ? $n['x'] : $n['y']);
$labelKey = $tall ? 'label_tall' : 'label_at';
$ids = $tall ? ['net-title-tall', 'net-desc-tall'] : ['net-title', 'net-desc'];
?>
<div class="net-frame net-frame-<?= e($frame) ?>">
    <svg class="net-svg" viewBox="0 0 <?= e($vw) ?> <?= e($vh) ?>" role="img" aria-labelledby="<?= e(implode(' ', $ids)) ?>" focusable="false">
        <title id="<?= e($ids[0]) ?>"><?= e($title) ?></title>
        <desc id="<?= e($ids[1]) ?>"><?= e($desc) ?></desc>
        <g class="net-edges">
            <?php foreach ($edges as $edge): ?>
                <?php [$x1, $y1, $x2, $y2] = $tall ? [$edge['y1'], $edge['x1'], $edge['y2'], $edge['x2']] : [$edge['x1'], $edge['y1'], $edge['x2'], $edge['y2']]; ?>
                <line class="net-edge <?= e($types[$edge['type']][2]) ?><?= $edge['imported'] ? ' is-imported' : '' ?>"
                      x1="<?= e($f1((float) $x1)) ?>" y1="<?= e($f1((float) $y1)) ?>" x2="<?= e($f1((float) $x2)) ?>" y2="<?= e($f1((float) $y2)) ?>"
                      stroke-width="<?= e($edge['width']) ?>" vector-effect="non-scaling-stroke"
                      data-e="<?= e($edge['id']) ?>" data-from="<?= e($edge['source']) ?>" data-to="<?= e($edge['target']) ?>"
                      data-dates="<?= e(implode(' ', $edge['shown_dates'])) ?>"/>
            <?php endforeach; ?>
        </g>
        <g class="net-nodes">
            <?php foreach ($nodes as $node): ?>
                <g class="net-node k-<?= e($node['kind']) ?><?= $node['hub'] ? ' is-hub' : '' ?>" transform="translate(<?= e($f1($px($node))) ?> <?= e($f1($py($node))) ?>)"
                   data-n="<?= e($node['id']) ?>"><g class="net-glyph"><?= $glyph($node['kind'], (float) $node['shown_radius']) ?></g></g>
            <?php endforeach; ?>
        </g>
        <g class="net-labels">
            <?php foreach ($nodes as $node): ?>
                <?php if ($node[$labelKey] === null) {
                    continue;
                } ?>
                <text class="net-label<?= $node['major'] ? ' is-major' : '' ?>" data-n="<?= e($node['id']) ?>"
                      x="<?= e($f1((float) $node[$labelKey]['x'])) ?>" y="<?= e($f1((float) $node[$labelKey]['y'])) ?>"
                      text-anchor="<?= e($node[$labelKey]['anchor']) ?>"><?= e($node['label']) ?></text>
            <?php endforeach; ?>
        </g>
    </svg>
    <svg class="net-hits" viewBox="0 0 <?= e($vw) ?> <?= e($vh) ?>" role="group" data-hits
         aria-label="<?= e($plural(count($nodes), 'node', 'nodes')) ?>: use the arrow keys to move between them<?= $names ? ', Enter to open one' : '' ?>">
        <?php foreach ($nodes as $node): ?>
            <?php
            $rows = $readout($node);
            $aria = $node['label'] . ', ' . strtolower($kindWords[$node['kind']]) . ': ' . implode('; ', array_map(
                static fn (array $r): string => trim($r['v'] . ' ' . $r['n']),
                $rows,
            ));
            $hitR = max(12.0, (float) $node['shown_radius'] + 5);
            $attrs = 'class="chart-hit net-hit" data-n="' . e($node['id']) . '"'
                . ' transform="translate(' . e($f1($px($node))) . ' ' . e($f1($py($node))) . ')"'
                . ' data-anchor="top" data-label="' . e($node['label']) . '" data-value="' . e($kindWords[$node['kind']]) . '"'
                . ' data-rows="' . e(json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . '" aria-label="' . e($aria) . '"';
            ?>
            <?php if ($node['href'] !== null): ?>
                <a href="<?= e($node['href']) ?>" <?= $attrs ?>><circle class="chart-hit-area" r="<?= e($f1($hitR)) ?>"/></a>
            <?php else: ?>
                <g role="img" tabindex="-1" <?= $attrs ?>><circle class="chart-hit-area" r="<?= e($f1($hitR)) ?>"/></g>
            <?php endif; ?>
        <?php endforeach; ?>
    </svg>
</div>
