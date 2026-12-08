<?php

declare(strict_types=1);

use App\Controllers\Landlord\TenancyController as LandlordTenancyController;
use App\Controllers\Landlord\TenantListController;
use App\Controllers\Landlord\TenantLookupController;
use App\Controllers\Tenant\DashboardController as TenantDashboardController;
use App\Controllers\Tenant\TenancyController as TenantTenancyController;
use App\Core\Router;

/*
 * Module C — Tenancy Management & Tenant Workspace (POTVMS.md §5.5, §6.1, §6.3; FR6, O2).
 * Record-level access (own institution's / own tenancies only) is enforced by TenancyGuard
 * inside TenancyService and TenantLookupService.
 */

return static function (Router $router): void {
    $router->group(['prefix' => '/landlord', 'middleware' => ['auth', 'role:landlord']], static function (Router $r): void {
        $r->get('/tenancies', [LandlordTenancyController::class, 'index']);
        // Registered before /tenancies/{id} so "new" is never read as an ID.
        $r->get('/tenancies/new', [LandlordTenancyController::class, 'create']);
        $r->post('/tenancies', [LandlordTenancyController::class, 'store']);
        $r->get('/tenancies/{id}', [LandlordTenancyController::class, 'show']);
        $r->get('/tenancies/{id}/edit', [LandlordTenancyController::class, 'edit']);
        $r->put('/tenancies/{id}', [LandlordTenancyController::class, 'update']);
        $r->post('/tenancies/{id}/send', [LandlordTenancyController::class, 'send']);
        $r->post('/tenancies/{id}/withdraw', [LandlordTenancyController::class, 'withdraw']);
        $r->post('/tenancies/{id}/renew', [LandlordTenancyController::class, 'renew']);
        $r->post('/tenancies/{id}/end', [LandlordTenancyController::class, 'end']);
        $r->post('/tenancies/{id}/terminate', [LandlordTenancyController::class, 'terminate']);
        $r->post('/tenancies/{id}/dispute', [LandlordTenancyController::class, 'dispute']);
        $r->post('/tenancies/{id}/resolve', [LandlordTenancyController::class, 'resolve']);

        $r->get('/tenant-lookup', [TenantLookupController::class, 'show']);
        $r->post('/tenant-lookup', [TenantLookupController::class, 'search']);

        $r->get('/tenants', [TenantListController::class, 'index']);
    });

    $router->group(['prefix' => '/tenant', 'middleware' => ['auth', 'role:tenant']], static function (Router $r): void {
        $r->get('/', [TenantDashboardController::class, 'index']);
        $r->get('/tenancies', [TenantTenancyController::class, 'index']);
        $r->get('/tenancies/{id}', [TenantTenancyController::class, 'show']);
        $r->post('/tenancies/{id}/confirm', [TenantTenancyController::class, 'confirm']);
        $r->post('/tenancies/{id}/reject', [TenantTenancyController::class, 'reject']);
        $r->post('/tenancies/{id}/move-out', [TenantTenancyController::class, 'moveOut']);
    });
};
