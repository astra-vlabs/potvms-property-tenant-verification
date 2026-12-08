<?php

declare(strict_types=1);

namespace App\Services\Chain;

use App\Repositories\ChainHealthRepository;

/**
 * The integrity heartbeat (prompt "Integrity Heartbeat"; docs/CHAIN-ARCHITECTURE.md §9): one state per day from
 * the integrity runs over the whole register (the nightly integrity-check job and the administrator's manual runs;
 * a demo run checks one record and is left out), for Chart::calendar's status mode on /admin and /admin/chain.
 *
 * A day's state is the most serious thing a run found that day, so a mismatch found in the morning keeps the day
 * red even when the record was restored by the evening: the heartbeat is the register's standing claim, and a
 * detection is part of it.
 *
 *   mismatch   a run found a record or audit batch that no longer matches the chain      critical, a cross
 *   pending    nothing altered, but some anchors had not reached the chain yet           warning, a dot
 *   clean      every anchored record and batch matched the chain                         good, a check
 *   error      the register was checked but the chain could not be read (TC35)           neutral grey, a dash
 *   (none)     no run that day                                                           the grid tone
 *
 * Two kinds of run never colour a day (review P0-2), because neither says anything about the register as it stands:
 *
 *   - a run on an EARLIER CHAIN INSTANCE (its report's chain genesis is not the running deployment's: a Ganache
 *     restart or demo-reset is a new instance, and what the old one found concerns anchors that no longer exist);
 *   - a TAMPER REHEARSAL: a whole-register run whose only findings are records the demo's "Simulate tampering" had
 *     broken and not yet put back (the latest demo run on each of them, at that moment, was a mismatch).
 *
 * Both are counted and named under the calendar ("left out"), never dropped silently. The calendar starts at the
 * week of the first counted run (or of the deployment, when earlier), at least MIN_WEEKS and at most the requested
 * span, so a young register is not a grid of empty "No check" days (review P2-10).
 *
 * The colours follow the integrity runs' badges (chain/integrity/_labels.php: success, warning, danger, muted),
 * so a run reads the same in its table row and on the calendar. No row here holds a record: dates, statuses and
 * counts only. Runs are never invented: a day without a real run stays empty, however sparse that makes it.
 */
final class IntegrityHeartbeat
{
    /** The calendar's span: a quarter, so a phone still shows every week (Chart::calendar draws 13 below 446px). */
    public const WEEKS = 13;

    /** The shortest calendar drawn: a month, so a register first checked today still reads as a calendar. */
    public const MIN_WEEKS = 4;

    /** Most serious first: a day takes the first state any of its runs had. */
    public const SEVERITY = ['mismatch', 'pending', 'clean', 'error'];

    /** State => [label, chart status, glyph], in legend order (best first). */
    public const STATES = [
        'clean' => ['Clean', 'good', 'check'],
        'pending' => ['Anchors pending', 'warning', 'dot'],
        'mismatch' => ['Mismatch found', 'critical', 'cross'],
        'error' => ['Chain not read', 'none', 'dash'],
    ];

    public const TRIGGERS = ['cron' => 'nightly', 'manual' => 'manual'];

    public function __construct(private readonly ChainHealthRepository $repo)
    {
    }

