<?php

declare(strict_types=1);

namespace App\Services\Dashboards;

use App\Core\AuthUser;
use App\Repositories\Analytics\ZrpAnalyticsRepository;
use App\Services\InvestigativeAccessService;
use DateTimeImmutable;

/**
 * The ZRP workspace home (§5.9, FR13–FR16): the officer's own investigations, or the
 * supervisor's decisions and oversight for their institution.
 *
 * Authorisation and the audit entry stay in InvestigativeAccessService::dashboard(): the
 * InvestigativeAccessGuard check (`list-own` for an officer, `supervise` for a supervisor)
 * and one `zrp.dashboard.view` entry per view. The extra aggregates come from
 * ZrpAnalyticsRepository with the same scope: an officer's own requests only, a supervisor's
 * own institution only. Nothing here reads a docket, purpose, basis or subject.
 */
final class ZrpDashboardService
{
    /** "Ended recently" and the activity feed look back this far. */
    private const RECENT_DAYS = 30;
    private const FEED_DAYS = 60;
    private const FEED_ITEMS = 6;
    private const MONTHS = 6;

    /** Display statuses in lifecycle order, with the words the request lists use. */
    public const STATUS_LABELS = [
        'pending' => 'Pending review',
        'approved' => 'Active',
        'denied' => 'Denied',
        'revoked' => 'Revoked',
        'expired' => 'Expired',
        'closed' => 'Closed',
    ];

