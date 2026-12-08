<?php

declare(strict_types=1);

namespace App\Services\Analytics;

/**
 * One day's analytics snapshot cells, read through SuppressionPolicy (TC46) and the coordinated suppression the
 * analytics-refresh job stored with each cell (AreaSuppression; TC54, TC55). Every getter returns a figure
 * already suppressed (null = not shown) and counts each suppressed cell, so the audit entry can say how many
 * cells a view hid without saying what they held (TC49).
 *
 * After a getter returns null, why() says which kind of null it was:
 *  - 'primary':   fewer than 5 people or households behind it ("Fewer than 5");
 *  - 'secondary': hidden so that a smaller group cannot be worked out from the totals around it;
 *  - 'missing':   not computable (e.g. the stability index of an area with too little data);
 *  - 'none':      nothing to measure (a rate over nobody).
 */
final class SnapshotSet
{
    /** @var array<string, array{level: string, key: string, label: string, parent: string}> */
    private array $areas = [];

    /** @var array<string, array{0: float, 1: int, 2: int}> "level|key|metric|dim" → [value, n, suppression state] */
    private array $cells = [];

    private int $suppressed = 0;

    private ?string $reason = null;

    /**
     * @param list<array{metric: string, area_level: string, area_key: string, area_label: string, parent_key: string,
     *     dimension: string, value: float, n: int, suppressed?: int}> $rows
     */
    public function __construct(array $rows, public readonly ?string $date = null, public readonly ?string $computedAt = null)
    {
        foreach ($rows as $r) {
            if (str_starts_with($r['metric'], '_')) {
                continue; // bookkeeping rows (the snapshot's format marker)
            }
            $area = $r['area_level'] . '|' . $r['area_key'];
            $this->areas[$area] ??= ['level' => $r['area_level'], 'key' => $r['area_key'], 'label' => $r['area_label'], 'parent' => $r['parent_key']];
            $this->cells[$area . '|' . $r['metric'] . '|' . $r['dimension']] = [$r['value'], $r['n'], (int) ($r['suppressed'] ?? 0)];
        }
    }

    public function isEmpty(): bool
    {
        return $this->cells === [];
    }

    /**
     * Every area of the snapshot (for the location tree).
     *
     * @return list<array{level: string, key: string, label: string, parent: string}>
     */
    public function allAreas(): array
    {
        return array_values($this->areas);
    }

    /**
     * Areas of one level (optionally under one parent key), largest by $sortMetric first.
     *
     * @return list<array{level: string, key: string, label: string, parent: string}>
     */
    public function areas(string $level, ?string $parent = null, string $sortMetric = 'properties'): array
    {
        $out = array_values(array_filter(
            $this->areas,
            static fn (array $a): bool => $a['level'] === $level && ($parent === null || $a['parent'] === $parent),
        ));
        usort($out, fn (array $a, array $b): int => [$this->raw($b, $sortMetric)[0], $a['label']] <=> [$this->raw($a, $sortMetric)[0], $b['label']]);

        return $out;
    }

    /**
     * @return array{level: string, key: string, label: string, parent: string}|null
     */
    public function area(string $level, string $key): ?array
    {
        return $this->areas[$level . '|' . $key] ?? null;
    }

    /**
     * The area of a location-tree node id ("level|key"), or null when the snapshot has no row for it.
     *
     * @return array{level: string, key: string, label: string, parent: string}|null
     */
    public function areaOf(string $id): ?array
    {
        if ($id === AreaTree::ROOT) {
            return $this->areas[$id] ?? null;
        }

        return $this->areas[$id] ?? null;
    }

    /**
     * The exact cell, unsuppressed: for the service's own arithmetic only (never returned to a view).
     *
     * @param array{level: string, key: string} $area
     * @return array{0: float, 1: int}
     */
    public function raw(array $area, string $metric, string $dimension = ''): array
    {
        $cell = $this->cells[$area['level'] . '|' . $area['key'] . '|' . $metric . '|' . $dimension] ?? [0.0, 0, 0];

        return [$cell[0], $cell[1]];
    }

