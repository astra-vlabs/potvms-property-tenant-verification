<?php

declare(strict_types=1);

use App\Controllers\Tenant\NoticeController as TenantNoticeController;
use App\Controllers\Zrp\ApprovalController;
use App\Controllers\Zrp\CaseController;
use App\Controllers\Zrp\DashboardController;
use App\Controllers\Zrp\GrantController;
use App\Controllers\Zrp\NoticeController;
use App\Controllers\Zrp\RequestController;
use App\Controllers\Zrp\ReviewController;
use App\Core\Router;

/*
 * ZRP investigative access (POTVMS.md §5.9, §6.4; FR13–FR16). Role middleware per group;
 * record-level rules (own request / own institution / never your own decision) live in
 * InvestigativeAccessGuard and, for tenant notices, InvestigativeNoticeGuard. Officer routes
 * are registered first so /zrp/requests/new is matched before /zrp/requests/{id}.
 */
return static function (Router $router): void {
    $router->group(['prefix' => '/zrp', 'middleware' => ['auth', 'role:institution.officer']], static function (Router $r): void {
        $r->get('/requests', [RequestController::class, 'index']);
        $r->get('/requests/new', [RequestController::class, 'create']);
        $r->post('/requests', [RequestController::class, 'store']);
        $r->get('/cases', [CaseController::class, 'index']);
        $r->get('/cases/{id}', [CaseController::class, 'show']);
        $r->post('/cases/{id}/subjects', [CaseController::class, 'requestSubject']);
        $r->post('/cases/{id}/extensions', [CaseController::class, 'requestExtension']);
        $r->post('/cases/{id}/flags', [CaseController::class, 'raiseFlag']);
        $r->post('/cases/{id}/close', [CaseController::class, 'close']);
    });

    $shared = ['auth', 'role:institution.officer,institution.supervisor'];
    $router->group(['prefix' => '/zrp', 'middleware' => $shared], static function (Router $r): void {
        $r->get('/', [DashboardController::class, 'index']);
        $r->get('/requests/{id}', [RequestController::class, 'show']);
        $r->post('/requests/{id}/notes', [RequestController::class, 'addNote']);
    });

    $router->group(['prefix' => '/zrp', 'middleware' => ['auth', 'role:institution.supervisor']], static function (Router $r): void {
        $r->get('/review', [ReviewController::class, 'index']);
        $r->get('/review/{id}', [ReviewController::class, 'show']);
        $r->post('/review/{id}', [ReviewController::class, 'decide']);
        $r->get('/grants', [GrantController::class, 'index']);
        $r->post('/grants/{id}/revoke', [GrantController::class, 'revoke']);
        $r->get('/approvals', [ApprovalController::class, 'index']);
        $r->post('/approvals/subjects/{id}', [ApprovalController::class, 'decideSubject']);
        $r->post('/approvals/extensions/{id}', [ApprovalController::class, 'decideExtension']);
        $r->post('/approvals/flags/{id}/resolve', [ApprovalController::class, 'resolveFlag']);
        $r->get('/notices', [NoticeController::class, 'index']);
        $r->post('/notices/{id}/defer', [NoticeController::class, 'defer']);
    });

    // Tenant side of the §5.9 notification policy: sent notices about the tenant's own record.
    $router->group(['prefix' => '/tenant/notices', 'middleware' => ['auth', 'role:tenant']], static function (Router $r): void {
        $r->get('/', [TenantNoticeController::class, 'index']);
        $r->get('/{id}', [TenantNoticeController::class, 'show']);
    });
};
