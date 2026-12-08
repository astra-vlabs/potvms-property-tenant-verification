<?php

declare(strict_types=1);

namespace App\Services\Analytics;

/**
 * The "By location" section of an insight page (TC56, TC58): one role's key measures compared across the areas
 * one level below the selected one (or, at a ward or locality, across its siblings), as
 *  - ranked bars of one measure (the viewer picks which),
 *  - a comparison table of each area against the area above it (differences in points or units),
 *  - a location × measure heat table with drill-down links,
 *  - a quarterly trend of one flow for the largest areas,
 * and the same rows in the CSV export.
 *
 * Figures come from the caller's getters, each returning [value, reason] where a null value carries why it is
 * not shown (SnapshotSet::why(): primary, secondary, missing, none). This class never sees a cell it may not
 * show: suppression has already been applied, coordinated across the hierarchy (AreaSuppression), so a hidden
 * area here is hidden on every other page too. Links are query arrays; the view turns them into URLs.
 */
final class LocationBreakdown
{
    /** Lines in the trend chart (Chart::line carries at most four). */
    public const TREND_AREAS = 4;

    /** Bars in the ranked chart before the rest are left to the tables. */
    public const RANK_BARS = 12;

    /**
     * @param callable(string): (array<string, mixed>|null) $areaOf  node id → the figure source of that area (or null)
     * @param list<array<string, mixed>> $metrics  key, label, long, format (count|percent|months|decimal|index), get
     *     (callable(array|null): array{0: int|float|null, 1: string|null}), and flags heat, rank, compare (default true)
     * @param array<string, string|null> $filters  the validated query (rank, trend kept on every link)
     * @param array<string, array{label: string, get: callable}> $trends  key → label and getter (area, quarter key)
     * @param list<array{key: string, label: string, tip: string}> $quarters
     * @return array<string, mixed>
     */
    public static function build(
        LocationScope $scope,
        callable $areaOf,
        array $metrics,
        array $filters,
        string $sizeKey,
        array $trends,
        array $quarters,
        InsightsExport $x,
        ?string $defaultRank = null,
        ?callable $include = null,
    ): array {
        $metrics = array_values($metrics);
        $byKey = array_column($metrics, null, 'key');
        $rankable = array_values(array_filter($metrics, static fn (array $m): bool => $m['rank'] ?? true));
        $first = $defaultRank !== null && isset($byKey[$defaultRank]) ? $defaultRank : (string) ($rankable[0]['key'] ?? $sizeKey);
        $rankKey = isset($filters['rank'], $byKey[$filters['rank']]) && ($byKey[$filters['rank']]['rank'] ?? true)
            ? (string) $filters['rank'] : $first;
        $trendKey = isset($filters['trend'], $trends[$filters['trend']]) ? (string) $filters['trend'] : (string) array_key_first($trends);
        $keep = ['rank' => $rankKey !== $first ? $rankKey : null, 'trend' => $trendKey !== array_key_first($trends) ? $trendKey : null];
        $keepBy = $scope->partition !== null ? ['by' => $scope->partition] : [];

        $nouns = AreaTree::NOUNS[$scope->level ?? 'platform'] ?? ['area', 'areas'];
        $parentNode = (array) $scope->tree->node($scope->parentId);
        $parentArea = $areaOf($scope->parentId);
        $figure = static fn (array $metric, ?array $area): array => $area === null ? [null, 'none'] : ($metric['get'])($area);

        // Every area's figures, once.
        $rows = [];
        foreach ($scope->areas as $node) {
            $area = $areaOf($node['id']);
            if ($include !== null && !$scope->isSelected($node['id']) && !$include($area)) {
                continue; // nobody lives there (e.g. offices only): nothing to compare
            }
            $cells = [];
            foreach ($metrics as $metric) {
                $cells[$metric['key']] = $figure($metric, $area);
            }
            $rows[] = ['node' => $node, 'area' => $area, 'cells' => $cells, 'selected' => $scope->isSelected($node['id'])];
        }
        $parentCells = [];
        foreach ($metrics as $metric) {
            $parentCells[$metric['key']] = $figure($metric, $parentArea);
        }

        $drill = static function (array $node) use ($scope, $keep): ?array {
            // An area drills down when it has areas below it; a ward or locality filters to itself.
            return $scope->query($node['id'], $keep);
        };

        // Ranked bars: the chosen measure, largest first, hidden figures last.
        $ranked = $rows;
        usort($ranked, static function (array $a, array $b) use ($rankKey): int {
            $va = $a['cells'][$rankKey][0];
            $vb = $b['cells'][$rankKey][0];

            return [$va === null ? 1 : 0, -(float) $va, $a['node']['label']] <=> [$vb === null ? 1 : 0, -(float) $vb, $b['node']['label']];
        });
        // Areas whose figure is not shown stay in the tables; the bars rank only what can be shown.
        $notShown = count(array_filter($ranked, static fn (array $r): bool => $r['cells'][$rankKey][0] === null));
        $ranked = array_slice(
            array_values(array_filter($ranked, static fn (array $r): bool => $r['cells'][$rankKey][0] !== null)),
            0,
            self::RANK_BARS
        );
        $emphasis = null;
        foreach ($ranked as $i => $row) {
            if ($row['selected']) {
                $emphasis = $i;
            }
        }

        // The largest areas (by the size measure) carry the trend lines.
        $sized = array_values(array_filter(
            $rows,
            static fn (array $r): bool => $r['cells'][$sizeKey][0] !== null && (float) $r['cells'][$sizeKey][0] > 0
        ));
        usort($sized, static fn (array $a, array $b): int => [(float) $b['cells'][$sizeKey][0],
            $a['node']['label']] <=> [(float) $a['cells'][$sizeKey][0], $b['node']['label']]);
        $series = [];
        foreach (array_slice($sized, 0, self::TREND_AREAS) as $row) {
            $values = [];
            $reasons = [];
            foreach ($quarters as $quarter) {
                [$value, $reason] = $row['area'] === null ? [null, 'none'] : ($trends[$trendKey]['get'])($row['area'], $quarter['key']);
                $values[] = $value;
                $reasons[] = $reason;
            }
            $series[] = ['name' => $row['node']['label'], 'values' => $values, 'reasons' => $reasons];
        }

        // The export: every area's measures, then the area above for reference.
        $section = 'By ' . $nouns[0] . ($scope->mode === 'siblings' ? ' (' . $parentNode['label'] . ')' : '');
        foreach (array_merge($rows, [['node' => $parentNode, 'cells' => $parentCells]]) as $row) {
            foreach ($metrics as $metric) {
                [$value, $reason] = $row['cells'][$metric['key']];
                $x->add($section, (string) $row['node']['label'], self::measure($metric), $value, self::decimals($metric), '', $reason);
            }
        }
        foreach ($series as $line) {
            foreach ($quarters as $i => $quarter) {
                $x->add('Trend: ' . $trends[$trendKey]['label'], $line['name'], $quarter['label'], $line['values'][$i], 0, '', $line['reasons'][$i]);
            }
        }

        $compare = array_values(array_filter($metrics, static fn (array $m): bool => $m['compare'] ?? true));

        return [
            'mode' => $scope->mode,
            'level' => $scope->level,
            'noun' => $nouns,
            'title' => $scope->mode === 'none' ? 'By location' : 'By ' . $nouns[0],
            'parent' => ['label' => (string) ($parentNode['label'] ?? ''), 'level' => (string) ($parentNode['level'] ?? 'platform'),
                'query' => $scope->query($scope->parentId, $keep)],
            'partitions' => array_map(static fn (string $p): array => [
                'key' => $p,
                'label' => $p === 'ward' ? 'Wards' : 'Localities',
                'query' => $scope->query($scope->node['id'], $keep + ['by' => $p]),
                'current' => $p === $scope->partition,
            ], count($scope->partitions) > 1 ? $scope->partitions : []),
            'metrics' => array_map(static fn (array $m): array => array_diff_key($m, ['get' => true]), $metrics),
            'rank' => [
                'key' => $rankKey,
                'label' => (string) $byKey[$rankKey]['long'],
                'format' => (string) $byKey[$rankKey]['format'],
                'options' => array_map(static fn (array $m): array => [
                    'key' => $m['key'],
                    'label' => $m['label'],
                    'query' => $scope->query($scope->node['id'], ['rank' => $m['key'] === $first ? null : $m['key'],
                        'trend' => $keep['trend']] + $keepBy),
                    'current' => $m['key'] === $rankKey,
                ], $rankable),
                'rows' => array_map(static fn (array $r): array => ['label' => $r['node']['label'], 'value' => $r['cells'][$rankKey][0]], $ranked),
                'emphasis' => $emphasis,
                'parent' => $parentCells[$rankKey],
                'more' => max(0, count($rows) - $notShown - self::RANK_BARS),
                'not_shown' => $notShown,
            ],
            'compare' => [
                'columns' => array_map(static fn (array $m): array => array_diff_key($m, ['get' => true]), $compare),
                'parent' => ['label' => (string) ($parentNode['label'] ?? ''), 'cells' => array_intersect_key(
                    $parentCells,
                    array_column($compare, null, 'key')
                )],
                'rows' => array_map(static function (array $r) use ($compare, $parentCells, $drill): array {
                    $cells = [];
                    foreach ($compare as $m) {
                        [$value, $reason] = $r['cells'][$m['key']];
                        $parent = $parentCells[$m['key']][0];
                        $cells[$m['key']] = [
                            'value' => $value,
                            'reason' => $reason,
                            'delta' => $value !== null && $parent !== null && ($m['delta'] ?? true)
                                ? round((float) $value - (float) $parent, 1) : null,
                        ];
                    }

                    return ['label' => $r['node']['label'], 'query' => $drill($r['node']), 'selected' => $r['selected'], 'cells' => $cells];
                }, $rows),
            ],
            'heat' => [
                'columns' => array_map(static fn (array $m): array => self::column($m), array_values(array_filter(
                    $metrics,
                    static fn (array $m): bool => $m['heat'] ?? true
                ))),
                'rows' => array_map(static function (array $r) use ($metrics, $drill): array {
                    $cells = [];
                    $notes = [];
                    foreach ($metrics as $m) {
                        [$value, $reason] = $r['cells'][$m['key']];
                        $cells[$m['key']] = $value;
                        if ($value === null && $reason !== null && $reason !== 'primary') {
                            $notes[$m['key']] = $reason;
                        }
                    }

                    return ['label' => $r['node']['label'], 'query' => $drill($r['node']), 'selected' => $r['selected'], 'cells' => $cells,
                        'notes' => $notes];
                }, $rows),
            ],
            'trend' => [
                'key' => $trendKey,
                'label' => $trends[$trendKey]['label'] ?? '',
                'options' => count($trends) > 1 ? array_map(static fn (string $k, array $t): array => [
                    'key' => $k,
                    'label' => $t['label'],
                    'query' => $scope->query($scope->node['id'], ['rank' => $keep['rank'],
                        'trend' => $k === array_key_first($trends) ? null : $k] + $keepBy),
                    'current' => $k === $trendKey,
                ], array_keys($trends), $trends) : [],
                'labels' => array_column($quarters, 'label'),
                'tips' => array_column($quarters, 'tip'),
                'series' => $series,
            ],
            'count' => count($rows),
        ];
    }

