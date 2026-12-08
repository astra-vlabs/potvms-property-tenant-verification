<?php
/**
 * The Merkle path as an SVG tree (chain/proofs/audit.php; chain.css §5c "the Merkle visualiser"): the root on top, the
 * leaf at the bottom, the recomputed nodes on the spine and each level's sibling beside it, every parent joined to
 * its two children. Horizontal positions are percentages and vertical ones pixels (MerklePathLayout), so the text
 * keeps its size at every width; each box carries a short and a long form of its hash and label, and the figure's
 * width picks one (a container query).
 *
 * Rendered in its final state, with the server's values: readable without JavaScript. public/assets/js/chain/
 * merkle-viz.js then recomputes it in the browser from the entry, step by step (data-mv-* hooks).
 *
 * @var array{levels: int, height: int, nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>} $tree
 * @var array<string, mixed> $proof
 * @var string $mvState
 */

$verified = $proof['verified'];
$block = $proof['anchor']['block_number'] ?? null;
$rootNode = null;
foreach ($tree['nodes'] as $node) {
    if ($node['role'] === 'root') {
        $rootNode = $node;
    }
}
$descId = 'mv-tree-desc';
$verdictText = $verified
    ? ($block !== null ? 'equals the root anchored in block ' . number_format((int) $block) : 'equals the batch root')
    : 'does not equal the batch root';
?>
<svg class="mv-tree" width="100%" height="<?= e((string) $tree['height']) ?>" role="img" aria-labelledby="mv-tree-title <?= e($descId) ?>" focusable="false">
    <title id="mv-tree-title">The Merkle path of this entry</title>
    <desc id="<?= e($descId) ?>"><?= e(sprintf(
        'From the leaf, the hash of this entry, up %d %s to the root. At each level the node is hashed with its sibling. The recomputed root %s.',
        $tree['levels'],
        $tree['levels'] === 1 ? 'level' : 'levels',
        $verdictText,
    )) ?></desc>
    <g class="mv-edges">
        <?php foreach ($tree['edges'] as $edge): ?>
            <line class="mv-edge is-<?= e($edge['kind']) ?><?= $verified ? ' is-done' : ' is-bad' ?>" data-mv-edge="<?= e((string) $edge['step']) ?>" pathLength="1"
                  x1="<?= e((string) $edge['x1']) ?>%" y1="<?= e((string) $edge['y1']) ?>" x2="<?= e((string) $edge['x2']) ?>%" y2="<?= e((string) $edge['y2']) ?>"/>
        <?php endforeach; ?>
    </g>
    <?php foreach ($tree['nodes'] as $node): ?>
        <?php
        $computed = in_array($node['role'], ['path', 'root'], true);
        $state = match (true) {
            $node['role'] === 'sibling' => 'is-given',
            $node['role'] === 'leaf' => $proof['leaf_matches'] ? 'is-done' : 'is-bad',
            default => $verified ? 'is-done' : 'is-bad',
        };
        $y = (int) $node['y'];
        $h = (int) $node['h'];
        ?>
        <g class="mv-node is-<?= e($node['role']) ?> <?= e($state) ?>" data-mv-node="<?= e($node['key']) ?>" data-mv-role="<?= e($node['role']) ?>"
           data-mv-level="<?= e((string) $node['level']) ?>" data-mv-step="<?= e((string) $node['step']) ?>" data-mv-expect="<?= e($node['hash']) ?>">
            <title><?= e($node['label_long'] . ': ' . $node['hash']) ?></title>
            <rect class="mv-box" x="<?= e((string) $node['x0']) ?>%" y="<?= e((string) $y) ?>" width="<?= e((string) $node['w']) ?>%" height="<?= e((string) $h) ?>" rx="8"/>
            <text class="mv-label mv-s" x="<?= e((string) $node['x']) ?>%" y="<?= e((string) ($y + ($h > 48 ? 22 : 19))) ?>" text-anchor="middle"><?= e($node['label']) ?></text>
            <text class="mv-label mv-l" x="<?= e((string) $node['x']) ?>%" y="<?= e((string) ($y + ($h > 48 ? 22 : 19))) ?>" text-anchor="middle"><?= e($node['label_long']) ?></text>
            <text class="mv-hash mv-s" data-mv-hash="s" x="<?= e((string) $node['x']) ?>%" y="<?= e((string) ($y + ($h > 48 ? 42 : 37))) ?>" text-anchor="middle"><?= e($node['short']) ?></text>
            <text class="mv-hash mv-l" data-mv-hash="l" x="<?= e((string) $node['x']) ?>%" y="<?= e((string) ($y + ($h > 48 ? 42 : 37))) ?>" text-anchor="middle"><?= e($node['long']) ?></text>
        </g>
    <?php endforeach; ?>
    <?php if ($rootNode !== null && $proof['root'] !== null): ?>
        <?php $ry = (int) $rootNode['y'] + intdiv((int) $rootNode['h'], 2); ?>
        <svg class="mv-verdict <?= $verified ? 'is-good' : 'is-bad' ?>" data-mv-verdict x="<?= e((string) ($rootNode['x0'] + $rootNode['w'] + 2)) ?>%" y="<?= e((string) ($ry - 16)) ?>" width="120" height="32" overflow="visible">
            <circle class="mv-verdict-disc" cx="16" cy="16" r="14"/>
            <path class="mv-verdict-glyph mv-when-good" d="M10 16.5 L14 20.5 L22 12"/>
            <path class="mv-verdict-glyph mv-when-bad" d="M11 11 L21 21 M21 11 L11 21"/>
            <text class="mv-verdict-text" x="38" y="13"><?= $block !== null ? 'Block ' . e(number_format((int) $block)) : 'Batch root' ?></text>
            <text class="mv-verdict-sub mv-when-good" x="38" y="28">matches</text>
            <text class="mv-verdict-sub mv-when-bad" x="38" y="28">differs</text>
        </svg>
    <?php endif; ?>
</svg>
