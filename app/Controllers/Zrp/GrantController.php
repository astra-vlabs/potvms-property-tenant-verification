<?php

declare(strict_types=1);

namespace App\Controllers\Zrp;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;
use App\Services\Chain\ChainAutostart;
use App\Services\Dashboards\ZrpWorkspaceService;
use App\Services\InvestigativeAccessService;

/**
 * Supervisor view of active grants, with revocation (FR14).
 */
final class GrantController
{
    public function __construct(
        private readonly InvestigativeAccessService $access,
        private readonly ZrpWorkspaceService $workspace,
        private readonly Validator $validator,
        private readonly View $view,
        private readonly Session $session,
        private readonly ChainAutostart $autostart,
    ) {
    }

    /**
     * GET /zrp/grants — active grants of the supervisor's institution.
     */
    public function index(Request $request): Response
    {
        return $this->view->render('zrp/grants/index', [
            'grants' => $this->workspace->grants($request->user()),
            'awaiting' => $this->access->awaitingSignature($request->user()),
            'generated_at' => date('Y-m-d H:i:s'),
        ], 'Active grants');
    }

    /**
     * POST /zrp/grants/{id}/revoke — revoke a grant before it expires. With the blockchain layer on, access
     * ends in POTVMS at once and the same revocation is offered for signing on chain on the request page.
     */
    public function revoke(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), ['reason' => 'required|string|max:1000'], ['reason' => 'revocation reason']);
        $id = $request->param('id');
        $result = $this->access->revoke($request->user(), $id, (string) $data['reason']);
        $chain = $result['chain'];
        if ($chain['prepared']) {
            $this->session->flash('success', sprintf(
                'Access %s revoked on %s: the officer has lost access. Now sign the revocation on chain so the public record matches.',
                $result['reference'],
                format_date($result['revoked_at'], true),
            ));
            // The request page opens MetaMask with the on-chain revocation at once (ChainAutostart, §20).
            $this->autostart->mark($chain['anchor_id']);

            return Response::redirect('/zrp/requests/' . $id);
        }
        $this->session->flash('success', sprintf('Access %s revoked on %s.', $result['reference'], format_date($result['revoked_at'], true)));
        if ($chain['reason'] === 'wallet_unbound') {
            $this->autostart->refused($request->user(), $chain['message']);
        } elseif ($chain['message'] !== null) {
            $this->session->flash('error', 'The revocation is not on chain yet: ' . $chain['message']);
        }

        return Response::redirect('/zrp/grants');
    }
}
