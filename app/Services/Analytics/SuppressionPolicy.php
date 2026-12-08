<?php

declare(strict_types=1);

namespace App\Services\Analytics;

/**
 * Small-cell suppression for every analytics figure (plan §2 rule 2, k-anonymity with k = 5; TC46).
 *
 * The rules, applied on every read and every export, never only in a view:
 *  - PRIMARY: a cell derived from 1–4 people, households, tenancies or properties (its n) is not shown.
 *    It reads "Fewer than 5" and its value is null. A cell derived from nobody (n = 0) is a true zero and
 *    reveals no one, so it is shown as 0.
 *  - SECONDARY (distributions): when exactly one cell of a distribution is suppressed and the total is
 *    shown, the suppressed value could be worked out as total minus the rest, so the next-smallest
 *    non-zero cell is suppressed too. When the total itself is below k, every cell is hidden, zeros
 *    included ("0, 0, fewer than 5, 0" would say which group all of them are in).
 *  - RATES: a rate is shown only when its denominator is at least k and its numerator is 0 or at least k.
 *    For a rate about people or households ($complement), the complement (denominator − numerator) must
 *    also be 0 or at least k: "18 of 20 households hold a proof" would otherwise name the 2 that do not.
 *    A suppressed cell therefore never feeds a rate that could reveal it.
 *
 * Suppression works on n, not on the value: a mean tenure of 30 months over 3 tenancies is suppressed
 * because 3 tenancies are behind it.
 */
final class SuppressionPolicy
{
    /** The smallest group a figure may describe. */
    public const K = 5;

    /** What a suppressed cell says, everywhere (views and CSV exports alike). */
    public const LABEL = 'Fewer than 5';

    /** The short form for tight table cells and chart readouts. */
    public const SHORT = '<5';

    /** What a cell hidden only to protect another (secondary or coordinated suppression) says. */
    public const WITHHELD = 'Hidden to protect a smaller group';

    /** Its short form in tight table cells. */
    public const WITHHELD_SHORT = 'hidden';

    /** What a figure that could not be computed says. */
    public const MISSING = 'Not enough data';

    /**
     * Whether a cell derived from $n units must be hidden.
     */
    public static function suppressed(int $n): bool
    {
        return $n > 0 && $n < self::K;
    }

    /**
     * A single figure: its value, or null when it is suppressed.
     */
    public static function value(int|float $value, int $n): int|float|null
    {
        return self::suppressed($n) ? null : $value;
    }

    /**
     * A rate in percent (0–100, one decimal), or null when it could reveal a small group.
     */
    public static function rate(int|float $numerator, int|float $denominator, bool $complement = true): ?float
    {
        $num = (int) round($numerator);
        $den = (int) round($denominator);
        if ($den < self::K || self::suppressed($num) || ($complement && self::suppressed($den - $num))) {
            return null;
        }

        return round($num / $den * 100, 1);
    }

    /**
     * A distribution (e.g. households by size): each cell's value or null, with secondary suppression.
     * Cells are [value, n]; a plain integer is a count (its own n).
     *
     * @param array<string, int|array{0: int|float, 1: int}> $cells
     * @param list<string|int> $alreadyHidden  cells another rule already hid (the coordinated suppression across
     *     areas, AreaSuppression): they count as hidden before the secondary rule runs
     * @return array{cells: array<string, int|float|null>, total: int|null, suppressed: int}
     *     total: the sum of every cell's n, or null when it is itself below k
     */
    public static function distribution(array $cells, array $alreadyHidden = []): array
    {
        $values = [];
        $ns = [];
        foreach ($cells as $key => $cell) {
            [$value, $n] = is_array($cell) ? [$cell[0], (int) $cell[1]] : [$cell, (int) $cell];
            $values[$key] = $value;
            $ns[$key] = $n;
        }
        $total = array_sum($ns);
        $hidden = array_filter($ns, static fn (int $n): bool => self::suppressed($n));
        foreach ($alreadyHidden as $key) {
            if (($ns[$key] ?? 0) > 0) {
                $hidden[$key] = true;
            }
        }
        $totalShown = !self::suppressed($total);

        if (count($hidden) === 1 && $totalShown) {
            $candidates = array_filter($ns, static fn (int $n, string|int $key): bool => $n > 0 && !isset($hidden[$key]), ARRAY_FILTER_USE_BOTH);
            if ($candidates !== []) {
                asort($candidates);
                $hidden[(string) array_key_first($candidates)] = true;
            }
        }

        $out = [];
        foreach ($values as $key => $value) {
            // A total below k hides the whole distribution: zeros beside one hidden cell would say where everyone is.
            $out[$key] = isset($hidden[$key]) || !$totalShown ? null : $value;
        }

        return ['cells' => $out, 'total' => $totalShown ? $total : null, 'suppressed' => count($hidden)];
    }

    /**
     * How a figure reads in a table or a CSV cell: the formatted value, or "Fewer than 5".
     */
    public static function text(int|float|null $value, int $decimals = 0, string $suffix = '', ?string $reason = null): string
    {
        if ($value === null) {
            return match ($reason) {
                'secondary' => self::WITHHELD,
                'missing' => self::MISSING,
                'none' => 'None',
                default => self::LABEL,
            };
        }

        return number_format((float) $value, $decimals) . $suffix;
    }
}
