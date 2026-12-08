<?php

declare(strict_types=1);

namespace App\Services\Dashboards;

use App\Core\AuthUser;
use App\Core\Chart;
use App\Repositories\Analytics\InstitutionAnalyticsRepository;
use App\Services\InstitutionVerificationService;
use DateTimeImmutable;

/**
 * The institution verifier's dashboard (FR9, O4): the inline check form, a KPI row, every check day by
 * day (a 26-week calendar) beside the last 30 days against the 30 before, the checks per week with the
 * checks that did not verify on the same scale, checks by purpose and method, and the recent checks.
 *
 * Authorisation and the audit entry stay where they were: InstitutionVerificationService::
 * dashboard() runs the CertificateGuard `verify` check, guards every listed record
 * (`view_record`) and audits `verification_record.list` (view: dashboard) once per view. Every
 * figure here is an aggregate of that same institution's verification records — exactly the
 * rows its verifiers already see in their verification history — and never another's.
 *
 * Windows are whole days before today ("last 30 days" = the 30 days up to yesterday), so a
 * partly elapsed day never reads as a dip; today's checks have their own tile. Each chart is titled
 * on the window it plots: the 30-day change sits over the two 30-day periods it compares, and the
 * weekly charts (the last 12 complete Monday-to-Sunday weeks, the same weeks as the administrator's
 * institution page, labelled "Week of 7 Sep") are titled on those 12 weeks. The reports instead use
 * whole 7-day windows ending on the range's last day (ReportPeriods). "Verified" means a current or a
 * past residence confirmed (InstitutionCheckLabels::VERIFIED), as in the reports.
 */
final class InstitutionDashboardService
{
    private const WINDOW_DAYS = 30;
    public const WEEKS = 12;
    public const SPARK_DAYS = 14;

    /** The calendar of every check: 26 weeks of whole days, ending yesterday. */
    public const CALENDAR_WEEKS = 26;