    /**
     * The stored suppression decision of a cell (AreaSuppression::SHOWN, PRIMARY or SECONDARY), with the
     * per-cell rule applied too, so a snapshot without stored decisions is still safe cell by cell.
     *
     * @param array{level: string, key: string} $area
     */
    public function state(array $area, string $metric, string $dimension = ''): int
    {
        $cell = $this->cells[$area['level'] . '|' . $area['key'] . '|' . $metric . '|' . $dimension] ?? [0.0, 0, 0];
        if (SuppressionPolicy::suppressed($cell[1]) || $cell[2] === AreaSuppression::PRIMARY) {
            return AreaSuppression::PRIMARY;
        }

        return $cell[2] === AreaSuppression::SECONDARY ? AreaSuppression::SECONDARY : AreaSuppression::SHOWN;
    }

    /**
     * Why the last getter returned null ('primary', 'secondary', 'missing', 'none'), or null when it returned a figure.
     */
    public function why(): ?string
    {
        return $this->reason;
    }

    /**
     * A count or measure, suppressed below k and wherever the coordinated suppression hid it.
     *
     * @param array{level: string, key: string} $area
     */
    public function value(array $area, string $metric, string $dimension = ''): int|float|null
    {
        $this->reason = null;
        $state = $this->state($area, $metric, $dimension);
        if ($state !== AreaSuppression::SHOWN) {
            return $this->hide($state);
        }

        return self::tidy($this->raw($area, $metric, $dimension)[0]);
    }

    /**
     * A figure that exists only where it could be computed (e.g. the stability index): null when the cell is
     * absent ("Not enough data", not a suppression), otherwise suppressed like value(). The stability index also
     * follows its area's household count: where the households are hidden, so is the index.
     *
     * @param array{level: string, key: string} $area
     */
    public function optional(array $area, string $metric, string $dimension = '', ?string $follows = null): int|float|null
    {
        $this->reason = null;
        if (!isset($this->cells[$area['level'] . '|' . $area['key'] . '|' . $metric . '|' . $dimension])) {
            $this->reason = 'missing';

            return null;
        }
        if ($follows !== null && ($state = $this->state($area, $follows)) !== AreaSuppression::SHOWN) {
            return $this->hide($state);
        }

        return $this->value($area, $metric, $dimension);
    }

    /**
     * A share in percent of two stored counts (numerator, denominator and, for a rate about people or households,
     * the complement), or null when any of them is hidden or the rate could reveal a small group.
     *
     * @param array{level: string, key: string} $area
     */
    public function share(array $area, string $numerator, string $denominator, ?string $complement = null, string $dimension = ''): ?float
    {
        $this->reason = null;
        $num = $this->raw($area, $numerator, $dimension)[0];
        $den = $this->raw($area, $denominator)[0];
        if ($den <= 0) {
            $this->reason = 'none';

            return null;
        }
        $states = [$this->state($area, $numerator, $dimension), $this->state($area, $denominator)];
        if ($complement !== null) {
            $states[] = $this->state($area, $complement);
        }
        if (in_array(AreaSuppression::PRIMARY, $states, true)) {
            return $this->hide(AreaSuppression::PRIMARY);
        }
        if (in_array(AreaSuppression::SECONDARY, $states, true)) {
            return $this->hide(AreaSuppression::SECONDARY);
        }
        $rate = SuppressionPolicy::rate($num, $den, $complement !== null);
        if ($rate === null) {
            return $this->hide(AreaSuppression::PRIMARY);
        }

        return $rate;
    }

    /**
     * A rate in percent from two cells of the area (the per-cell rule only; kept for live comparisons).
     *
     * @param array{level: string, key: string} $area
     */
    public function rate(array $area, string $numerator, string $denominator, bool $complement = true): ?float
    {
        $this->reason = null;
        $num = $this->raw($area, $numerator)[0];
        $den = $this->raw($area, $denominator)[0];
        if ($den <= 0) {
            $this->reason = 'none';

            return null;
        }
        $rate = SuppressionPolicy::rate($num, $den, $complement);
        if ($rate === null) {
            return $this->hide(AreaSuppression::PRIMARY);
        }

        return $rate;
    }

