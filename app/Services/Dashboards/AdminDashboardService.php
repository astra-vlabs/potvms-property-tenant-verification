<?php

declare(strict_types=1);

namespace App\Services\Dashboards;

use App\Core\AuthUser;
use App\Core\Database;
use App\Repositories\AdminStatsRepository;
use App\Repositories\Analytics\AdminAnalyticsRepository;
use App\Services\Audit;
use App\Services\Chain\ChainHealthService;
use App\Services\Guards\PlatformGuard;

/**
 * The platform administrator's command centre (§5.14, with the §5.12 verification activity and
 * management summary figures): the work queues with their oldest item, platform KPIs, the platform's
 * pulse (checks on every day of 26 weeks, AdminCheckPulse), check outcomes, the certificate pipeline
 * (requests and certificates per month), turnaround, accounts and institutions, and recent activity.
 *
 * Everything is platform-wide aggregate data the administrator already sees on the admin, report and
 * audit pages; the only personal data are the activity feed's actor names and references, as /audit
 * shows them. One guard call, one transaction, one audit entry (admin.dashboard.view) as before.
 */
final class AdminDashboardService
{
    /**
     * The administrator's queues, most pressing tier first: tier 1 blocks a person (a tenant cannot
     * confirm a tenancy or get a certificate), tier 2 waits for a decision, tier 3 is housekeeping and
     * tier 0 is shown for oversight only (administrators cannot edit tenancies, §4.2).
     * key => [label, hint, icon, path, query, tier, focus title (one), focus title (many), focus lead, action, illustration]
     */
    public const QUEUES = [
        'identity_checks' => [
            'Identity checks', 'Tenants waiting for an identity check', 'id-card', '/admin/identity', [], 1,
            '1 tenant is waiting for an identity check.', '%d tenants are waiting for an identity check.',
            'A tenant cannot confirm a tenancy until their identity has been checked against their document.',
            'Review identity checks', 'identity-check',
        ],
        'certificate_requests' => [
            'Certificate requests', 'Requests to approve or decline', 'inbox', '/admin/verification-requests', [], 1,
            '1 certificate request is waiting for a decision.', '%d certificate requests are waiting for a decision.',
            'Each one is a tenant waiting for proof of residence they can share with a bank, school or employer.',
            'Review certificate requests', 'step-issue-certificate',
        ],
        'identity_changes' => [
            'Identity changes', 'Change requests to approve or decline', 'user-check', '/admin/identity', [], 2,
            '1 identity change is waiting for a decision.', '%d identity changes are waiting for a decision.',
            'Tenants cannot edit a checked identity themselves: every change waits for you.',
            'Decide identity changes', 'identity-check',
        ],
        'endorsements' => [
            'Property endorsement', 'Stands awaiting council endorsement', 'building', '/admin/properties', ['status' => 'pending'], 2,
            '1 property is waiting for endorsement.', '%d properties are waiting for endorsement.',
            'Certificates can be issued only for properties the council has endorsed.',
            'Review properties', 'step-register-property',
        ],
        'rating_disputes' => [
            'Rating disputes', 'Disputes raised by tenants', 'flag', '/admin/ratings', [], 2,
            '1 rating dispute is waiting for a decision.', '%d rating disputes are waiting for a decision.',
            'A disputed rating is left out of every average until you decide it.',
            'Decide rating disputes', 'step-invite-tenant',
        ],
        'rating_comments' => [
            'Rating comments', 'Landlord comments to moderate', 'star', '/admin/ratings', [], 2,
            '1 rating comment is waiting for moderation.', '%d rating comments are waiting for moderation.',
            'A landlord\'s comment is shown only after a moderator approves it.',
            'Moderate comments', 'feature-notice',
        ],
        'flagged_accounts' => [
            'Access review', 'Inactive accounts flagged for review', 'user-check', '/admin/users/review', [], 3,
            '1 account is flagged for access review.', '%d accounts are flagged for access review.',
            'They have not signed in for the configured period. Confirm each is still needed, or suspend it.',
            'Review access', 'feature-audit',
        ],
        'tenancy_disputes' => [
            'Disputed tenancies', 'For the landlord and tenant to resolve', 'alert-triangle', null, [], 0,
            '', '', '', '', '',
        ],
    ];

