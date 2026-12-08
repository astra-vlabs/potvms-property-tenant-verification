<?php

declare(strict_types=1);

namespace App\Controllers\Audit;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Core\View;
use App\Services\Lookups\LookupActivityService;

/**
 * "Lookup activity" for auditors and administrators (new-upgrade/LOOKUPS-PLAN.md): every stakeholder lookup, never
 * its query or result. Read-only.
 */
final class LookupActivityController
{
    public function __construct(
        private readonly LookupActivityService $activity,
        private readonly Validator $validator,
        private readonly View $view,
    ) {
    }

    /**
     * GET /audit/lookups (audited as lookup.activity.view)
     */
    public function index(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'kind' => 'nullable|in:' . implode(',', LookupActivityService::KINDS),
            'outcome' => 'nullable|in:' . implode(',', LookupActivityService::OUTCOMES),
            'page' => 'nullable|integer|min:1',
        ], [], '/audit/lookups');
        $result = $this->activity->page($request->user(), [
            'kind' => $data['kind'] === null ? null : (string) $data['kind'],
            'outcome' => $data['outcome'] === null ? null : (string) $data['outcome'],
        ], (int) ($data['page'] ?? 1));

        return $this->view->render('audit/lookups', $result, 'Lookup activity');
    }
}
