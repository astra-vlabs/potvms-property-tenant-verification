<?php

declare(strict_types=1);

namespace App\Services\Dashboards;

/**
 * Time buckets and period words for the report charts (pure; no database, no I/O).
 *
 * Aggregates come out of the repositories as per-day counts over a bounded, half-open range;
 * this class decides which unit a chart is drawn in, lists the ordered buckets with their axis
 * labels and folds the daily counts into them. Days with no activity become explicit zeros, so a
 * quiet day is a dip in the line, not a gap.
 *
 * Honest periods (the same rules as the dashboards, so a report and a dashboard never disagree):
 * - The presets are whole days ending yesterday ("Last 30 days" = the 30 days up to yesterday).
 *   Today, which is still running, is only included when the reader asks for it.
 * - Buckets longer than a day are windows of equal length (7 or 28 days) that END on the range's
 *   last day, so the latest bar or point always covers a whole week. A remainder at the start that
 *   is shorter than one window is left out of the chart (the subtitle says "whole weeks only"),
 *   so no bucket stands for fewer days than its neighbours. Seven-day windows hold one of each
 *   weekday, so a quiet weekend never makes one bucket look smaller than another.
 * - A range that includes today is compared with the previous period cut at the same clock time.
 *
 * Ranges are the arrays ReportService::dateRange() returns: from / to as Y-m-d (inclusive),
 * start / end as 'Y-m-d H:i:s' (half-open) and days.
 */
final class ReportPeriods
{
    public const DAY = 'day';
    public const WEEK = 'week';
    public const FOUR_WEEKS = 'four_weeks';

    /** Preset ranges offered above every dated report (days => label), each ending yesterday. */
    public const PRESETS = [7 => 'Last 7 days', 30 => 'Last 30 days', 90 => 'Last 90 days', 365 => 'Last 12 months'];

    /**
     * The unit a series is drawn in. Dense series (checks, audit events: many a day) stay daily up
     * to about a quarter; sparse series (certificates, requests: a few a week) go to 7-day windows
     * past two weeks and to 4-week windows past six months, so a line is not a comb of zeros and ones.
     */
    public static function unit(int $days, bool $sparse = false): string
    {
        if ($sparse) {
            return $days <= 14 ? self::DAY : ($days <= 186 ? self::WEEK : self::FOUR_WEEKS);
        }

        return $days <= 92 ? self::DAY : self::WEEK;
    }

    /**
     * Days in one bucket of the unit.
     */
    public static function length(string $unit): int
    {
        return match ($unit) {
            self::WEEK => 7,
            self::FOUR_WEEKS => 28,
            default => 1,
        };
    }

    /**
     * The whole buckets covering [from, to], oldest first: windows of the unit's length ending on
     * `to`, each labelled with its last day ("24 Sep"). A leading remainder shorter than one window
     * is not a bucket (see uncharted()).
     *
     * @return list<array{from: string, to: string, label: string}>
     */
    public static function buckets(string $from, string $to, string $unit): array
    {
        $length = self::length($unit);
        $first = new \DateTimeImmutable(substr($from, 0, 10));
        $cursor = new \DateTimeImmutable(substr($to, 0, 10));
        $buckets = [];
        while (true) {
            $start = $cursor->modify('-' . ($length - 1) . ' days');
            if ($start < $first) {
                break;
            }
            $buckets[] = ['from' => $start->format('Y-m-d'), 'to' => $cursor->format('Y-m-d'), 'label' => $cursor->format('j M')];
            $cursor = $start->modify('-1 day');
        }

        return array_reverse($buckets);
    }

    /**
     * The axis labels of a bucket list.
     *
     * @param list<array{from: string, to: string, label: string}> $buckets
     * @return list<string>
     */
    public static function labels(array $buckets): array
    {
        return array_column($buckets, 'label');
    }

    /**
     * Fold per-day counts into the buckets, in bucket order (days outside every bucket are ignored).
     *
     * @param array<string, int> $daily Y-m-d => count
     * @param list<array{from: string, to: string, label: string}> $buckets from buckets()
     * @return list<int>
     */
    public static function fold(array $daily, array $buckets): array
    {
        $index = [];
        foreach ($buckets as $i => $bucket) {
            $day = new \DateTimeImmutable($bucket['from']);
            $last = new \DateTimeImmutable($bucket['to']);
            for (; $day <= $last; $day = $day->modify('+1 day')) {
                $index[$day->format('Y-m-d')] = $i;
            }
        }
        $totals = array_fill(0, count($buckets), 0);
        foreach ($daily as $day => $count) {
            $key = substr((string) $day, 0, 10);
            if (isset($index[$key])) {
                $totals[$index[$key]] += (int) $count;
            }
        }

        return $totals;
    }

