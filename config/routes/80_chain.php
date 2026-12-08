<?php

declare(strict_types=1);

use App\Controllers\Chain\AnchorController;
use App\Controllers\Chain\IntegrityController;
use App\Controllers\Chain\ProofController;
use App\Controllers\Chain\WalletController;
use App\Core\Router;

/*
 * Chain layer core (docs/CHAIN-ARCHITECTURE.md §16): wallet binding for every role, and the Transaction
 * Lifecycle Indicator's status and post-back. Domain pages that render a chain action use their own routes
 * (and partials/chain-action.php); these are shared by all of them.
 *
 * The wallet routes are self-service for every signed-in role (a user links their OWN wallet, as they change
 * their own password): Reports/AuditorReadOnlyTest lists them as such. A Path A post-back is only ever made
 * by a role that attests something on chain.
 */

return static function (Router $router): void {
    $router->group(['middleware' => ['auth']], static function (Router $r): void {
        $r->get('/account/wallet', [WalletController::class, 'show']);
        $r->post('/account/wallet/nonce', [WalletController::class, 'nonce']);
        $r->post('/account/wallet/unbind', [WalletController::class, 'unbind']);
        $r->post('/account/wallet', [WalletController::class, 'bind']);
        $r->get('/chain/anchors/{id}', [AnchorController::class, 'status']);
    });
    $router->post(
        '/chain/anchors/{id}/tx',
        [AnchorController::class, 'postTx'],
        ['auth', 'role:tenant,landlord,institution.endorser,institution.officer,institution.supervisor,platform_admin'],
    );

    // ---- chain-integrity: certificates on chain, integrity checks, audit proofs (§9, TC30, TC33) ----------------
    // The admin integrity panel; the demo-only tamper and restore controls answer 404 outside demo mode.
    $router->group(['prefix' => '/admin/chain/integrity', 'middleware' => ['auth', 'role:platform_admin']], static function (Router $r): void {
        $r->get('/', [IntegrityController::class, 'index']);
        $r->post('/run', [IntegrityController::class, 'run']);
        $r->post('/tenancy/{id}/tamper', [IntegrityController::class, 'tamper']);
        $r->post('/tenancy/{id}/restore', [IntegrityController::class, 'restore']);
        $r->get('/{type}/{id}', [IntegrityController::class, 'show']);
    });
    // One audit entry's Merkle proof (JSON, read-only): whoever may read the audit log (ChainIntegrityGuard).
    $router->get('/chain/proofs/audit/{id}', [ProofController::class, 'audit'], ['auth', 'role:platform_admin,institution.auditor']);
    // ---- end chain-integrity ------------------------------------------------------------------------------------

    // ---- integrity-viz (stage 7): the live tamper-detection panel and the Merkle visualiser (docs/CHAIN-INTEGRITY.md §7)
    // The record page's live check (JSON; ?panel=1 adds the panel's HTML, audited): the platform admin only.
    $router->get(
        '/admin/chain/integrity/{type}/{id}/check',
        [IntegrityController::class, 'check'],
        ['auth', 'role:platform_admin'],
    );
    // One audit entry's Merkle proof as a page: whoever may read the audit log (ChainIntegrityGuard proof.view).
    $router->get(
        '/audit/proofs/{id}',
        [\App\Controllers\Chain\MerkleProofController::class, 'show'],
        ['auth', 'role:platform_admin,institution.auditor'],
    );
    // ---- end integrity-viz --------------------------------------------------------------------------------------

    // ---- chain-zrp: investigative access on chain (docs/CHAIN-ZRP.md, TC32) -------------------------------------
    // Decisions, extensions and revocations of active grants go through the existing review, approvals and grants
    // forms (config/routes/50_zrp.php), which prepare their own chain step; InvestigativeAccessGuard decides per record.
    // The officer prepares their request's on-chain signature again (e.g. after linking a wallet).
    $router->post(
        '/zrp/requests/{id}/chain/request',
        [\App\Controllers\Zrp\ChainController::class, 'request'],
        ['auth', 'role:institution.officer'],
    );
    // A supervisor revokes on chain a grant that has already ended in POTVMS (revoked, or its case closed).
    $router->post(
        '/zrp/requests/{id}/chain/revoke',
        [\App\Controllers\Zrp\ChainController::class, 'revoke'],
        ['auth', 'role:institution.supervisor'],
    );
    // ---- end chain-zrp ------------------------------------------------------------------------------------------

    // ---- chain-tenancy: council endorsement, property anchoring, tenancy attestation (§5.2, §5.3, §12, TC29) ----
    // The council endorser's workspace (§2 C9): the queue, one property's attested facts, the on-chain endorsement.
    $router->group(['prefix' => '/council', 'middleware' => ['auth', 'role:institution.endorser']], static function (Router $r): void {
        $r->get('/', [\App\Controllers\Council\DashboardController::class, 'index']);
        $r->get('/properties/{id}', [\App\Controllers\Council\PropertyController::class, 'show']);
        $r->post('/properties/{id}/endorse', [\App\Controllers\Council\PropertyController::class, 'endorse']);
    });
    // The administrator's own Path A steps on a property (§18): re-commit an edited (e.g. endorsed) property, and move
    // management on chain after a transfer. Signed on the review page with the administrator's deployer wallet.
    $router->group(['prefix' => '/admin/properties', 'middleware' => ['auth', 'role:platform_admin']], static function (Router $r): void {
        $r->post('/{id}/chain/recommit', [\App\Controllers\Admin\PropertyController::class, 'chainRecommit']);
        $r->post('/{id}/chain/transfer', [\App\Controllers\Admin\PropertyController::class, 'chainTransfer']);
    });
    // Each POST prepares one Path A step that the person signs on the record's own page; PropertyGuard and
    // TenancyGuard decide per record, and MySQL changes only when the confirmed anchor is applied.
    $router->group(['prefix' => '/landlord', 'middleware' => ['auth', 'role:landlord']], static function (Router $r): void {
        $r->post('/properties/{id}/chain/anchor', [\App\Controllers\Chain\PropertyChainController::class, 'anchor']);
        $r->post('/tenancies/{id}/chain/propose', [\App\Controllers\Chain\TenancyChainController::class, 'propose']);
        $r->post('/tenancies/{id}/chain/withdraw', [\App\Controllers\Chain\TenancyChainController::class, 'withdraw']);
        $r->post('/tenancies/{id}/chain/end', [\App\Controllers\Chain\TenancyChainController::class, 'landlordEnd']);
        $r->post('/tenancies/{id}/chain/renew', [\App\Controllers\Chain\TenancyChainController::class, 'recommit']);
    });
    $router->group(['prefix' => '/tenant', 'middleware' => ['auth', 'role:tenant']], static function (Router $r): void {
        $r->post('/tenancies/{id}/chain/confirm', [\App\Controllers\Chain\TenancyChainController::class, 'confirm']);
        $r->post('/tenancies/{id}/chain/reject', [\App\Controllers\Chain\TenancyChainController::class, 'reject']);
        $r->post('/tenancies/{id}/chain/end', [\App\Controllers\Chain\TenancyChainController::class, 'tenantEnd']);
    });
    // ---- end chain-tenancy --------------------------------------------------------------------------------------

    // ---- provenance (stage 7): the Certificate Provenance Timeline's live status (feature 1) --------------------
    // Read-only JSON for provenance.js: the timeline's live part again, so a pending step settles in place. Whoever may
    // see the record may ask (ProvenanceGuard: the holder, the tenancy's landlords and tenant, the council, the admin).
    $router->get(
        '/chain/provenance/{type}/{id}',
        [\App\Controllers\Chain\ProvenanceController::class, 'status'],
        ['auth', 'role:tenant,landlord,institution.endorser,platform_admin'],
    );
    // ---- end provenance -----------------------------------------------------------------------------------------

    // ---- network-zrp (stage 7): the attestation network graph and the ZRP grant monitor (features 6 and 9) -------
    // The network of on-chain attestations: the admin sees names and links; an oversight auditor role labels only
    // (ChainNetworkGuard decides both). Read-only.
    $router->get('/admin/chain/network', [\App\Controllers\Chain\NetworkController::class, 'index'], ['auth', 'role:platform_admin']);
    $router->get('/audit/network', [\App\Controllers\Chain\NetworkController::class, 'index'], ['auth', 'role:institution.auditor,platform_admin']);
    // The supervisor's grant monitor: every grant of the institution as the contract holds it, read live; the live
    // JSON re-asks the contract when a countdown reaches zero; revoking ends access in POTVMS at once and prepares the
    // on-chain revocation for the supervisor's wallet (InvestigativeAccessGuard decides per record).
    $router->group(['prefix' => '/zrp/monitor', 'middleware' => ['auth', 'role:institution.supervisor']], static function (Router $r): void {
        $r->get('/', [\App\Controllers\Zrp\MonitorController::class, 'index']);
        $r->get('/live', [\App\Controllers\Zrp\MonitorController::class, 'live']);
        $r->post('/{id}/revoke', [\App\Controllers\Zrp\MonitorController::class, 'revoke']);
        $r->post('/{id}/chain-revoke', [\App\Controllers\Zrp\MonitorController::class, 'chainRevoke']);
    });
    // ---- end network-zrp ----------------------------------------------------------------------------------------

    // ---- ops (stage 7-8): chain health, integrity heartbeat, block explorer (features 7, 10 and 3) ----------------
    // The chain health dashboard with the integrity heartbeat: the admin; an oversight auditor reads the same page under
    // /audit (ChainOpsGuard decides both). Read-only; the manual integrity run stays on /admin/chain/integrity/run.
    $router->get('/admin/chain', [\App\Controllers\Chain\ChainHealthController::class, 'index'], ['auth', 'role:platform_admin']);
    $router->get('/audit/chain', [\App\Controllers\Chain\ChainHealthController::class, 'index'], ['auth', 'role:institution.auditor,platform_admin']);
    // The embedded block explorer (the admin only: it resolves wallets to people). Read-only; its JSON is the page's poll.
    $router->group(['prefix' => '/admin/chain/explorer', 'middleware' => ['auth', 'role:platform_admin']], static function (Router $r): void {
        $r->get('/', [\App\Controllers\Chain\ChainExplorerController::class, 'index']);
        $r->get('/blocks', [\App\Controllers\Chain\ChainExplorerController::class, 'blocks']);
    });
    // ---- end ops ------------------------------------------------------------------------------------------------
};