    /**
     * The heartbeat over at most $weeks weeks ending today (today drawn as a day still running).
     *
     * @param string|null $genesis the running chain instance (null: unknown, every run counts)
     * @param string|null $since   the running deployment's date (the calendar may start there)
     * @return array{weeks: int, today: string, from: string, since: string|null, daily: array<string, array<string, mixed>>,
     *     days: int, days_checked: int, days_mismatch: int, days_clean: int, runs: int, left_out: array{earlier_instance: int,
     *     rehearsal: int}, latest: array<string, mixed>|null, states: array<string, array{label: string, status: string,
     *     glyph: string}>}
     */
    public function build(string $now, int $weeks = self::WEEKS, ?string $genesis = null, ?string $since = null): array
    {
        $today = (new \DateTimeImmutable($now))->setTime(0, 0);
        $monday = self::mondayOf($today);
        $earliest = $monday->modify('-' . ($weeks - 1) . ' weeks');
        [$runs, $leftOut] = self::counted($this->repo->runsSince($earliest->format('Y-m-d H:i:s')), $genesis);

        // The calendar starts at the first counted run, or at the deployment when that is earlier.
        $start = null;
        foreach ([$runs[0]['run_at'] ?? null, $since] as $candidate) {
            if ($candidate === null || $candidate === '') {
                continue;
            }
            try {
                $day = (new \DateTimeImmutable((string) $candidate))->setTime(0, 0);
            } catch (\Exception) {
                continue;
            }
            $start = $start === null || $day < $start ? $day : $start;
        }
        if ($start !== null) {
            $start = max($earliest, min($today, $start));
        }
        $span = $weeks;
        if ($start !== null) {
            $sinceStart = intdiv((int) self::mondayOf($start)->diff($monday)->days, 7) + 1;
            $span = max(min(self::MIN_WEEKS, $weeks), min($weeks, $sinceStart));
        }
        $from = $monday->modify('-' . ($span - 1) . ' weeks');

        $byDay = [];
        foreach ($runs as $run) {
            $byDay[substr($run['run_at'], 0, 10)][] = $run;
        }
        $daily = [];
        $counts = array_fill_keys(array_keys(self::STATES), 0);
        foreach ($byDay as $day => $dayRuns) {
            $state = self::dayState(array_column($dayRuns, 'status'));
            if ($state === null || $day < $from->format('Y-m-d')) {
                continue;
            }
            $counts[$state]++;
            $daily[$day] = self::day($state, $dayRuns);
        }
        $latest = $this->repo->latestRegisterRun();
        if ($latest === null || (string) $latest['status'] !== 'running') {
            $latest = $runs === [] ? null : $runs[count($runs) - 1];
        }

        return [
            'weeks' => $span,
            'today' => $today->format('Y-m-d'),
            'from' => $from->format('Y-m-d'),
            'since' => $start?->format('Y-m-d'),
            'daily' => $daily,
            'days' => (int) ($start ?? $from)->diff($today)->days + 1,
            'days_checked' => count($daily),
            'days_mismatch' => $counts['mismatch'],
            'days_clean' => $counts['clean'],
            'runs' => count($runs),
            'left_out' => $leftOut,
            'latest' => $latest === null ? null : [
                'run_at' => (string) $latest['run_at'],
                'status' => (string) $latest['status'],
                'trigger' => self::TRIGGERS[(string) $latest['trigger_source']] ?? (string) $latest['trigger_source'],
                'records' => (int) $latest['records_checked'],
                'mismatches' => (int) $latest['mismatches_found'],
                'pending' => (int) $latest['pending_anchors'],
            ],
            'states' => array_map(
                static fn (array $s): array => ['label' => $s[0], 'status' => $s[1], 'glyph' => $s[2]],
                self::STATES,
            ),
        ];
    }

    /**
     * The whole-register runs that speak for the register as it stands, and how many were left out: runs on an
     * earlier chain instance, and tamper rehearsals (see the class comment). Demo runs are read only to recognise
     * a rehearsal; they never count themselves.
     *
     * @param list<array<string, mixed>> $runs ChainHealthRepository::runsSince(), oldest first
     * @return array{0: list<array<string, mixed>>, 1: array{earlier_instance: int, rehearsal: int}}
     */
    public static function counted(array $runs, ?string $genesis): array
    {
        $genesis = $genesis === null || $genesis === '' ? null : strtolower($genesis);
        $reports = [];
        $demo = []; // record id => list of [run_at, status], oldest first
        foreach ($runs as $i => $run) {
            $report = json_decode((string) ($run['report_json'] ?? ''), true);
            $reports[$i] = is_array($report) ? $report : [];
            $scope = $reports[$i]['scope'] ?? null;
            if ($run['trigger_source'] === 'demo' && is_array($scope) && isset($scope['id'])) {
                $demo[(string) $scope['id']][] = [(string) $run['run_at'], (string) $run['status']];
            }
        }
        $kept = [];
        $leftOut = ['earlier_instance' => 0, 'rehearsal' => 0];
        foreach ($runs as $i => $run) {
            if (!isset(self::TRIGGERS[$run['trigger_source']])) {
                continue;
            }
            $runGenesis = $reports[$i]['chain']['genesis'] ?? null;
            if ($genesis !== null && is_string($runGenesis) && $runGenesis !== '' && strtolower($runGenesis) !== $genesis) {
                $leftOut['earlier_instance']++;
                continue;
            }
            if ($run['status'] === 'mismatch' && self::rehearsal($reports[$i], (string) $run['run_at'], $demo)) {
                $leftOut['rehearsal']++;
                continue;
            }
            unset($run['report_json']);
            $kept[] = $run;
        }

        return [$kept, $leftOut];
    }

