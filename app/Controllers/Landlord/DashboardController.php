<?php

declare(strict_types=1);

namespace App\Controllers\Landlord;

use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\Dashboards\LandlordDashboardService;

/**
 * Landlord workspace home (§7): occupancy of the institution's portfolio as the focal figure,
 * the work waiting, move-in/move-out trends, open tenancies per property and recent tenancy
 * events — all for the landlord's own institution only.
 */
final class DashboardController
{
    public function __construct(
        private readonly LandlordDashboardService $dashboard,
        private readonly View $view,
    ) {
    }

    /**
     * GET /landlord
     */
    public function index(Request $request): Response
    {
        return $this->view->render('landlord/dashboard', $this->dashboard->build($request->user()), 'Landlord dashboard');
    }
}