    /**
     * Role keys in the order the accounts chart lists them. Their labels are the management reports'
     * (ReportAnalytics::ROLE_LABELS), so a role reads the same on the dashboard and on /admin/reports.
     */
    public const ROLES = [
        'tenant',
        'landlord',
        'institution.verifier',
        'institution.officer',
        'institution.supervisor',
        'institution.auditor',
        'platform_admin',
    ];

    /**
     * Turnaround measures: hours within which a decision counts as prompt (a measure, not a target). An
     * item still waiting beyond that limit is already a miss, so it counts against the share as well.
     */
    public const IDENTITY_HOURS = 48;
    public const CERTIFICATE_HOURS = 72;
    public const TURNAROUND_DAYS = 90;
    public const EXPIRY_DAYS = 30;

    public function __construct(
        private readonly AdminStatsRepository $stats,
        private readonly AdminAnalyticsRepository $analytics,
        private readonly AdminDashboardFeed $feed,
        private readonly PlatformGuard $guard,
        private readonly Audit $audit,
        private readonly Database $db,
        private readonly ChainHealthService $chainHealth,
    ) {
    }

    /**
     * Everything the dashboard shows. Audited as admin.dashboard.view with the queue sizes.
     *
     * @return array<string, mixed>
     */
    public function overview(AuthUser $admin): array
    {
        $this->guard->authorize($admin, 'dashboard.view', []);

        return $this->db->transaction(function () use ($admin): array {
            $now = $this->db->now();
            $queues = $this->queues($now);
            $focus = null;
            foreach ($queues as $queue) {
                if ($queue['tier'] > 0 && $queue['count'] > 0) {
                    $focus = $queue;
                    break;
                }
            }

            $pulse = $this->pulse($now);
            $data = [
                'generated_at' => $now,
                'queues' => $queues,
                'focus' => $focus,
                'waiting' => [
                    'items' => array_sum(array_map(static fn (array $q): int => $q['tier'] > 0 ? $q['count'] : 0, $queues)),
                    'queues' => count(array_filter($queues, static fn (array $q): bool => $q['tier'] > 0 && $q['count'] > 0)),
                ],
                'kpis' => $this->kpis($now, $pulse),
                'pulse' => $pulse,
                'weekly' => $this->weekly($now),
                'pipeline' => $this->pipeline($now),
                'service' => $this->serviceLevels($now),
                'roles' => $this->roles(),
                'institutions' => $this->byInstitution($now),
                'activity' => $this->feed->recent($now),
                // The blockchain layer's integrity heartbeat and queue; null (and not shown) while the layer is off.
                'chain' => $this->chainHealth->glance($admin, $now),
            ];

            $counts = [];
            foreach ($queues as $queue) {
                $counts[$queue['key']] = $queue['count'];
            }
            ksort($counts);
            $this->audit->record('admin.dashboard.view', context: ['queues' => $counts]);

            return $data;
        });
    }

    /**
     * Every queue with its size, its oldest item and how long that item has waited, most pressing first:
     * non-empty queues by tier then oldest item, then the clear ones, then the oversight-only row.
     *
     * @return list<array<string, mixed>>
     */
    private function queues(string $now): array
    {
        $summaries = $this->stats->queueSummaries();
        $order = array_flip(array_keys(self::QUEUES));
        $queues = [];
        foreach (self::QUEUES as $key => $q) {
            $summary = $summaries[$key] ?? ['count' => 0, 'oldest' => null];
            $count = $summary['count'];
            $queues[] = [
                'key' => $key,
                'label' => $q[0],
                'hint' => $q[1],
                'icon' => $q[2],
                'path' => $q[3],
                'query' => $q[4],
                'tier' => $q[5],
                'count' => $count,
                'oldest' => $count > 0 ? $summary['oldest'] : null,
                'waited' => $count > 0 && $summary['oldest'] !== null ? self::waited($summary['oldest'], $now) : null,
                'title' => $count === 1 ? $q[6] : sprintf($q[7], $count),
                'lead' => $q[8],
                'action' => $q[9],
                'illustration' => $q[10],
            ];
        }
        // Waiting queues (by tier, then oldest item), then clear ones, then the oversight-only row;
        // ties keep the declaration order.
        $sortKey = static function (array $q) use ($order): array {
            if ($q['tier'] === 0) {
                return [2, 0, '', $order[$q['key']]];
            }

            return $q['count'] > 0 ? [0, $q['tier'], (string) $q['oldest'], $order[$q['key']]] : [1, 0, '', $order[$q['key']]];
        };
        usort($queues, static fn (array $a, array $b): int => $sortKey($a) <=> $sortKey($b));

        return $queues;
    }

