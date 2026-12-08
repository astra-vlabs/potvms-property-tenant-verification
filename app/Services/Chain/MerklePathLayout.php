<?php

declare(strict_types=1);

namespace App\Services\Chain;

/**
 * The geometry of one audit entry's Merkle path as a tree fragment (stage 7, the Merkle visualiser;
 * docs/CHAIN-INTEGRITY.md §7). Pure: no database, no chain.
 *
 * The path is drawn as a spine, from the root at the top down to the leaf at the bottom. At each level the node the
 * proof recomputes sits on the spine, its sibling (a proof hash, standing for a whole subtree of other entries) sits
 * beside it on the side the tree puts it, and their parent sits on the spine one row up. A node promoted unchanged
 * (the last node of an odd level) has no sibling. So every parent visibly has its two children, and the drawing stays
 * three columns wide however deep the batch is (a 2,000-entry batch is 11 levels).
 *
 * Coordinates follow the chart convention (docs/design-system.md §7): horizontal positions are percentages of the
 * drawing's width and vertical positions are pixels, so text keeps its true size at every width. Nothing here is
 * personal data: hashes, levels and positions in the batch.
 */
final class MerklePathLayout
{
    /** Vertical pitch between levels, the box heights and the top margin (px, on the 8px grid). */
    public const ROW = 88;
    public const BOX = 48;
    public const ROOT_BOX = 56;
    public const TOP = 8;
    public const BOTTOM = 8;

    /** Column centres and the box width, % of the drawing's width. */
    public const LEFT = 17.0;
    public const SPINE = 50.0;
    public const RIGHT = 83.0;
    public const WIDTH = 31.0;

    /**
     * @param list<array<string, mixed>> $steps ProofService::steps(): level, index, node, sibling (null: promoted),
     *                                          sibling_index, position ('left' when the node is the left child), parent
     * @param string $leaf the leaf recomputed from the entry
     * @param int $leafIndex the entry's position in its batch (0-based)
     * @param int $leafCount the batch's leaf count
     * @return array{levels: int, height: int, nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>}
     */
    public static function build(array $steps, string $leaf, int $leafIndex, int $leafCount): array
    {
        $levels = count($steps);
        $count = max(1, $leafCount);
        $nodes = [];
        $edges = [];
        $rowOf = static fn (int $level): int => $levels - $level;
        $top = static fn (int $level): int => self::TOP + $rowOf($level) * self::ROW;
        $height = static fn (int $level): int => $level === $levels ? self::ROOT_BOX : self::BOX;

        for ($level = 0; $level <= $levels; $level++) {
            $hash = $level === 0 ? strtolower($leaf) : strtolower((string) $steps[$level - 1]['parent']);
            $promoted = $level > 0 && ($steps[$level - 1]['sibling'] ?? null) === null;
            $role = match (true) {
                $level === $levels => 'root',
                $level === 0 => 'leaf',
                default => 'path',
            };
            $nodes[] = self::node([
                'key' => 'spine-' . $level,
                'role' => $role,
                'level' => $level,
                'hash' => $hash,
                'side' => null,
                'x' => self::SPINE,
                'y' => $top($level),
                'h' => $height($level),
                'label' => match ($role) {
                    'root' => $levels === 0 ? 'Leaf and root' : 'Root',
                    'leaf' => 'Leaf',
                    default => 'Level ' . $level,
                },
                'label_long' => match ($role) {
                    'root' => $levels === 0 ? 'Leaf and root · the only entry' : 'Root · what was anchored',
                    'leaf' => 'Leaf · this entry, ' . number_format($leafIndex + 1) . ' of ' . number_format($count),
                    default => $promoted ? 'Level ' . $level . ' · carried up unchanged' : 'Level ' . $level . ' · recomputed',
                },
                'covers' => self::covers($leafIndex >> $level, $level, $count),
                'step' => $level,
            ]);
        }

        foreach ($steps as $k => $step) {
            $level = (int) $step['level'];
            $childTop = $top($level);
            $parentBottom = $top($level + 1) + $height($level + 1);
            $edges[] = [
                'key' => 'spine-' . $level,
                'kind' => ($step['sibling'] ?? null) === null ? 'promoted' : 'spine',
                'level' => $level,
                'step' => $k + 1,
                'x1' => self::SPINE, 'y1' => $childTop,
                'x2' => self::SPINE, 'y2' => $parentBottom,
            ];
            if (($step['sibling'] ?? null) === null) {
                continue;
            }
            // The node is the left child: its sibling sits to its right (and the other way round).
            $side = ($step['position'] ?? 'left') === 'left' ? 'right' : 'left';
            $x = $side === 'right' ? self::RIGHT : self::LEFT;
            $covers = self::covers((int) $step['sibling_index'], $level, $count);
            $nodes[] = self::node([
                'key' => 'sibling-' . $level,
                'role' => 'sibling',
                'level' => $level,
                'hash' => strtolower((string) $step['sibling']),
                'side' => $side,
                'x' => $x,
                'y' => $childTop,
                'h' => self::BOX,
                'label' => 'Sibling',
                'label_long' => 'Sibling · ' . self::coversText($covers),
                'covers' => $covers,
                'step' => $k + 1,
            ]);
            $edges[] = [
                'key' => 'sibling-' . $level,
                'kind' => 'sibling',
                'level' => $level,
                'step' => $k + 1,
                'x1' => $x, 'y1' => $childTop,
                'x2' => self::SPINE, 'y2' => $parentBottom,
            ];
        }

        return [
            'levels' => $levels,
            'height' => self::TOP + $levels * self::ROW + ($levels === 0 ? self::ROOT_BOX : self::BOX) + self::BOTTOM,
            'nodes' => $nodes,
            'edges' => $edges,
        ];
    }

    /**
     * The entries (1-based positions in the batch) under node $index of $level: [from, to].
     *
     * @return array{0: int, 1: int}
     */
    public static function covers(int $index, int $level, int $count): array
    {
        $span = 1 << $level;
        $from = $index * $span;

        return [$from + 1, min($count, $from + $span)];
    }

    /**
     * "entry 58" or "entries 1,025–2,000".
     *
     * @param array{0: int, 1: int} $covers
     */
    public static function coversText(array $covers): string
    {
        return $covers[0] === $covers[1]
            ? 'entry ' . number_format($covers[0])
            : 'entries ' . number_format($covers[0]) . '–' . number_format($covers[1]);
    }

    /**
     * A node with its box's left edge and short hash forms.
     *
     * @param array<string, mixed> $node
     * @return array<string, mixed>
     */
    private static function node(array $node): array
    {
        $node['x0'] = round((float) $node['x'] - self::WIDTH / 2, 2);
        $node['w'] = self::WIDTH;
        $node['short'] = self::short((string) $node['hash'], 6, 4);
        $node['long'] = self::short((string) $node['hash'], 10, 8);

        return $node;
    }

    public static function short(string $hash, int $head, int $tail): string
    {
        return strlen($hash) <= $head + $tail + 2 ? $hash : substr($hash, 0, $head) . '…' . substr($hash, -$tail);
    }
}
