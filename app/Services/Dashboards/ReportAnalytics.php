<?php

declare(strict_types=1);

namespace App\Services\Dashboards;

use App\Core\Chart;
use App\Repositories\Analytics\ReportAnalyticsRepository;
use App\Repositories\ReportRepository;
use App\Services\InstitutionService;

/**
 * Chart-ready figures for the report pages (FR11, POTVMS.md §5.12): the series, rankings, status
 * mixes, takeaway sentences and timeline rails the report views hand to App\Core\Chart.
 *
 * Not an entry point: every method is called by ReportService from inside a report method that
 * has already authorised the viewer with ReportGuard and runs in the same transaction as its
 * report.view audit entry. Scope is decided by the caller (the institution report passes the
 * viewer's own institution id; landlord and tenant rails are built from rows the caller already
 * scoped). Counts only on the aggregate reports: no names, addresses or identity numbers.
 *
 * Reading rules (docs/design-system.md §3, the dataviz method):
 * - Chart titles state the finding ("CBZ Bank ran the most checks: 123 of 480"); what the chart
 *   is, its unit, scope and period go in the subtitle.
 * - Below ten, counts are stated as counts ("2 of 5 decisions"), never as percentages, and a
 *   change is "up from 1", not "+300%". One delta unit per row of figures.
 * - Buckets are whole periods (ReportPeriods): the latest bar or point always covers whole days.
 * - Outcome and status breakdowns use the status palette with its reserved meanings; identity
 *   series use the categorical slots in fixed order. When one outcome dwarfs the rest (verified
 *   checks are ~90%), the chart shows the part worth reading and the dominant share goes in the
 *   caption summary; a big saturated block is never the story.
 */
final class ReportAnalytics
{
    /** Account roles (users.role, or role.institution_role for institution staff) in words. */
    public const ROLE_LABELS = [
        'tenant' => 'Tenants',
        'landlord' => 'Landlords',
        'institution' => 'Institution staff',
        'institution.verifier' => 'Institution verifiers',
        'institution.officer' => 'Investigating officers',
        'institution.supervisor' => 'Investigation supervisors',
        'institution.auditor' => 'Auditors',
        'platform_admin' => 'Platform administrators',
    ];

    /** Investigative access request statuses (as stored) in stacking order, with their status colour. */
    private const ZRP_STATUSES = [
        'approved' => ['Approved', 'good'],
        'pending' => ['Waiting for a decision', 'warning'],
        'denied' => ['Denied', 'serious'],
        'revoked' => ['Revoked', 'critical'],
        'expired' => ['Expired', null],
    ];

    /** Time-to-decision bins: upper bound in hours => label, in order. */
    private const TURNAROUND_BINS = [
        [24, 'Under 1 day'],
        [48, "1\u{2013}2 days"],
        [96, "2\u{2013}4 days"],
        [168, "4\u{2013}7 days"],
        [null, 'Over 7 days'],
    ];

    public const LOOKUP_LABELS = [
        'certificate_reference' => 'Certificate reference',
        'qr_token' => 'QR code scan',
        'consent' => 'Consent code',
    ];

    /** A lookup method as the object of "…% of lookups used …". */
    private const LOOKUP_PHRASES = [
        'certificate_reference' => 'a certificate reference',
        'qr_token' => 'a QR code scan',
        'consent' => 'a consent code',
    ];

    /**
     * Outcomes that did not verify, in stacking order, with the status the badge gives them: the dashboards'
     * words and colours (no match is the neutral grey). A consent check that could not confirm residence
     * (not_verified) is folded into the no-match series, named InstitutionCheckLabels::NOT_CONFIRMED when
     * the period has any (docs/design-system.md §3: two greys in one stack could not be told apart).
     */
    private const UNVERIFIED = InstitutionCheckLabels::NOT_VERIFIED;

    /** The same outcomes in a takeaway, one and many ("Expired certificates were the most common failure"). */
    private const UNVERIFIED_SUBJECTS = [
        'certificate_expired' => ['an expired certificate', 'expired certificates'],
        'no_match' => ['a lookup with no match', 'lookups with no match'],
        'certificate_revoked' => ['a revoked certificate', 'revoked certificates'],
    ];

    /** The folded no-match series in a takeaway, when consent checks that were not confirmed are part of it. */
    private const NOT_CONFIRMED_SUBJECTS = ['a check with no match or not confirmed', 'checks with no match or not confirmed'];

    private const VERIFIED = ['verified_current', 'verified_historical'];

    /** Audit areas drawn as their own line, each in a fixed categorical slot (the rest are "Other areas"). */
    private const AUDIT_AREA_SLOTS = ['tenancy' => 1, 'certificate' => 2, 'zrp' => 3];

    private const WEEKDAYS = [
        'Mon' => 'Monday', 'Tue' => 'Tuesday', 'Wed' => 'Wednesday', 'Thu' => 'Thursday',
        'Fri' => 'Friday', 'Sat' => 'Saturday', 'Sun' => 'Sunday',
    ];

    /** Past this many rows a ranking folds its tail into one "Other" row. */
    private const MAX_ROWS = 8;

    /** Idle institutions named in a subtitle before the rest become "and N more". */
    private const MAX_NAMED = 4;

    /** From this many days (8 weeks) an institution report range is drawn as a calendar heatmap. */
    public const CALENDAR_MIN_DAYS = 56;

    /** Weeks the oversight calendars cover at least (more when the range is longer, up to 53). */
    public const OVERSIGHT_CALENDAR_WEEKS = 26;

    /** Weeks of audit history a calendar of the audit trail needs before it is drawn. */
    private const MIN_HISTORY_WEEKS = 4;

    /**
     * The lowest top of scale for the per-period count stacks (checks that did not verify, audit events that
     * did not succeed, investigative access requests): a week with one or two is a short column on a scale
     * of ten, never a block filling the plot (docs/design-system.md §3, "Big saturated blocks"). Larger
     * counts set their own scale.
     */
    public const COUNT_SCALE_FLOOR = 10;

    public function __construct(
        private readonly ReportAnalyticsRepository $analytics,
        private readonly ReportRepository $reports,
    ) {
    }

    // ------------------------------------------------------------------ management summary (platform admin)