    /**
     * A rate in percent from two figures the caller derived, suppressed by the per-cell rule.
     */
    public function rateOf(int|float $numerator, int|float $denominator, bool $complement = true): ?float
    {
        $this->reason = null;
        if ($denominator <= 0) {
            $this->reason = 'none';

            return null;
        }
        $rate = SuppressionPolicy::rate($numerator, $denominator, $complement);
        if ($rate === null) {
            return $this->hide(AreaSuppression::PRIMARY);
        }

        return $rate;
    }

    /**
     * Count one suppressed cell the caller decided on (e.g. a ratio withheld).
     */
    public function countSuppressed(int $cells = 1): void
    {
        $this->suppressed += $cells;
    }

    /**
     * A distribution over $dimensions (keys) with primary, secondary and the stored coordinated suppression. With
     * $totalMetric, the total is shown only where that cell is (a hidden household count never reappears as the
     * sum of a chart).
     *
     * @param array{level: string, key: string} $area
     * @param list<string> $dimensions
     * @return array{cells: array<string, int|float|null>, total: int|null, reasons: array<string, string>}
     */
    public function distribution(array $area, string $metric, array $dimensions, ?string $totalMetric = null): array
    {
        $cells = [];
        $pre = [];
        foreach ($dimensions as $dimension) {
            [$value, $n] = $this->raw($area, $metric, $dimension);
            $cells[$dimension] = [self::tidy($value), $n];
            $state = $this->state($area, $metric, $dimension);
            if ($state !== AreaSuppression::SHOWN && $n > 0) {
                $pre[$dimension] = $state;
            }
        }
        $out = SuppressionPolicy::distribution($cells, array_keys($pre));
        $reasons = [];
        foreach ($out['cells'] as $dimension => $value) {
            if ($value === null) {
                $reasons[$dimension] = ($pre[$dimension] ?? AreaSuppression::PRIMARY) === AreaSuppression::SECONDARY
                    || (!SuppressionPolicy::suppressed($cells[$dimension][1]) && $cells[$dimension][1] > 0 && $out['total'] !== null)
                    ? 'secondary' : 'primary';
            }
        }
        $this->suppressed += $out['suppressed'];
        $total = $out['total'];
        if ($total !== null && $totalMetric !== null && $this->state($area, $totalMetric) !== AreaSuppression::SHOWN) {
            $total = null;
        }

        return ['cells' => $out['cells'], 'total' => $total, 'reasons' => $reasons];
    }

    /**
     * A mean per unit (e.g. residents per household): shown only when the denominator is at least k and neither
     * count is hidden.
     *
     * @param array{level: string, key: string} $area
     */
    public function mean(array $area, string $numerator, string $denominator, int $decimals = 1): ?float
    {
        $this->reason = null;
        $den = $this->raw($area, $denominator)[0];
        if ($den <= 0) {
            $this->reason = 'none';

            return null;
        }
        $states = [$this->state($area, $numerator), $this->state($area, $denominator)];
        if ($den < SuppressionPolicy::K || in_array(AreaSuppression::PRIMARY, $states, true)) {
            return $this->hide(AreaSuppression::PRIMARY);
        }
        if (in_array(AreaSuppression::SECONDARY, $states, true)) {
            return $this->hide(AreaSuppression::SECONDARY);
        }

        return round($this->raw($area, $numerator)[0] / $den, $decimals);
    }

    /**
     * How many cells this view has suppressed so far.
     */
    public function suppressedCount(): int
    {
        return $this->suppressed;
    }

    private function hide(int $state): null
    {
        $this->suppressed++;
        $this->reason = $state === AreaSuppression::SECONDARY ? 'secondary' : 'primary';

        return null;
    }

    private static function tidy(float $value): int|float
    {
        return abs($value - round($value)) < 0.00001 ? (int) round($value) : round($value, 2);
    }
}
