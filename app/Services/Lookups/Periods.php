<?php

declare(strict_types=1);

namespace App\Services\Lookups;

use DateTimeImmutable;

/**
 * Date arithmetic for the lookup histories (new-upgrade/LOOKUPS-PLAN.md): when a tenancy really ended, how long a
 * residence lasted, let and vacant periods of a space, months let and tenancies started per year. Pure: every
 * method takes "today" as an argument, so the results are testable (tests/Unit/Lookups/PeriodsTest.php).
 *
 * Dates are 'Y-m-d' strings. An open period has a null end ("now").
 */
final class Periods
{
    /** Statuses of a tenancy someone still lives under. */
    public const LIVING = ['active', 'disputed'];

    /**
     * The day a confirmed tenancy ended, or null while it is still lived in (active or disputed, started, and not
     * past a fixed end date). The move-out date wins, then the agreed end date, then the day it was ended.
     *
     * @param array<string, mixed> $tenancy start_date, end_date, moved_out_on, ended_on?, status
     */
    public static function endOf(array $tenancy, string $today): ?string
    {
        $status = (string) $tenancy['status'];
        $end = self::date($tenancy['moved_out_on'] ?? null) ?? self::date($tenancy['end_date'] ?? null);
        if (in_array($status, self::LIVING, true)) {
            return $end !== null && $end < $today ? $end : null;
        }
        if ($status === 'upcoming') {
            return $end;
        }

        return $end ?? self::date($tenancy['ended_on'] ?? null) ?? self::date($tenancy['start_date'] ?? null);
    }

    /**
     * 'current' (lived in today), 'upcoming' (starts later) or 'past'.
     *
     * @param array<string, mixed> $tenancy
     */
    public static function stateOf(array $tenancy, string $today): string
    {
        if ((string) $tenancy['status'] === 'upcoming' || (string) $tenancy['start_date'] > $today) {
            return 'upcoming';
        }

        return self::endOf($tenancy, $today) === null ? 'current' : 'past';
    }

    /**
     * Whole months from $from to $to (or today), never negative.
     */
    public static function months(string $from, ?string $to, string $today): int
    {
        $start = new DateTimeImmutable(substr($from, 0, 10));
        $end = new DateTimeImmutable(substr($to ?? $today, 0, 10));
        if ($end <= $start) {
            return 0;
        }
        $diff = $start->diff($end);

        return $diff->y * 12 + $diff->m;
    }

    /**
     * A duration in words: "2 years 3 months", "5 months", "Under a month".
     */
    public static function words(int $months): string
    {
        if ($months < 1) {
            return 'Under a month';
        }
        $years = intdiv($months, 12);
        $rest = $months % 12;
        $parts = [];
        if ($years > 0) {
            $parts[] = $years . ($years === 1 ? ' year' : ' years');
        }
        if ($rest > 0) {
            $parts[] = $rest . ($rest === 1 ? ' month' : ' months');
        }

        return implode(' ', $parts);
    }

    /**
     * Merge overlapping or touching periods into disjoint ones, oldest first. An open end (null) runs to today.
     *
     * @param list<array{0: string, 1: string|null}> $periods
     * @return list<array{0: string, 1: string|null}>
     */
    public static function merge(array $periods): array
    {
        usort($periods, static fn (array $a, array $b): int => strcmp($a[0], $b[0]));
        $out = [];
        foreach ($periods as [$from, $to]) {
            $last = count($out) - 1;
            if ($last >= 0) {
                $lastTo = $out[$last][1];
                if ($lastTo === null) {
                    continue;
                }
                if ($from <= self::nextDay($lastTo)) {
                    $out[$last][1] = $to === null ? null : max($lastTo, $to);
                    continue;
                }
            }
            $out[] = [$from, $to];
        }

        return $out;
    }

    /**
     * Let and vacant periods of one space (a property or a unit) from $since to today, oldest first. A space is
     * vacant between lettings and from $since to its first letting; an open letting runs to today.
     *
     * @param list<array{0: string, 1: string|null}> $lettings
     * @return list<array{state: string, from: string, to: string|null, months: int}>
     */
    public static function letAndVacant(array $lettings, string $since, string $today): array
    {
        $out = [];
        $cursor = $since;
        foreach (self::merge(array_values(array_filter($lettings, static fn (array $p): bool => $p[0] <= $today))) as [$from, $to]) {
            if ($from > $cursor) {
                $out[] = ['state' => 'vacant', 'from' => $cursor, 'to' => self::previousDay($from), 'months' => self::months($cursor, $from, $today)];
            }
            $start = max($from, $since);
            $out[] = ['state' => 'let', 'from' => $start, 'to' => $to, 'months' => self::months($start, $to, $today)];
            if ($to === null) {
                return $out;
            }
            $cursor = max($cursor, self::nextDay($to));
        }
        if ($cursor <= $today) {
            $out[] = ['state' => 'vacant', 'from' => $cursor, 'to' => null, 'months' => self::months($cursor, null, $today)];
        }

        return $out;
    }

    /**
     * Calendar months of each year in which the space was let on at least one day.
     *
     * @param list<array{0: string, 1: string|null}> $lettings
     * @param list<int> $years
     * @return array<int, int> year => months (0–12)
     */
    public static function monthsLetPerYear(array $lettings, array $years, string $today): array
    {
        $out = array_fill_keys($years, 0);
        foreach ($years as $year) {
            for ($m = 1; $m <= 12; $m++) {
                $first = sprintf('%04d-%02d-01', $year, $m);
                if ($first > $today) {
                    break;
                }
                $last = (new DateTimeImmutable($first))->modify('last day of this month')->format('Y-m-d');
                foreach ($lettings as [$from, $to]) {
                    if ($from <= $last && ($to ?? $today) >= $first) {
                        $out[$year]++;
                        break;
                    }
                }
            }
        }

        return $out;
    }

    /**
     * The years from the earliest date (or $minYear) to this year, oldest first, at most $max of them (the latest).
     *
     * @return list<int>
     */
    public static function years(?string $earliest, string $today, int $max = 6): array
    {
        $now = (int) substr($today, 0, 4);
        $first = $earliest === null ? $now : (int) substr($earliest, 0, 4);
        $first = max($first, $now - $max + 1);

        return range(min($first, $now), $now);
    }

    private static function date(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : substr((string) $value, 0, 10);
    }

    private static function nextDay(string $date): string
    {
        return (new DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
    }

    private static function previousDay(string $date): string
    {
        return (new DateTimeImmutable($date))->modify('-1 day')->format('Y-m-d');
    }
}
