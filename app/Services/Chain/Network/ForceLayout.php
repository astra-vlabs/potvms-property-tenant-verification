<?php

declare(strict_types=1);

namespace App\Services\Chain\Network;

/**
 * A small, deterministic force-directed layout for the attestation network (prompt feature 6).
 *
 * The page draws the graph server-side as SVG attributes (the CSP forbids inline styles, and the graph must be
 * readable with JavaScript off), so the layout is computed here, in PHP, once per request. It is Fruchterman and
 * Reingold's spring embedder in its grid variant (repulsion only between nodes within 2k of each other, so a pass
 * costs O(n) rather than O(n²)), plus three forces that suit a register:
 *
 *   - an elliptical gravity towards the centre, so the picture fills a wide frame and stays in it;
 *   - a cluster force: every node that belongs to a group (a property to its managing institution, a tenant to the
 *     property it lives in) is pulled towards its group's centroid, so each landlord's portfolio reads as a cluster;
 *   - mass by degree: hubs push their neighbours further off, so a hub's spokes fan out instead of piling up.
 *
 * DETERMINISM. The same nodes and edges always give the same picture, whatever order they arrive in: nodes are
 * sorted by key, edges are merged and sorted, and the only randomness is a 32-bit xorshift generator with a fixed
 * seed. Floating point is IEEE 754 double everywhere PHP runs, so a screenshot in the dissertation is reproducible.
 * ForceLayoutTest checks both properties.
 *
 * Pure: no I/O, no clock, no global state.
 */
final class ForceLayout
{
    /** "POTV" */
    public const DEFAULT_SEED = 0x504F5456;

    /** Default frame (SVG user units); the network page draws it at this width on a wide screen. */
    public const WIDTH = 1120;
    public const HEIGHT = 700;

    /** Node-iterations the simulation may cost: 320 iterations up to 100 nodes, fewer beyond (at least 60). */
    private const BUDGET = 32_000;

