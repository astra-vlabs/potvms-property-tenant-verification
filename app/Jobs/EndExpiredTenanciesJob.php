<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\TenancyService;

/**
 * Nightly housekeeping (§8.5, §5.5): an active tenancy whose fixed end date has passed
 * becomes ended, as the system actor (history changed_by NULL). Each one gets a history row,
 * a `tenancy.end` audit entry and immediate revocation of its certificates, all in one
 * transaction per tenancy. Open-ended leases are never touched.
 */
final class EndExpiredTenanciesJob implements Job
{
    public function __construct(private readonly TenancyService $tenancies)
    {
    }

    /**
     * CLI name used by bin/cron.php.
     */
    public function name(): string
    {
        return 'end-expired-tenancies';
    }

    /**
     * One-line description for `php bin/cron.php --list`.
     */
    public function description(): string
    {
        return 'End active tenancies whose end date has passed and revoke their certificates';
    }

    /**
     * End expired tenancies; returns a PII-free summary.
     */
    public function run(): string
    {
        return 'ended ' . $this->tenancies->endExpired() . ' tenancy(ies)';
    }
}