    /**
     * The days at the start of the range that no whole bucket covers, as a span (or null).
     *
     * @param array{from: string, to: string} $range
     * @param list<array{from: string, to: string, label: string}> $buckets
     * @return array{from: string, to: string}|null
     */
    public static function uncharted(array $range, array $buckets): ?array
    {
        $first = $buckets[0]['from'] ?? null;
        if ($first === null || $first <= $range['from']) {
            return null;
        }

        return ['from' => $range['from'], 'to' => (new \DateTimeImmutable($first))->modify('-1 day')->format('Y-m-d')];
    }

    /**
     * A chart subtitle for a bucketed series: "Per day, 26 Aug – 24 Sep 2026", "Per 7 days,
     * 29 Aug – 24 Sep 2026 (whole weeks only)", with "(today so far)" when the latest bucket is
     * still running. $what prefixes the unit ("Checks per day, …").
     *
     * @param array{from: string, to: string} $range
     * @param list<array{from: string, to: string, label: string}> $buckets
     */
    public static function subtitle(array $range, string $unit, array $buckets, string $today, string $what = '', string $scope = ''): string
    {
        $shown = $buckets === [] ? $range : ['from' => $buckets[0]['from'], 'to' => $range['to']];
        $per = self::per($unit);
        $text = ($what !== '' ? $what . ' ' . lcfirst($per) : $per) . ($scope !== '' ? ', ' . $scope : '') . ', ' . self::span($shown);
        $notes = [];
        if (self::uncharted($range, $buckets) !== null) {
            $notes[] = $unit === self::WEEK ? 'whole weeks only' : 'whole 4-week periods only';
        }
        if ($range['to'] >= $today) {
            $notes[] = match ($unit) {
                self::WEEK => 'the latest week includes today so far',
                self::FOUR_WEEKS => 'the latest 4 weeks include today so far',
                default => 'today so far',
            };
        }

        return $text . ($notes !== [] ? ' (' . implode('; ', $notes) . ')' : '');
    }

    /**
     * The heading of a bucketed table view's first column (its rows are the tips() spans).
     */
    public static function xLabel(string $unit): string
    {
        return match ($unit) {
            self::WEEK => 'Week',
            self::FOUR_WEEKS => '4 weeks',
            default => 'Day',
        };
    }

    /**
     * The exact days of each bucket, for a chart's tooltips and table rows (Chart 'tipLabels'): the
     * axis says "24 Sep", the readout says which days that is. A day reads "Thu 24 Sep"; a longer
     * bucket reads "18 – 24 Sep" (the month and year only where they change). Chart appends
     * "(to date)" to a bucket that is still running.
     *
     * @param list<array{from: string, to: string, label: string}> $buckets
     * @return list<string>
     */
    public static function tips(array $buckets): array
    {
        $tips = [];
        foreach ($buckets as $bucket) {
            $from = new \DateTimeImmutable($bucket['from']);
            $to = new \DateTimeImmutable($bucket['to']);
            if ($bucket['from'] === $bucket['to']) {
                $tips[] = $to->format('D j M');
                continue;
            }
            $crossesYear = $from->format('Y') !== $to->format('Y');
            $start = match (true) {
                $crossesYear => $from->format('j M Y'),
                $from->format('m') !== $to->format('m') => $from->format('j M'),
                default => $from->format('j'),
            };
            $tips[] = $start . " \u{2013} " . $to->format($crossesYear ? 'j M Y' : 'j M');
        }

        return $tips;
    }

    /**
     * The same unit in words, for takeaways: "day", "week", "4 weeks".
     */
    public static function noun(string $unit): string
    {
        return match ($unit) {
            self::WEEK => 'week',
            self::FOUR_WEEKS => '4 weeks',
            default => 'day',
        };
    }