    /**
     * Whether a mismatch run found nothing but records under an unrestored demo tamper at $at: no batch problem, no
     * anomaly, and for every mismatched record the latest demo run on it (at or before $at) was itself a mismatch.
     *
     * @param array<string, mixed> $report
     * @param array<string, list<array{0: string, 1: string}>> $demo
     */
    private static function rehearsal(array $report, string $at, array $demo): bool
    {
        $counts = is_array($report['counts'] ?? null) ? $report['counts'] : [];
        if ((int) ($counts['batch_problems'] ?? 0) > 0 || (int) ($counts['anomalies'] ?? 0) > 0) {
            return false;
        }
        $mismatched = array_filter(
            is_array($report['records'] ?? null) ? $report['records'] : [],
            static fn (mixed $r): bool => is_array($r) && ($r['state'] ?? null) === 'mismatch',
        );
        if ($mismatched === []) {
            return false;
        }
        foreach ($mismatched as $record) {
            $latest = null;
            foreach ($demo[(string) ($record['id'] ?? '')] ?? [] as [$runAt, $status]) {
                if ($runAt <= $at) {
                    $latest = $status;
                }
            }
            if ($latest !== 'mismatch') {
                return false;
            }
        }

        return true;
    }

    private static function mondayOf(\DateTimeImmutable $day): \DateTimeImmutable
    {
        return $day->modify('-' . ((int) $day->format('N') - 1) . ' days');
    }

    /**
     * The day's state from its runs' statuses: the most serious one (SEVERITY), ignoring runs still running.
     *
     * @param list<string> $statuses
     */
    public static function dayState(array $statuses): ?string
    {
        foreach (self::SEVERITY as $state) {
            if (in_array($state, $statuses, true)) {
                return $state;
            }
        }

        return null;
    }

    /**
     * One day for the calendar: its state, the readout (runs per outcome, then the last run's time and kind) and
     * the same in words for assistive technology.
     *
     * @param list<array<string, mixed>> $runs the day's runs, oldest first
     * @return array{state: string, rows: list<array<string, string>>, note: string}
     */
    private static function day(string $state, array $runs): array
    {
        $per = [];
        foreach ($runs as $run) {
            if (isset(self::STATES[$run['status']])) {
                $per[$run['status']] = ($per[$run['status']] ?? 0) + 1;
            }
        }
        $rows = [];
        $words = [];
        foreach (self::SEVERITY as $status) {
            if (isset($per[$status])) {
                $n = $per[$status];
                $rows[] = ['state' => $status, 'value' => $n . ($n === 1 ? ' run' : ' runs')];
                $words[] = $n . ' ' . strtolower(self::STATES[$status][0]);
            }
        }
        $last = $runs[count($runs) - 1];
        $when = (new \DateTimeImmutable($last['run_at']))->format('H:i');
        $kind = self::TRIGGERS[$last['trigger_source']] ?? $last['trigger_source'];
        $rows[] = ['text' => 'Last run ' . $when . ', ' . $kind . ', ' . number_format($last['records_checked']) . ' records'];
        $n = count($runs);

        return [
            'state' => $state,
            'rows' => $rows,
            'note' => $n . ($n === 1 ? ' integrity run: ' : ' integrity runs: ') . implode(', ', $words) . '. The last at ' . $when . ' ('
                . $kind . ').',
        ];
    }
}
