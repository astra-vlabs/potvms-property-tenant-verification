<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Core\Storage;
use App\Services\ReportService;

/**
 * Daily verification statistics (POTVMS.md §8.5 "Produce daily verification statistics",
 * §10 Scalability "statistics moved to cron"): counts by outcome, institution type, purpose
 * and lookup type, public verify lookups and certificate issue/revoke/expiry for each day,
 * written to storage/cache/statistics/<Y-m-d>.json. Counts only, never personal data.
 *
 * [Decision] The job covers the previous CATCH_UP_DAYS days and writes only the files that
 * are missing, so it is idempotent when bin/cron.php `all` runs every 15 minutes and it
 * catches up after the scheduler was down. A finished day's file is never rewritten.
 */
final class VerificationStatisticsJob implements Job
{
    public const CATCH_UP_DAYS = 7;

    public function __construct(private readonly ReportService $reports, private readonly Storage $storage)
    {
    }

    /**
     * CLI name of the job.
     */
    public function name(): string
    {
        return 'verification-statistics';
    }

    /**
     * One-line description for `php bin/cron.php --list`.
     */
    public function description(): string
    {
        return 'Write daily verification statistics (counts only) to storage/cache/statistics';
    }

    /**
     * Write the statistics file of every missing day in the catch-up window.
     */
    public function run(): string
    {
        $written = [];
        $today = new \DateTimeImmutable('today');
        for ($offset = self::CATCH_UP_DAYS; $offset >= 1; $offset--) {
            $date = $today->modify('-' . $offset . ' days')->format('Y-m-d');
            $path = self::path($date);
            if ($this->storage->exists($path)) {
                continue;
            }
            $statistics = $this->reports->dailyStatistics($date);
            $this->storage->put($path, (string) json_encode($statistics, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_FORCE_OBJECT));
            $written[] = $date . ': ' . $statistics['verifications']['total'];
        }

        return $written === []
            ? 'up to date'
            : 'wrote ' . count($written) . ' statistics file(s) (' . implode(', ', $written) . ' verifications)';
    }

    /**
     * Storage path (relative to storage/) of one day's statistics.
     */
    public static function path(string $date): string
    {
        return 'cache/statistics/' . $date . '.json';
    }
}