    /**
     * @param array<string, mixed> $pulse pulse()
     * @return array<string, array<string, mixed>>
     */
    private function kpis(string $now, array $pulse): array
    {
        // Checks in the last 30 whole days (ending yesterday) against the 30 before: the oversight
        // report's default period and comparison, so the tile and the report state the same figure and
        // change (FR11). Both periods lie inside the calendar's 26 weeks, so they come from its days.
        $days = array_values($pulse['daily']);
        $recent = array_sum(array_slice($days, -30));
        $before = array_sum(array_slice($days, -60, 30));
        $at = new \DateTimeImmutable($now);
        // The tiles carry no sparklines: the calendar right below them is the checks' trend.
        [$previous, $current] = $this->analytics->certificatesInForceAt([
            $at->modify('-30 days')->format('Y-m-d H:i:s'),
            $at->format('Y-m-d H:i:s'),
        ]);
        $tenancies = $this->analytics->currentTenancies();
        $institutions = ['active' => 0, 'suspended' => 0];
        foreach ($this->stats->institutionsByStatus() as $row) {
            $institutions[(string) $row['status']] = (int) $row['n'];
        }

        return [
            'checks' => [
                'value' => $recent,
                'previous' => $before,
                'change' => self::change($recent, $before),
            ],
            'certificates' => [
                'value' => $current,
                'previous' => $previous,
            ],
            'tenancies' => $tenancies,
            'institutions' => $institutions,
        ];
    }

    /**
     * The platform's pulse: institutional checks on every day of the last 26 whole weeks, the latest
     * week ending yesterday (today is still running), with the takeaway AdminCheckPulse states.
     *
     * @return array<string, mixed>
     */
    private function pulse(string $now): array
    {
        $today = (new \DateTimeImmutable($now))->setTime(0, 0);
        [$from, $to] = AdminCheckPulse::window($today->modify('-1 day'));
        $counts = array_map(
            static fn (array $day): int => $day['total'],
            $this->analytics->checksPerDay($from->format('Y-m-d H:i:s'), $today->format('Y-m-d H:i:s')),
        );

        return AdminCheckPulse::summarise($counts, $from, $to) + ['today' => $today->format('Y-m-d')];
    }

    /**
     * Outcomes of the last 12 complete weeks (Monday to Sunday): the checks that did not verify, by
     * kind, and the verified share of all checks.
     *
     * @return array<string, mixed>
     */
    private function weekly(string $now): array
    {
        $today = (new \DateTimeImmutable($now))->setTime(0, 0);
        $monday = $today->modify('-' . ((int) $today->format('N') - 1) . ' days');
        $from = $monday->modify('-84 days');
        $index = [];
        $labels = [];
        for ($i = 0; $i < 12; $i++) {
            $week = $from->modify('+' . (7 * $i) . ' days');
            $index[$week->format('Y-m-d')] = $i;
            $labels[] = $week->format('j M');
        }
        $series = ['expired' => array_fill(0, 12, 0), 'no_match' => array_fill(0, 12, 0), 'revoked' => array_fill(0, 12, 0)];
        $total = 0;
        $verified = 0;
        foreach ($this->analytics->outcomesPerWeek($from->format('Y-m-d H:i:s'), $monday->format('Y-m-d H:i:s')) as $row) {
            $i = $index[$row['week']] ?? null;
            if ($i === null) {
                continue;
            }
            $total += $row['n'];
            if (in_array($row['outcome'], AdminAnalyticsRepository::VERIFIED, true)) {
                $verified += $row['n'];
            } else {
                // no_match and not_verified (a consent check that did not confirm residence) share a series.
                $kind = ['certificate_expired' => 'expired', 'certificate_revoked' => 'revoked'][$row['outcome']] ?? 'no_match';
                $series[$kind][$i] += $row['n'];
            }
        }

        return [
            'labels' => $labels,
            'series' => $series,
            'total' => $total,
            'verified' => $verified,
            'from' => $from->format('Y-m-d'),
            'to' => $monday->modify('-1 day')->format('Y-m-d'),
        ];
    }