    /**
     * The comparison range: the same number of days just before this one. When the range reaches
     * into today (or later), the previous period is cut at the same clock time, so a partly elapsed
     * day is compared with an equally elapsed one ("up 18% on the previous 30 days" stays fair).
     *
     * @param array{from: string, to: string, start: string, end: string, days: int} $range
     * @return array{from: string, to: string, start: string, end: string, days: int}
     */
    public static function previous(array $range, ?\DateTimeImmutable $now = null): array
    {
        $days = $range['days'];
        $start = new \DateTimeImmutable($range['start']);
        $end = new \DateTimeImmutable($range['end']);
        $cut = $now !== null && $now < $end ? ($now > $start ? $now : $start) : $end;
        $prevStart = $start->modify('-' . $days . ' days');

        return [
            'from' => $prevStart->format('Y-m-d'),
            'to' => $start->modify('-1 day')->format('Y-m-d'),
            'start' => $prevStart->format('Y-m-d H:i:s'),
            'end' => $cut->modify('-' . $days . ' days')->format('Y-m-d H:i:s'),
            'days' => $days,
        ];
    }

    /**
     * Preset ranges ending yesterday (whole days), marking the one that matches the current range;
     * a range that is the same preset moved on to include today also marks it.
     *
     * @param array{from: string, to: string, days: int} $range
     * @return list<array{label: string, from: string, to: string, active: bool}>
     */
    public static function presets(array $range, string $today): array
    {
        $end = (new \DateTimeImmutable($today))->modify('-1 day');
        $presets = [];
        foreach (self::PRESETS as $days => $label) {
            $from = $end->modify('-' . ($days - 1) . ' days');
            $presets[] = [
                'label' => $label,
                'from' => $from->format('Y-m-d'),
                'to' => $end->format('Y-m-d'),
                'active' => ($range['from'] === $from->format('Y-m-d') && $range['to'] === $end->format('Y-m-d'))
                    || ($range['from'] === $from->modify('+1 day')->format('Y-m-d') && $range['to'] === $today),
            ];
        }

        return $presets;
    }

