<?php

declare(strict_types=1);

namespace App\Controllers\Zrp;

use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\Dashboards\ZrpDashboardService;

/**
 * ZRP workspace home (§7): the officer's own requests and cases, or the supervisor's queues.
 */
final class DashboardController
{
    public function __construct(
        private readonly ZrpDashboardService $dashboard,
        private readonly View $view,
    ) {
    }

    /**
     * GET /zrp — officer or supervisor dashboard.
     */
    public function index(Request $request): Response
    {
        $data = $this->dashboard->overview($request->user());
        $template = $data['role'] === 'supervisor' ? 'zrp/dashboard/supervisor' : 'zrp/dashboard/officer';

        return $this->view->render($template, $data, 'Investigative access');
    }
}