    /**
     * @param array{from: string, to: string, start: string, end: string, days: int} $range
     * @param array<string, mixed> $data ReportService management data for the same range
     * @return array<string, mixed>
     */
    public function management(array $range, array $data): array
    {
        $today = self::today();
        $prev = ReportPeriods::previous($range, new \DateTimeImmutable());
        $days = $range['days'];
        $span = ReportPeriods::span($range);

        // Pipeline: requests submitted and certificates issued per whole period.
        $unit = ReportPeriods::unit($days, true);
        $buckets = ReportPeriods::buckets($range['from'], $range['to'], $unit);
        $submitted = ReportPeriods::fold($this->analytics->requestsSubmittedDaily($range['start'], $range['end']), $buckets);
        $issued = ReportPeriods::fold($this->analytics->certificatesIssuedDaily($range['start'], $range['end']), $buckets);
        $peak = max([0, ...$submitted, ...$issued]);

        // Headline figures and their previous-period comparisons.
        $issuedNow = (int) $data['certificates']['issued'];
        $issuedPrev = $this->reports->certificateCounts($prev['start'], $prev['end'])['issued'];
        $requestsNow = (int) $data['requestsTotal'];
        $requestsPrev = array_sum($this->reports->verificationRequestsByStatus($prev['start'], $prev['end']));
        $accountsNow = (int) $data['registrationsTotal'];
        $accountsPrev = array_sum($this->reports->registrationsByRole($prev['start'], $prev['end']));
        $seconds = $this->reports->requestTurnaroundSeconds($range['start'], $range['end']);
        $hours = array_map(static fn (int $s): float => $s / 3600, $seconds);
        $decided = count($hours);
        $median = self::percentile($hours, 50);
        // A 90th percentile of a handful of decisions is just the slowest one: below ten, say so.
        $p90 = $decided >= 10 ? self::percentile($hours, 90) : null;
        $longest = $hours === [] ? null : max($hours);

        $trend = self::trendWords($issuedNow, $issuedPrev, $days);
        $sentence = ($issuedNow === 1 ? 'certificate' : 'certificates') . ' issued ' . ReportPeriods::spanWords($range, $today)
            . ($trend !== '' ? ', ' . $trend : '') . '.';
        $lead = self::plural($requestsNow, 'certificate request was', 'certificate requests were') . ' submitted and '
            . Chart::number($decided) . ' decided. ';
        $lead .= match (true) {
            $decided === 0 => 'With nothing decided, there is no turnaround to report yet.',
            $decided === 1 => 'The one decision took ' . self::duration((float) $median) . ' from submission.',
            $p90 === null => 'The median decision took ' . self::duration((float) $median) . '; the slowest took '
                . self::duration((float) $longest) . '.',
            default => 'Half of the decisions came within ' . self::duration((float) $median) . ', and nine in ten within '
                . self::duration($p90) . ' of submission.',
        };

        // One delta unit for the whole row of figures (percent only when every figure allows it).
        $percent = self::percentAllowed([[$requestsNow, $requestsPrev], [$accountsNow, $accountsPrev]]);

        // New accounts by role (institution staff by their institution role), busiest first, in words.
        $roles = [];
        foreach ($this->analytics->registrationsByRoleDetail($range['start'], $range['end']) as $role => $count) {
            $roles[] = ['label' => self::roleLabel($role), 'value' => $count];
        }
        usort($roles, static fn (array $a, array $b): int => [$b['value'], $a['label']] <=> [$a['value'], $b['label']]);

        // Turnaround distribution (ordered bins).
        $bins = [];
        foreach (self::TURNAROUND_BINS as [, $label]) {
            $bins[$label] = 0;
        }
        foreach ($hours as $h) {
            foreach (self::TURNAROUND_BINS as [$limit, $label]) {
                if ($limit === null || $h < $limit) {
                    $bins[$label]++;
                    break;
                }
            }
        }
        $withinDay = $bins['Under 1 day'];

        $rejections = [];
        foreach ($data['rejectionReasons'] as $reason => $count) {
            $rejections[] = ['label' => (string) $reason === '' ? 'No reason recorded' : (string) $reason, 'value' => (int) $count];
        }
        $rejected = array_sum(array_column($rejections, 'value'));
        $topTies = $rejections === [] ? 0 : count(array_keys(array_column($rejections, 'value'), $rejections[0]['value'], true));
        foreach ($rejections as $i => $row) {
            $rejections[$i]['share'] = self::shareOf($row['value'], $rejected, 'rejections');
            $rejections[$i]['countText'] = self::plural($row['value'], 'rejection', 'rejections');
        }

        return [
            'headline' => [
                'issued' => $issuedNow,
                'sentence' => $sentence,
                'lead' => $lead,
                'median' => $median === null ? null : round($median, 1),
                'decided' => $decided,
            ],
            'kpis' => [
                'requests' => [
                    'value' => $requestsNow,
                    'delta' => self::delta($requestsNow, $requestsPrev, null, $percent),
                    'hint' => self::versus($requestsPrev, $days),
                ],
                'decided' => [
                    'value' => $decided,
                    'hint' => match (true) {
                        $decided === 0 => 'None decided in this period',
                        $rejected === 0 => 'All approved',
                        $rejected >= $decided => 'All rejected',
                        default => Chart::number($decided - $rejected) . ' approved, ' . Chart::number($rejected) . ' rejected',
                    },
                ],
                'turnaround' => [
                    'value' => $median === null ? 0 : self::durationFigure($median)[0],
                    'suffix' => $median === null ? '' : self::durationFigure($median)[1],
                    'hint' => match (true) {
                        $decided === 0 => 'Nothing decided yet',
                        $decided === 1 => 'One decision',
                        $p90 === null => 'Slowest ' . self::duration((float) $longest) . ' · ' . Chart::number($decided) . ' decisions',
                        default => '90th percentile ' . self::duration($p90) . ' · ' . Chart::number($decided) . ' decisions',
                    },
                ],
                'accounts' => [
                    'value' => $accountsNow,
                    'delta' => self::delta($accountsNow, $accountsPrev, true, $percent),
                    'hint' => self::versus($accountsPrev, $days),
                ],
            ],
            // Requests and certificates side by side per whole period (grouped columns: two series compared
            // period by period on one scale, so equal small counts never hide one line under the other).
            'pipeline' => [
                'labels' => ReportPeriods::labels($buckets),
                'tips' => ReportPeriods::tips($buckets),
                'series' => $peak === 0 ? [] : [
                    ['name' => 'Requests submitted', 'values' => $submitted, 'slot' => 2],
                    ['name' => 'Certificates issued', 'values' => $issued, 'slot' => 1],
                ],
                'title' => self::paceTitle($requestsNow, $issuedNow),
                'subtitle' => ReportPeriods::subtitle($range, $unit, $buckets, $today, 'Requests submitted and certificates issued'),
                'xLabel' => ReportPeriods::xLabel($unit),
                'partial' => $range['to'] >= $today,
            ],
            'roles' => [
                'rows' => array_map(static fn (array $row): array => $row + [
                    'countText' => self::plural($row['value'], 'account', 'accounts'),
                ], $roles),
                // One or two roles read better as a list than as one or two bars.
                'list' => count($roles) <= 2,
                'title' => match (true) {
                    $roles === [] => 'New accounts by role',
                    count($roles) === 1 && $roles[0]['value'] === 1 => $roles[0]['label'] . ' opened the one new account',
                    count($roles) === 1 => $roles[0]['label'] . ' opened all ' . Chart::number($roles[0]['value']) . ' new accounts',
                    $roles[0]['value'] === $roles[1]['value'] => self::plural($accountsNow, 'new account', 'new accounts') . ' across '
                        . Chart::number(count($roles)) . ' roles',
                    default => $roles[0]['label'] . ' opened the most accounts: ' . Chart::number($roles[0]['value']) . ' of '
                        . Chart::number($accountsNow),
                },
                'subtitle' => 'New accounts by role, ' . $span,
            ],
            'registrationRows' => array_combine(
                array_map(static fn (string $role): string => self::roleLabel($role), array_map('strval', array_keys($data['registrations']))),
                array_values($data['registrations']),
            ),
            'standing' => self::standing($data['properties'], $data['tenanciesCreated'], $data['requests'], $span),
            'turnaround' => [
                'rows' => $decided === 0 ? [] : $bins,
                'title' => match (true) {
                    $decided === 0 => 'How long decisions took',
                    $decided < 10 => Chart::number($withinDay) . ' of ' . self::plural($decided, 'decision', 'decisions') . ' came within a day',
                    default => self::share($withinDay, $decided) . ' of decisions came within a day',
                },
                'subtitle' => 'Time from submission to decision, for certificate requests decided ' . $span,
                'summary' => $median === null ? null : ['value' => self::durationShort($median), 'label' => 'median'],
            ],
            'rejections' => [
                'rows' => $rejections,
                'total' => $rejected,
                // A chart of one or two reasons says nothing a sentence does not: a list with the full text.
                'list' => count($rejections) <= 2,
                'title' => match (true) {
                    $rejected === 0 => 'Why requests were rejected',
                    $rejected === 1 => 'One request was rejected',
                    count($rejections) === 1 => 'All ' . Chart::number($rejected) . ' rejections gave the same reason',
                    // A tie at the top has no "most common" reason: say how the rejections spread instead.
                    $topTies === count($rejections) => Chart::number($rejected) . ' rejections, spread evenly over '
                        . Chart::number(count($rejections)) . ' reasons',
                    $topTies > 1 => Chart::number($topTies) . ' reasons tie as the most common: '
                        . self::plural($rejections[0]['value'], 'rejection', 'rejections') . ' each',
                    default => 'The most common reason covers ' . Chart::number($rejections[0]['value']) . ' of '
                        . Chart::number($rejected) . ' rejections',
                },
                'subtitle' => 'Why certificate requests were rejected, ' . $span . ', most frequent first',
            ],
            'unverified' => self::unverifiedMix($data['verificationByOutcome'], $span),
            'turnaroundCells' => [
                'average' => self::durationCell($data['turnaround']['average_hours']),
                'median' => self::durationCell($data['turnaround']['median_hours']),
                'longest' => self::durationCell($data['turnaround']['max_hours']),
            ],
        ];
    }

    /**
     * An account role code ("tenant", "institution.verifier") in words.
     */
    public static function roleLabel(string $role): string
    {
        return self::ROLE_LABELS[$role] ?? ucfirst(str_replace(['_', '.'], ' ', $role));
    }

    // ------------------------------------------------------------------ oversight (auditor / platform admin)

