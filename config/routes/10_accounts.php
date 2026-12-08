<?php

declare(strict_types=1);

use App\Controllers\Admin\DashboardController;
use App\Controllers\Admin\IdentityController;
use App\Controllers\Admin\InstitutionController;
use App\Controllers\Admin\SettingsController;
use App\Controllers\Admin\SystemController;
use App\Controllers\Admin\UserController;
use App\Controllers\RecoveryController;
use App\Controllers\RegistrationController;
use App\Controllers\Tenant\ProfileController;
use App\Core\Router;

/*
 * Module A — Accounts, Onboarding & Tenant Identity (FR1 recovery, FR2, FR5; §5.1, §5.2, §5.4, §5.14).
 * Literal paths are registered before parameterised ones (first match wins).
 */

return static function (Router $router): void {
    // Guest: tenant self-registration (neutral answers + email verification) and password recovery.
    $router->get('/register', [RegistrationController::class, 'show'], ['guest']);
    $router->post('/register', [RegistrationController::class, 'register'], ['throttle:register', 'guest']);
    $router->get('/register/check-email', [RegistrationController::class, 'checkEmail'], ['guest']);
    $router->get('/register/resend', [RegistrationController::class, 'showResend'], ['guest']);
    $router->post('/register/resend', [RegistrationController::class, 'resend'], ['throttle:register', 'guest']);
    $router->get('/register/verify/{token}', [RegistrationController::class, 'verify'], ['guest']);
    $router->get('/recover', [RecoveryController::class, 'showRequest'], ['guest']);
    $router->post('/recover', [RecoveryController::class, 'sendLink'], ['throttle:recovery', 'guest']);
    $router->get('/recover/{token}', [RecoveryController::class, 'showReset'], ['guest']);
    $router->post('/recover/{token}', [RecoveryController::class, 'reset'], ['throttle:recovery', 'guest']);

    // Tenant: own identity profile and change requests.
    $router->group(['prefix' => '/tenant/profile', 'middleware' => ['auth', 'role:tenant']], static function (Router $r): void {
        $r->get('/', [ProfileController::class, 'show']);
        $r->post('/change-requests', [ProfileController::class, 'requestChange']);
        $r->get('/change-requests/{id}', [ProfileController::class, 'showChange']);
    });

    // Platform administration.
    $router->group(['prefix' => '/admin', 'middleware' => ['auth', 'role:platform_admin']], static function (Router $r): void {
        $r->get('/', [DashboardController::class, 'index']);

        $r->get('/institutions', [InstitutionController::class, 'index']);
        $r->get('/institutions/new', [InstitutionController::class, 'create']);
        $r->post('/institutions', [InstitutionController::class, 'store']);
        $r->get('/institutions/{id}', [InstitutionController::class, 'show']);
        $r->get('/institutions/{id}/edit', [InstitutionController::class, 'edit']);
        $r->put('/institutions/{id}', [InstitutionController::class, 'update']);
        $r->post('/institutions/{id}/suspend', [InstitutionController::class, 'suspend']);
        $r->post('/institutions/{id}/reactivate', [InstitutionController::class, 'reactivate']);

        $r->get('/users', [UserController::class, 'index']);
        $r->get('/users/new', [UserController::class, 'create']);
        $r->get('/users/review', [UserController::class, 'review']);
        $r->post('/users', [UserController::class, 'store']);
        $r->get('/users/{id}', [UserController::class, 'show']);
        $r->post('/users/{id}/institution-role', [UserController::class, 'changeRole']);
        $r->post('/users/{id}/suspend', [UserController::class, 'suspend']);
        $r->post('/users/{id}/deactivate', [UserController::class, 'deactivate']);
        $r->post('/users/{id}/reactivate', [UserController::class, 'reactivate']);
        $r->post('/users/{id}/reset-link', [UserController::class, 'issueResetLink']);
        $r->post('/users/{id}/reset-mfa', [UserController::class, 'resetMfa']);
        $r->post('/users/{id}/confirm-access', [UserController::class, 'confirmAccess']);

        $r->get('/identity', [IdentityController::class, 'index']);
        $r->get('/identity/changes/{id}', [IdentityController::class, 'showChange']);
        $r->post('/identity/changes/{id}/approve', [IdentityController::class, 'approveChange']);
        $r->post('/identity/changes/{id}/reject', [IdentityController::class, 'rejectChange']);
        $r->get('/identity/{id}', [IdentityController::class, 'show']);
        $r->post('/identity/{id}/check', [IdentityController::class, 'check']);
        $r->post('/identity/{id}/reject', [IdentityController::class, 'reject']);
        $r->post('/identity/{id}/conflict/reject', [IdentityController::class, 'rejectConflict']);
        $r->post('/identity/{id}/conflict/resolve', [IdentityController::class, 'resolveConflict']);

        $r->get('/settings', [SettingsController::class, 'index']);
        $r->put('/settings', [SettingsController::class, 'update']);
        $r->put('/settings/purposes', [SettingsController::class, 'updatePurposes']);
        $r->get('/system', [SystemController::class, 'index']);
    });
};