    /**
     * A heat-table column for a measure.
     *
     * @param array<string, mixed> $m
     * @return array<string, mixed>
     */
    public static function column(array $m): array
    {
        $column = ['key' => $m['key'], 'label' => $m['label']];
        match ($m['format']) {
            'percent' => $column += ['format' => 'percent', 'decimals' => 0],
            'months' => $column += ['suffix' => ' mo', 'decimals' => 1],
            'decimal' => $column += ['decimals' => 1],
            default => null,
        };

        return $column;
    }

    /**
     * @param array<string, mixed> $m
     */
    public static function decimals(array $m): int
    {
        return match ($m['format']) {
            'percent', 'months', 'decimal' => 1,
            default => 0,
        };
    }

    /**
     * The export's measure name, with the unit the value is in ("Occupancy (%)", "Mean tenure (months)").
     *
     * @param array<string, mixed> $m
     */
    public static function measure(array $m): string
    {
        return (string) $m['long'] . match ($m['format']) {
            'percent' => ' (%)',
            'months' => ' (months)',
            default => '',
        };
    }

    /**
     * The quarters of the twelve months ending with $date's month, as the snapshot stores them ('YYYY-Qn'), with
     * a tip saying when a quarter is only partly inside the window.
     *
     * @return list<array{key: string, label: string, tip: string}>
     */
    public static function quarters(string $date): array
    {
        $months = [];
        $first = (new \DateTimeImmutable(substr($date, 0, 7) . '-01'))->modify('-11 months');
        for ($i = 0; $i < 12; $i++) {
            $months[] = $first->modify('+' . $i . ' months')->format('Y-m');
        }
        $quarters = [];
        foreach ($months as $month) {
            $quarters[AnalyticsRefreshService::quarterOf($month)][] = $month;
        }
        $out = [];
        foreach ($quarters as $key => $in) {
            $label = 'Q' . substr($key, -1) . ' ' . substr($key, 0, 4);
            $out[] = ['key' => $key, 'label' => $label, 'tip' => $label . (count($in) < 3 ? ' (' . count($in) . ' of 3 months)' : '')];
        }

        return $out;
    }
}
