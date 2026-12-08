<?php

declare(strict_types=1);

namespace App\Controllers\Council;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Core\View;
use App\Services\Lookups\PropertyLookupService;

/**
 * The council's "Property lookup" (new-upgrade/LOOKUPS-PLAN.md): a stand within the council's jurisdiction city,
 * with its endorsement, occupancy, household (aggregate) and management history. No names.
 */
final class LookupController
{
    public function __construct(
        private readonly PropertyLookupService $properties,
        private readonly Validator $validator,
        private readonly View $view,
    ) {
    }

    /**
     * GET /council/lookup
     */
    public function show(Request $request): Response
    {
        return $this->view->render('council/lookup', $this->properties->councilForm($request->user()) + ['result' => null], 'Property lookup');
    }

    /**
     * POST /council/lookup
     */
    public function search(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'query' => 'required|string|min:2|max:60',
            'purpose_code' => 'required|string|max:40',
            'lookup_reason' => 'nullable|string|max:255',
        ], ['query' => 'stand number', 'purpose_code' => 'purpose', 'lookup_reason' => 'stated purpose'], '/council/lookup');
        $result = $this->properties->council($request->user(), [
            'query' => (string) $data['query'],
            'purpose_code' => (string) $data['purpose_code'],
            'lookup_reason' => $data['lookup_reason'] === null ? null : (string) $data['lookup_reason'],
        ]);

        return $this->view->render('council/lookup', $this->properties->councilForm($request->user()) + ['result' => $result], 'Property lookup');
    }
}