    /**
     * @param array{from: string, to: string, start: string, end: string, days: int} $range
     * @param array<string, mixed> $data ReportService oversight data for the same range
     * @return array<string, mixed>
     */
    public function oversight(array $range, array $data): array
    {
        $today = self::today();
        $prev = ReportPeriods::previous($range, new \DateTimeImmutable());
        $days = $range['days'];
        $span = ReportPeriods::span($range);

        // Checks per day (dense) and the checks that did not verify per whole week (sparse).
        $unit = ReportPeriods::unit($days);
        $buckets = ReportPeriods::buckets($range['from'], $range['to'], $unit);
        $labels = ReportPeriods::labels($buckets);
        $tips = ReportPeriods::tips($buckets);
        $checks = ReportPeriods::fold($data['verificationByDay'], $buckets);
        $checksNow = (int) $data['verificationTotal'];
        $checksPrev = $this->analytics->verificationTotal($prev['start'], $prev['end']);
        $unverified = $this->unverifiedByPeriod($range, $this->analytics->verificationDailyOutcomes($range['start'], $range['end']));

        // Audit trail: events per day, outcomes that did not succeed per week, top actions.
        $auditRows = $this->analytics->auditDailyOutcomes($range['start'], $range['end']);
        $auditDaily = [];
        $auditOutcomes = ['success' => 0, 'denied' => 0, 'failed' => 0, 'no_match' => 0];
        foreach ($auditRows as $row) {
            $auditDaily[$row['day']] = ($auditDaily[$row['day']] ?? 0) + $row['total'];
            $auditOutcomes[$row['outcome']] = ($auditOutcomes[$row['outcome']] ?? 0) + $row['total'];
        }
        $auditSeries = ReportPeriods::fold($auditDaily, $buckets);
        $auditNow = array_sum($auditOutcomes);
        $auditPrev = $this->analytics->auditTotal($prev['start'], $prev['end']);
        $notOk = $auditNow - $auditOutcomes['success'];

        $weekUnit = ReportPeriods::unit($days, true);
        $weekBuckets = ReportPeriods::buckets($range['from'], $range['to'], $weekUnit);
        $weekTips = ReportPeriods::tips($weekBuckets);
        $byOutcome = ['denied' => [], 'failed' => [], 'no_match' => []];
        foreach ($auditRows as $row) {
            if (isset($byOutcome[$row['outcome']])) {
                $byOutcome[$row['outcome']][$row['day']] = ($byOutcome[$row['outcome']][$row['day']] ?? 0) + $row['total'];
            }
        }
        $notSucceeded = self::dropEmpty([
            ['name' => 'Denied', 'status' => 'serious', 'values' => ReportPeriods::fold($byOutcome['denied'], $weekBuckets)],
            ['name' => 'Failed', 'status' => 'critical', 'values' => ReportPeriods::fold($byOutcome['failed'], $weekBuckets)],
            ['name' => 'No match', 'status' => null, 'values' => ReportPeriods::fold($byOutcome['no_match'], $weekBuckets)],
        ]);

        $actions = [];
        foreach ($this->analytics->auditTopActions($range['start'], $range['end'], 6) as $code => $count) {
            $actions[] = ['label' => AuditActionLabel::label($code), 'value' => $count];
        }

        // Audit events per day by area. Colour follows the entity, never its rank: the record areas an
        // oversight reader follows keep fixed slots (tenancy, certificate, ZRP), everything else is folded
        // into grey "Other areas"; an area with no events in the range is dropped, the rest keep colour.
        $areaRows = $this->analytics->auditDailyAreas($range['start'], $range['end']);
        $areaTotals = [];
        $areaDaily = array_fill_keys(array_keys(self::AUDIT_AREA_SLOTS), []);
        $otherDaily = [];
        foreach ($areaRows as $row) {
            $areaTotals[$row['area']] = ($areaTotals[$row['area']] ?? 0) + $row['total'];
            if (isset($areaDaily[$row['area']])) {
                $areaDaily[$row['area']][$row['day']] = $row['total'];
            } else {
                $otherDaily[$row['day']] = ($otherDaily[$row['day']] ?? 0) + $row['total'];
            }
        }
        uksort($areaTotals, static fn (string $a, string $b): int => [$areaTotals[$b], $a] <=> [$areaTotals[$a], $b]);
        $topArea = array_key_first($areaTotals);
        $areaSeries = [];
        foreach (self::AUDIT_AREA_SLOTS as $area => $slot) {
            if ($areaDaily[$area] !== []) {
                $areaSeries[] = [
                    'name' => AuditActionLabel::label($area),
                    'values' => ReportPeriods::fold($areaDaily[$area], $buckets),
                    'slot' => $slot,
                ];
            }
        }
        if ($otherDaily !== []) {
            $areaSeries[] = ['name' => 'Other areas', 'values' => ReportPeriods::fold($otherDaily, $buckets), 'slot' => 'other'];
        }

        // Investigative access requests submitted per period, by where they stand today.
        $zrpDaily = array_fill_keys(array_keys(self::ZRP_STATUSES), []);
        foreach ($this->analytics->investigativeRequestsDaily($range['start'], $range['end']) as $row) {
            if (isset($zrpDaily[$row['status']])) {
                $zrpDaily[$row['status']][$row['day']] = $row['total'];
            }
        }
        $zrpSeries = [];
        foreach (self::ZRP_STATUSES as $status => [$name, $tone]) {
            $zrpSeries[] = ['name' => $name, 'status' => $tone, 'values' => ReportPeriods::fold($zrpDaily[$status], $weekBuckets)];
        }
        $zrpTotal = array_sum($data['zrpByStatus']);
        $zrpPending = (int) ($data['zrpByStatus']['pending'] ?? 0);

        // Sign-in activity per day (categorical: three identities, one unit).
        $auth = ['auth.login' => [], 'auth.login_failed' => [], 'auth.lockout' => []];
        foreach ($data['authByDay'] as $day => $counts) {
            foreach ($auth as $action => $_) {
                $auth[$action][(string) $day] = (int) ($counts[$action] ?? 0);
            }
        }
        $logins = (int) $data['authTotals']['logins'];
        $failedLogins = (int) $data['authTotals']['failed_logins'];
        $lockouts = (int) $data['authTotals']['lockouts'];

        $verifiedShare = self::share(self::verifiedCount($data['verificationByOutcome']), $checksNow);
        $unverifiedCount = $checksNow - self::verifiedCount($data['verificationByOutcome']);
        $trend = self::trendWords($checksNow, $checksPrev, $days);
        $title = $checksNow === 0
            ? 'No institution ran a check ' . ReportPeriods::spanWords($range, $today) . '.'
            : 'Institutions ran ' . self::plural($checksNow, 'check', 'checks') . ' ' . ReportPeriods::spanWords($range, $today)
                . ($trend !== '' ? ', ' . $trend : '') . '.';
        $lead = $checksNow === 0 ? '' : $verifiedShare . ' confirmed a residence; ' . Chart::number($unverifiedCount) . ' did not verify. ';
        $lead .= $zrpTotal === 0
            ? 'No investigative access requests were submitted.'
            : self::plural($zrpTotal, 'investigative access request was', 'investigative access requests were') . ' submitted.';

        $publicTotal = array_sum($data['publicVerify']);
        $peakIndex = $checks === [] || max($checks) === 0 ? null : (int) array_search(max($checks), $checks, true);

        return [
            'headline' => [
                'title' => $title,
                'lead' => $lead,
                'auditEvents' => $auditNow,
                'publicChecks' => $publicTotal,
                'failedLogins' => $failedLogins,
            ],
            'checks' => [
                'labels' => $labels,
                'tips' => $tips,
                'series' => array_sum($checks) === 0 ? [] : [['name' => 'Checks', 'values' => $checks]],
                'title' => $peakIndex === null ? 'Institutional checks'
                    : 'Checks peaked at ' . Chart::number($checks[$peakIndex]) . ' ' . self::bucketWhen($unit, $labels[$peakIndex]),
                'subtitle' => ReportPeriods::subtitle($range, $unit, $buckets, $today, 'Institutional checks', 'all institutions'),
                'xLabel' => ReportPeriods::xLabel($unit),
                'partial' => $range['to'] >= $today,
            ],
            'kpis' => [
                'audit' => [
                    'value' => $auditNow,
                    'delta' => self::delta($auditNow, $auditPrev, null),
                    'hint' => $auditPrev > 0 ? self::versus($auditPrev, $days) : 'in this period',
                    'spark' => array_slice($auditSeries, -12),
                    'partial' => $range['to'] >= $today,
                ],
                'deniedFailed' => [
                    'value' => $auditOutcomes['denied'] + $auditOutcomes['failed'],
                    'hint' => $auditNow > 0
                        ? self::shareOf($auditOutcomes['denied'] + $auditOutcomes['failed'], $auditNow, 'events')
                        : 'Nothing refused',
                ],
                'public' => [
                    'value' => $publicTotal,
                    'hint' => $publicTotal === 0
                        ? 'None in this period'
                        : Chart::number((int) ($data['publicVerify']['no_match'] ?? 0)) . ' found no certificate',
                ],
                'failedLogins' => [
                    'value' => $failedLogins,
                    'hint' => self::plural($lockouts, 'lockout', 'lockouts'),
                ],
                'issued' => [
                    'value' => (int) $data['certificates']['issued'],
                    'hint' => Chart::number((int) $data['certificates']['revoked']) . ' revoked, '
                        . Chart::number((int) $data['certificates']['expired']) . ' expired',
                ],
            ],
            'audit' => [
                'labels' => $labels,
                'tips' => $tips,
                'series' => $auditNow === 0 ? [] : $areaSeries,
                'title' => $topArea === null ? 'Audit events by area'
                    : 'The ' . self::lower(AuditActionLabel::label((string) $topArea)) . ' area was the busiest: '
                        . Chart::number($areaTotals[$topArea]) . ' of ' . self::plural($auditNow, 'event', 'events'),
                'subtitle' => ReportPeriods::subtitle(
                    $range,
                    $unit,
                    $buckets,
                    $today,
                    'Audit events',
                    'tenancy, certificate and ZRP against the rest',
                ),
                'xLabel' => ReportPeriods::xLabel($unit),
                'partial' => $range['to'] >= $today,
            ],
            'notSucceeded' => [
                'categories' => ReportPeriods::labels($weekBuckets),
                'tips' => $weekTips,
                'series' => $notSucceeded,
                'title' => match (true) {
                    $auditNow === 0 => 'Audit events that did not succeed',
                    $notOk === 0 => 'Every audit event succeeded',
                    default => Chart::number($notOk) . ' of ' . self::plural($auditNow, 'audit event', 'audit events') . ' did not succeed',
                },
                'subtitle' => ReportPeriods::subtitle($range, $weekUnit, $weekBuckets, $today, 'Denied, failed and no-match events'),
                'summary' => $auditNow > 0 ? ['value' => self::share($auditOutcomes['success'], $auditNow), 'label' => 'succeeded'] : null,
                'xLabel' => ReportPeriods::xLabel($weekUnit),
                'partial' => $range['to'] >= $today,
                'yMax' => self::COUNT_SCALE_FLOOR,
            ],
            'actions' => [
                'rows' => $actions,
                'title' => $actions === [] ? 'Most frequent actions'
                    : $actions[0]['label'] . ' is the most frequent action: ' . self::plural($actions[0]['value'], 'entry', 'entries'),
                'subtitle' => 'Audit entries by action, ' . $span,
            ],
            // Shown in place of the audit-derived charts when the trail has nothing in the range.
            'auditNone' => [
                'title' => 'No audit events were recorded ' . ReportPeriods::spanWords($range, $today),
                'subtitle' => 'Audit events by area, the most frequent actions, refused events and sign-in activity, ' . $span,
            ],
            'institutionTypeLabels' => InstitutionService::TYPES,
            'areaLabels' => array_combine(
                array_map('strval', array_keys($data['auditAreas'])),
                array_map(static fn (int|string $area): string => AuditActionLabel::label((string) $area), array_keys($data['auditAreas'])),
            ),
            'institutions' => $this->byInstitution($range, $checksNow, $span),
            'unverified' => $unverified + [
                'summary' => $checksNow > 0 ? ['value' => $verifiedShare, 'label' => 'verified'] : null,
            ],
            'zrp' => [
                'categories' => ReportPeriods::labels($weekBuckets),
                'tips' => $weekTips,
                'series' => self::dropEmpty($zrpSeries),
                'title' => match (true) {
                    $zrpTotal === 0 => 'Investigative access requests',
                    $zrpPending === 0 => self::plural($zrpTotal, 'investigative access request', 'investigative access requests')
                        . ', none waiting for a decision',
                    default => self::plural($zrpTotal, 'investigative access request', 'investigative access requests') . '; '
                        . Chart::number($zrpPending) . ' ' . ($zrpPending === 1 ? 'waits' : 'wait') . ' for a decision',
                },
                'subtitle' => ReportPeriods::subtitle($range, $weekUnit, $weekBuckets, $today, 'Submitted', 'by status today'),
                'xLabel' => ReportPeriods::xLabel($weekUnit),
                'partial' => $range['to'] >= $today,
                'yMax' => self::COUNT_SCALE_FLOOR,
                'total' => $zrpTotal,
            ],
            'auth' => [
                'labels' => $labels,
                'tips' => $tips,
                'series' => $logins + $failedLogins + $lockouts === 0 ? [] : [
                    ['name' => 'Sign-ins', 'values' => ReportPeriods::fold($auth['auth.login'], $buckets), 'slot' => 1],
                    ['name' => 'Failed sign-ins', 'values' => ReportPeriods::fold($auth['auth.login_failed'], $buckets), 'slot' => 2],
                    ['name' => 'Lockouts', 'values' => ReportPeriods::fold($auth['auth.lockout'], $buckets), 'slot' => 3],
                ],
                'title' => $logins + $failedLogins + $lockouts === 0 ? 'Sign-in activity'
                    : ucfirst(self::pluralOrNo($logins, 'sign-in', 'sign-ins')) . ', '
                        . self::pluralOrNo($failedLogins, 'failed sign-in', 'failed sign-ins')
                        . ' and ' . self::pluralOrNo($lockouts, 'lockout', 'lockouts'),
                'subtitle' => ReportPeriods::subtitle($range, $unit, $buckets, $today, 'Sign-in activity'),
                'xLabel' => ReportPeriods::xLabel($unit),
                'partial' => $range['to'] >= $today,
                'summary' => $logins > 0 ? ['value' => Chart::number($logins), 'label' => $logins === 1 ? 'sign-in' : 'sign-ins'] : null,
            ],
            'calendars' => $this->oversightCalendars($range, $today),
        ];
    }