    /**
     * @param list<array{key: string, radius?: float|int, group?: string|null}> $nodes
     * @param list<array{source: string, target: string, weight?: float|int}> $edges
     * @param array{width?: int, height?: int, seed?: int, iterations?: int, padding?: int} $options
     * @return array{width: int, height: int, iterations: int, positions: array<string, array{x: float, y: float}>}
     */
    public static function run(array $nodes, array $edges, array $options = []): array
    {
        $width = max(200, (int) ($options['width'] ?? self::WIDTH));
        $height = max(200, (int) ($options['height'] ?? self::HEIGHT));
        $padding = max(0, (int) ($options['padding'] ?? 28));
        $seed = (int) ($options['seed'] ?? self::DEFAULT_SEED);

        // ---- canonical order: nodes by key, edges merged per unordered pair ------------------------------------
        $byKey = [];
        foreach ($nodes as $node) {
            $key = (string) $node['key'];
            $byKey[$key] = [
                'radius' => max(1.0, (float) ($node['radius'] ?? 6)),
                'group' => isset($node['group']) && $node['group'] !== '' ? (string) $node['group'] : null,
            ];
        }
        ksort($byKey, SORT_STRING);
        $keys = array_keys($byKey);
        $n = count($keys);
        if ($n === 0) {
            return ['width' => $width, 'height' => $height, 'iterations' => 0, 'positions' => []];
        }
        $index = array_flip($keys);
        $radius = [];
        $group = [];
        foreach ($keys as $i => $key) {
            $radius[$i] = $byKey[$key]['radius'];
            $group[$i] = $byKey[$key]['group'];
        }

        $pairs = [];
        foreach ($edges as $edge) {
            $a = $index[(string) $edge['source']] ?? null;
            $b = $index[(string) $edge['target']] ?? null;
            if ($a === null || $b === null || $a === $b) {
                continue;
            }
            [$lo, $hi] = $a < $b ? [$a, $b] : [$b, $a];
            $pairs[$lo . ':' . $hi] = ($pairs[$lo . ':' . $hi] ?? 0.0) + max(0.0, (float) ($edge['weight'] ?? 1));
        }
        ksort($pairs, SORT_STRING);
        $links = [];
        $degree = array_fill(0, $n, 0);
        foreach ($pairs as $pair => $weight) {
            [$lo, $hi] = array_map('intval', explode(':', $pair));
            // Heavier links pull harder, but only logarithmically: a busy tenancy must not swallow its property.
            $links[] = [$lo, $hi, 1.0 + 0.35 * log(1.0 + $weight)];
            $degree[$lo]++;
            $degree[$hi]++;
        }
        // Hubs attract their spokes more weakly (ForceAtlas2's "dissuade hubs"): a tenant stays by the property they
        // live in rather than being dragged into the platform that certified them.
        foreach ($links as $l => [$lo, $hi, $w]) {
            $links[$l][2] = $w * min(1.0, 2.0 / sqrt((float) max($degree[$lo], $degree[$hi])));
        }

        // ---- the frame and the force constants ----------------------------------------------------------------------
        $cx = $width / 2;
        $cy = $height / 2;
        $area = ($width - 2 * $padding) * ($height - 2 * $padding);
        $k = 0.82 * sqrt($area / $n);
        $k2 = $k * $k;
        $cutoff = 2.0 * $k;
        $cutoff2 = $cutoff * $cutoff;
        $mass = [];
        for ($i = 0; $i < $n; $i++) {
            $mass[$i] = 1.0 + 0.45 * sqrt((float) $degree[$i]);
        }
        $iterations = (int) ($options['iterations'] ?? max(60, min(320, intdiv(self::BUDGET, max(1, $n)))));

        // ---- initial placement: group centres on a golden-angle spiral, members jittered round them ---------------
        $rng = $seed & 0xFFFFFFFF ?: 0x9E3779B9;
        $random = static function () use (&$rng): float {
            // xorshift32; & keeps every intermediate a 32-bit value on a 64-bit PHP.
            $rng ^= ($rng << 13) & 0xFFFFFFFF;
            $rng ^= $rng >> 17;
            $rng ^= ($rng << 5) & 0xFFFFFFFF;
            $rng &= 0xFFFFFFFF;

            return $rng / 4294967296.0;
        };
        $groups = array_values(array_unique(array_filter($group, static fn (?string $g): bool => $g !== null)));
        sort($groups, SORT_STRING);
        $centre = [];
        $golden = M_PI * (3.0 - sqrt(5.0));
        $spread = 0.34 * min($width, $height);
        foreach ($groups as $g => $name) {
            $r = $spread * sqrt(($g + 0.5) / max(1, count($groups)));
            $centre[$name] = [$cx + 1.45 * $r * cos($g * $golden), $cy + $r * sin($g * $golden)];
        }
        $x = [];
        $y = [];
        for ($i = 0; $i < $n; $i++) {
            $angle = 2.0 * M_PI * $random();
            $dist = ($group[$i] === null ? 0.18 : 0.10) * min($width, $height) * sqrt($random());
            [$ox, $oy] = $group[$i] === null ? [$cx, $cy] : $centre[$group[$i]];
            $x[$i] = $ox + 1.4 * $dist * cos($angle);
            $y[$i] = $oy + $dist * sin($angle);
        }

        // ---- the simulation -------------------------------------------------------------------------------------------
        $t0 = $width / 9.0;
        $gravity = 0.012;
        $pull = 0.035;
        $aspect = $width / $height;
        for ($iter = 0; $iter < $iterations; $iter++) {
            $temperature = $t0 * (1.0 - $iter / $iterations) ** 1.6 + 0.4;
            $dx = array_fill(0, $n, 0.0);
            $dy = array_fill(0, $n, 0.0);

            // Repulsion within the cutoff, through a uniform grid of cutoff-sized cells.
            $grid = [];
            for ($i = 0; $i < $n; $i++) {
                $grid[(int) floor($x[$i] / $cutoff)][(int) floor($y[$i] / $cutoff)][] = $i;
            }
            foreach ($grid as $gx => $column) {
                foreach ($column as $gy => $cell) {
                    $neighbours = [];
                    foreach ([[0, 0], [1, -1], [1, 0], [1, 1], [0, 1]] as [$ox, $oy]) {
                        if (isset($grid[$gx + $ox][$gy + $oy])) {
                            $neighbours[] = [$ox === 0 && $oy === 0, $grid[$gx + $ox][$gy + $oy]];
                        }
                    }
                    foreach ($cell as $a => $i) {
                        foreach ($neighbours as [$same, $others]) {
                            foreach ($others as $b => $j) {
                                if ($same && $b <= $a) {
                                    continue;
                                }
                                $vx = $x[$i] - $x[$j];
                                $vy = $y[$i] - $y[$j];
                                $d2 = $vx * $vx + $vy * $vy;
                                if ($d2 >= $cutoff2) {
                                    continue;
                                }
                                if ($d2 < 0.01) {
                                    // Coincident: a deterministic nudge, never a division by zero.
                                    $vx = 0.1 * (($i - $j) % 3 === 0 ? 1 : -1);
                                    $vy = 0.1;
                                    $d2 = 0.02;
                                }
                                $force = $k2 * $mass[$i] * $mass[$j] / $d2;
                                $dx[$i] += $vx * $force;
                                $dy[$i] += $vy * $force;
                                $dx[$j] -= $vx * $force;
                                $dy[$j] -= $vy * $force;
                            }
                        }
                    }
                }
            }

            // Springs along the edges.
            foreach ($links as [$i, $j, $w]) {
                $vx = $x[$i] - $x[$j];
                $vy = $y[$i] - $y[$j];
                $d = sqrt($vx * $vx + $vy * $vy) + 0.01;
                $force = $d * $w / $k;
                $dx[$i] -= $vx * $force;
                $dy[$i] -= $vy * $force;
                $dx[$j] += $vx * $force;
                $dy[$j] += $vy * $force;
            }

            // Cluster pull towards each group's centroid.
            if ($groups !== []) {
                $sum = [];
                foreach ($group as $i => $g) {
                    if ($g !== null) {
                        $sum[$g][0] = ($sum[$g][0] ?? 0.0) + $x[$i];
                        $sum[$g][1] = ($sum[$g][1] ?? 0.0) + $y[$i];
                        $sum[$g][2] = ($sum[$g][2] ?? 0) + 1;
                    }
                }
                foreach ($group as $i => $g) {
                    if ($g !== null && $sum[$g][2] > 1) {
                        $dx[$i] += $pull * $k * ($sum[$g][0] / $sum[$g][2] - $x[$i]);
                        $dy[$i] += $pull * $k * ($sum[$g][1] / $sum[$g][2] - $y[$i]);
                    }
                }
            }

            // Elliptical gravity (stronger vertically), then move each node at most the temperature.
            for ($i = 0; $i < $n; $i++) {
                $dx[$i] -= $gravity * $k * $mass[$i] * ($x[$i] - $cx) / $aspect;
                $dy[$i] -= $gravity * $k * $mass[$i] * ($y[$i] - $cy) * $aspect;
                $len = sqrt($dx[$i] * $dx[$i] + $dy[$i] * $dy[$i]);
                if ($len > 0.0) {
                    $step = min($len, $temperature) / $len;
                    $x[$i] += $dx[$i] * $step;
                    $y[$i] += $dy[$i] * $step;
                }
            }
        }

        // ---- fit the drawing into the frame (uniform scale, centred) ----------------------------------------------
        $minX = INF;
        $minY = INF;
        $maxX = -INF;
        $maxY = -INF;
        for ($i = 0; $i < $n; $i++) {
            $minX = min($minX, $x[$i] - $radius[$i]);
            $maxX = max($maxX, $x[$i] + $radius[$i]);
            $minY = min($minY, $y[$i] - $radius[$i]);
            $maxY = max($maxY, $y[$i] + $radius[$i]);
        }
        $spanX = max(1.0, $maxX - $minX);
        $spanY = max(1.0, $maxY - $minY);
        $scale = min(($width - 2 * $padding) / $spanX, ($height - 2 * $padding) / $spanY, 3.0);
        $offX = ($width - $spanX * $scale) / 2 - $minX * $scale;
        $offY = ($height - $spanY * $scale) / 2 - $minY * $scale;
        for ($i = 0; $i < $n; $i++) {
            $x[$i] = $x[$i] * $scale + $offX;
            $y[$i] = $y[$i] * $scale + $offY;
        }

        // ---- no two glyphs overlap (in the frame's own units, where the radii are drawn) ---------------------------
        for ($pass = 0; $pass < 30; $pass++) {
            $moved = false;
            for ($i = 0; $i < $n; $i++) {
                for ($j = $i + 1; $j < $n; $j++) {
                    $min = $radius[$i] + $radius[$j] + 4.0;
                    $vx = $x[$j] - $x[$i];
                    $vy = $y[$j] - $y[$i];
                    if (abs($vx) >= $min || abs($vy) >= $min) {
                        continue;
                    }
                    $d2 = $vx * $vx + $vy * $vy;
                    if ($d2 >= $min * $min) {
                        continue;
                    }
                    $d = sqrt($d2);
                    if ($d < 0.01) {
                        [$vx, $vy, $d] = [1.0, 0.0, 1.0];
                    }
                    $push = ($min - $d) / 2.0;
                    $x[$i] -= $vx / $d * $push;
                    $y[$i] -= $vy / $d * $push;
                    $x[$j] += $vx / $d * $push;
                    $y[$j] += $vy / $d * $push;
                    $moved = true;
                }
            }
            for ($i = 0; $i < $n; $i++) {
                $x[$i] = min(max($x[$i], $padding + $radius[$i]), $width - $padding - $radius[$i]);
                $y[$i] = min(max($y[$i], $padding + $radius[$i]), $height - $padding - $radius[$i]);
            }
            if (!$moved) {
                break;
            }
        }

        $positions = [];
        foreach ($keys as $i => $key) {
            $positions[$key] = [
                'x' => round($x[$i], 1),
                'y' => round($y[$i], 1),
            ];
        }

        return ['width' => $width, 'height' => $height, 'iterations' => $iterations, 'positions' => $positions];
    }
}
