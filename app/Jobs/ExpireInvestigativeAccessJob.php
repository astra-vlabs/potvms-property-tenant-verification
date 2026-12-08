<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\InvestigativeAccessService;

/**
 * Ends ZRP investigative access automatically at `expires_at` (§5.9, §8.5): every approved
 * grant past its expiry becomes `expired`, each audited as `zrp.request.expire`, and the tenant
 * notices of the grant are scheduled in the same transaction (send-investigative-notices sends
 * them when due).
 */
final class ExpireInvestigativeAccessJob implements Job
{
    public function __construct(private readonly InvestigativeAccessService $access)
    {
    }

    /**
     * CLI name used by `php bin/cron.php expire-investigative-access`.
     */
    public function name(): string
    {
        return 'expire-investigative-access';
    }

    /**
     * One-line description for `php bin/cron.php --list`.
     */
    public function description(): string
    {
        return 'Mark approved ZRP investigative access grants past their expiry as expired';
    }

    /**
     * Expire every due grant; returns a PII-free summary.
     */
    public function run(): string
    {
        return 'expired ' . $this->access->expireDue() . ' investigative access grant(s)';
    }
}
