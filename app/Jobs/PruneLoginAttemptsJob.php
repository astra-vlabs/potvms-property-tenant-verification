<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Repositories\LoginAttemptRepository;

/**
 * Housekeeping: drop rate-limit rows older than a day (every window is shorter than that).
 */
final class PruneLoginAttemptsJob implements Job
{
    public function __construct(private readonly LoginAttemptRepository $attempts)
    {
    }

    public function name(): string
    {
        return 'prune-login-attempts';
    }

    public function description(): string
    {
        return 'Delete rate-limit counters older than 24 hours';
    }

    public function run(): string
    {
        return 'pruned ' . $this->attempts->prune() . ' row(s)';
    }
}
