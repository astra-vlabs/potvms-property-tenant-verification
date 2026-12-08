<?php

declare(strict_types=1);

use App\Controllers\Admin\ReportController as AdminReportController;
use App\Controllers\Audit\ActivityReportController;
use App\Controllers\Audit\AuditLogController;
use App\Controllers\Institution\ReportController as InstitutionReportController;
use App\Controllers\Landlord\ActivityController as LandlordActivityController;
use App\Controllers\Landlord\ReportController as LandlordReportController;
use App\Controllers\Tenant\ReportController as TenantReportController;
use App\Core\Router;

/*
 * Module G — reports, audit-log views (FR10 views, FR11; POTVMS.md §5.12, §5.13).
 * Every route here is a read (GET): the audit log has no write path at all, and nothing in
 * this module lets an auditor change a record (§4.2). Record-level scope is enforced by
 * ReportGuard in the services.
 */
return static function (Router $router): void {
    $router->group(['prefix' => '/audit', 'middleware' => ['auth', 'role:institution.auditor,platform_admin']], static function (Router $r): void {
        $r->get('/', [AuditLogController::class, 'index']);
        $r->get('/export', [AuditLogController::class, 'export']);
        $r->get('/reports', [ActivityReportController::class, 'index']);
        $r->get('/reports/export', [ActivityReportController::class, 'export']);
    });

    $router->group(['prefix' => '/admin/reports', 'middleware' => ['auth', 'role:platform_admin']], static function (Router $r): void {
        $r->get('/', [AdminReportController::class, 'index']);
        $r->get('/export', [AdminReportController::class, 'export']);
    });

    $router->group(['prefix' => '/institution/reports', 'middleware' => ['auth', 'role:institution.verifier']], static function (Router $r): void {
        $r->get('/', [InstitutionReportController::class, 'index']);
        $r->get('/export', [InstitutionReportController::class, 'export']);
    });

    $router->group(['prefix' => '/landlord', 'middleware' => ['auth', 'role:landlord']], static function (Router $r): void {
        $r->get('/activity', [LandlordActivityController::class, 'index']);
        $r->get('/reports', [LandlordReportController::class, 'index']);
        $r->get('/reports/occupancy', [LandlordReportController::class, 'occupancy']);
        $r->get('/reports/tenancy-history', [LandlordReportController::class, 'tenancyHistory']);
    });

    $router->group(['prefix' => '/tenant/reports', 'middleware' => ['auth', 'role:tenant']], static function (Router $r): void {
        $r->get('/tenancy-history', [TenantReportController::class, 'tenancyHistory']);
    });
};
