<?php

declare(strict_types=1);

namespace App\Services\Dashboards;

use App\Core\Chart;

/**
 * The platform's pulse on the administrator's dashboard: institutional checks on every day of the
 * last 26 whole weeks (Monday to Sunday, the latest week ending yesterday), drawn as a calendar
 * heatmap, and the takeaway its title and subtitle state.
 *
 * The takeaway speaks only about the days the calendar draws (never a wider or narrower window than
 * the one plotted): whether checks came in every day, and the weekday rhythm the calendar's rows show.
 * Pure: the counts come from AdminAnalyticsRepository::checksPerDay() through AdminDashboardService.
 */
final class AdminCheckPulse
{
    /** Weeks the calendar draws. */
    public const WEEKS = 26;

    /**
     * The calendar's first and last day for a calendar ending on $end: the Monday that starts the
     * earliest of WEEKS whole weeks, and $end itself.
     *
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}
     */
    public static function window(\DateTimeImmutable $end, int $weeks = self::WEEKS): array
    {
        $end = $end->setTime(0, 0);
        $monday = $end->modify('-' . ((int) $end->format('N') - 1) . ' days');

        return [$monday->modify('-' . (max(1, $weeks) - 1) . ' weeks'), $end];
    }

    /**
     * Every day of [from, to] with its count (a day with no checks is 0), and what the days say.
     *
     * - title: the takeaway. "A check every day for 26 weeks" when no day was empty; "A check every
     *   day since 3 Jul" when the only empty days came before the first check; otherwise the empty
     *   days are the news: "No checks on 19 of 179 days" (or "Checks on 40 of 179 days" when most were).
     * - weekday / weekend: the average per weekday and per weekend day over the days drawn (null when
     *   the window has none of that kind), which the subtitle states as the calendar's rhythm.
     *
     * @param array<string, int> $counts 'Y-m-d' => checks (days outside [from, to] are ignored)
     * @return array{daily: array<string, int>, from: string, to: string, weeks: int, total: int, days: int,
     *     none: int, since: string|null, weekday: float|null, weekend: float|null, title: string, rhythm: string}
     */
    public static function summarise(array $counts, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $daily = [];
        $sums = ['weekday' => 0, 'weekend' => 0];
        $days = ['weekday' => 0, 'weekend' => 0];
        $none = 0;
        $since = null;
        $noneSince = 0;
        for ($d = $from->setTime(0, 0); $d <= $to; $d = $d->modify('+1 day')) {
            $key = $d->format('Y-m-d');
            $n = max(0, (int) ($counts[$key] ?? 0));
            $daily[$key] = $n;
            $kind = (int) $d->format('N') >= 6 ? 'weekend' : 'weekday';
            $sums[$kind] += $n;
            $days[$kind]++;
            if ($n === 0) {
                $none++;
                if ($since !== null) {
                    $noneSince++;
                }
            } elseif ($since === null) {
                $since = $key;
            }
        }
        $total = array_sum($daily);
        $count = count($daily);
        $weeks = (int) ceil($count / 7);
        $average = static fn (string $kind): ?float => $days[$kind] > 0 ? $sums[$kind] / $days[$kind] : null;
        $weekday = $average('weekday');
        $weekend = $average('weekend');

        $title = match (true) {
            $total === 0 => 'Checks every day',
            $none === 0 => 'A check every day for ' . $weeks . ' ' . ($weeks === 1 ? 'week' : 'weeks'),
            $noneSince === 0 && $since !== null => 'A check every day since ' . (new \DateTimeImmutable($since))->format('j M'),
            $none * 2 <= $count => 'No checks on ' . Chart::number($none) . ' of ' . Chart::number($count) . ' days',
            default => 'Checks on ' . Chart::number($count - $none) . ' of ' . Chart::number($count) . ' days',
        };

        return [
            'daily' => $daily,
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
            'weeks' => $weeks,
            'total' => $total,
            'days' => $count,
            'none' => $none,
            'since' => $since,
            'weekday' => $weekday,
            'weekend' => $weekend,
            'title' => $title,
            'rhythm' => $total === 0 || $weekday === null || $weekend === null ? '' : self::rhythm($weekday, $weekend),
        ];
    }

    /**
     * The weekly rhythm in words: "weekdays average 17 checks, weekend days 6".
     */
    private static function rhythm(float $weekday, float $weekend): string
    {
        $say = static fn (float $v): string => Chart::number($v, $v < 10 && abs($v - round($v)) >= 0.05 ? 1 : 0);

        return 'weekdays average ' . $say($weekday) . ' ' . (abs($weekday - 1) < 0.05 ? 'check' : 'checks')
            . ', weekend days ' . $say($weekend);
    }
}
