<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\HouseholdLifecycleService;

/**
 * Daily housekeeping for households (new-upgrade/IMPLEMENTATION-PLAN.md §3 rule 4): a pending
 * or active household whose tenancy is no longer its head's current tenancy becomes suspended,
 * and its proofs of residence are archived (they read as expired from then on). Tenancy end
 * paths already do this in their own transaction (TenancyService::finish); the job catches
 * anything that reached the database another way. One transaction and one household.suspend
 * audit entry per household.
 */
final class SuspendEndedHouseholdsJob implements Job
{
    public function __construct(private readonly HouseholdLifecycleService $households)
    {
    }

    /**
     * CLI name used by bin/cron.php.
     */
    public function name(): string
    {
        return 'suspend-ended-households';
    }

    /**
     * One-line description for `php bin/cron.php --list`.
     */
    public function description(): string
    {
        return 'Suspend households whose head\'s tenancy has ended and archive their proofs of residence';
    }

    /**
     * Suspend households; returns a PII-free summary.
     */
    public function run(): string
    {
        return 'suspended ' . $this->households->suspendEnded() . ' household(s)';
    }
}
