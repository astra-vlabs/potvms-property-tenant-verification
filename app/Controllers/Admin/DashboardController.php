<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\Dashboards\AdminDashboardService;

/**
 * Platform administrator dashboard: work queues, platform figures and activity (§5.14, §5.12).
 */
final class DashboardController
{
    public function __construct(private readonly AdminDashboardService $dashboard, private readonly View $view)
    {
    }

    /**
     * GET /admin
     */
    public function index(Request $request): Response
    {
        return $this->view->render('admin/dashboard/index', $this->dashboard->overview($request->user()), 'Administration');
    }
}
