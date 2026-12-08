<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;
use App\Services\Analytics\InsightsService;
use App\Services\Analytics\LocationScope;

/**
 * Platform analytics for administrators (/admin/analytics) and oversight auditors (/audit/analytics, in their
 * read-only area; /admin/analytics admits them too) (new-upgrade/ANALYTICS-IMPLEMENTATION-PLAN.md §4
 * "Admin / auditor"): every area aggregate, data completeness and the analytics access log. Administrators can
 * also recompute today's snapshot; auditors only read.
 */
final class AnalyticsController
{
    public function __construct(
        private readonly InsightsService $insights,
        private readonly Validator $validator,
        private readonly Session $session,
        private readonly View $view,
    ) {
    }

    /**
     * GET /admin/analytics[?location filter], or /audit/analytics for an auditor (audited as analytics.view).
     */
    public function index(Request $request): Response
    {
        $base = self::base($request);
        $filters = $this->validator->validate($request->all(), LocationScope::RULES, [], $base);
        $data = $this->insights->view($request->user(), 'platform', $filters);

        return $this->view->render('insights/platform', $data + ['base_path' => $base], 'Analytics');
    }

    /**
     * GET /admin/analytics/export[?location filter] or /audit/analytics/export (audited as analytics.export).
     */
    public function export(Request $request): Response
    {
        $filters = $this->validator->validate($request->all(), LocationScope::RULES, [], self::base($request));
        $export = $this->insights->export($request->user(), 'platform', $filters);

        return Response::download($export['content'], $export['filename'], 'text/csv; charset=UTF-8');
    }

    /**
     * POST /admin/analytics/refresh: recompute today's snapshot now (platform administrators only).
     */
    public function refresh(Request $request): Response
    {
        $result = $this->insights->refresh($request->user());
        $this->session->flash('success', sprintf(
            'The analytics snapshot of %s was recomputed: %d figures over %d areas.',
            format_date($result['date']),
            $result['rows'],
            $result['areas'],
        ));

        return Response::redirect('/admin/analytics');
    }

    /**
     * The page's own path: auditors read it in their /audit area, administrators in /admin.
     */
    private static function base(Request $request): string
    {
        return str_starts_with($request->path(), '/audit/') ? '/audit/analytics' : '/admin/analytics';
    }
}
