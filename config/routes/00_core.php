<?php

declare(strict_types=1);

use App\Controllers\AccountController;
use App\Controllers\AuthController;
use App\Controllers\HealthController;
use App\Controllers\HomeController;
use App\Controllers\MfaController;
use App\Core\Router;

return static function (Router $router): void {
    $router->get('/', [HomeController::class, 'index']);
    $router->get('/health', [HealthController::class, 'show']);

    $router->get('/login', [AuthController::class, 'showLogin'], ['guest']);
    $router->post('/login', [AuthController::class, 'login'], ['throttle:login', 'guest']);
    $router->post('/logout', [AuthController::class, 'logout'], ['auth']);
    $router->get('/dashboard', [AuthController::class, 'dashboard'], ['auth']);

    // Second sign-in factor (§5.1 MFA). Guest routes: after the password the session is still
    // not signed in, only marked "second factor pending" (see AuthService).
    $router->get('/login/mfa', [MfaController::class, 'showVerify'], ['guest']);
    $router->post('/login/mfa', [MfaController::class, 'verify'], ['throttle:mfa', 'guest']);
    $router->get('/login/mfa/setup', [MfaController::class, 'showSetup'], ['guest']);
    $router->post('/login/mfa/setup', [MfaController::class, 'confirmSetup'], ['throttle:mfa', 'guest']);

    $router->get('/account/password', [AccountController::class, 'showPassword'], ['auth']);
    $router->post('/account/password', [AccountController::class, 'updatePassword'], ['auth']);
    $router->get('/account/mfa', [MfaController::class, 'showAccount'], ['auth']);
    // Only accounts that use a second factor have recovery codes: the MFA roles (config
    // mfa.required_roles), which also keeps this route out of the auditor's reach.
    $router->post(
        '/account/mfa/recovery-codes',
        [MfaController::class, 'regenerateCodes'],
        ['throttle:mfa', 'auth', 'role:platform_admin,institution.supervisor'],
    );
};
