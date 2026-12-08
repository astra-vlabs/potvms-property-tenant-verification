<?php

declare(strict_types=1);

use App\Controllers\Admin\HouseholdController as AdminHouseholdController;
use App\Controllers\PublicHouseholdVerifyController;
use App\Controllers\PublicMemberVerifyController;
use App\Controllers\Tenant\HouseholdController;
use App\Core\Router;

/*
 * Households (new-upgrade/IMPLEMENTATION-PLAN.md §4; TC36–TC45): the tenant's household and its
 * proofs of residence, the administrator's verification queue and registry, and the public
 * household proof check. Static paths are registered before {id} paths that would also match.
 */

return static function (Router $router): void {
    // Tenant: the head of household (member management, proofs) or a member's limited view.
    $router->group(['prefix' => '/tenant/household', 'middleware' => ['auth', 'role:tenant']], static function (Router $r): void {
        $r->get('/', [HouseholdController::class, 'index']);
        $r->post('/', [HouseholdController::class, 'store']);
        $r->get('/proofs/{id}/download', [HouseholdController::class, 'download']);
        $r->get('/member-proofs/{id}/download', [HouseholdController::class, 'downloadMemberProof']);
        $r->post('/{id}/members', [HouseholdController::class, 'addMember']);
        $r->post('/{id}/members/{member}/delist', [HouseholdController::class, 'delist']);
        $r->post('/{id}/members/{member}/proofs', [HouseholdController::class, 'generateMemberProof']);
        $r->post('/{id}/dissolve', [HouseholdController::class, 'dissolve']);
        $r->post('/{id}/relink', [HouseholdController::class, 'relink']);
        $r->post('/{id}/proofs', [HouseholdController::class, 'generate']);
    });

    // Platform administrator: verification and registry officer.
    $router->group(['prefix' => '/admin/households', 'middleware' => ['auth', 'role:platform_admin']], static function (Router $r): void {
        $r->get('/', [AdminHouseholdController::class, 'index']);
        $r->get('/search', [AdminHouseholdController::class, 'search']);
        $r->get('/proofs/{id}/download', [AdminHouseholdController::class, 'download']);
        $r->get('/member-proofs/{id}/download', [AdminHouseholdController::class, 'downloadMemberProof']);
        $r->get('/{id}', [AdminHouseholdController::class, 'show']);
        $r->post('/{id}/verify', [AdminHouseholdController::class, 'verify']);
        $r->post('/{id}/members/{member}/delist', [AdminHouseholdController::class, 'mandateDelist']);
        $r->post('/{id}/member-proofs', [AdminHouseholdController::class, 'generateMemberProof']);
    });

    // Public: no login, rate-limited like the certificate check.
    $router->get('/verify/household/{token}', [PublicHouseholdVerifyController::class, 'show'], ['throttle:verify']);
    // Public check of an individual (member) proof of residence: status only, never a name or an address.
    $router->get('/verify/member/{token}', [PublicMemberVerifyController::class, 'show'], ['throttle:verify']);
};
