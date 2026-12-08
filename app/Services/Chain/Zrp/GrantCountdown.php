<?php

declare(strict_types=1);

namespace App\Services\Chain\Zrp;

/**
 * One grant's countdown to its on-chain expiry, for the grant monitor's ring (prompt feature 9). Pure: the view draws
 * the server's ring from it, and public/assets/js/chain/zrp-monitor.js ticks it down with the same arithmetic from
 * the data attributes it carries (start, end and the server's "now" at render).
 *
 * The ring is the part of the grant's own window still open: from the decision (the block that approved it) to the
 * expiry the contract holds (the latest extension included). A grant the contract no longer confirms is "lapsed"
 * whatever its clock says: revoked, expired, or suspended with its officer.
 */
final class GrantCountdown
{
    /** A grant ending within 72 hours carries the warning status (as the grants page's meter does). */
    public const SOON_SECONDS = 72 * 3600;

    /**
     * @param int|null $start unix seconds the window opened (the decision), or null
     * @param int|null $end unix seconds of the expiry, or null
     * @param bool $live whether the contract confirms the grant now (isAccessActive, read live)
     * @return array{start: int|null, end: int|null, now: int, remaining: int, total: int, fraction: float, dash: float,
     *     text: string, unit: string, words: string, tone: string, soon: bool}
     */
    public static function of(?int $start, ?int $end, int $now, bool $live): array
    {
        $end = $end !== null && $end > 0 ? $end : null;
        $start = $start !== null && $start > 0 ? $start : null;
        $remaining = $end === null ? 0 : max(0, $end - $now);
        $total = $end === null ? 1 : max(1, $end - ($start !== null && $start < $end ? $start : $now));
        $open = $live && $remaining > 0;
        $fraction = $open ? min(1.0, max(0.0, $remaining / $total)) : 0.0;
        [$text, $unit] = $open ? self::short($remaining) : ['Ended', ''];

        return [
            'start' => $start,
            'end' => $end,
            'now' => $now,
            'remaining' => $open ? $remaining : 0,
            'total' => $total,
            'fraction' => round($fraction, 4),
            // The arc is drawn with pathLength 100: its dash is the percentage still open.
            'dash' => round($fraction * 100, 2),
            'text' => $text,
            'unit' => $unit,
            'words' => $open ? self::words($remaining) . ' left' : 'no longer active on chain',
            'tone' => $open ? ($remaining <= self::SOON_SECONDS ? 'warning' : 'ink') : 'lapsed',
            'soon' => $open && $remaining <= self::SOON_SECONDS,
        ];
    }

    /**
     * The figure in the ring and the unit under it: "5d 4h" / "left", "3h 12m", "12m 30s".
     *
     * @return array{0: string, 1: string}
     */
    public static function short(int $seconds): array
    {
        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        return match (true) {
            $days > 0 => [$days . 'd ' . $hours . 'h', 'left'],
            $hours > 0 => [$hours . 'h ' . $minutes . 'm', 'left'],
            default => [$minutes . 'm ' . ($seconds % 60) . 's', 'left'],
        };
    }

    /**
     * The time left in words, for assistive technology: "5 days 4 hours", "3 hours 12 minutes", "12 minutes".
     */
    public static function words(int $seconds): string
    {
        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $part = static fn (int $n, string $unit): string => $n . ' ' . $unit . ($n === 1 ? '' : 's');

        return match (true) {
            $days > 0 => $part($days, 'day') . ($hours > 0 ? ' ' . $part($hours, 'hour') : ''),
            $hours > 0 => $part($hours, 'hour') . ($minutes > 0 ? ' ' . $part($minutes, 'minute') : ''),
            $minutes > 0 => $part($minutes, 'minute'),
            default => $part($seconds, 'second'),
        };
    }
}
