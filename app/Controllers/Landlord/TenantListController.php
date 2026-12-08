<?php

declare(strict_types=1);

namespace App\Controllers\Landlord;

use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\TenancyService;

/**
 * The landlord institution's current tenants (§7 "tenant list"): tenants in active or
 * disputed tenancies on the properties it manages.
 */
final class TenantListController
{
    public function __construct(
        private readonly TenancyService $tenancies,
        private readonly View $view,
    ) {
    }

    /**
     * GET /landlord/tenants — current tenants.
     */
    public function index(Request $request): Response
    {
        return $this->view->render('landlord/tenants/index', $this->tenancies->currentTenants($request->user()), 'Tenants');
    }
}