    public function __construct(
        private readonly InvestigativeAccessService $access,
        private readonly ZrpAnalyticsRepository $analytics,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function overview(AuthUser $user, ?DateTimeImmutable $now = null): array
    {
        // Authorises the role (403 otherwise) and audits zrp.dashboard.view.
        $base = $this->access->dashboard($user);
        $now ??= new DateTimeImmutable();

        return $base['role'] === 'supervisor' ? $this->supervisor($user, $base, $now) : $this->officer($user, $base, $now);
    }

    /**
     * @param array<string, mixed> $base
     * @return array<string, mixed>
     */
    private function officer(AuthUser $user, array $base, DateTimeImmutable $now): array
    {
        $counts = $base['counts'];
        // Each status with its own key, so the view prints it as the status pill the request lists use
        // (never as one colour for every status: denied and revoked must not read as success).
        $statusRows = [];
        foreach (self::STATUS_LABELS as $status => $text) {
            $statusRows[] = ['status' => $status, 'label' => $text, 'value' => (int) ($counts[$status] ?? 0)];
        }
        $requestTotal = array_sum(array_column($statusRows, 'value'));
        $windows = array_map(fn (array $grant): array => $this->window($grant, $now), $base['active']);
        $since = self::sql($now->modify('-' . self::RECENT_DAYS . ' days'));

        return $base + [
            'windows' => $windows,
            'timeline' => $this->accessWindows(
                $base['active'],
                $this->analytics->officerEndedGrants($user->id, $since),
                $this->analytics->officerPendingExtensions($user->id),
                $now,
                false,
            ),
            'follow_ups' => $this->analytics->officerPendingFollowUps($user->id),
            'ended_recently' => $this->analytics->officerEndedSince($user->id, self::sql($now->modify('-' . self::RECENT_DAYS . ' days'))),
            'status_rows' => $statusRows,
            'status_max' => max(array_column($statusRows, 'value')),
            'status_title' => self::statusTitle((int) ($counts['approved'] ?? 0), (int) ($counts['pending'] ?? 0), $requestTotal),
            'request_total' => $requestTotal,
            'events' => $this->events(
                $this->analytics->officerRecentLifecycle($user->id, self::sql($now->modify('-' . self::FEED_DAYS . ' days')), 20),
                $user->id,
                $now,
            ),
            'next_end' => $windows[0] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $base
     * @return array<string, mixed>
     */
    private function supervisor(AuthUser $user, array $base, DateTimeImmutable $now): array
    {
        $institutionId = (string) $user->institutionId;
        $summary = $this->analytics->pendingSummary($institutionId, $user->id);

        // Requests by month and outcome, the current month included.
        $first = $now->modify('first day of this month')->setTime(0, 0)->modify('-' . (self::MONTHS - 1) . ' months');
        $months = [];
        for ($i = 0; $i < self::MONTHS; $i++) {
            $month = $first->modify('+' . $i . ' months');
            $months[$month->format('Y-m')] = ['label' => $month->format('M'), 'granted' => 0, 'pending' => 0, 'revoked' => 0, 'denied' => 0];
        }
        foreach ($this->analytics->monthlyOutcomes($institutionId, self::sql($first)) as $row) {
            if (isset($months[$row['month']][$row['bucket']])) {
                $months[$row['month']][$row['bucket']] += $row['n'];
            }
        }
        $monthly = [
            'labels' => array_column($months, 'label'),
            'granted' => array_column($months, 'granted'),
            'pending' => array_column($months, 'pending'),
            'revoked' => array_column($months, 'revoked'),
            'denied' => array_column($months, 'denied'),
            'range' => $first->format('M') . ' – ' . $now->format('M Y'),
        ];
        $perMonth = array_map(
            static fn (array $m): int => $m['granted'] + $m['pending'] + $m['revoked'] + $m['denied'],
            array_values($months),
        );
        $monthly['total'] = array_sum($perMonth);
        $monthly['title'] = self::monthlyTitle($perMonth);

        return $base + [
            'decidable_count' => $summary['decidable'],
            'own_pending_count' => $summary['total'] - $summary['decidable'],
            'urgent_pending_count' => $summary['urgent_decidable'],
            'oldest_wait' => $summary['oldest_decidable'] !== null
                ? RelativeTime::span($now->getTimestamp() - (new DateTimeImmutable($summary['oldest_decidable']))->getTimestamp())
                : null,
            'windows' => array_map(fn (array $grant): array => $this->window($grant, $now), $base['grants']),
            'timeline' => $this->accessWindows(
                $base['grants'],
                $this->analytics->institutionEndedGrants($institutionId, self::sql($now->modify('-' . self::RECENT_DAYS . ' days'))),
                $this->analytics->institutionPendingExtensions($institutionId),
                $now,
                true,
            ),
            'notices' => $this->analytics->noticeCounts($institutionId),
            'monthly' => $monthly,
            'events' => $this->events(
                $this->analytics->institutionRecentLifecycle($institutionId, self::sql($now->modify('-' . self::FEED_DAYS . ' days')), 20),
                $user->id,
                $now,
            ),
        ];
    }

    /**
     * The time left of one active grant, for a meter: remaining days of its whole window
     * (decision to expiry).
     *
     * @param array<string, mixed> $grant a presented list row (InvestigativeAccessService::presentListRow)
     * @return array<string, mixed>
     */
    private function window(array $grant, DateTimeImmutable $now): array
    {
        return [
            'id' => $grant['id'],
            'reference' => $grant['reference'],
            'officer_name' => $grant['officer_name'],
            'expires_at' => (string) $grant['expires_at'],
        ] + ZrpGrantWindow::of($grant, $now);
    }

    /**
     * The access-windows timeline (Chart::timeline rows, ZRP domain statuses): every active grant, soonest
     * end first, each followed by an extension still waiting for a supervisor (drawn from the current
     * expiry to the one asked for), then the grants that ended in the last RECENT_DAYS days, newest end
     * first. The words at each bar's end are the ones the focus panel and the meters use ("5 days left",
     * from ZrpGrantWindow), so the page never says "2 days" in one place and "1 day" in another.
     *
     * Scope is the caller's: the officer's own grants, or the supervisor's own institution. Rows carry
     * references, dates, statuses and the officer's display name (supervisor only): never a docket,
     * purpose or subject.
     *
     * @param list<array<string, mixed>> $active   presented active grants (InvestigativeAccessService::presentListRow)
     * @param list<array<string, mixed>> $ended    ZrpAnalyticsRepository::*EndedGrants rows
     * @param list<array<string, mixed>> $pending  ZrpAnalyticsRepository::*PendingExtensions rows
     * @return array{rows: list<array<string, mixed>>, active: int, ended: int, extensions: int, today: string}
     */
    private function accessWindows(array $active, array $ended, array $pending, DateTimeImmutable $now, bool $supervisor): array
    {
        $day = static fn (mixed $at): string => (new DateTimeImmutable((string) $at))->format('Y-m-d');
        $short = static fn (mixed $at): string => (new DateTimeImmutable((string) $at))->format('j M');
        $extensions = [];
        foreach ($pending as $extension) {
            $extensions[$extension['request_id']] = $extension;
        }
        usort(
            $active,
            static fn (array $a, array $b): int => [(string) $a['expires_at'], $a['reference']] <=> [(string) $b['expires_at'], $b['reference']],
        );

        $rows = [];
        $extensionCount = 0;
        foreach ($active as $grant) {
            $window = ZrpGrantWindow::of($grant, $now);
            $expires = new DateTimeImmutable((string) $grant['expires_at']);
            $rows[] = [
                'kind' => 'grant',
                'id' => (string) $grant['id'],
                'label' => (string) $grant['reference'],
                'start' => $day($grant['decided_at'] ?? $grant['created_at']),
                'end' => $expires->format('Y-m-d'),
                'status' => 'approved',
                'statusLabel' => self::STATUS_LABELS['approved'],
                'endText' => $window['left_text'] . ' left',
                'note' => ($supervisor ? $grant['officer_name'] . ' · ' : '') . ucfirst($window['window_text'])
                    . ', ends ' . $expires->format('j M, H:i') . ($window['soon'] ? '. Ends within 72 hours.' : '.'),
            ];
            $extension = $extensions[(string) $grant['id']] ?? null;
            if ($extension === null) {
                continue;
            }
            $extensionCount++;
            $asked = new DateTimeImmutable($extension['requested_expires_at']);
            $rows[] = [
                'kind' => 'extension',
                'id' => (string) $grant['id'],
                'label' => $grant['reference'] . ' extension',
                'start' => min($expires->modify('+1 day')->format('Y-m-d'), $asked->format('Y-m-d')),
                'end' => $asked->format('Y-m-d'),
                'status' => 'pending',
                'statusLabel' => 'Extension waiting for a supervisor',
                'endText' => 'Awaiting decision',
                'note' => 'Asked ' . $short($extension['created_at']) . ' by ' . $extension['requested_by_name'] . ' to run to '
                    . $asked->format('j M, H:i') . '. Access still ends ' . $expires->format('j M') . ' unless a supervisor approves.',
            ];
        }
        foreach ($ended as $grant) {
            $status = match (true) {
                $grant['status'] === 'revoked' => 'revoked',
                $grant['closed_at'] !== null && (string) $grant['closed_at'] <= (string) $grant['expires_at'] => 'closed',
                default => 'expired',
            };
            $rows[] = [
                'kind' => 'ended',
                'id' => (string) $grant['id'],
                'label' => (string) $grant['reference'],
                'start' => $day($grant['decided_at']),
                'end' => $day($grant['ended_at']),
                'status' => $status,
                'statusLabel' => self::STATUS_LABELS[$status],
                'endText' => self::STATUS_LABELS[$status] . ' ' . $short($grant['ended_at']),
                'note' => $supervisor ? (string) $grant['officer_name'] : null,
            ];
        }

        return [
            'rows' => $rows,
            'active' => count($active),
            'ended' => count($ended),
            'extensions' => $extensionCount,
            'today' => $now->format('Y-m-d'),
        ];
    }

    /**
     * Lifecycle events of the given requests (submitted, decided, revoked, closed, lapsed), newest
     * first. Names are the display names the request screens already show to this viewer.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function events(array $rows, string $viewerId, DateTimeImmutable $now): array
    {
        $since = $now->modify('-' . self::FEED_DAYS . ' days');
        // The viewer reads their own actions as "You"; everyone else by the display name the request screens show.
        $name = static fn (mixed $id, mixed $display): string => $id !== null && (string) $id === $viewerId
            ? 'You'
            : (string) ($display ?? 'A supervisor');
        $events = [];
        foreach ($rows as $r) {
            $base = ['id' => (string) $r['id'], 'reference' => (string) $r['reference']];
            $officer = $name($r['officer_user_id'], $r['officer_name']);
            $events[] = $base + ['at' => (string) $r['created_at'], 'icon' => 'file-text', 'tone' => '', 'who' => $officer, 'what' => 'submitted'];
            if ($r['decided_at'] !== null) {
                $approved = $r['status'] !== 'denied';
                $events[] = $base + [
                    'at' => (string) $r['decided_at'],
                    'icon' => $approved ? 'check' : 'x',
                    'tone' => $approved ? 'is-good' : 'is-bad',
                    'who' => $name($r['decided_by'], $r['decided_by_name']),
                    'what' => $approved ? 'approved' : 'denied',
                ];
            }
            if ($r['revoked_at'] !== null) {
                $events[] = $base + [
                    'at' => (string) $r['revoked_at'],
                    'icon' => 'x',
                    'tone' => 'is-bad',
                    'who' => $name($r['revoked_by'], $r['revoked_by_name']),
                    'what' => 'revoked access on',
                ];
            }
            $lapsed = in_array($r['status'], ['approved', 'expired'], true)
                && $r['expires_at'] !== null
                && new DateTimeImmutable((string) $r['expires_at']) <= $now;
            if ($r['closed_at'] !== null) {
                $events[] = $base + ['at' => (string) $r['closed_at'], 'icon' => 'lock', 'tone' => '', 'who' => $officer, 'what' => 'closed case'];
            } elseif ($lapsed) {
                $events[] = $base + ['at' => (string) $r['expires_at'], 'icon' => 'clock', 'tone' => '', 'who' => 'Access', 'what' => 'expired on'];
            }
        }
        $events = array_values(array_filter($events, static fn (array $e): bool => new DateTimeImmutable($e['at']) >= $since));
        usort($events, static fn (array $a, array $b): int => [$b['at'], $b['reference']] <=> [$a['at'], $a['reference']]);

        return array_map(static fn (array $e): array => $e + [
            'ago' => RelativeTime::ago($e['at'], $now),
        ], array_slice($events, 0, self::FEED_ITEMS));
    }

    /**
     * The takeaway of the officer's requests by status: how many are active now (or, with none active,
     * how many wait for a supervisor), out of every request they have submitted.
     */
    private static function statusTitle(int $active, int $pending, int $total): string
    {
        if ($total === 0) {
            return 'Your requests by status';
        }
        $of = static fn (int $n): string => $total === 1 ? 'Your only request' : $n . ' of your ' . $total . ' requests';
        $is = static fn (int $n): string => $total === 1 || $n === 1 ? ' is' : ' are';

        return match (true) {
            $active > 0 => $of($active) . $is($active) . ' active',
            $pending > 0 => $of($pending) . $is($pending) . ' waiting for a supervisor',
            default => $total === 1 ? 'Your only request has ended' : 'None of your ' . $total . ' requests is active',
        };
    }

    /**
     * The chart title states the takeaway only when it is plainly true: this month (so far)
     * already has more requests than any earlier month in the window.
     *
     * @param list<int> $perMonth oldest first, the current month last
     */
    private static function monthlyTitle(array $perMonth): string
    {
        $current = (int) end($perMonth);
        $earlier = array_slice($perMonth, 0, -1);
        if ($current > 0 && $earlier !== [] && $current > max($earlier)) {
            return ($current === 1 ? '1 request' : $current . ' requests') . ' so far this month, the most in ' . count($perMonth) . ' months';
        }

        return 'Requests by month';
    }

    private static function sql(DateTimeImmutable $at): string
    {
        return $at->format('Y-m-d H:i:s');
    }
}
