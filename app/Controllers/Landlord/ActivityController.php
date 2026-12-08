<?php

declare(strict_types=1);

namespace App\Controllers\Landlord;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Core\View;
use App\Services\AuditQueryService;

/**
 * Landlord workspace "audit activity" (§7): read-only list of audit entries whose actor
 * belongs to the landlord's own institution.
 */
final class ActivityController
{
    public function __construct(
        private readonly AuditQueryService $audit,
        private readonly Validator $validator,
        private readonly View $view,
    ) {
    }

    /**
     * GET /landlord/activity — own institution's activity (audited as audit.search).
     */
    public function index(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'action' => 'nullable|string|max:64|regex:/^[a-z0-9_.]+$/i',
            'from' => 'nullable|date',
            'to' => 'nullable|date|after_or_equal:from',
            'page' => 'nullable|integer|min:1',
        ], ['action' => 'action code', 'from' => 'start date', 'to' => 'end date'], '/landlord/activity');
        $filters = [
            'action' => $data['action'] !== null ? (string) $data['action'] : null,
            'from' => $data['from'] !== null ? (string) $data['from'] : null,
            'to' => $data['to'] !== null ? (string) $data['to'] : null,
        ];
        $result = $this->audit->institutionActivity($request->user(), $filters, (int) ($data['page'] ?? 1));

        return $this->view->render('landlord/activity/index', $result + ['filters' => $filters], 'Activity');
    }
}
