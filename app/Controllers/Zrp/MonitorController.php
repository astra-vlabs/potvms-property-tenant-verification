<?php

declare(strict_types=1);

namespace App\Controllers\Zrp;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Core\View;
use App\Services\Chain\ChainAutostart;
use App\Services\Chain\Zrp\ZrpGrantMonitorService;

/**
 * The supervisor's grant monitor (prompt feature 9; docs/CHAIN-ZRP.md):
 *
 *   GET  /zrp/monitor                   every grant of the institution as the contract holds it, read live
 *   GET  /zrp/monitor/live?ids=a,b      JSON: the contract asked again (the script, when a countdown reaches zero)
 *   POST /zrp/monitor/{id}/revoke       revoke an active grant (reason): ends in POTVMS at once, then sign on chain
 *   POST /zrp/monitor/{id}/chain-revoke prepare the on-chain revocation of a grant that already ended in POTVMS
 */
final class MonitorController
{
    public function __construct(
        private readonly ZrpGrantMonitorService $monitor,
        private readonly Validator $validator,
        private readonly View $view,
        private readonly Session $session,
        private readonly ChainAutostart $autostart,
    ) {
    }

    public function index(Request $request): Response
    {
        return $this->view->render('zrp/monitor/index', $this->monitor->monitor($request->user()), 'Grant monitor');
    }

    public function live(Request $request): Response
    {
        $ids = array_values(array_filter(array_map('trim', explode(',', (string) $request->query('ids', '')))));

        return Response::json($this->monitor->live($request->user(), $ids));
    }

    public function revoke(Request $request): Response
    {
        $data = $this->validator->validate(
            $request->all(),
            ['reason' => 'required|string|max:1000'],
            ['reason' => 'revocation reason'],
            '/zrp/monitor',
        );
        try {
            $result = $this->monitor->revoke($request->user(), $request->param('id'), (string) $data['reason']);
        } catch (ValidationException $e) {
            throw new ValidationException($e->errors, '/zrp/monitor');
        }
        $anchor = '#grant-' . strtolower($result['reference']);
        if ($result['chain']['prepared']) {
            $this->session->flash('success', sprintf(
                'Access %s revoked: the officer lost access at %s. Now sign the revocation on chain below, so the public record matches.',
                $result['reference'],
                format_date($result['revoked_at'], true),
            ));
            // The monitor opens MetaMask with the on-chain revocation at once (ChainAutostart, §20).
            $this->autostart->mark($result['chain']['anchor_id']);
        } else {
            $this->session->flash('success', sprintf('Access %s revoked at %s.', $result['reference'], format_date($result['revoked_at'], true)));
            if ($result['chain']['reason'] === 'wallet_unbound') {
                $this->autostart->refused($request->user(), $result['chain']['message']);
            } elseif ($result['chain']['message'] !== null) {
                $this->session->flash('error', 'The revocation is not on chain yet: ' . $result['chain']['message']);
            }
        }

        return Response::redirect('/zrp/monitor' . $anchor);
    }

    public function chainRevoke(Request $request): Response
    {
        try {
            $result = $this->monitor->chainRevoke($request->user(), $request->param('id'));
        } catch (ValidationException $e) {
            throw new ValidationException($e->errors, '/zrp/monitor');
        }
        $this->session->flash('success', sprintf(
            'The on-chain revocation of %s is ready. Sign it with your wallet below.',
            $result['reference'],
        ));
        $this->autostart->mark($result['anchor_id']);

        return Response::redirect('/zrp/monitor#grant-' . strtolower($result['reference']));
    }
}
