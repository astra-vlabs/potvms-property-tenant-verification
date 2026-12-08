<?php

declare(strict_types=1);

use App\Controllers\Admin\PropertyController as AdminPropertyController;
use App\Controllers\Landlord\DashboardController;
use App\Controllers\Landlord\PropertyController;
use App\Controllers\Landlord\UnitController;
use App\Core\Router;

/*
 * Module B — Property Registry (POTVMS.md §5.3; FR3, FR4, O1).
 * Record-level access (own institution only) is enforced by PropertyGuard in PropertyService.
 */

return static function (Router $router): void {
    $router->group(['prefix' => '/landlord', 'middleware' => ['auth', 'role:landlord']], static function (Router $r): void {
        $r->get('/', [DashboardController::class, 'index']);

        $r->get('/properties', [PropertyController::class, 'index']);
        // Registered before /properties/{id} so "new" is never read as an ID.
        $r->get('/properties/new', [PropertyController::class, 'create']);
        $r->post('/properties', [PropertyController::class, 'store']);
        $r->get('/properties/{id}', [PropertyController::class, 'show']);
        $r->get('/properties/{id}/edit', [PropertyController::class, 'edit']);
        $r->put('/properties/{id}', [PropertyController::class, 'update']);

        $r->get('/properties/{id}/units', [UnitController::class, 'index']);
        $r->post('/properties/{id}/units', [UnitController::class, 'store']);
        $r->post('/properties/{id}/units/{unit}/deactivate', [UnitController::class, 'deactivate']);
        $r->post('/properties/{id}/units/{unit}/reactivate', [UnitController::class, 'reactivate']);
    });

    $router->group(['prefix' => '/admin/properties', 'middleware' => ['auth', 'role:platform_admin']], static function (Router $r): void {
        $r->get('/', [AdminPropertyController::class, 'index']);
        $r->get('/{id}', [AdminPropertyController::class, 'show']);
        $r->post('/{id}/endorse', [AdminPropertyController::class, 'endorse']);
        $r->post('/{id}/reject', [AdminPropertyController::class, 'reject']);
        $r->post('/{id}/transfer', [AdminPropertyController::class, 'transfer']);
    });
};
