<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Core\Database;
use App\Services\Analytics\AnalyticsRefreshService;

/**
 * Nightly analytics snapshot (new-upgrade/ANALYTICS-IMPLEMENTATION-PLAN.md §3; TC52). bin/cron.php runs every
 * job every 15 minutes, so the job computes today's snapshot once, on the first run of the day, and skips
 * afterwards; ANALYTICS_FORCE=1 recomputes it on demand (`ANALYTICS_FORCE=1 php bin/cron.php analytics-refresh`),
 * and an administrator can do the same from /admin/analytics. Re-running is safe: a run replaces its whole day.
 * The snapshot holds de-identified aggregates only; its summary is counts only.
 */
final class AnalyticsRefreshJob implements Job
{
    public function __construct(
        private readonly AnalyticsRefreshService $refresher,
        private readonly Database $db,
    ) {
    }

    /**
     * CLI name used by bin/cron.php.
     */
    public function name(): string
    {
        return 'analytics-refresh';
    }

    /**
     * One-line description for `php bin/cron.php --list`.
     */
    public function description(): string
    {
        return 'Compute today\'s de-identified analytics snapshot (once a day; ANALYTICS_FORCE=1 recomputes)';
    }

    /**
     * Compute (or skip) today's snapshot; returns a PII-free summary.
     */
    public function run(): string
    {
        $today = substr($this->db->now(), 0, 10);
        $force = in_array(strtolower((string) getenv('ANALYTICS_FORCE')), ['1', 'true', 'yes'], true);
        if (!$force && $this->refresher->hasSnapshot($today)) {
            return 'skipped: the snapshot of ' . $today . ' already exists (ANALYTICS_FORCE=1 recomputes it)';
        }
        $result = $this->refresher->refresh($today);

        return sprintf(
            'snapshot %s: %d cells over %d areas (%d old cells pruned)',
            $result['date'],
            $result['rows'],
            $result['areas'],
            $result['pruned'],
        );
    }
}