    /**
     * The "Include today so far" switch for a range that ends yesterday or today: the same number of
     * days moved one day on (or back). Null for any other range.
     *
     * @param array{from: string, to: string} $range
     * @return array{label: string, from: string, to: string, active: bool}|null
     */
    public static function todaySwitch(array $range, string $today): ?array
    {
        $yesterday = (new \DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d');
        $from = new \DateTimeImmutable($range['from']);

        return match ($range['to']) {
            $yesterday => ['label' => 'Include today so far', 'from' => $from->modify('+1 day')->format('Y-m-d'), 'to' => $today, 'active' => false],
            $today => ['label' => 'Include today so far', 'from' => $from->modify('-1 day')->format('Y-m-d'), 'to' => $yesterday, 'active' => true],
            default => null,
        };
    }

    /**
     * The range in words for a chart subtitle: "27 Aug – 25 Sep 2026" (years shown once when shared).
     *
     * @param array{from: string, to: string} $range
     */
    public static function span(array $range): string
    {
        $from = new \DateTimeImmutable($range['from']);
        $to = new \DateTimeImmutable($range['to']);
        if ($range['from'] === $range['to']) {
            return $to->format('j M Y');
        }

        return $from->format($from->format('Y') === $to->format('Y') ? 'j M' : 'j M Y') . " \u{2013} " . $to->format('j M Y');
    }

    /**
     * The range in words for a headline: "from 26 Aug to 24 Sep", "from 1 Mar to 31 Mar 2021",
     * "from 27 Aug to today", "on 24 Sep". The year is added when it is not the current one.
     *
     * @param array{from: string, to: string} $range
     */
    public static function spanWords(array $range, string $today): string
    {
        $year = substr($today, 0, 4);
        $from = new \DateTimeImmutable($range['from']);
        $to = new \DateTimeImmutable($range['to']);
        $crosses = $from->format('Y') !== $to->format('Y');
        $toText = $range['to'] === $today ? 'today' : $to->format($to->format('Y') === $year ? 'j M' : 'j M Y');
        if ($range['from'] === $range['to']) {
            return $range['to'] === $today ? 'today' : 'on ' . $toText;
        }

        return 'from ' . $from->format($crosses ? 'j M Y' : 'j M') . ' to ' . $toText;
    }

    /**
     * The window a calendar heatmap draws: whole Monday-to-Sunday weeks ending with the week of `to`,
     * at least $minWeeks of them and as many as it takes to reach back to `from` (at most 53), so a
     * long range is drawn whole and a short one gets its surrounding weeks for context. The end is
     * `to`, but never later than today (a future day has nothing to show). start / end are the
     * half-open timestamps to query the days with.
     *
     * @param array{from: string, to: string} $range
     * @return array{from: string, to: string, start: string, end: string, weeks: int, today: bool}
     */
    public static function calendarWindow(array $range, string $today, int $minWeeks = 26): array
    {
        $to = new \DateTimeImmutable(min($range['to'], $today));
        $monday = $to->modify('-' . ((int) $to->format('N') - 1) . ' days');
        $reach = (new \DateTimeImmutable(min($range['from'], $to->format('Y-m-d'))))->diff($monday)->days;
        $needed = $range['from'] < $monday->format('Y-m-d') ? (int) ceil($reach / 7) + 1 : 1;
        $weeks = max(1, min(53, max($minWeeks, $needed)));
        $from = $monday->modify('-' . ($weeks - 1) . ' weeks');

        return [
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
            'start' => $from->format('Y-m-d 00:00:00'),
            'end' => $to->modify('+1 day')->format('Y-m-d 00:00:00'),
            'weeks' => $weeks,
            'today' => $to->format('Y-m-d') === $today,
        ];
    }

    /**
     * The window a calendar heatmap of the range itself draws: the whole Monday-to-Sunday weeks inside
     * the range, ending with the week of `to` (drawn up to `to`, never past today). Days before the
     * first Monday of the range are left out, as the other bucketed report charts leave out a leading
     * remainder ("whole weeks only"), so every square drawn is a day of the range. At most 53 weeks.
     *
     * @param array{from: string, to: string} $range
     * @return array{from: string, to: string, start: string, end: string, weeks: int, today: bool, trimmed: bool}
     */
    public static function rangeCalendarWindow(array $range, string $today): array
    {
        $to = new \DateTimeImmutable(min($range['to'], $today));
        $lastMonday = $to->modify('-' . ((int) $to->format('N') - 1) . ' days');
        $from = new \DateTimeImmutable($range['from']);
        $firstMonday = $from->format('N') === '1' ? $from : $from->modify('next monday');
        $weeks = $firstMonday > $lastMonday ? 1 : (int) ($firstMonday->diff($lastMonday)->days / 7) + 1;
        $weeks = min(53, $weeks);
        $start = $lastMonday->modify('-' . ($weeks - 1) . ' weeks');

        return [
            'from' => $start->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
            'start' => $start->format('Y-m-d 00:00:00'),
            'end' => $to->modify('+1 day')->format('Y-m-d 00:00:00'),
            'weeks' => $weeks,
            'today' => $to->format('Y-m-d') === $today,
            'trimmed' => $start->format('Y-m-d') > $range['from'],
        ];
    }

    /**
     * "Per day" / "Per 7 days" / "Per 4 weeks" for a chart subtitle.
     */
    public static function per(string $unit): string
    {
        return match ($unit) {
            self::WEEK => 'Per 7 days',
            self::FOUR_WEEKS => 'Per 4 weeks',
            default => 'Per day',
        };
    }

    /**
     * A signed percentage change, or null when there is nothing to compare with.
     */
    public static function change(int|float $current, int|float $previous): ?float
    {
        if ($previous <= 0) {
            return null;
        }

        return round(($current - $previous) / $previous * 100, 1);
    }

    /**
     * The change in words for a takeaway: "up 18% on the previous 30 days", "level with …", or ''
     * when the previous period had nothing to compare with. Rounded once, to whole percent, exactly
     * as the dashboards round it.
     */
    public static function trend(int|float $current, int|float $previous, int $days): string
    {
        if ($previous <= 0) {
            return '';
        }
        $period = 'the previous ' . $days . ' ' . ($days === 1 ? 'day' : 'days');
        $rounded = (int) round(($current - $previous) / $previous * 100);
        if ($rounded === 0) {
            return 'level with ' . $period;
        }

        return ($rounded > 0 ? 'up ' : 'down ') . abs($rounded) . '% on ' . $period;
    }
}
