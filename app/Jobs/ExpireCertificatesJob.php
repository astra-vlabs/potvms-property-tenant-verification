<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\CertificateService;

/**
 * Scheduled job (§8.5): mark valid certificates whose expiry time has passed as `expired`.
 * Each certificate expired is audited as `certificate.expire`; the run itself as `cron.run`.
 * Screens and lookups already treat such certificates as expired (live status), so this job
 * only brings the stored status in line.
 */
final class ExpireCertificatesJob implements Job
{
    public function __construct(private readonly CertificateService $certificates)
    {
    }

    /**
     * CLI name.
     */
    public function name(): string
    {
        return 'expire-certificates';
    }

    /**
     * One-line description for `php bin/cron.php --list`.
     */
    public function description(): string
    {
        return 'Mark valid proof of residence certificates past their expiry date as expired';
    }

    /**
     * Expire every certificate due; returns a PII-free summary.
     */
    public function run(): string
    {
        return 'expired ' . $this->certificates->expireDue() . ' certificate(s)';
    }
}
