<?php

declare(strict_types=1);

use App\Controllers\Admin\CertificateController as AdminCertificateController;
use App\Controllers\Admin\VerificationRequestController;
use App\Controllers\Institution\DashboardController;
use App\Controllers\Institution\VerificationHistoryController;
use App\Controllers\Institution\VerifyController;
use App\Controllers\PublicVerifyController;
use App\Controllers\Tenant\CertificateController;
use App\Core\Router;

/*
 * Module D — Proof of Residence Certificates, public QR verification and institutional
 * verification (POTVMS.md §5.6–§5.8; FR7, FR8, FR9, FR11; TC07, TC15, TC22).
 * Static paths are registered before {id} paths that would otherwise also match them.
 */

return static function (Router $router): void {
    // Tenant: requests, certificates, PDF download, consent codes.
    $router->group(['prefix' => '/tenant/certificates', 'middleware' => ['auth', 'role:tenant']], static function (Router $r): void {
        $r->get('/', [CertificateController::class, 'index']);
        $r->get('/new', [CertificateController::class, 'create']);
        $r->post('/requests', [CertificateController::class, 'store']);
        $r->get('/requests/{id}', [CertificateController::class, 'showRequest']);
        $r->post('/requests/{id}/respond', [CertificateController::class, 'respond']);
        $r->post('/consents/{id}/revoke', [CertificateController::class, 'revokeConsent']);
        $r->get('/{id}', [CertificateController::class, 'show']);
        $r->get('/{id}/download', [CertificateController::class, 'download']);
        $r->post('/{id}/consents', [CertificateController::class, 'issueConsent']);
    });

    // Platform administrator: review queue, decisions, certificate list, revocation.
    $router->group(['prefix' => '/admin', 'middleware' => ['auth', 'role:platform_admin']], static function (Router $r): void {
        $r->get('/verification-requests', [VerificationRequestController::class, 'index']);
        $r->get('/verification-requests/{id}', [VerificationRequestController::class, 'show']);
        $r->post('/verification-requests/{id}/review', [VerificationRequestController::class, 'startReview']);
        $r->post('/verification-requests/{id}/approve', [VerificationRequestController::class, 'approve']);
        $r->post('/verification-requests/{id}/reject', [VerificationRequestController::class, 'reject']);
        $r->post('/verification-requests/{id}/more-info', [VerificationRequestController::class, 'requestMoreInfo']);
        $r->get('/certificates', [AdminCertificateController::class, 'index']);
        $r->post('/certificates/{id}/revoke', [VerificationRequestController::class, 'revokeCertificate']);
    });

    // Institution verifiers (access level enforced per request by CertificateGuard).
    $router->group(['prefix' => '/institution', 'middleware' => ['auth', 'role:institution.verifier']], static function (Router $r): void {
        $r->get('/', [DashboardController::class, 'index']);
        $r->get('/verify', [VerifyController::class, 'form']);
        $r->post('/verify', [VerifyController::class, 'verify']);
        $r->get('/verifications', [VerificationHistoryController::class, 'index']);
    });

    // Public: no login, rate-limited.
    $router->get('/verify', [PublicVerifyController::class, 'form'], ['throttle:verify']);
    $router->get('/verify/{token}', [PublicVerifyController::class, 'show'], ['throttle:verify']);
};