    /**
     * The certificate pipeline: requests submitted and certificates issued per month, the last 12 months
     * including the current one (to date), on one scale. A request and the certificate it led to can fall
     * in different months, so the two series are compared month by month, never as a conversion rate.
     *
     * @return array{labels: list<string>, tips: list<string>, requests: list<int>, issued: list<int>,
     *     requested: int, issuedTotal: int, from: string, to: string}
     */
    private function pipeline(string $now): array
    {
        $month = (new \DateTimeImmutable($now))->modify('first day of this month')->setTime(0, 0);
        $from = $month->modify('-11 months');
        $range = [$from->format('Y-m-d H:i:s'), $month->modify('+1 month')->format('Y-m-d H:i:s')];
        $issued = $this->analytics->certificatesIssuedPerMonth(...$range);
        $requests = $this->analytics->requestsSubmittedPerMonth(...$range);
        $out = ['labels' => [], 'tips' => [], 'requests' => [], 'issued' => []];
        for ($i = 0; $i < 12; $i++) {
            $m = $from->modify('+' . $i . ' months');
            $out['labels'][] = $m->format('M');
            $out['tips'][] = $m->format('F Y');
            $out['requests'][] = $requests[$m->format('Y-m')] ?? 0;
            $out['issued'][] = $issued[$m->format('Y-m')] ?? 0;
        }

        return $out + [
            'requested' => array_sum($out['requests']),
            'issuedTotal' => array_sum($out['issued']),
            'from' => $from->format('Y-m-d'),
            'to' => $month->format('Y-m-d'),
        ];
    }

    /**
     * Turnaround over the last 90 days, and the renewal horizon. Measures, not targets: no setting
     * defines a service level, so the dashboard states the share and never a pass or fail.
     *
     * The share is decided-in-time over decided plus still waiting beyond the limit: counting only the
     * decided items would read 100% exactly while a backlog ages unseen.
     *
     * @return array<string, array<string, int|float|string|null>>
     */
    private function serviceLevels(string $now): array
    {
        $at = new \DateTimeImmutable($now);
        $from = $at->modify('-' . self::TURNAROUND_DAYS . ' days')->format('Y-m-d H:i:s');
        $to = $at->modify('+1 second')->format('Y-m-d H:i:s');
        $identity = $this->analytics->identityCheckHours($from, $to);
        $certificates = $this->analytics->certificateDecisionHours($from, $to);
        $identityLate = $this->analytics->identityChecksWaitingSince(
            $at->modify('-' . self::IDENTITY_HOURS . ' hours')->format('Y-m-d H:i:s'),
        );
        $certificatesLate = $this->analytics->certificateRequestsWaitingSince(
            $at->modify('-' . self::CERTIFICATE_HOURS . ' hours')->format('Y-m-d H:i:s'),
        );
        $expiry = $this->analytics->certificatesExpiring($now, $at->modify('+' . self::EXPIRY_DAYS . ' days')->format('Y-m-d H:i:s'));
        $level = static fn (array $hours, int $limit, array $late): array => [
            'decided' => count($hours),
            'within' => count(array_filter($hours, static fn (float $h): bool => $h <= $limit)),
            'median' => self::median($hours),
            'overdue' => $late['count'],
            'oldest' => $late['oldest'] !== null ? self::waited($late['oldest'], $now) : null,
            'measured' => count($hours) + $late['count'],
        ];

        return [
            'identity' => $level($identity, self::IDENTITY_HOURS, $identityLate),
            'certificates' => $level($certificates, self::CERTIFICATE_HOURS, $certificatesLate),
            'expiring' => $expiry,
        ];
    }