    public function __construct(
        private readonly InstitutionVerificationService $verification,
        private readonly InstitutionAnalyticsRepository $analytics,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function overview(AuthUser $user, ?DateTimeImmutable $now = null): array
    {
        // Authorises (403 for any other role or level), guards each recent record and audits the view.
        $base = $this->verification->dashboard($user);
        $form = $this->verification->form($user);
        $institutionId = (string) $user->institutionId;
        $now ??= new DateTimeImmutable();
        $today = $now->setTime(0, 0);
        $tomorrow = $today->modify('+1 day');

        $data = [
            'level' => $base['level'],
            'institution' => (string) ($user->institutionName ?? ''),
            'purposes' => $form['purposes'],
            'total' => (int) $base['total'],
            'recent' => $this->feed($base['recent'], $now),
            'has_checks' => (int) $base['total'] > 0,
        ];
        if (!$data['has_checks']) {
            return $data;
        }

        // ---- Checks per day: one bounded query (the calendar's first Monday to the end of today) feeds
        // the calendar, today's tile and its sparkline. -----------------------------------------------
        $yesterday = $today->modify('-1 day');
        $calendarStart = $yesterday->modify('-' . ((int) $yesterday->format('N') - 1) . ' days')
            ->modify('-' . (self::CALENDAR_WEEKS - 1) . ' weeks');
        $daily = $this->analytics->dailyCounts($institutionId, self::sql($calendarStart), self::sql($tomorrow));

        // ---- KPI row -------------------------------------------------------------------------
        // Today's count is the tile's figure; its sparkline is the 14 whole days before today, so a
        // partly elapsed day is never drawn as the trend's latest point.
        $sparkFrom = $today->modify('-' . self::SPARK_DAYS . ' days');
        $spark = [];
        for ($d = $sparkFrom; $d < $today; $d = $d->modify('+1 day')) {
            $spark[] = $daily[$d->format('Y-m-d')] ?? 0;
        }
        $checksToday = $daily[$today->format('Y-m-d')] ?? 0;

        $monthStart = $today->modify('first day of this month');
        $monthCount = $this->analytics->countBetween($institutionId, self::sql($monthStart), self::sql($tomorrow));
        $lastMonthStart = $monthStart->modify('-1 month');
        $sameDay = min((int) $today->format('j'), (int) $lastMonthStart->format('t'));
        $lastMonthEnd = $lastMonthStart->modify('+' . $sameDay . ' days');
        $lastMonthCount = $this->analytics->countBetween($institutionId, self::sql($lastMonthStart), self::sql($lastMonthEnd));

        $windowStart = $today->modify('-' . self::WINDOW_DAYS . ' days');
        $previousStart = $today->modify('-' . (2 * self::WINDOW_DAYS) . ' days');
        $window = self::shares($this->analytics->lookupOutcomeCounts($institutionId, self::sql($windowStart), self::sql($today)));
        $previous = self::shares($this->analytics->lookupOutcomeCounts($institutionId, self::sql($previousStart), self::sql($windowStart)));

        $data['kpis'] = [
            'today' => ['value' => $checksToday, 'spark' => $spark],
            'month' => [
                'value' => $monthCount,
                // Whole percent, like every other change in the product.
                'delta' => $lastMonthCount > 0 ? (int) round(($monthCount - $lastMonthCount) / $lastMonthCount * 100) : null,
                'period' => '1–' . $sameDay . ' ' . $lastMonthStart->format('M'),
            ],
            'verified' => [
                'value' => $window['total'] > 0 ? (int) round($window['verified_ratio'] * 100) : null,
                // Percentage points from the unrounded shares (113/129 against 114/125 is −3.6, so −4).
                'delta' => $window['total'] > 0 && $previous['total'] > 0
                    ? (int) round(($window['verified_ratio'] - $previous['verified_ratio']) * 100)
                    : null,
                'total' => $window['total'],
            ],
            'qr' => [
                'value' => $window['total'] > 0 ? (int) round($window['qr_ratio'] * 100) : null,
                'count' => $window['qr'],
                'total' => $window['total'],
            ],
        ];

        // ---- Complete Monday weeks: checks, and the checks that did not verify -----------------
        $monday = $today->modify('-' . ((int) $today->format('N') - 1) . ' days');
        $weeksStart = $monday->modify('-' . (7 * self::WEEKS) . ' days');
        $buckets = [];
        // The axis names each week by its Monday ("7 Sep"); the tooltip and the table say "Week of 7 Sep".
        $weekLabels = [];
        $weekTips = [];
        for ($w = 0; $w < self::WEEKS; $w++) {
            $buckets[$w] = ['total' => 0, 'verified' => 0] + array_fill_keys(array_keys(InstitutionCheckLabels::NOT_VERIFIED), 0);
            $weekLabels[] = $weeksStart->modify('+' . (7 * $w) . ' days')->format('j M');
            $weekTips[] = 'Week of ' . end($weekLabels);
        }
        foreach ($this->analytics->dailyOutcomes($institutionId, self::sql($weeksStart), self::sql($monday)) as $row) {
            $index = intdiv((int) (new DateTimeImmutable($row['day']))->diff($weeksStart)->days, 7);
            if (!isset($buckets[$index])) {
                continue;
            }
            $buckets[$index][InstitutionCheckLabels::seriesOf($row['outcome'])] += $row['n'];
            $buckets[$index]['total'] += $row['n'];
        }
        $weeksTotal = array_sum(array_column($buckets, 'total'));
        $weeksVerified = array_sum(array_column($buckets, 'verified'));
        $weeksRange = $weeksStart->format('j M') . ' – ' . $monday->modify('-1 day')->format('j M');
        $notVerified = [];
        foreach (array_keys(InstitutionCheckLabels::NOT_VERIFIED) as $key) {
            $notVerified[$key] = array_column($buckets, $key);
        }
        $weekTotals = array_column($buckets, 'total');
        $data['weekly'] = [
            'labels' => $weekLabels,
            'tips' => $weekTips,
            'checks' => $weekTotals,
            'checks_title' => self::weeklyTitle($weeksTotal),
            // The busiest week: the one scale the checks and the checks that did not verify share.
            'scale_max' => max($weekTotals),
            'series' => $notVerified,
            'failed' => $weeksTotal - $weeksVerified,
            'verified_pct' => $weeksTotal > 0 ? (int) round($weeksVerified / $weeksTotal * 100) : null,
            'total' => $weeksTotal,
            'range' => $weeksRange,
        ];

        // ---- Every check, day by day: the calendar's whole days, its first Monday to yesterday ---
        $calendarDaily = array_filter(
            $daily,
            static fn (string $day): bool => $day < $today->format('Y-m-d'),
            ARRAY_FILTER_USE_KEY,
        );
        $data['calendar'] = [
            'daily' => $calendarDaily,
            'today' => $today->format('Y-m-d'),
            'weeks' => self::CALENDAR_WEEKS,
            'range' => $calendarStart->format('j M') . ' – ' . $yesterday->format('j M Y'),
            'total' => array_sum($calendarDaily),
        ];

        // ---- The last 30 whole days against the 30 before: the headline plots both periods --------
        $windowTotal = $window['total'];
        $data['compare'] = [
            'title' => self::trendTitle($windowTotal, $previous['total']) ?? 'Checks in the last 30 days and the 30 before',
            'current' => $windowTotal,
            'previous' => $previous['total'],
            'range' => $windowStart->format('j M') . ' – ' . $yesterday->format('j M'),
            'previous_range' => $previousStart->format('j M') . ' – ' . $windowStart->modify('-1 day')->format('j M'),
        ];
        // The purposes and methods card names its window like the comparison it sits under.
        $data['trend'] = ['range' => $data['compare']['range']];

        // ---- Checks by purpose and by how the certificate was looked up, last 30 whole days -----
        $data['purpose_counts'] = array_map(
            static fn (array $r): array => ['label' => $r['label'], 'value' => $r['n']],
            $this->analytics->purposeCounts($institutionId, self::sql($windowStart), self::sql($today)),
        );
        $methods = [];
        foreach (InstitutionCheckLabels::LOOKUPS as $type => $text) {
            // A consent row only exists for a Level 2 institution; never show an empty consent bar.
            if ($type !== 'consent' || $window['lookups']['consent'] > 0) {
                $methods[] = ['label' => $text, 'value' => $window['lookups'][$type] ?? 0];
            }
        }
        $data['method_counts'] = $windowTotal > 0 ? $methods : [];

        return $data;
    }

    /**
     * Verified and QR-scan shares of a window's checks, as unrounded ratios (0–1): callers round
     * the figure they show, and a change between two shares is taken before any rounding.
     *
     * @param list<array{lookup_type: string, outcome: string, n: int}> $rows
     * @return array{total: int, verified: int, qr: int, verified_ratio: float, qr_ratio: float, lookups: array<string, int>}
     */
    private static function shares(array $rows): array
    {
        $total = 0;
        $verified = 0;
        $lookups = array_fill_keys(array_keys(InstitutionCheckLabels::LOOKUPS), 0);
        foreach ($rows as $row) {
            $total += $row['n'];
            $verified += in_array($row['outcome'], InstitutionCheckLabels::VERIFIED, true) ? $row['n'] : 0;
            $lookups[$row['lookup_type']] = ($lookups[$row['lookup_type']] ?? 0) + $row['n'];
        }
        $qr = $lookups['qr_token'];

        return [
            'total' => $total,
            'verified' => $verified,
            'qr' => $qr,
            'lookups' => $lookups,
            'verified_ratio' => $total > 0 ? $verified / $total : 0.0,
            'qr_ratio' => $total > 0 ? $qr / $total : 0.0,
        ];
    }

    /**
     * The recent checks as feed items: the same rows (already guarded) the history lists.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function feed(array $rows, DateTimeImmutable $now): array
    {
        return array_map(static function (array $row) use ($now): array {
            $outcome = (string) $row['outcome'];
            [$icon, $tone] = match ($outcome) {
                'verified_current' => ['check', 'is-good'],
                'certificate_expired' => ['alert-triangle', 'is-warning'],
                'certificate_revoked' => ['x', 'is-bad'],
                'no_match' => ['search', ''],
                'verified_historical' => ['clock', ''],
                default => ['shield', ''],
            };

            return [
                'reference' => (string) $row['reference'],
                'certificate_reference' => $row['certificate_reference'] !== null ? (string) $row['certificate_reference'] : null,
                'outcome' => $outcome,
                'outcome_text' => InstitutionCheckLabels::checkText($outcome, (string) $row['lookup_type']),
                'purpose_label' => (string) $row['purpose_label'],
                'requester_name' => (string) $row['requester_name'],
                'lookup_type' => (string) $row['lookup_type'],
                'created_at' => (string) $row['created_at'],
                'ago' => RelativeTime::ago((string) $row['created_at'], $now),
                'icon' => $icon,
                'tone' => $tone,
            ];
        }, $rows);
    }

    /**
     * The takeaway of the checks-per-week chart, on the 12 weeks it plots: the weekly average ("About 30
     * checks a week"), or the plain total when there is less than one check a week.
     */
    private static function weeklyTitle(int $total): string
    {
        $average = $total / self::WEEKS;
        if ($total === 0) {
            return 'Checks per week';
        }
        if ($average < 1) {
            return $total . ' ' . ($total === 1 ? 'check' : 'checks') . ' in ' . self::WEEKS . ' weeks';
        }
        $rounded = (int) round($average);

        return 'About ' . Chart::number($rounded) . ' ' . ($rounded === 1 ? 'check' : 'checks') . ' a week';
    }

    /**
     * The takeaway of the 30-day comparison: the change on the previous 30 days, or null without one.
     */
    private static function trendTitle(int $current, int $previous): ?string
    {
        if ($previous <= 0) {
            return null;
        }
        $change = (int) round(($current - $previous) / $previous * 100);

        return match (true) {
            $change >= 1 => 'Checks are up ' . Chart::number($change) . '% on the previous 30 days',
            $change <= -1 => 'Checks are down ' . Chart::number(abs($change)) . '% on the previous 30 days',
            default => 'Checks are level with the previous 30 days',
        };
    }

    private static function sql(DateTimeImmutable $at): string
    {
        return $at->format('Y-m-d H:i:s');
    }
}
