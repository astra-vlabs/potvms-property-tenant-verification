<?php

declare(strict_types=1);

/*
 * Scheduled task dispatcher (POTVMS.md §8.5). Run from system cron, e.g. every 15 minutes:
 *
 *   php bin/cron.php all                  run every job
 *   php bin/cron.php expire-certificates  run one job
 *   php bin/cron.php --list               list jobs
 *
 * Exit code is non-zero if any job failed. Every run writes a `cron.run` audit entry.
 */

use App\Core\Bootstrap;
use App\Jobs\JobRunner;

$basePath = dirname(__DIR__);
require $basePath . '/vendor/autoload.php';

$container = Bootstrap::createContainer($basePath);
$runner = new JobRunner($container, $basePath . '/app/Jobs');
$jobs = $runner->discover();
$target = $argv[1] ?? '--list';

if ($target === '--list') {
    foreach ($jobs as $name => $job) {
        printf("  %-32s %s\n", $name, $job->description());
    }
    exit(0);
}

$selected = $target === 'all' ? $jobs : array_intersect_key($jobs, [$target => true]);
if ($selected === []) {
    fwrite(STDERR, "Unknown job: {$target}. Use --list.\n");
    exit(1);
}

$failed = false;
foreach ($selected as $name => $job) {
    [$ok, $summary] = $runner->run($job);
    printf("[%s] %-32s %s\n", $ok ? ' ok ' : 'FAIL', $name, $summary);
    $failed = $failed || !$ok;
}
exit($failed ? 1 : 0);