    /**
     * The oversight report's day-by-day view: institutional checks and audit events per day over the
     * 26 weeks to the end of the range (more when the range is longer, up to 53 weeks), each on its own
     * scale. Counts only, platform-wide.
     *
     * The audit trail is drawn only over days it can speak for: when it begins inside the window the
     * calendar starts with the week of its first entry (days before it would read as quiet days), and
     * with fewer than MIN_HISTORY_WEEKS weeks of history there is no calendar, only what there is so far.
     *
     * @param array{from: string, to: string} $range
     * @return array<string, mixed>
     */
    private function oversightCalendars(array $range, string $today): array
    {
        $window = ReportPeriods::calendarWindow($range, $today, self::OVERSIGHT_CALENDAR_WEEKS);
        $checks = $this->reports->verificationCounts('day', $window['start'], $window['end']);

        return [
            'window' => $window,
            'title' => 'Day by day: the ' . $window['weeks'] . ' weeks to ' . self::dayWords($window['to'], $today),
            'subtitle' => 'Each square is one day, Monday at the top and the latest week on the right. Checks and audit events '
                . 'each have their own scale.',
            'checks' => [
                'daily' => $checks,
                'title' => self::calendarTitle($checks, $window, $today, 'checks') ?? 'Institutional checks per day',
                'subtitle' => 'Institutional checks per day, all institutions, ' . ReportPeriods::span($window)
                    . ($window['today'] ? ' (today so far)' : ''),
            ],
            'audit' => $this->auditCalendar($window, $today),
        ];
    }

    /**
     * The audit trail per day for the oversight calendar, or an honest note when there is too little
     * of it to draw: state 'calendar' (daily counts and their window), 'sparse' (the trail began less
     * than MIN_HISTORY_WEEKS weeks before the window ends: what it holds so far) or 'empty' (nothing in
     * the window: the trail is empty or begins after it).
     *
     * @param array{from: string, to: string, start: string, end: string, weeks: int, today: bool} $window
     * @return array<string, mixed>
     */
    private function auditCalendar(array $window, string $today): array
    {
        $first = $this->analytics->auditFirstEntry();
        $firstDay = $first === null ? null : substr($first, 0, 10);
        $base = ['firstDay' => $firstDay, 'firstToday' => $firstDay === $today];
        if ($firstDay === null || $firstDay > $window['to']) {
            return $base + [
                'state' => 'empty',
                'title' => 'Audit events per day',
                'subtitle' => 'Every area, ' . ReportPeriods::span($window),
                'note' => $firstDay === null
                    ? 'The audit trail has no entries yet.'
                    : 'No audit events fall in these ' . $window['weeks'] . ' weeks: the audit trail begins on '
                        . self::dateWords($firstDay) . ($firstDay === $today ? ', today' : '') . '.',
            ];
        }

        $calendar = $window;
        $since = null;
        if ($firstDay > $window['from']) {
            // The window starts on a Monday, so the weeks before the trail's first week are whole weeks.
            $monday = new \DateTimeImmutable($firstDay);
            $monday = $monday->modify('-' . ((int) $monday->format('N') - 1) . ' days');
            $weeks = $window['weeks'] - intdiv((int) (new \DateTimeImmutable($window['from']))->diff($monday)->days, 7);
            if ($weeks < self::MIN_HISTORY_WEEKS) {
                $daily = $this->analytics->auditDaily($firstDay . ' 00:00:00', $window['end']);
                $days = (int) (new \DateTimeImmutable($firstDay))->diff(new \DateTimeImmutable($window['to']))->days + 1;
                $busiest = null;
                foreach ($daily as $day => $count) {
                    if ($busiest === null || $count > $busiest[1]) {
                        $busiest = [(string) $day, $count];
                    }
                }
                $total = array_sum($daily);
                $holds = match (true) {
                    $days === 1 && $window['today'] => self::plural($total, 'event', 'events') . ' so far today',
                    $days === 1 => self::plural($total, 'event', 'events') . ', all on that day',
                    default => self::plural($total, 'event', 'events') . ' over ' . self::plural($days, 'day', 'days')
                        . ($window['today'] ? ' (today so far)' : ''),
                };

                return $base + [
                    'state' => 'sparse',
                    'title' => 'The audit trail began ' . ($firstDay === $today ? 'today' : 'on ' . self::dateWords($firstDay)),
                    'subtitle' => 'Audit events per day, every area, since ' . self::dateWords($firstDay)
                        . ($window['today'] ? ' (today so far)' : ''),
                    'note' => 'It holds ' . $holds . '. A calendar needs ' . self::MIN_HISTORY_WEEKS . ' weeks of history to show a '
                        . 'rhythm, so until then the trail is counted here.',
                    'total' => $total,
                    'days' => $days,
                    'busiest' => $busiest === null ? null : [
                        'day' => (new \DateTimeImmutable($busiest[0]))->format('D j M'),
                        'count' => $busiest[1],
                    ],
                ];
            }
            $calendar = ['from' => $monday->format('Y-m-d'), 'start' => $monday->format('Y-m-d 00:00:00'), 'weeks' => $weeks] + $window;
            $since = $firstDay;
        }
        $daily = $this->analytics->auditDaily($calendar['start'], $calendar['end']);

        return $base + [
            'state' => 'calendar',
            'window' => $calendar,
            'daily' => $daily,
            'title' => self::calendarTitle($daily, $calendar, $today, 'audit events') ?? 'Audit events per day',
            'subtitle' => 'Audit events per day, every area, ' . ReportPeriods::span($calendar)
                . ($since !== null ? ', since the audit trail began on ' . self::dateWords($since) : '')
                . ($calendar['today'] ? ' (today so far)' : ''),
        ];
    }

    /**
     * The takeaway of a calendar heatmap, from its whole days (today, still running, is left out):
     * quiet weekends when fewer than a fifth of the total fall on a Saturday or Sunday (an even spread
     * would put 2 in 7 there); otherwise a change of 10% or more between the latest 13 weeks and the
     * 13 before (26 weeks of whole days, ten or more in each); otherwise how many days had any.
     * Null when there is nothing in the window.
     *
     * @param array<string, int> $daily Y-m-d => count
     * @param array{from: string, to: string, today: bool} $window
     */
    private static function calendarTitle(array $daily, array $window, string $today, string $noun): ?string
    {
        $last = $window['today'] ? (new \DateTimeImmutable($today))->modify('-1 day') : new \DateTimeImmutable($window['to']);
        $days = [];
        for ($day = new \DateTimeImmutable($window['from']); $day <= $last; $day = $day->modify('+1 day')) {
            $days[$day->format('Y-m-d')] = (int) ($daily[$day->format('Y-m-d')] ?? 0);
        }
        $total = array_sum($days);
        if ($total === 0) {
            return null;
        }
        $weekend = 0;
        foreach ($days as $day => $count) {
            $weekend += (int) (new \DateTimeImmutable($day))->format('N') >= 6 ? $count : 0;
        }
        if ($total >= 20 && count($days) >= 14 && $weekend / $total < 0.2) {
            return 'Weekends are quiet: ' . self::share($weekend, $total) . ' of ' . $noun . ' fall on a Saturday or Sunday';
        }
        if (count($days) >= 182) {
            $values = array_values($days);
            $recent = array_sum(array_slice($values, -91));
            $before = array_sum(array_slice($values, -182, 91));
            $change = $before > 0 ? (int) round(($recent - $before) / $before * 100) : 0;
            if ($recent >= 10 && $before >= 10 && abs($change) >= 10) {
                return ucfirst($noun) . ' ' . ($change > 0 ? 'rose ' : 'fell ') . abs($change) . '% in the latest 13 weeks';
            }
        }
        $none = count(array_filter($days, static fn (int $n): bool => $n === 0));

        return $none === 0
            ? 'Every one of the ' . Chart::number(count($days)) . ' days had ' . $noun
            : Chart::number(count($days) - $none) . ' of ' . Chart::number(count($days)) . ' days had ' . $noun;
    }

    /**
     * A day in words for a heading: "today", "24 Sep" this year, "30 Jun 2019" otherwise.
     */
    private static function dayWords(string $day, string $today): string
    {
        if ($day === $today) {
            return 'today';
        }
        $date = new \DateTimeImmutable($day);

        return $date->format(substr($day, 0, 4) === substr($today, 0, 4) ? 'j M' : 'j M Y');
    }

    /**
     * A date in words for a sentence: "25 Sep 2026".
     */
    private static function dateWords(string $day): string
    {
        return (new \DateTimeImmutable($day))->format('j M Y');
    }

    // ------------------------------------------------------------------ institution verification activity (verifier)

