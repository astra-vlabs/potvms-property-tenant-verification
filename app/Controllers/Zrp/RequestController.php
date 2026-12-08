<?php

declare(strict_types=1);

namespace App\Controllers\Zrp;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;
use App\Repositories\InvestigativeAccessRepository;
use App\Services\Chain\ChainAutostart;
use App\Services\InvestigativeAccessService;
use App\Services\InvestigativeCaseService;

/**
 * Officer investigative access requests (FR13, FR16): new request, my requests, detail.
 * The detail page and case notes are shared with supervisors of the same institution.
 */
final class RequestController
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
     * GET /zrp/requests — the officer's own requests, filterable by status.
     */
    public function index(Request $request): Response
    {
        $filters = $this->validator->validate($request->all(), [
            'status' => 'nullable|in:' . implode(',', InvestigativeAccessRepository::DISPLAY_STATUSES),
            'page' => 'nullable|integer|min:1',
        ], [], '/zrp/requests');
        $data = $this->access->listOwn($request->user(), $filters['status'], (int) ($filters['page'] ?? 1));

        return $this->view->render('zrp/requests/index', $data, 'My access requests');
    }

    /**
     * GET /zrp/requests/new — the request form.
     */
    public function create(Request $request): Response
    {
        return $this->view->render('zrp/requests/create', $this->access->formDefaults($request->user()), 'New access request');
    }

    /**
     * POST /zrp/requests — submit a request for supervisor review.
     */
    public function store(Request $request): Response
    {
        $rules = [
            'docket_reference' => 'required|string|max:60',
            'lawful_purpose' => 'required|string|min:' . InvestigativeAccessService::MIN_PURPOSE_LENGTH . '|max:2000',
            'authorisation_basis' => 'required|string|max:1000',
            'requested_expires_at' => 'required|string|max:20',
        ];
        $labels = ['requested_expires_at' => 'requested expiry'];
        foreach (InvestigativeAccessService::SCOPES as $scope) {
            $rules['scope_' . $scope] = 'nullable|boolean';
        }
        for ($n = 1; $n <= InvestigativeAccessService::FORM_SUBJECT_ROWS; $n++) {
            $rules["subject_{$n}_type"] = 'nullable|in:' . implode(',', InvestigativeAccessService::SUBJECT_TYPES);
            $rules["subject_{$n}_identifier"] = 'nullable|string|max:40';
            $rules["subject_{$n}_label"] = 'nullable|string|max:120';
            $labels["subject_{$n}_type"] = "subject {$n} identifier type";
            $labels["subject_{$n}_identifier"] = "subject {$n} ID or passport number";
            $labels["subject_{$n}_label"] = "subject {$n} name or description";
        }
        $data = $this->validator->validate($request->all(), $rules, $labels, '/zrp/requests/new');

        $result = $this->access->submit($request->user(), $data);
        $chain = $result['chain'];
        $this->session->flash('success', sprintf(
            'Request %s submitted on %s. %s',
            $result['reference'],
            format_date($result['submitted_at'], true),
            $chain['prepared']
                ? 'Now sign it on chain with your wallet, below: a supervisor can decide it once the chain holds it.'
                : 'It is awaiting supervisor review.',
        ));
        if ($chain['prepared']) {
            // The request page opens MetaMask with the officer's requestAccess at once (ChainAutostart, §20).
            $this->autostart->mark($chain['anchor_id']);
        } elseif ($chain['reason'] === 'wallet_unbound') {
            // Saved; the page's call to action links the officer's wallet (not an error).
            $this->autostart->refused($request->user(), $chain['message']);
        } elseif ($chain['message'] !== null) {
            // With the blockchain layer on: the request is saved, but not on chain yet, and the page says why.
            $this->session->flash('error', 'Not recorded on chain yet: ' . $chain['message']);
        }

        return Response::redirect('/zrp/requests/' . $result['id']);
    }

    /**
     * GET /zrp/requests/{id} — request detail, decision, subjects, activity and audit trail.
     */
    public function show(Request $request): Response
    {
        $data = $this->access->show($request->user(), $request->param('id'));

        return $this->view->render('zrp/requests/show', $data, 'Request ' . $data['request']['reference']);
    }

    /**
     * POST /zrp/requests/{id}/notes — add a case note (officer or supervisor).
     */
    public function addNote(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'note' => 'required|string|max:2000',
            'return_to' => 'nullable|in:request,case,review',
        ]);
        $id = $request->param('id');
        $result = $this->cases->addNote($request->user(), $id, (string) $data['note']);
        $this->session->flash('success', sprintf('Note added to %s on %s.', $result['reference'], format_date($result['created_at'], true)));

        return Response::redirect(match ($data['return_to']) {
            'case' => '/zrp/cases/' . $id,
            'review' => '/zrp/review/' . $id,
            default => '/zrp/requests/' . $id,
        });
    }
}
