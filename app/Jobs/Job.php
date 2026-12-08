<?php

declare(strict_types=1);

namespace App\Jobs;

/**
 * A scheduled task run by bin/cron.php. Put each job in app/Jobs/<Name>Job.php; the
 * dispatcher discovers them automatically. Each run is audited as `cron.run`.
 */
interface Job
{
    /**
     * CLI name, e.g. "expire-certificates".
     */
    public function name(): string;

    /**
     * One-line description for `php bin/cron.php --list`.
     */
    public function description(): string;

    /**
     * Do the work. Returns a short, PII-free summary (e.g. "expired 3 certificates").
     */
    public function run(): string;
}
