<?php

declare(strict_types=1);

namespace App\Controllers\Tenant;

use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\Chain\ProvenanceService;
use App\Services\Dashboards\TenantDashboardService;

/**
 * Tenant workspace home (§7): the valid certificate (or the path to one) as the focal point,
 * where the tenant has lived, invitations waiting for confirmation, the trust tier and notices.
 */
final class DashboardController
{
    public function __construct(
        private readonly TenantDashboardService $dashboard,
        private readonly ProvenanceService $provenance,
        private readonly View $view,
    ) {
    }

    /**
     * GET /tenant — dashboard.
     */
    public function index(Request $request): Response
    {
        $data = $this->dashboard->build($request->user());
        // The certificate's chain of custody, compact on its hero, while the chain layer is on (null otherwise).
        $data['provenance'] = ($data['certificate'] ?? null) !== null
            ? $this->provenance->certificate($request->user(), (string) $data['certificate']['id'])
            : null;

        return $this->view->render('tenant/dashboard', $data, 'Dashboard');
    }
}
