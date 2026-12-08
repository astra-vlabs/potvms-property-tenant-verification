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
use App\Services\InvestigativeAccessService;
use App\Services\InvestigativeCaseService;

/**
 * Supervisor approvals on active grants: subject additions, extensions and flags (§5.9).
 */
final class ApprovalController
{
    public function __construct(
        private readonly InvestigativeAccessService $access,
        private readonly InvestigativeCaseService $cases,
        private readonly Validator $validator,
        private readonly View $view,
        private readonly Session $session,
        private readonly ChainAutostart $autostart,
    ) {
    }

    /**
     * GET /zrp/approvals — pending subjects and extensions, open flags.
     */
    public function index(Request $request): Response
    {
        return $this->view->render('zrp/approvals/index', $this->access->approvals($request->user()), 'Extensions & subjects');
    }

    /**
     * POST /zrp/approvals/subjects/{id} — approve or deny a subject addition.
     */
    public function decideSubject(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), ['decision' => 'required|in:approve,deny'], [], '/zrp/approvals');
        $result = $this->access->decideSubject($request->user(), $request->param('id'), (string) $data['decision']);
        $this->session->flash('success', sprintf(
            'Subject on %s %s on %s.',
            $result['reference'],
            $result['decision'],
            format_date($result['decided_at'], true),
        ));

        return Response::redirect('/zrp/approvals');
    }

    /**
     * POST /zrp/approvals/extensions/{id} — approve or deny an extension.
     */
    public function decideExtension(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'decision' => 'required|in:approve,deny',
            'note' => 'nullable|string|max:1000',
        ], [], '/zrp/approvals');
        try {
            $result = $this->access->decideExtension($request->user(), $request->param('id'), (string) $data['decision'], $data['note']);
        } catch (ValidationException $e) {
            // With the chain layer on an approved extension exists only on chain: no wallet means the call to link one.
            $this->autostart->walletHint($request->user());
            throw $e;
        }
        if ($result['chain'] !== null) {
            // Blockchain layer on: the extension is ready to sign; the expiry moves once the chain confirms it.
            $this->session->flash('success', sprintf(
                'The extension of %s is ready to sign on chain. The new expiry takes effect once the chain confirms your signature.',
                $result['reference'],
            ));
            // The request page opens MetaMask with the extension at once (ChainAutostart, §20).
            $this->autostart->mark($result['chain']['anchor_id'] ?? null);

            return Response::redirect('/zrp/requests/' . $result['request_id']);
        }
        $this->session->flash('success', sprintf(
            'Extension of %s %s on %s; access ends %s.',
            $result['reference'],
            $result['decision'],
            format_date($result['decided_at'], true),
            format_date($result['expires_at'], true),
        ));

        return Response::redirect('/zrp/approvals');
    }

    /**
     * POST /zrp/approvals/flags/{id}/resolve — mark a flag resolved.
     */
    public function resolveFlag(Request $request): Response
    {
        $result = $this->cases->resolveFlag($request->user(), $request->param('id'));
        $this->session->flash('success', sprintf('Flag on %s resolved on %s.', $result['reference'], format_date($result['resolved_at'], true)));

        return Response::redirect('/zrp/approvals');
    }
}
