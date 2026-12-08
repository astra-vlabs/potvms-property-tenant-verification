<?php

declare(strict_types=1);

namespace App\Controllers\Institution;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Core\View;
use App\Services\Analytics\InsightsService;
use App\Services\Analytics\LocationScope;

/**
 * A verifier institution's insights (new-upgrade/ANALYTICS-IMPLEMENTATION-PLAN.md §2, §4): a bank gets area
 * stability aggregates, ZIMRA property and rented-unit aggregates. Every other institution type is refused
 * (403, InsightsService::verifierDashboard): it has no analytic purpose the plan names.
 */
final class InsightsController
{
    public function __construct(
        private readonly InsightsService $insights,
        private readonly Validator $validator,
        private readonly View $view,
    ) {
    }

    /**
     * GET /institution/insights[?province=&district=&city=&ward=|locality=&by=&rank=&trend=] (audited as analytics.view).
     */
    public function index(Request $request): Response
    {
        $filters = $this->validator->validate($request->all(), LocationScope::RULES, [], '/institution/insights');
        $dashboard = $this->insights->verifierDashboard($request->user());
        $data = $this->insights->view($request->user(), $dashboard, $filters);

        return $this->view->render('insights/' . $dashboard, $data, $dashboard === 'bank' ? 'Area insights' : 'Rental market insights');
    }

    /**
     * GET /institution/insights/export[?…the same location filter] (audited as analytics.export).
     */
    public function export(Request $request): Response
    {
        $filters = $this->validator->validate($request->all(), LocationScope::RULES, [], '/institution/insights');
        $dashboard = $this->insights->verifierDashboard($request->user());
        $export = $this->insights->export($request->user(), $dashboard, $filters);

        return Response::download($export['content'], $export['filename'], 'text/csv; charset=UTF-8');
    }
}