    /**
     * @param string $institutionId the viewer's own institution (resolved and authorised by the caller)
     * @param array{from: string, to: string, start: string, end: string, days: int} $range
     * @param array<string, mixed> $data ReportService institution data for the same range and filters
     * @return array<string, mixed>
     */
    public function institution(string $institutionId, array $range, ?string $outcome, ?string $purpose, array $data): array
    {
        $today = self::today();
        $prev = ReportPeriods::previous($range, new \DateTimeImmutable());
        $days = $range['days'];
        $span = ReportPeriods::span($range);
        $total = (int) $data['total'];
        $previous = $this->analytics->verificationTotal($prev['start'], $prev['end'], $institutionId, $outcome, $purpose);

        $unit = ReportPeriods::unit($days);
        $buckets = ReportPeriods::buckets($range['from'], $range['to'], $unit);
        $labels = ReportPeriods::labels($buckets);
        $checks = ReportPeriods::fold($data['byDay'], $buckets);
        $unverified = $this->unverifiedByPeriod(
            $range,
            $this->analytics->verificationDailyOutcomes($range['start'], $range['end'], $institutionId, $outcome, $purpose),
        );

        $purposes = [];
        foreach ($data['byPurpose'] as $code => $count) {
            $purposes[] = ['label' => (string) ($data['purposes'][$code] ?? ucfirst(str_replace('_', ' ', (string) $code))), 'value' => (int) $count];
        }
        $lookups = [];
        $topLookup = null;
        foreach (self::LOOKUP_LABELS as $code => $label) {
            if (isset($data['byLookupType'][$code])) {
                $lookups[] = ['label' => $label, 'value' => (int) $data['byLookupType'][$code]];
                if ($topLookup === null || (int) $data['byLookupType'][$code] > $topLookup[1]) {
                    $topLookup = [$code, (int) $data['byLookupType'][$code]];
                }
            }
        }

        $weekday = self::weekdayAverages($data['byDay'], $range, $today);
        $busiest = null;
        foreach ($data['byDay'] as $day => $count) {
            if ($busiest === null || (int) $count > $busiest[1]) {
                $busiest = [(string) $day, (int) $count];
            }
        }
        $purposeTitle = 'Checks by purpose';
        if ($purposes !== [] && $total > 0) {
            $top = $purposes[0];
            foreach ($purposes as $row) {
                $top = $row['value'] > $top['value'] ? $row : $top;
            }
            $purposeTitle = self::shareOf($top['value'], $total, 'checks') . ' were for ' . $top['label'];
        }
        $lookupTitle = $topLookup === null || $total === 0
            ? 'How certificates were looked up'
            : self::shareOf($topLookup[1], $total, 'lookups') . ' used ' . self::LOOKUP_PHRASES[$topLookup[0]];

        $trend = self::trendWords($total, $previous, $days);
        $filtered = $outcome !== null || $purpose !== null;
        $title = match (true) {
            $total === 0 && $filtered => 'No checks match these filters in this period.',
            $total === 0 => 'Your institution ran no checks in this period.',
            default => self::plural($total, 'check', 'checks') . ($filtered ? ' matched' : '') . ' '
                . ReportPeriods::spanWords($range, $today) . ($trend !== '' ? ', ' . $trend : '') . '.',
        };

        $verified = self::verifiedCount($data['byOutcome']);
        $lead = $total === 0
            ? 'No checks match these filters in this period.'
            : self::share($verified, $total) . ' confirmed a current or past residence; ' . Chart::number($total - $verified) . ' did not verify.';
        $completeDays = max(1, self::completeDays($range, $today));
        $countedTotal = $total - ($range['to'] >= $today ? (int) ($data['byDay'][$today] ?? 0) : 0);
        $peakIndex = $checks === [] || max($checks) === 0 ? null : (int) array_search(max($checks), $checks, true);

        return [
            'headline' => [
                'title' => $title,
                'filtered' => $filtered,
                'total' => $total,
                'delta' => self::delta($total, $previous, null),
                'sub' => self::versus($previous, $days),
                'lead' => $lead,
                'busiest' => $busiest === null ? null : [
                    'day' => (new \DateTimeImmutable($busiest[0]))->format('D j M'),
                    'count' => $busiest[1],
                ],
                'average' => $countedTotal <= 0 ? 0 : round($countedTotal / $completeDays, $countedTotal / $completeDays < 10 ? 1 : 0),
                'verified' => $verified,
                'verifiedShare' => $total > 0 ? self::share($verified, $total) : null,
            ],
            'checks' => [
                'labels' => $labels,
                'tips' => ReportPeriods::tips($buckets),
                'series' => array_sum($checks) === 0 ? [] : [['name' => 'Checks', 'values' => $checks]],
                'title' => $peakIndex === null ? 'Checks per day'
                    : 'Checks peaked at ' . Chart::number($checks[$peakIndex]) . ' ' . self::bucketWhen($unit, $labels[$peakIndex]),
                'subtitle' => ReportPeriods::subtitle($range, $unit, $buckets, $today, 'Checks'),
                'xLabel' => ReportPeriods::xLabel($unit),
                'partial' => $range['to'] >= $today,
            ],
            'unverified' => $unverified + [
                'summary' => $total > 0 ? ['value' => self::share($verified, $total), 'label' => 'verified'] : null,
            ],
            'purposes' => $purposes,
            'purposeTitle' => $purposeTitle,
            'lookups' => $lookups,
            'lookupTitle' => $lookupTitle,
            'weekdays' => $total === 0 ? [] : $weekday['averages'],
            'weekdayRows' => $weekday['rows'],
            'busiestWeekday' => $total === 0 ? null : $weekday['busiest'],
            'weekdayTitle' => $total === 0 || $weekday['busiest'] === null
                ? 'Checks by day of the week'
                : self::WEEKDAYS[array_keys($weekday['averages'])[$weekday['busiest']]] . 's are busiest: '
                    . Chart::number(array_values($weekday['averages'])[$weekday['busiest']], 1) . ' checks on average',
            'weekdaySubtitle' => 'Average checks a day for each day of the week, ' . ReportPeriods::span(self::completeRange($range, $today))
                . ($range['to'] >= $today ? ' (today left out: it is still running)' : ''),
            'lookupLabels' => self::LOOKUP_LABELS,
            'includesToday' => $range['to'] >= $today,
            'calendar' => $range['days'] >= self::CALENDAR_MIN_DAYS ? self::rangeCalendar($data['byDay'], $range, $today) : null,
        ];
    }

    /**
     * A long report range (8 weeks or more) as a calendar heatmap of checks per day: the whole weeks
     * inside the range (a leading part-week is left out, as in the weekly charts), from the report's
     * own per-day counts, so it follows the same scope and filters as every other figure.
     *
     * @param array<string, int> $byDay Y-m-d => checks in the range (already scoped and filtered)
     * @param array{from: string, to: string} $range
     * @return array{window: array<string, mixed>, busiestWeek: array{label: string, count: int}|null, weeklyAverage: float|null,
     *     weeklyAverageText: string|null, daily: array<string, int>, title: string, subtitle: string}
     */
    private static function rangeCalendar(array $byDay, array $range, string $today): array
    {
        $window = ReportPeriods::rangeCalendarWindow($range, $today);
        $daily = array_filter(
            $byDay,
            static fn (int|string $day): bool => (string) $day >= $window['from'] && (string) $day <= $window['to'],
            ARRAY_FILTER_USE_KEY,
        );
        $notes = array_filter([
            $window['trimmed'] ? 'whole weeks only' : null,
            $window['today'] ? 'today so far' : null,
        ]);

        // Monday-to-Sunday weeks, as the calendar's columns and its table: the busiest one, and the average
        // over the weeks that are complete (a week cut short by the range's end, or still running, is not).
        $mondayOf = static function (string $day): \DateTimeImmutable {
            $date = new \DateTimeImmutable($day);

            return $date->modify('-' . ((int) $date->format('N') - 1) . ' days');
        };
        $weeks = [];
        foreach ($daily as $day => $count) {
            $monday = $mondayOf((string) $day)->format('Y-m-d');
            $weeks[$monday] = ($weeks[$monday] ?? 0) + (int) $count;
        }
        // The last complete week: the week of `to` when `to` is a Sunday that is over, else the week before.
        $complete = $mondayOf($window['to']);
        if ((new \DateTimeImmutable($window['to']))->format('N') !== '7' || $window['today']) {
            $complete = $complete->modify('-1 week');
        }
        $wholeWeeks = $complete->format('Y-m-d') < $window['from']
            ? 0
            : intdiv((int) (new \DateTimeImmutable($window['from']))->diff($complete)->days, 7) + 1;
        $wholeTotal = 0;
        foreach ($weeks as $monday => $count) {
            $wholeTotal += (string) $monday <= $complete->format('Y-m-d') ? $count : 0;
        }
        $average = $wholeWeeks > 0 ? round($wholeTotal / $wholeWeeks, $wholeTotal / $wholeWeeks < 10 ? 1 : 0) : null;
        // Stable: of equal weeks, the earliest stays first.
        arsort($weeks);
        $busiestMonday = array_key_first($weeks);
        // A busiest week that is not over says so, as every running period does: "(to date)" while it
        // holds today, "(to Wed 23 Sep)" when the range ends before its Sunday.
        $busiestLabel = null;
        if ($busiestMonday !== null) {
            $monday = new \DateTimeImmutable((string) $busiestMonday);
            $busiestLabel = 'Week of ' . $monday->format('j M');
            if ($monday->format('Y-m-d') > $complete->format('Y-m-d')) {
                $busiestLabel .= $window['today'] ? ' (to date)' : ' (to ' . (new \DateTimeImmutable($window['to']))->format('D j M') . ')';
            }
        }

        return [
            'window' => $window,
            'busiestWeek' => $busiestMonday === null || $weeks[$busiestMonday] === 0 ? null : [
                'label' => (string) $busiestLabel,
                'count' => $weeks[$busiestMonday],
            ],
            'weeklyAverage' => $average,
            'weeklyAverageText' => $average === null ? null : Chart::number($average, fmod($average, 1.0) !== 0.0 ? 1 : 0),
            'daily' => array_map('intval', $daily),
            'title' => self::calendarTitle(array_map('intval', $daily), $window, $today, 'checks') ?? 'Checks per day',
            'subtitle' => 'Checks per day, ' . ReportPeriods::span($window) . ($notes !== [] ? ' (' . implode('; ', $notes) . ')' : ''),
        ];
    }

    // ------------------------------------------------------------------ landlord occupancy (rows already scoped)

