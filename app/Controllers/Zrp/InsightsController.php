<?php

declare(strict_types=1);

namespace App\Controllers\Zrp;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Core\View;
use App\Services\Analytics\InsightsService;
use App\Services\Analytics\LocationScope;

/**
 * A ZRP supervisor's area insights (new-upgrade/ANALYTICS-IMPLEMENTATION-PLAN.md §4 "ZRP"): residents and
 * turnover by area, and the station's own investigative-access activity. Never a person: the only person-level
 * path stays the supervised, audited investigative access request.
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
     * GET /zrp/insights[?location filter] (audited as analytics.view).
     */
    public function index(Request $request): Response
    {
        $filters = $this->validator->validate($request->all(), LocationScope::RULES, [], '/zrp/insights');

        return $this->view->render('insights/zrp', $this->insights->view($request->user(), 'zrp', $filters), 'Area insights');
    }

    /**
     * GET /zrp/insights/export[?location filter] (audited as analytics.export).
     */
    public function export(Request $request): Response
    {
        $filters = $this->validator->validate($request->all(), LocationScope::RULES, [], '/zrp/insights');
        $export = $this->insights->export($request->user(), 'zrp', $filters);

        return Response::download($export['content'], $export['filename'], 'text/csv; charset=UTF-8');
    }
}
