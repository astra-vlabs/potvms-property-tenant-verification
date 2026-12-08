<?php

declare(strict_types=1);

use App\Controllers\Admin\DocumentController as AdminDocumentController;
use App\Controllers\Admin\RatingModerationController;
use App\Controllers\Landlord\DocumentController as LandlordDocumentController;
use App\Controllers\Landlord\RatingController as LandlordRatingController;
use App\Controllers\Tenant\DocumentController as TenantDocumentController;
use App\Controllers\Tenant\RatingController as TenantRatingController;
use App\Core\Router;

/*
 * Tenant conduct ratings (§5.10) and supporting documents (§5.11).
 * Record-level access is enforced by RatingGuard / DocumentGuard in the services.
 */

return static function (Router $router): void {
    $router->group(['prefix' => '/landlord', 'middleware' => ['auth', 'role:landlord']], static function (Router $r): void {
        $r->get('/ratings', [LandlordRatingController::class, 'index']);
        $r->get('/ratings/tenancies/{id}', [LandlordRatingController::class, 'create']);
        $r->post('/ratings/tenancies/{id}', [LandlordRatingController::class, 'store']);
        $r->get('/ratings/{id}', [LandlordRatingController::class, 'show']);

        $r->get('/documents', [LandlordDocumentController::class, 'index']);
        $r->post('/documents', [LandlordDocumentController::class, 'store']);
        $r->get('/documents/{id}', [LandlordDocumentController::class, 'download']);
    });

    $router->group(['prefix' => '/tenant', 'middleware' => ['auth', 'role:tenant']], static function (Router $r): void {
        $r->get('/ratings', [TenantRatingController::class, 'index']);
        $r->get('/ratings/{id}', [TenantRatingController::class, 'show']);
        $r->post('/ratings/{id}/reply', [TenantRatingController::class, 'reply']);
        $r->post('/ratings/{id}/dispute', [TenantRatingController::class, 'dispute']);

        $r->get('/documents', [TenantDocumentController::class, 'index']);
        $r->post('/documents', [TenantDocumentController::class, 'store']);
        $r->get('/documents/{id}', [TenantDocumentController::class, 'download']);
    });

    $router->group(['prefix' => '/admin', 'middleware' => ['auth', 'role:platform_admin']], static function (Router $r): void {
        $r->get('/ratings', [RatingModerationController::class, 'index']);
        $r->get('/ratings/{id}', [RatingModerationController::class, 'show']);
        $r->post('/ratings/{id}/moderate', [RatingModerationController::class, 'moderate']);
        $r->post('/ratings/{id}/resolve', [RatingModerationController::class, 'resolve']);

        $r->get('/documents', [AdminDocumentController::class, 'index']);
        $r->get('/documents/{id}', [AdminDocumentController::class, 'download']);
    });
};
