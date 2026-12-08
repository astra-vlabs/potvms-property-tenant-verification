<?php

declare(strict_types=1);

namespace App\Controllers\Tenant;

use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\ReportService;

/**
 * Tenant reports (§5.12): printable tenancy history of the signed-in tenant.
 */
final class ReportController
{
    public function __construct(private readonly ReportService $reports, private readonly View $view)
    {
    }

    /**
     * GET /tenant/reports/tenancy-history — own confirmed tenancies (audited as report.view).
     */
    public function tenancyHistory(Request $request): Response
    {
        return $this->view->render(
            'tenant/reports/tenancy_history',
            $this->reports->tenantTenancyHistory($request->user()),
            'Tenancy history report',
        );
    }
}
