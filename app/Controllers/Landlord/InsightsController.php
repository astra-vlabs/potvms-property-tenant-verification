<?php

declare(strict_types=1);

namespace App\Controllers\Landlord;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Core\View;
use App\Services\Analytics\LandlordInsightsService;
use App\Services\Analytics\LocationScope;

/**
 * The landlord's insights (new-upgrade/ANALYTICS-IMPLEMENTATION-PLAN.md §4): the institution's own portfolio,
 * tenants' households as suppressed aggregates, and the comparison with each city. Scope, suppression and the
 * audit entry live in LandlordInsightsService.
 */
final class InsightsController
{
    public function __construct(
        private readonly LandlordInsightsService $insights,
        private readonly Validator $validator,
        private readonly View $view,
    ) {
    }

    /**
     * GET /landlord/insights[?location of the landlord's own properties] (audited as analytics.view).
     */
    public function index(Request $request): Response
    {
        $filters = $this->validator->validate($request->all(), LocationScope::RULES, [], '/landlord/insights');

        return $this->view->render('insights/landlord', $this->insights->view($request->user(), $filters), 'Insights');
    }

    /**
     * GET /landlord/insights/export: the same figures as CSV (audited as analytics.export).
     */
    public function export(Request $request): Response
    {
        $filters = $this->validator->validate($request->all(), LocationScope::RULES, [], '/landlord/insights');
        $export = $this->insights->export($request->user(), $filters);

        return Response::download($export['content'], $export['filename'], 'text/csv; charset=UTF-8');
    }
}
