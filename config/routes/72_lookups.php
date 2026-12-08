<?php

declare(strict_types=1);

use App\Controllers\Admin\PersonLookupController;
use App\Controllers\Audit\LookupActivityController;
use App\Controllers\Council\LookupController as CouncilLookupController;
use App\Controllers\Institution\LookupController as InstitutionLookupController;
use App\Controllers\Zrp\LookupController as ZrpLookupController;
use App\Core\Router;

/*
 * Stakeholder lookups with history (new-upgrade/LOOKUPS-PLAN.md). Each role's lookup sits behind the lawful gate
 * that fits it, checked per record by LookupGuard in the services (the role middleware only proves the role class):
 * ZRP starts a supervised request; a verifier needs the customer's history consent (ZIMRA: property level only);
 * a council sees its jurisdiction only; the administrator has registry duty; auditors see the activity, never
 * a result. Searches are POSTs so an identity number never lands in a URL. The landlord's tenant lookup keeps its
 * routes in 30_tenancies.php.
 */
return static function (Router $router): void {
    $router->group(['prefix' => '/zrp', 'middleware' => ['auth', 'role:institution.officer']], static function (Router $r): void {
        $r->get('/lookup', [ZrpLookupController::class, 'show']);
        $r->post('/lookup', [ZrpLookupController::class, 'store']);
    });

    $router->group(['prefix' => '/institution', 'middleware' => ['auth', 'role:institution.verifier']], static function (Router $r): void {
        $r->get('/lookup', [InstitutionLookupController::class, 'show']);
        $r->post('/lookup', [InstitutionLookupController::class, 'search']);
    });

    $router->group(['prefix' => '/council', 'middleware' => ['auth', 'role:institution.endorser']], static function (Router $r): void {
        $r->get('/lookup', [CouncilLookupController::class, 'show']);
        $r->post('/lookup', [CouncilLookupController::class, 'search']);
    });

    $router->group(['prefix' => '/admin', 'middleware' => ['auth', 'role:platform_admin']], static function (Router $r): void {
        $r->get('/lookup', [PersonLookupController::class, 'show']);
        $r->post('/lookup', [PersonLookupController::class, 'search']);
    });

    $router->group(['prefix' => '/audit', 'middleware' => ['auth', 'role:institution.auditor,platform_admin']], static function (Router $r): void {
        $r->get('/lookups', [LookupActivityController::class, 'index']);
    });
};
