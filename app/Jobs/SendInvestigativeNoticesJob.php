<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\InvestigativeNoticeService;

/**
 * Sends tenant notices after ZRP investigative access has ended (§5.9 notification policy,
 * see InvestigativeNoticeService): notices scheduled past their due date, or deferred past the
 * supervisor's date, become `sent` — visible at /tenant/notices and emailed when the tenant's
 * identifier is an email address — each audited as `zrp.notice.sent`.
 */
final class SendInvestigativeNoticesJob implements Job
{
    public function __construct(private readonly InvestigativeNoticeService $notices)
    {
    }

    /**
     * CLI name used by `php bin/cron.php send-investigative-notices`.
     */
    public function name(): string
    {
        return 'send-investigative-notices';
    }

    /**
     * One-line description for `php bin/cron.php --list`.
     */
    public function description(): string
    {
        return 'Tell tenants, once the notice period or a deferral has passed, that ZRP accessed their record';
    }

    /**
     * Send every due notice; returns a PII-free summary.
     */
    public function run(): string
    {
        return 'sent ' . $this->notices->sendDue() . ' tenant notice(s)';
    }
}
