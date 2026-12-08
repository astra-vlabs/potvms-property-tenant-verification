<?php

declare(strict_types=1);

namespace App\Controllers\Council;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Core\View;
use App\Services\Analytics\InsightsService;
use App\Services\Analytics\LocationScope;

/**
 * A council's population insights (new-upgrade/ANALYTICS-IMPLEMENTATION-PLAN.md §4 "Council"): households and
 * residents of its own jurisdiction city by ward and locality, age bands, composition and growth.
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
     * GET /council/insights[?ward=|locality=&by=&rank=&trend=] (the filter stays inside the council's city; audited as analytics.view).
     */
    public function index(Request $request): Response
    {
        $filters = $this->validator->validate($request->all(), LocationScope::RULES, [], '/council/insights');

        return $this->view->render('insights/council', $this->insights->view($request->user(), 'council', $filters), 'Population insights');
    }

    /**
     * GET /council/insights/export (audited as analytics.export).
     */
    public function export(Request $request): Response
    {
        $filters = $this->validator->validate($request->all(), LocationScope::RULES, [], '/council/insights');
        $export = $this->insights->export($request->user(), 'council', $filters);

        return Response::download($export['content'], $export['filename'], 'text/csv; charset=UTF-8');
    }
}