    /**
     * Per-property occupancy for meters, lowest occupancy first, from the occupancy report rows.
     *
     * @param list<array<string, mixed>> $rows ReportService occupancy rows (one per lettable space)
     * @return array{properties: list<array<string, mixed>>, groups: list<array<string, mixed>>, pending: int, upcoming: int,
     *     propertyTitle: string, cities: array{title: string, categories: list<string>, series: list<array<string, mixed>>}}
     */
    public static function occupancy(array $rows): array
    {
        $properties = [];
        $cities = [];
        $pending = 0;
        $upcoming = 0;
        foreach ($rows as $row) {
            $stand = (string) $row['stand_number'];
            $properties[$stand] ??= [
                'stand' => $stand,
                'city' => (string) $row['city'],
                'endorsement' => (string) $row['endorsement_status'],
                'spaces' => 0,
                'occupied' => 0,
                'pending' => 0,
                'upcoming' => 0,
            ];
            $properties[$stand]['spaces']++;
            $properties[$stand]['occupied'] += $row['occupied'] ? 1 : 0;
            $properties[$stand]['pending'] += (int) $row['pending'];
            $properties[$stand]['upcoming'] += count($row['upcoming']);
            $city = (string) $row['city'];
            $cities[$city] ??= ['occupied' => 0, 'vacant' => 0];
            $cities[$city][$row['occupied'] ? 'occupied' : 'vacant']++;
            $pending += (int) $row['pending'];
            $upcoming += count($row['upcoming']);
        }
        $list = array_values($properties);
        usort($list, static fn (array $a, array $b): int => [$a['occupied'] / max(1, $a['spaces']), $a['stand']]
            <=> [$b['occupied'] / max(1, $b['spaces']), $b['stand']]);
        // Cities with the most lettable spaces first.
        uksort($cities, static fn (string $a, string $b): int => [array_sum($cities[$b]), $a] <=> [array_sum($cities[$a]), $b]);

        // Takeaways: which properties have room, and where the vacant spaces are.
        $withRoom = count(array_filter($list, static fn (array $p): bool => $p['occupied'] < $p['spaces']));
        $vacant = array_sum(array_column($cities, 'vacant'));
        $vacantCities = array_filter(array_map(static fn (array $c): int => $c['vacant'], $cities));
        arsort($vacantCities);
        $topCity = (string) array_key_first($vacantCities);
        $cityTitle = match (true) {
            $cities === [] => 'Occupancy by city',
            $vacant === 0 => 'Every lettable space is occupied',
            count($vacantCities) === 1 => ($vacant === 1 ? 'The one vacant space is' : 'All ' . Chart::number($vacant) . ' vacant spaces are')
                . ' in ' . $topCity,
            count(array_keys($vacantCities, $vacantCities[$topCity], true)) > 1 => self::plural($vacant, 'vacant space', 'vacant spaces')
                . ' across ' . Chart::number(count($vacantCities)) . ' cities',
            default => Chart::number($vacantCities[$topCity]) . ' of ' . self::plural($vacant, 'vacant space', 'vacant spaces') . ' '
                . ($vacantCities[$topCity] === 1 ? 'is' : 'are') . ' in ' . $topCity,
        };

        return [
            'properties' => $list,
            'groups' => self::occupancyGroups($rows),
            'withRoom' => $withRoom,
            'pending' => $pending,
            'upcoming' => $upcoming,
            'propertyTitle' => match (true) {
                $list === [] => 'Occupancy by property',
                $withRoom === 0 => 'Every property is fully occupied',
                default => Chart::number($withRoom) . ' of ' . self::plural(count($list), 'property', 'properties') . ' '
                    . ($withRoom === 1 ? 'has' : 'have') . ' space to let',
            },
            'cities' => [
                'title' => $cityTitle,
                'categories' => array_map('strval', array_keys($cities)),
                // "A tenant lives there" is status good on every landlord page (the dashboard's city chart and
                // the property meters); vacant is the neutral grey. Empty series are dropped from the legend.
                'series' => self::dropEmpty([
                    ['name' => 'Occupied', 'values' => array_column($cities, 'occupied'), 'status' => 'good'],
                    ['name' => 'Vacant', 'values' => array_column($cities, 'vacant'), 'slot' => 'other'],
                ]),
            ],
        ];
    }

