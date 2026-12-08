<?php

declare(strict_types=1);

namespace App\Services\Chain\Network;

use App\Core\Chart;

/**
 * Places the hub labels of the attestation network so that no two collide and none sits on a glyph (prompt
 * feature 6: "labels only for hubs"). Greedy and deterministic: the most connected hub chooses first, each label
 * tries eight spots round its node (right, left, above, below, then the diagonals) and takes the one that covers the
 * least of the glyphs and labels already placed; a minor label that would still overlap another label is dropped
 * (its node keeps its readout and its table row). The measure is Chart::textWidth, the charts' own estimate.
 *
 * Pure: no I/O. The sizes are the drawing's user units at its widest (the stylesheet enlarges labels on narrower
 * screens and keeps only the major ones there).
 */
final class LabelPlacer
{
    public const FONT_SIZE = 14.0;
    private const GAP = 6.0;

    /**
     * @param list<array{id: string, x: float, y: float, r: float, text: string, major: bool, rank: int}> $labels
     * @param list<array{x: float, y: float, r: float}> $glyphs every node on the drawing
     * @param float $size the label's font size in the drawing's units
     * @param float $scale how much the stylesheet enlarges the glyphs in this frame
     * @return array<string, array{x: float, y: float, anchor: string}> label id => where its text goes (baseline)
     */
    public static function place(array $labels, array $glyphs, int $width, int $height, float $size = self::FONT_SIZE, float $scale = 1.0): array
    {
        usort($labels, static fn (array $a, array $b): int => [$b['major'], $b['rank'], $a['id']] <=> [$a['major'], $a['rank'], $b['id']]);
        $h = $size * 1.25;
        $boxes = [];
        $glyphBoxes = array_map(static fn (array $g): array => [
            $g['x'] - $g['r'] * $scale, $g['y'] - $g['r'] * $scale, $g['x'] + $g['r'] * $scale, $g['y'] + $g['r'] * $scale,
        ], $glyphs);
        $out = [];
        foreach ($labels as $label) {
            $w = Chart::textWidth($label['text'], $size, $label['major']);
            [$x, $y, $r] = [(float) $label['x'], (float) $label['y'], (float) $label['r'] * $scale];
            $d = $r + self::GAP;
            $diag = $r * 0.7 + self::GAP;
            $candidates = [
                ['start', $x + $d, $y, $x + $d, $y - $h / 2],
                ['end', $x - $d, $y, $x - $d - $w, $y - $h / 2],
                ['middle', $x, $y - $d - $h / 2, $x - $w / 2, $y - $d - $h],
                ['middle', $x, $y + $d + $h / 2, $x - $w / 2, $y + $d],
                ['start', $x + $diag, $y - $diag - $h / 2, $x + $diag, $y - $diag - $h],
                ['start', $x + $diag, $y + $diag + $h / 2, $x + $diag, $y + $diag],
                ['end', $x - $diag, $y - $diag - $h / 2, $x - $diag - $w, $y - $diag - $h],
                ['end', $x - $diag, $y + $diag + $h / 2, $x - $diag - $w, $y + $diag],
            ];
            $best = null;
            foreach ($candidates as $i => [$anchor, $tx, $ty, $bx, $by]) {
                $box = [$bx, $by, $bx + $w, $by + $h];
                $labelOverlap = 0.0;
                foreach ($boxes as $other) {
                    $labelOverlap += self::overlap($box, $other);
                }
                $glyphOverlap = 0.0;
                foreach ($glyphBoxes as $other) {
                    $glyphOverlap += self::overlap($box, $other);
                }
                $outside = max(0.0, -$box[0]) + max(0.0, $box[2] - $width) + max(0.0, -$box[1]) + max(0.0, $box[3] - $height);
                $score = 4.0 * $labelOverlap + $glyphOverlap + 40.0 * $outside + $i * 0.5;
                if ($best === null || $score < $best['score']) {
                    $best = ['score' => $score, 'anchor' => $anchor, 'x' => $tx, 'y' => $ty, 'box' => $box, 'labels' => $labelOverlap];
                }
            }
            if ($best === null || (!$label['major'] && $best['labels'] > 0.0)) {
                continue;
            }
            $boxes[] = $best['box'];
            $out[$label['id']] = [
                'x' => round($best['x'], 1),
                // The text's baseline: its box is centred on y.
                'y' => round($best['y'] + $size * 0.36, 1),
                'anchor' => $best['anchor'],
            ];
        }

        return $out;
    }

    /**
     * @param array{0: float, 1: float, 2: float, 3: float} $a
     * @param array{0: float, 1: float, 2: float, 3: float} $b
     */
    private static function overlap(array $a, array $b): float
    {
        $w = min($a[2], $b[2]) - max($a[0], $b[0]);
        $h = min($a[3], $b[3]) - max($a[1], $b[1]);

        return $w > 0 && $h > 0 ? $w * $h : 0.0;
    }
}
