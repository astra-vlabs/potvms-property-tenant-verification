<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Core\View;
use App\Services\Lookups\PersonHistoryService;

/**
 * The administrator's unified "Person history" (new-upgrade/LOOKUPS-PLAN.md): tenancies, household memberships,
 * certificates and household proofs on one timeline. Purpose-bound, audited and rate limited.
 */
final class PersonLookupController
{
    public function __construct(
        private readonly PersonHistoryService $history,
        private readonly Validator $validator,
        private readonly View $view,
    ) {
    }

    /**
     * GET /admin/lookup
     */
    public function show(Request $request): Response
    {
        return $this->view->render('admin/lookup', $this->history->form($request->user()) + ['result' => null], 'Person history');
    }

    /**
     * POST /admin/lookup
     */
    public function search(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'by' => 'required|in:' . implode(',', PersonHistoryService::TYPES),
            'query' => 'required|string|min:4|max:40',
            'purpose_code' => 'required|string|max:40',
            'lookup_reason' => 'nullable|string|max:255',
        ], [
            'query' => 'identity number or POTVMS reference',
            'purpose_code' => 'purpose',
            'lookup_reason' => 'stated purpose',
        ], PersonHistoryService::REDIRECT);
        $result = $this->history->lookup($request->user(), [
            'by' => (string) $data['by'],
            'query' => (string) $data['query'],
            'purpose_code' => (string) $data['purpose_code'],
            'lookup_reason' => $data['lookup_reason'] === null ? null : (string) $data['lookup_reason'],
        ]);

        return $this->view->render('admin/lookup', $this->history->form($request->user()) + ['result' => $result], 'Person history');
    }
}
