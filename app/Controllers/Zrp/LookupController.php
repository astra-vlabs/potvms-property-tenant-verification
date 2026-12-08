<?php

declare(strict_types=1);

namespace App\Controllers\Zrp;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;
use App\Services\Chain\ChainAutostart;
use App\Services\InvestigativeAccessService;
use App\Services\Lookups\ZrpLookupService;

/**
 * ZRP "Person lookup" (new-upgrade/LOOKUPS-PLAN.md): starts a supervised investigative request for one person,
 * pre-filled with the full residence scope. Nothing is shown until a different supervisor approves it.
 */
final class LookupController
{
    public function __construct(
        private readonly ZrpLookupService $lookups,
        private readonly Validator $validator,
        private readonly View $view,
        private readonly Session $session,
        private readonly ChainAutostart $autostart,
    ) {
    }

    /**
     * GET /zrp/lookup
     */
    public function show(Request $request): Response
    {
        return $this->view->render('zrp/lookup/index', $this->lookups->form($request->user()), 'Person lookup');
    }

    /**
     * POST /zrp/lookup — submit the request for supervisor review (audited as lookup.zrp.search and zrp.request.submit).
     */
    public function store(Request $request): Response
    {
        $rules = [
            'subject_type' => 'required|in:' . implode(',', ZrpLookupService::TYPES),
            'subject_identifier' => 'required|string|max:40',
            'subject_label' => 'nullable|string|max:120',
            'docket_reference' => 'required|string|max:60',
            'purpose_code' => 'required|string|max:40',
            'lawful_purpose' => 'required|string|min:' . InvestigativeAccessService::MIN_PURPOSE_LENGTH . '|max:2000',
            'authorisation_basis' => 'required|string|max:1000',
            'requested_expires_at' => 'required|string|max:20',
            'urgent' => 'nullable|boolean',
        ];
        foreach (InvestigativeAccessService::SCOPES as $scope) {
            $rules['scope_' . $scope] = 'nullable|boolean';
        }
        $data = $this->validator->validate($request->all(), $rules, [
            'subject_type' => 'identified by',
            'subject_identifier' => 'national ID, passport or POTVMS reference',
            'subject_label' => 'name or description',
            'purpose_code' => 'purpose',
            'requested_expires_at' => 'access needed until',
        ], ZrpLookupService::REDIRECT);

        $result = $this->lookups->start($request->user(), $data);
        $chain = $result['chain'];
        $this->session->flash('success', sprintf(
            'Lookup %s started request %s%s. %s',
            $result['lookup_reference'],
            $result['reference'],
            $result['urgent'] ? ', flagged urgent' : '',
            $chain['prepared']
                ? 'Now sign it on chain with your wallet, below: a supervisor can decide it once the chain holds it.'
                : 'A supervisor must approve it before the residence timeline opens in the case.',
        ));
        if ($chain['prepared']) {
            $this->autostart->mark($chain['anchor_id']);
        } elseif ($chain['reason'] === 'wallet_unbound') {
            $this->autostart->refused($request->user(), $chain['message']);
        } elseif ($chain['message'] !== null) {
            $this->session->flash('error', 'Not recorded on chain yet: ' . $chain['message']);
        }

        return Response::redirect('/zrp/requests/' . $result['id']);
    }
}
