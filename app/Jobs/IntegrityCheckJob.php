<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Repositories\IntegrityRepository;
use App\Services\Chain\ChainMode;
use App\Services\Chain\IntegrityChecker;

/**
 * integrity-check (docs/CHAIN-ARCHITECTURE.md §9; prompt "Integrity Heartbeat"): once a day, re-verify every
 * anchored record and audit batch against the chain (IntegrityChecker) and record the run in integrity_checks,
 * the admin panel's heartbeat. `php bin/cron.php all` runs every 15 minutes, so the job decides when it is due:
 *  - a day after the last scheduled run (MIN_INTERVAL_HOURS);
 *  - sooner, RETRY_AFTER_ERROR_MINUTES after a run that could not read the chain (TC35: the node was down; the
 *    database half ran, the chain half is retried instead of waiting for tomorrow);
 *  - always with INTEGRITY_FORCE=1 (`INTEGRITY_FORCE=1 php bin/cron.php integrity-check`).
 * Manual runs from the admin panel do not move the schedule. With the chain layer off it does nothing.
 */
final class IntegrityCheckJob implements Job
{
    public const MIN_INTERVAL_HOURS = 20;
    public const RETRY_AFTER_ERROR_MINUTES = 60;

    public function __construct(
        private readonly ChainMode $mode,
        private readonly IntegrityChecker $checker,
        private readonly IntegrityRepository $repo,
    ) {
    }

    public function name(): string
    {
        return 'integrity-check';
    }

    public function description(): string
    {
        return 'Chain layer: daily integrity heartbeat — recompute every anchored commitment and audit batch root and compare with the chain';
    }

    public function run(): string
    {
        if (!$this->mode->enabled()) {
            return 'chain layer off';
        }
        $last = $this->repo->latestFinished(['cron']);
        $force = in_array(strtolower((string) getenv('INTEGRITY_FORCE')), ['1', 'true', 'yes'], true);
        if (!$force && $last !== null) {
            $age = (int) $last['age_seconds'];
            $due = $last['status'] === 'error'
                ? $age >= self::RETRY_AFTER_ERROR_MINUTES * 60
                : $age >= self::MIN_INTERVAL_HOURS * 3600;
            if (!$due) {
                return sprintf('skipped: last check %s (%s)', (string) $last['run_at'], (string) $last['status']);
            }
        }
        $run = $this->checker->run('cron');

        return self::summary($run);
    }

    /**
     * @param array<string, mixed> $run the finished integrity_checks row with 'report'
     */
    public static function summary(array $run): string
    {
        $report = $run['report'];
        $counts = $report['counts'];
        $chain = $report['chain']['complete']
            ? 'chain compared'
            : 'chain not compared (' . ($report['chain']['problem'] ?? 'unavailable') . '; retried in ' . self::RETRY_AFTER_ERROR_MINUTES . ' min)';

        return sprintf(
            '%s: %d records (%d match, %d awaiting anchor, %d mismatched), %d audit batches (%d with problems), %d anomalies; %s',
            (string) $run['status'],
            $counts['records'],
            $counts['match'],
            $counts['pending'],
            $counts['mismatch'],
            $counts['batches'],
            $counts['batch_problems'],
            $counts['anomalies'],
            $chain,
        );
    }
}
