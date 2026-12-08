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

/**
 * Supervisor review of pending investigative access requests (FR14): approve, approve with
 * a narrower scope or shorter expiry, or deny with a reason.
 */
final class ReviewController
{
    public function __construct(
        private readonly InvestigativeAccessService $access,
        private readonly Validator $validator,
        private readonly View $view,
        private readonly Session $session,
        private readonly ChainAutostart $autostart,
    ) {
    }

    /**
     * GET /zrp/review — pending requests of the supervisor's institution.
     */
    public function index(Request $request): Response
    {
        return $this->view->render('zrp/review/index', [
            'requests' => $this->access->reviewQueue($request->user()),
        ], 'Pending requests');
    }

    /**
     * GET /zrp/review/{id} — one request with the decision form.
     */
    public function show(Request $request): Response
    {
        $data = $this->access->reviewDetail($request->user(), $request->param('id'));

        return $this->view->render('zrp/review/show', $data, 'Review ' . $data['request']['reference']);
    }

    /**
     * POST /zrp/review/{id} — record the decision.
     */
    public function decide(Request $request): Response
    {
        $rules = [
            'decision' => 'required|in:approve,deny',
            'expires_at' => 'nullable|string|max:20',
            'reason' => 'nullable|string|max:1000',
        ];
        foreach (InvestigativeAccessService::SCOPES as $scope) {
            $rules['approve_' . $scope] = 'nullable|boolean';
        }
        $data = $this->validator->validate($request->all(), $rules, ['expires_at' => 'expiry']);

        $id = $request->param('id');
        try {
            $result = $this->access->decide($request->user(), $id, $data);
        } catch (ValidationException $e) {
            // With the chain layer on the decision exists only on chain: no wallet means the call to link one.
            $this->autostart->walletHint($request->user());
            throw $e;
        }
        if ($result['chain'] !== null) {
            // Blockchain layer on: prepared for the supervisor's signature; nothing is decided until the chain confirms it.
            $this->session->flash('success', sprintf(
                'Your %s of %s is ready to sign on chain. It takes effect only once the chain confirms your signature.',
                $result['decision'] === 'deny' ? 'denial' : ($result['narrowed'] ? 'narrowed approval' : 'approval'),
                $result['reference'],
            ));
            // The review page opens MetaMask with the decision at once (ChainAutostart, §20).
            $this->autostart->mark($result['chain']['anchor_id'] ?? null);

            return Response::redirect('/zrp/review/' . $id);
        }
        $message = $result['decision'] === 'deny'
            ? sprintf('Request %s denied on %s.', $result['reference'], format_date((string) $result['decided_at'], true))
            : sprintf(
                'Request %s approved%s on %s; access ends %s.',
                $result['reference'],
                $result['narrowed'] ? ' with a narrowed scope' : '',
                format_date((string) $result['decided_at'], true),
                format_date($result['expires_at'], true),
            );
        $this->session->flash('success', $message);

        return Response::redirect('/zrp/review');
    }
}
