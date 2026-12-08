<?php

declare(strict_types=1);

namespace App\Services\Dashboards;

use DateTimeImmutable;

/**
 * The time left on one active investigative grant, for a meter: the remaining part of its
 * whole window (decision to expiry) and the words the views print ("5 days left", "14-day
 * window"). Pure formatting of a presented list row (InvestigativeAccessService::presentListRow):
 * it reads no data and changes nothing.
 *
 * The meter's value and limit are whole units, so what a screen reader hears ("36%, 5 of 14
 * days") matches what the page says: whole days, or whole hours once less than a day is left
 * (or the whole window is shorter than two days), never "5.7 of 14 days".
 */
final class ZrpGrantWindow
{
    private const DAY = 86400;
    private const HOUR = 3600;

    /**
     * @param array<string, mixed> $grant a presented list row with expires_at, decided_at, created_at, expiring_soon
     * @return array{value: int, max: int, unit: string, left_seconds: int, window_seconds: int, left_text: string,
     *     window_text: string, soon: bool}
     */
    public static function of(array $grant, DateTimeImmutable $now): array
    {
        $expires = new DateTimeImmutable((string) $grant['expires_at']);
        $start = new DateTimeImmutable((string) ($grant['decided_at'] ?? $grant['created_at']));
        $total = max(self::HOUR, $expires->getTimestamp() - $start->getTimestamp());
        $left = min($total, max(0, $expires->getTimestamp() - $now->getTimestamp()));

        $hours = $left < self::DAY || $total < 2 * self::DAY;
        $max = $hours ? max(1, (int) round($total / self::HOUR)) : max(1, (int) round($total / self::DAY));
        // Whole units counted down like the words (5.7 days left reads "5 days" and counts 5), and never 0
        // while any time is left (20 minutes left is 1 of 336 hours, not 0).
        $value = intdiv($left, $hours ? self::HOUR : self::DAY);
        $value = $left > 0 ? max(1, $value) : 0;
        $windowDays = (int) round($total / self::DAY);

        return [
            'value' => min($max, $value),
            'max' => $max,
            'unit' => $hours ? 'hours' : 'days',
            'left_seconds' => $left,
            'window_seconds' => $total,
            'left_text' => RelativeTime::span($left),
            'window_text' => $total < 2 * self::DAY
                ? max(1, (int) round($total / self::HOUR)) . '-hour window'
                : $windowDays . '-day window',
            'soon' => (bool) ($grant['expiring_soon'] ?? false),
        ];
    }
}
