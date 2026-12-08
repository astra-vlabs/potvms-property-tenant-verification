<?php

declare(strict_types=1);

namespace App\Controllers\Institution;

use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\Dashboards\InstitutionDashboardService;

/**
 * Institution verifier dashboard: the inline check, this institution's checks as analytics and its
 * recent checks (FR9, O4). Scope, guard and audit live in the services.
 */
final class DashboardController
{
    public function __construct(
        private readonly InstitutionDashboardService $dashboard,
        private readonly View $view,
    ) {
    }

    /**
     * GET /institution
     */
    public function index(Request $request): Response
    {
        return $this->view->render('institution/dashboard', $this->dashboard->overview($request->user()), 'Verification dashboard');
    }
}
