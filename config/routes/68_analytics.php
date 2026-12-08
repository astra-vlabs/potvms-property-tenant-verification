<?php

declare(strict_types=1);

use App\Controllers\Admin\AnalyticsController;
use App\Controllers\Council\InsightsController as CouncilInsightsController;
use App\Controllers\Institution\InsightsController as InstitutionInsightsController;
use App\Controllers\Landlord\InsightsController as LandlordInsightsController;
use App\Controllers\Zrp\InsightsController as ZrpInsightsController;
use App\Core\Router;

/*
 * Analytics and role dashboards (new-upgrade/ANALYTICS-IMPLEMENTATION-PLAN.md; TC46–TC53). Reads only, except
 * the administrator's on-demand snapshot refresh. Role middleware proves the role class; AnalyticsGuard proves
 * the institution and its type (a bank or ZIMRA verifier, a council endorser, a ZRP supervisor, an oversight
 * auditor), and the services suppress every figure below k = 5 and audit every view and export.
 */
return static function (Router $router): void {
    $router->group(['prefix' => '/landlord/insights', 'middleware' => ['auth', 'role:landlord']], static function (Router $r): void {
        $r->get('/', [LandlordInsightsController::class, 'index']);
        $r->get('/export', [LandlordInsightsController::class, 'export']);
    });

    $router->group(['prefix' => '/institution/insights', 'middleware' => ['auth', 'role:institution.verifier']], static function (Router $r): void {
        $r->get('/', [InstitutionInsightsController::class, 'index']);
        $r->get('/export', [InstitutionInsightsController::class, 'export']);
    });

    $router->group(['prefix' => '/council/insights', 'middleware' => ['auth', 'role:institution.endorser']], static function (Router $r): void {
        $r->get('/', [CouncilInsightsController::class, 'index']);
        $r->get('/export', [CouncilInsightsController::class, 'export']);
    });

    $router->group(['prefix' => '/zrp/insights', 'middleware' => ['auth', 'role:institution.supervisor']], static function (Router $r): void {
        $r->get('/', [ZrpInsightsController::class, 'index']);
        $r->get('/export', [ZrpInsightsController::class, 'export']);
    });

    $readers = ['auth', 'role:platform_admin,institution.auditor'];
    $router->group(['prefix' => '/admin/analytics', 'middleware' => $readers], static function (Router $r): void {
        $r->get('/', [AnalyticsController::class, 'index']);
        $r->get('/export', [AnalyticsController::class, 'export']);
    });

    // The same page in the auditor's read-only /audit area (the menu links here; nothing under /audit writes).
    $router->group(['prefix' => '/audit/analytics', 'middleware' => $readers], static function (Router $r): void {
        $r->get('/', [AnalyticsController::class, 'index']);
        $r->get('/export', [AnalyticsController::class, 'export']);
    });

    $router->group(['prefix' => '/admin/analytics', 'middleware' => ['auth', 'role:platform_admin']], static function (Router $r): void {
        $r->post('/refresh', [AnalyticsController::class, 'refresh']);
    });
};
