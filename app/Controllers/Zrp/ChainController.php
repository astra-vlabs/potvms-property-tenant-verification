<?php

declare(strict_types=1);

namespace App\Controllers\Zrp;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Services\Chain\ChainAutostart;
use App\Services\Chain\Zrp\ZrpChainService;

/**
 * ZRP steps on chain that are not part of an existing form (docs/CHAIN-ZRP.md): the officer prepares the
 * on-chain request again (after linking a wallet, or after the chain was unreachable), and a supervisor
 * revokes on chain a grant that has already ended in POTVMS. Both land on the request page, where the step
 * is signed (partials/chain-action.php). Decisions, extensions and revocations of active grants go through
 * the review, approvals and grants forms, which prepare their chain step themselves.
 */
final class ChainController
{
    public function __construct(
        private readonly ZrpChainService $chain,
        private readonly Session $session,
        private readonly ChainAutostart $autostart,
    ) {
    }

    /**
     * POST /zrp/requests/{id}/chain/request — the officer's requestAccess, prepared (again) for signing.
     */
    public function request(Request $request): Response
    {
        $id = $request->param('id');
        $result = $this->chain->prepareRequest($request->user(), $id);
        $this->session->flash('success', sprintf(
            'Request %s is ready to sign on chain. Sign it with your wallet below.',
            $result['reference'],
        ));
        $this->autostart->mark($result['anchor_id']);

        return Response::redirect('/zrp/requests/' . $id);
    }

    /**
     * POST /zrp/requests/{id}/chain/revoke — revoke on chain a grant that has ended in POTVMS.
     */
    public function revoke(Request $request): Response
    {
        $id = $request->param('id');
        $result = $this->chain->prepareChainRevocation($request->user(), $id);
        $this->session->flash('success', sprintf(
            'The on-chain revocation of %s is ready to sign. Sign it with your wallet below.',
            $result['reference'],
        ));
        $this->autostart->mark($result['anchor_id']);

        return Response::redirect('/zrp/requests/' . $id);
    }
}