    /**
     * The occupancy record table grouped by property: one heading per property (its name as a name, not
     * the registry spelling, its address and how many of its spaces are occupied), then its spaces in
     * natural order (the whole property first, then "Room 2" before "Room 10").
     *
     * @param list<array<string, mixed>> $rows ReportService occupancy rows, in property order
     * @return list<array{name: string, stand: string, address: string, endorsement: string, spaces: int, occupied: int,
     *     rows: list<array<string, mixed>>}>
     */
    private static function occupancyGroups(array $rows): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $stand = (string) $row['stand_number'];
            $groups[$stand] ??= [
                'name' => LandlordPropertyName::display($stand),
                'stand' => $stand,
                'address' => trim((string) $row['address']) . ', ' . (string) $row['city'],
                'endorsement' => (string) $row['endorsement_status'],
                'spaces' => 0,
                'occupied' => 0,
                'rows' => [],
            ];
            $groups[$stand]['spaces']++;
            $groups[$stand]['occupied'] += $row['occupied'] ? 1 : 0;
            $groups[$stand]['rows'][] = $row + ['unit_label' => $row['unit'] ?? 'Whole property'];
        }
        $isUnit = static fn (array $row): int => $row['unit'] !== null && $row['unit'] !== 'Whole property' ? 1 : 0;
        foreach (array_keys($groups) as $stand) {
            usort(
                $groups[$stand]['rows'],
                static fn (array $a, array $b): int => $isUnit($a) <=> $isUnit($b)
                    ?: strnatcasecmp((string) $a['unit_label'], (string) $b['unit_label']),
            );
        }

        return array_values($groups);
    }

    // ------------------------------------------------------------------ timeline rails (rows already scoped)

    /**
     * Milestones of one tenancy for a .timeline-rail, from its status history (or its dates when
     * no history was recorded).
     *
     * @param array<string, mixed> $tenancy presented tenancy
     * @param list<array<string, mixed>> $history status changes, oldest first
     * @return list<array{label: string, date: string|null, state: string}>
     */
    public static function tenancyRail(array $tenancy, array $history, string $today): array
    {
        $milestones = [
            'draft' => 'Drafted',
            'awaiting_tenant_confirmation' => 'Invitation sent',
            'active' => 'Confirmed by tenant',
            'disputed' => 'Disputed',
            'ended' => 'Ended',
            'terminated' => 'Terminated',
            'rejected' => 'Invitation declined',
        ];
        $items = [];
        foreach ($history as $change) {
            $to = (string) $change['to_status'];
            $label = $milestones[$to] ?? ucfirst(str_replace('_', ' ', $to));
            if ($to === 'active' && $change['from_status'] === 'disputed') {
                $label = 'Dispute resolved';
            }
            $items[] = ['label' => $label, 'date' => substr((string) $change['created_at'], 0, 10), 'state' => 'done'];
        }
        if ($items === []) {
            if ($tenancy['confirmed_at'] !== null) {
                $items[] = ['label' => 'Confirmed by tenant', 'date' => substr((string) $tenancy['confirmed_at'], 0, 10), 'state' => 'done'];
            }
            if ($tenancy['ended_at'] !== null) {
                $items[] = [
                    'label' => $milestones[$tenancy['status']] ?? 'Ended',
                    'date' => substr((string) $tenancy['ended_at'], 0, 10),
                    'state' => 'done',
                ];
            }
        }
        if (count($items) > 6) {
            $items = array_merge([$items[0]], array_slice($items, -5));
        }

        $status = (string) $tenancy['status'];
        if (in_array($status, ['draft', 'awaiting_tenant_confirmation', 'active', 'disputed'], true) && $items !== []) {
            $items[count($items) - 1]['state'] = 'current';
        }
        if (in_array($status, ['awaiting_tenant_confirmation', 'active', 'disputed'], true) && (string) $tenancy['start_date'] > $today) {
            $items[] = ['label' => 'Tenancy starts', 'date' => (string) $tenancy['start_date'], 'state' => 'upcoming'];
        }
        if (in_array($status, ['active', 'disputed'], true) && $tenancy['end_date'] !== null && (string) $tenancy['end_date'] >= $today) {
            $items[] = ['label' => 'Agreed end date', 'date' => (string) $tenancy['end_date'], 'state' => 'upcoming'];
        }

        return $items;
    }

    /**
     * A short rail for one tenancy in a property's history: moved in, then present / moved out.
     *
     * @param array<string, mixed> $t presented tenancy
     * @return list<array{label: string, date: string|null, state: string}>
     */
    public static function tenancySpanRail(array $t, string $today): array
    {
        $start = (string) $t['start_date'];
        $created = $t['created_at'] !== null ? substr((string) $t['created_at'], 0, 10) : null;

        return match ((string) $t['status']) {
            'draft' => [['label' => 'Drafted', 'date' => $created, 'state' => 'current']],
            'awaiting_tenant_confirmation' => [
                ['label' => 'Invitation sent', 'date' => $created, 'state' => 'current'],
                ['label' => 'Tenancy starts', 'date' => $start, 'state' => 'upcoming'],
            ],
            'rejected' => [
                ['label' => 'Invitation sent', 'date' => $created, 'state' => 'done'],
                ['label' => 'Invitation declined', 'date' => self::day($t['rejected_at']), 'state' => 'done'],
            ],
            'ended', 'terminated' => [
                ['label' => 'Moved in', 'date' => $start, 'state' => 'done'],
                [
                    'label' => $t['status'] === 'terminated' ? 'Terminated' : 'Moved out',
                    'date' => $t['moved_out_on'] ?? $t['end_date'] ?? ($t['ended_at'] !== null ? substr((string) $t['ended_at'], 0, 10) : null),
                    'state' => 'done',
                ],
            ],
            default => $start > $today
                ? [['label' => 'Confirmed', 'date' => self::day($t['confirmed_at']), 'state' => 'current'],
                    ['label' => 'Moves in', 'date' => $start, 'state' => 'upcoming']]
                : array_merge(
                    [
                        ['label' => 'Moved in', 'date' => $start, 'state' => 'done'],
                        ['label' => $t['status'] === 'disputed' ? 'Disputed' : 'Living here now', 'date' => null, 'state' => 'current'],
                    ],
                    $t['end_date'] !== null && (string) $t['end_date'] >= $today
                        ? [['label' => 'Agreed end date', 'date' => (string) $t['end_date'], 'state' => 'upcoming']]
                        : [],
                ),
        };
    }

    /**
     * A tenant's residences as a rail, oldest first (at most the latest six).
     *
     * @param list<array<string, mixed>> $tenancies presented confirmed tenancies, newest first
     * @return list<array{label: string, from: string, to: string|null, state: string, status: string}>
     */
    public static function residenceRail(array $tenancies, string $today): array
    {
        $items = [];
        foreach (array_reverse($tenancies) as $t) {
            $place = trim((string) ($t['locality'] ?? ''));
            $city = (string) $t['city'];
            $label = $place !== '' && strcasecmp($place, $city) !== 0 ? $place . ', ' . $city : $city;
            $started = (string) $t['start_date'] <= $today;
            $closed = in_array($t['status'], ['ended', 'terminated'], true);
            $items[] = [
                'label' => $label,
                'from' => (string) $t['start_date'],
                'to' => $closed ? ($t['moved_out_on'] ?? $t['end_date'] ?? self::day($t['ended_at'])) : null,
                'state' => $closed ? 'done' : ($started ? 'current' : 'upcoming'),
                'status' => (string) $t['status'],
            ];
        }

        return array_slice($items, -6);
    }

    // ------------------------------------------------------------------ helpers

    /**
     * Checks per institution, busiest first. Rows are the institutions that made checks (a suspended
     * one is labelled so); an institution allowed to check that made none is named in the subtitle,
     * never drawn as an empty bar or folded into "Other". Past MAX_ROWS the tail of checking
     * institutions folds into one "Other institutions (n)" row.
     *
     * @param array{from: string, to: string, start: string, end: string, days: int} $range
     * @return array{rows: list<array{label: string, value: int}>, title: string, subtitle: string, idle: list<string>}
     */
    private function byInstitution(array $range, int $checksNow, string $span): array
    {
        $institutions = $this->analytics->verificationsByInstitution($range['start'], $range['end']);
        $active = array_values(array_filter($institutions, static fn (array $i): bool => $i['total'] > 0));
        $idle = array_values(array_map(
            static fn (array $i): string => $i['name'],
            array_filter($institutions, static fn (array $i): bool => $i['total'] === 0),
        ));
        $rows = [];
        foreach (array_slice($active, 0, count($active) > self::MAX_ROWS ? self::MAX_ROWS - 1 : self::MAX_ROWS) as $institution) {
            $rows[] = [
                'label' => $institution['name'] . ($institution['status'] === 'suspended' ? ' (suspended)' : ''),
                'value' => $institution['total'],
            ];
        }
        if (count($active) > self::MAX_ROWS) {
            $rest = array_slice($active, self::MAX_ROWS - 1);
            $rows[] = ['label' => 'Other institutions (' . count($rest) . ')', 'value' => array_sum(array_column($rest, 'total'))];
        }

        $subtitle = 'Checks per institution, ' . $span . '.';
        if ($idle !== []) {
            $named = array_slice($idle, 0, count($idle) > self::MAX_NAMED ? self::MAX_NAMED - 1 : self::MAX_NAMED);
            if (count($idle) > count($named)) {
                $named[] = Chart::number(count($idle) - count($named)) . ' more';
            }
            $subtitle .= ' No checks from ' . self::listWords($named) . '.';
        }

        return [
            'rows' => $rows,
            'title' => $active === [] || $checksNow === 0
                ? 'Checks per institution'
                : $active[0]['name'] . ' ran the most checks: ' . Chart::number($active[0]['total']) . ' of ' . Chart::number($checksNow),
            'subtitle' => $subtitle,
            'idle' => $idle,
        ];
    }

    /**
     * Checks that did not verify per whole period, as status series (empty series dropped), with a
     * takeaway title naming the commonest failure.
     *
     * @param array{from: string, to: string, days: int} $range
     * @param list<array{day: string, outcome: string, total: int}> $rows
     * @return array{categories: list<string>, tips: list<string>, series: list<array<string, mixed>>, title: string, subtitle: string,
     *     xLabel: string, partial: bool, yMax: int}
     */
    private function unverifiedByPeriod(array $range, array $rows): array
    {
        $today = self::today();
        $unit = ReportPeriods::unit($range['days'], true);
        $buckets = ReportPeriods::buckets($range['from'], $range['to'], $unit);
        $daily = array_fill_keys(array_keys(self::UNVERIFIED), []);
        $totals = array_fill_keys(array_keys(self::UNVERIFIED), 0);
        $folded = false;
        foreach ($rows as $row) {
            $outcome = $row['outcome'] === 'not_verified' ? 'no_match' : $row['outcome'];
            $folded = $folded || ($row['outcome'] === 'not_verified' && $row['total'] > 0);
            if (isset($daily[$outcome])) {
                $daily[$outcome][$row['day']] = ($daily[$outcome][$row['day']] ?? 0) + $row['total'];
                $totals[$outcome] += $row['total'];
            }
        }
        $series = [];
        foreach (self::UNVERIFIED as $outcome => [$name, $status]) {
            $series[] = [
                'name' => $outcome === 'no_match' && $folded ? InstitutionCheckLabels::NOT_CONFIRMED : $name,
                'status' => $status,
                'values' => ReportPeriods::fold($daily[$outcome], $buckets),
            ];
        }

        return [
            'categories' => ReportPeriods::labels($buckets),
            'tips' => ReportPeriods::tips($buckets),
            'series' => self::dropEmpty($series),
            'title' => self::failureTitle($totals, 'Checks that did not verify', $folded),
            'subtitle' => ReportPeriods::subtitle($range, $unit, $buckets, $today, 'Checks that did not verify'),
            'xLabel' => ReportPeriods::xLabel($unit),
            'partial' => $range['to'] >= $today,
            'yMax' => self::COUNT_SCALE_FLOOR,
        ];
    }

    /**
     * The checks that did not verify as one status stack (fixed order; empty outcomes dropped), with the
     * verified share for the caption: the dominant verified block is summarised, not drawn.
     *
     * @param array<string, int> $byOutcome
     * @return array{categories: list<string>, series: list<array<string, mixed>>, total: int,
     *     summary: array{value: string, label: string}|null, title: string, subtitle: string}
     */
    private static function unverifiedMix(array $byOutcome, string $span): array
    {
        $total = array_sum($byOutcome);
        $folded = (int) ($byOutcome['not_verified'] ?? 0) > 0;
        $series = [];
        $totals = [];
        foreach (self::UNVERIFIED as $outcome => [$name, $status]) {
            $count = (int) ($byOutcome[$outcome] ?? 0) + ($outcome === 'no_match' ? (int) ($byOutcome['not_verified'] ?? 0) : 0);
            $series[] = [
                'name' => $outcome === 'no_match' && $folded ? InstitutionCheckLabels::NOT_CONFIRMED : $name,
                'status' => $status,
                'values' => [$count],
            ];
            $totals[$outcome] = $count;
        }
        $failed = $total - self::verifiedCount($byOutcome);

        return [
            'categories' => ['Did not verify'],
            'series' => self::dropEmpty($series),
            'total' => $failed,
            'summary' => $total > 0 ? ['value' => self::share(self::verifiedCount($byOutcome), $total), 'label' => 'verified'] : null,
            'title' => self::failureTitle($totals, 'Institutional checks that did not verify', $folded),
            'subtitle' => self::plural($failed, 'check', 'checks') . ' that did not verify, by outcome, ' . $span,
        ];
    }

    /**
     * "Expired certificates were the most common failure: 8 of 15" (or the plain label when nothing failed).
     *
     * @param array<string, int> $totals unverified outcome => count
     * @param bool $folded whether the no-match count includes consent checks that were not confirmed
     */
    private static function failureTitle(array $totals, string $fallback, bool $folded = false): string
    {
        $failed = array_sum($totals);
        if ($failed === 0) {
            return $fallback;
        }
        arsort($totals);
        $top = (string) array_key_first($totals);
        $ties = count(array_filter($totals, static fn (int $n): bool => $n === $totals[$top]));
        if ($ties > 1) {
            return self::plural($failed, 'check', 'checks') . ' did not verify';
        }

        [$one, $many] = $top === 'no_match' && $folded ? self::NOT_CONFIRMED_SUBJECTS : self::UNVERIFIED_SUBJECTS[$top];

        return match (true) {
            $failed === 1 => 'The one check that did not verify was ' . $one,
            $totals[$top] === $failed => 'All ' . Chart::number($failed) . ' checks that did not verify were ' . $many,
            default => ucfirst($many) . ' were the most common failure: ' . Chart::number($totals[$top]) . ' of ' . Chart::number($failed),
        };
    }

    /**
     * Where this period's records stand today: for properties, tenancies and certificate requests
     * created in the range, how many are still open (waiting on someone, drafted or disputed) out of
     * those created. Shown as ink meters with the settled breakdown underneath: the open share is the
     * story, and no saturated block dominates the panel.
     *
     * @param array<string, int> $properties endorsement_status => count
     * @param array<string, int> $tenancies status => count
     * @param array<string, int> $requests status => count
     * @return array{rows: list<array<string, mixed>>, title: string, subtitle: string}
     */
    private static function standing(array $properties, array $tenancies, array $requests, string $span): array
    {
        $sum = static fn (array $map, string ...$keys): int => array_sum(array_map(static fn (string $k): int => (int) ($map[$k] ?? 0), $keys));
        $types = [
            [
                'label' => 'Properties registered',
                'noun' => ['new property', 'new properties'],
                'created' => array_sum(array_map('intval', $properties)),
                'open' => $sum($properties, 'pending'),
                'openText' => 'waiting for endorsement',
                'settled' => ['endorsed' => $sum($properties, 'endorsed'), 'rejected' => $sum($properties, 'rejected')],
            ],
            [
                'label' => 'Tenancies created',
                'noun' => ['new tenancy', 'new tenancies'],
                'created' => array_sum(array_map('intval', $tenancies)),
                'open' => $sum($tenancies, 'draft', 'awaiting_tenant_confirmation', 'disputed'),
                'openText' => 'drafted, disputed or waiting for the tenant',
                'settled' => [
                    'active' => $sum($tenancies, 'active'),
                    'ended' => $sum($tenancies, 'ended', 'terminated'),
                    'declined' => $sum($tenancies, 'rejected'),
                ],
            ],
            [
                'label' => 'Certificate requests',
                'noun' => ['certificate request', 'certificate requests'],
                'created' => array_sum(array_map('intval', $requests)),
                'open' => $sum($requests, 'requested', 'under_review', 'more_info_requested'),
                'openText' => 'waiting for a decision or more information',
                'settled' => ['approved' => $sum($requests, 'approved'), 'rejected' => $sum($requests, 'rejected')],
            ],
        ];
        $rows = [];
        $top = null;
        foreach ($types as $type) {
            $settled = [];
            foreach ($type['settled'] as $word => $n) {
                if ($n > 0) {
                    $settled[] = Chart::number($n) . ' ' . $word;
                }
            }
            $rows[] = [
                'label' => $type['label'],
                'open' => $type['open'],
                'created' => $type['created'],
                'valueText' => $type['created'] === 0 ? 'None' : Chart::number($type['open']) . ' of ' . Chart::number($type['created']) . ' open',
                'hint' => match (true) {
                    $type['created'] === 0 => 'None created in this period',
                    $settled === [] => 'All ' . $type['openText'],
                    default => 'Settled: ' . implode(', ', $settled),
                },
            ];
            if ($type['open'] > 0 && ($top === null || $type['open'] > $top['open'])) {
                $top = $type;
            }
        }
        $created = array_sum(array_column($rows, 'created'));

        return [
            'rows' => $created === 0 ? [] : $rows,
            'title' => match (true) {
                $created === 0 => "Where this period's records stand today",
                $top === null => 'Everything created in this period is settled',
                default => Chart::number($top['open']) . ' of ' . Chart::number($top['created']) . ' '
                    . ($top['created'] === 1 ? $top['noun'][0] : $top['noun'][1]) . ' ' . ($top['open'] === 1 ? 'is' : 'are') . ' still open',
            },
            'subtitle' => 'Records created ' . $span . ', by where they stand today',
        ];
    }

    /**
     * Average checks a day for each weekday, over the whole days of the range (today, still running,
     * is left out). Each weekday is divided by how many times it occurs, so a range with five Thursdays
     * and four Mondays does not invent a Thursday peak. One busiest weekday is emphasised; a tie
     * emphasises none.
     *
     * @param array<string, int> $byDay Y-m-d => checks
     * @param array{from: string, to: string} $range
     * @return array{averages: array<string, float>, rows: list<array{day: string, days: int, checks: int, average: float|null}>, busiest: int|null}
     */
    private static function weekdayAverages(array $byDay, array $range, string $today): array
    {
        $occurrences = array_fill_keys(array_keys(self::WEEKDAYS), 0);
        $totals = array_fill_keys(array_keys(self::WEEKDAYS), 0);
        $complete = self::completeRange($range, $today);
        if ($complete['from'] <= $complete['to']) {
            $day = new \DateTimeImmutable($complete['from']);
            $last = new \DateTimeImmutable($complete['to']);
            for (; $day <= $last; $day = $day->modify('+1 day')) {
                $occurrences[$day->format('D')]++;
            }
        }
        foreach ($byDay as $day => $count) {
            if ((string) $day >= $complete['from'] && (string) $day <= $complete['to']) {
                $totals[(new \DateTimeImmutable((string) $day))->format('D')] += (int) $count;
            }
        }
        $averages = [];
        $rows = [];
        foreach (self::WEEKDAYS as $short => $long) {
            $average = $occurrences[$short] > 0 ? round($totals[$short] / $occurrences[$short], 1) : null;
            if ($average !== null) {
                $averages[$short] = $average;
            }
            $rows[] = ['day' => $long, 'days' => $occurrences[$short], 'checks' => $totals[$short], 'average' => $average];
        }
        $busiest = null;
        if ($averages !== [] && max($averages) > 0 && count(array_keys($averages, max($averages), true)) === 1) {
            $busiest = (int) array_search(max($averages), array_values($averages), true);
        }

        return ['averages' => $averages, 'rows' => $rows, 'busiest' => $busiest];
    }

    /**
     * The whole days of a range: the range itself, or up to yesterday when it reaches today or later.
     *
     * @param array{from: string, to: string} $range
     * @return array{from: string, to: string}
     */
    private static function completeRange(array $range, string $today): array
    {
        $yesterday = (new \DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d');

        return ['from' => $range['from'], 'to' => $range['to'] >= $today ? $yesterday : $range['to']];
    }

    /**
     * @param array{from: string, to: string} $range
     */
    private static function completeDays(array $range, string $today): int
    {
        $complete = self::completeRange($range, $today);
        if ($complete['from'] > $complete['to']) {
            return 0;
        }

        return (int) (new \DateTimeImmutable($complete['from']))->diff(new \DateTimeImmutable($complete['to']))->days + 1;
    }

    /**
     * "Requests outpaced certificates issued, 12 to 4" and its variants.
     */
    private static function paceTitle(int $requests, int $issued): string
    {
        return match (true) {
            $requests === 0 && $issued === 0 => 'Certificate requests and certificates issued',
            $requests > $issued => 'Requests outpaced certificates issued, ' . Chart::number($requests) . ' to ' . Chart::number($issued),
            $issued > $requests => 'Certificates issued outpaced new requests, ' . Chart::number($issued) . ' to ' . Chart::number($requests),
            default => 'Certificates issued kept pace with requests: ' . Chart::number($issued) . ' each',
        };
    }

    /**
     * When a bucket was: "on 21 Sep" for a day, "in the week ending 21 Sep" for a week.
     */
    private static function bucketWhen(string $unit, string $label): string
    {
        return match ($unit) {
            ReportPeriods::WEEK => 'in the week ending ' . $label,
            ReportPeriods::FOUR_WEEKS => 'in the 4 weeks ending ' . $label,
            default => 'on ' . $label,
        };
    }

    /**
     * @param list<array<string, mixed>> $series
     * @return list<array<string, mixed>>
     */
    private static function dropEmpty(array $series): array
    {
        return array_values(array_filter($series, static fn (array $s): bool => array_sum($s['values']) > 0));
    }

    /**
     * @param array<string, int> $byOutcome
     */
    private static function verifiedCount(array $byOutcome): int
    {
        return array_sum(array_map(static fn (string $o): int => (int) ($byOutcome[$o] ?? 0), self::VERIFIED));
    }

    /**
     * A share as text: "89%" (one decimal under 10%, "<1%" for a sliver).
     */
    public static function share(int|float $part, int|float $whole): string
    {
        if ($whole <= 0) {
            return '0%';
        }
        $pct = $part / $whole * 100;
        if ($pct > 0 && $pct < 0.5) {
            return '<1%';
        }

        return Chart::number($pct, $pct < 10 ? 1 : 0) . '%';
    }

    /**
     * A share for a takeaway: "90% of checks" once the whole is ten or more, "4 of 5 checks" below that.
     */
    private static function shareOf(int $part, int $whole, string $noun): string
    {
        return $whole >= 10 ? self::share($part, $whole) . ' of ' . $noun : Chart::number($part) . ' of ' . Chart::number($whole) . ' ' . $noun;
    }

    /**
     * Delta options for a hero or stat tile: a percentage once both figures are 10 or more, the plain
     * difference below that (a change from 3 to 4 is "+1", not "+33%"). $percent forces the unit, so a
     * row of figures shares one. Empty when there is nothing to compare with or nothing changed (the
     * words beside it say "Level with …" instead of a "0" pill).
     *
     * @return array{delta?: int|float, deltaSuffix?: string, deltaGood?: bool}
     */
    public static function delta(int $current, int $previous, ?bool $upIsGood, ?bool $percent = null): array
    {
        $diff = $current - $previous;
        if ($previous <= 0 || $diff === 0) {
            return [];
        }
        $percent ??= $current >= 10 && $previous >= 10;
        $opts = $percent
            ? ['delta' => (int) round($diff / $previous * 100), 'deltaSuffix' => '%']
            : ['delta' => $diff, 'deltaSuffix' => ''];
        if ($opts['delta'] === 0) {
            return [];
        }
        if ($upIsGood !== null) {
            $opts['deltaGood'] = ($diff > 0) === $upIsGood;
        }

        return $opts;
    }

    /**
     * Whether a row of [current, previous] pairs can all show a percentage delta (both ten or more,
     * or nothing to compare); otherwise the whole row shows plain differences.
     *
     * @param list<array{0: int, 1: int}> $pairs
     */
    private static function percentAllowed(array $pairs): bool
    {
        foreach ($pairs as [$current, $previous]) {
            if ($previous > 0 && $current !== $previous && ($current < 10 || $previous < 10)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The words beside a delta: the previous figure itself, "vs 12 in the previous 30 days".
     */
    private static function versus(int $previous, int $days): string
    {
        return ($previous === 0 ? 'None' : 'vs ' . Chart::number($previous)) . ' in the previous ' . $days . ' ' . ($days === 1 ? 'day' : 'days');
    }

    /**
     * The change in words for a headline: a percentage when both figures are ten or more ("up 18% on
     * the previous 30 days"), otherwise the previous count ("up from 2 in the previous 30 days").
     */
    private static function trendWords(int $current, int $previous, int $days): string
    {
        $period = 'the previous ' . $days . ' ' . ($days === 1 ? 'day' : 'days');

        return match (true) {
            $previous === 0 && $current === 0 => '',
            $previous === 0 => 'none in ' . $period,
            $current >= 10 && $previous >= 10 => ReportPeriods::trend($current, $previous, $days),
            $current === $previous => 'level with ' . $period,
            default => ($current > $previous ? 'up' : 'down') . ' from ' . Chart::number($previous) . ' in ' . $period,
        };
    }

    /**
     * "1 sign-in", "12 sign-ins".
     */
    private static function plural(int $n, string $one, string $many): string
    {
        return Chart::number($n) . ' ' . ($n === 1 ? $one : $many);
    }

    /**
     * "no lockouts", "1 lockout", "3 lockouts".
     */
    private static function pluralOrNo(int $n, string $one, string $many): string
    {
        return $n === 0 ? 'no ' . $many : self::plural($n, $one, $many);
    }

    /**
     * "a, b and c".
     *
     * @param list<string> $items
     */
    private static function listWords(array $items): string
    {
        if (count($items) <= 1) {
            return implode('', $items);
        }

        return implode(', ', array_slice($items, 0, -1)) . ' and ' . $items[count($items) - 1];
    }

    /**
     * Lower-case a label except for an all-capitals acronym ("ZRP" stays).
     */
    private static function lower(string $label): string
    {
        return preg_match('/^[A-Z]{2,}\b/', $label) === 1 ? $label : lcfirst($label);
    }

    /**
     * The Y-m-d day of a timestamp, or null.
     */
    private static function day(mixed $timestamp): ?string
    {
        return $timestamp !== null ? substr((string) $timestamp, 0, 10) : null;
    }

    private static function today(): string
    {
        return (new \DateTimeImmutable('today'))->format('Y-m-d');
    }

    /**
     * Nearest-rank percentile of a list of numbers, or null when empty.
     *
     * @param list<float> $values
     */
    public static function percentile(array $values, int $p): ?float
    {
        if ($values === []) {
            return null;
        }
        sort($values);
        if ($p === 50) {
            $n = count($values);
            $mid = intdiv($n, 2);

            return $n % 2 === 1 ? $values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2;
        }

        return $values[max(0, (int) ceil($p / 100 * count($values)) - 1)];
    }

    /**
     * A duration in hours in words: "under an hour", "24 hours", "6.4 days" (days from 48 hours on).
     */
    public static function duration(float $hours): string
    {
        return match (true) {
            $hours < 1 => 'under an hour',
            $hours < 48 => Chart::number(round($hours)) . ((int) round($hours) === 1 ? ' hour' : ' hours'),
            default => Chart::number(round($hours / 24, 1), 1) . ' days',
        };
    }

    /**
     * A duration for a caption summary: "9 h", "24 h", "6.4 days".
     */
    public static function durationShort(float $hours): string
    {
        return $hours < 48 ? Chart::number($hours, 1) . ' h' : Chart::number(round($hours / 24, 1), 1) . ' days';
    }

    /**
     * A duration as a stat figure and its unit: [24, 'h'] or [6.4, 'days'].
     *
     * @return array{0: float|int, 1: string}
     */
    public static function durationFigure(float $hours): array
    {
        return $hours < 48 ? [round($hours, 1), 'h'] : [round($hours / 24, 1), 'days'];
    }

    /**
     * A duration in a report table: "10.8 h" below 48 hours, "6.4 days" from there on.
     */
    public static function durationCell(?float $hours): string
    {
        return match (true) {
            $hours === null => "\u{2014}",
            $hours < 48 => number_format($hours, 1) . ' h',
            default => number_format($hours / 24, 1) . ' days',
        };
    }
}