    /**
     * Accounts per role (fixed order) and status.
     *
     * @return list<array{key: string, label: string, active: int, pending: int, suspended: int, deactivated: int, total: int}>
     */
    private function roles(): array
    {
        $counts = [];
        foreach ($this->stats->usersByRoleAndStatus() as $row) {
            $key = $row['role'] . ($row['institution_role'] !== null ? '.' . $row['institution_role'] : '');
            $counts[$key] ??= ['active' => 0, 'pending' => 0, 'suspended' => 0, 'deactivated' => 0];
            $status = (string) $row['status'];
            $counts[$key][$status] = ($counts[$key][$status] ?? 0) + (int) $row['n'];
        }
        $out = [];
        $keys = array_merge(self::ROLES, array_diff(array_keys($counts), self::ROLES));
        foreach ($keys as $key) {
            if (!isset($counts[$key])) {
                continue;
            }
            $c = $counts[$key];
            $out[] = [
                'key' => $key,
                'label' => ReportAnalytics::roleLabel($key),
                'active' => $c['active'],
                'pending' => $c['pending'],
                'suspended' => $c['suspended'],
                'deactivated' => $c['deactivated'],
                'total' => array_sum($c),
            ];
        }

        return $out;
    }

    /**
     * Checks per checking institution (access level validity or confirmation, active) over the last 30
     * complete days, most checks first; institutions that made none are kept, so the chart shows them.
     *
     * @return array{rows: list<array{label: string, value: int}>, idle: int, total: int, from: string, to: string}
     */
    private function byInstitution(string $now): array
    {
        $today = (new \DateTimeImmutable($now))->setTime(0, 0);
        $from = $today->modify('-30 days');
        $institutions = $this->analytics->checkingInstitutions();
        $counts = $this->analytics->checksByInstitution(
            array_column($institutions, 'id'),
            $from->format('Y-m-d H:i:s'),
            $today->format('Y-m-d H:i:s'),
        );
        $rows = array_map(static fn (array $i): array => ['label' => (string) $i['name'], 'value' => $counts[$i['id']] ?? 0], $institutions);
        // Most checks first; ties (and the idle ones) by name.
        usort($rows, static fn (array $a, array $b): int => [$b['value'], $a['label']] <=> [$a['value'], $b['label']]);

        return [
            'rows' => $rows,
            'idle' => count(array_filter($rows, static fn (array $r): bool => $r['value'] === 0)),
            'total' => array_sum(array_column($rows, 'value')),
            'from' => $from->format('Y-m-d'),
            'to' => $today->modify('-1 day')->format('Y-m-d'),
        ];
    }

    /**
     * Whole-percent change from $previous to $current; null when there is nothing to compare with.
     */
    public static function change(int $current, int $previous): ?int
    {
        return $previous > 0 ? (int) round(($current - $previous) / $previous * 100) : null;
    }

    /**
     * How long an item has waited, in words: "under an hour", "5 hours", "1 day", "12 days".
     */
    public static function waited(string $since, string $now): string
    {
        $seconds = max(0, (new \DateTimeImmutable($now))->getTimestamp() - (new \DateTimeImmutable($since))->getTimestamp());
        if ($seconds < 3600) {
            return 'under an hour';
        }
        if ($seconds < 86400) {
            $hours = intdiv($seconds, 3600);

            return $hours . ($hours === 1 ? ' hour' : ' hours');
        }
        $days = intdiv($seconds, 86400);

        return $days . ($days === 1 ? ' day' : ' days');
    }

    /**
     * @param list<float> $values
     */
    public static function median(array $values): ?float
    {
        if ($values === []) {
            return null;
        }
        sort($values);
        $n = count($values);
        $mid = intdiv($n, 2);

        return $n % 2 === 1 ? $values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2;
    }
}
