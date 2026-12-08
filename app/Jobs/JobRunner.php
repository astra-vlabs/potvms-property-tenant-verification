<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Core\Container;
use App\Core\Database;
use App\Core\Logger;
use App\Core\RequestContext;
use App\Services\Audit;

/**
 * Discovers Job classes in app/Jobs and runs them with an audit entry per run, so the
 * scheduler is as accountable as a human actor (POTVMS.md §8.5).
 */
final class JobRunner
{
    public function __construct(private readonly Container $container, private readonly string $jobsDirectory)
    {
    }

    /**
     * @return array<string, Job> name => job
     */
    public function discover(): array
    {
        $jobs = [];
        foreach (glob($this->jobsDirectory . '/*Job.php') ?: [] as $file) {
            $class = 'App\\Jobs\\' . basename($file, '.php');
            if (!class_exists($class) || !is_subclass_of($class, Job::class)) {
                continue;
            }
            $job = $this->container->get($class);
            $jobs[$job->name()] = $job;
        }
        ksort($jobs);

        return $jobs;
    }

    /**
     * Run one job; audit success or failure. Returns [ok, summary].
     *
     * @return array{0: bool, 1: string}
     */
    public function run(Job $job): array
    {
        $this->container->get(RequestContext::class)->setCli($job->name());
        $audit = $this->container->get(Audit::class);
        $db = $this->container->get(Database::class);

        try {
            $summary = $job->run();
            $db->transaction(fn () => $audit->record('cron.run', 'job', $job->name(), context: ['summary' => $summary]));

            return [true, $summary];
        } catch (\Throwable $e) {
            $this->container->get(Logger::class)->exception($e, 'Scheduled job failed: ' . $job->name());
            try {
                $db->transaction(fn () => $audit->record(
                    'cron.run',
                    'job',
                    $job->name(),
                    Audit::OUTCOME_FAILED,
                    context: ['error' => $e::class],
                ));
            } catch (\Throwable) {
                // The failure is already in the application log.
            }

            return [false, $e->getMessage()];
        }
    }
}
