<?php

declare(strict_types=1);

namespace App\Controllers\Audit;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Core\View;
use App\Services\ReportService;

/**
 * Aggregate activity reports for auditors and administrators (§5.12, §4.3 Oversight):
 * counts only, no personal record content.
 */
final class ActivityReportController
{
    private const RULES = ['from' => 'nullable|date', 'to' => 'nullable|date|after_or_equal:from'];
    private const LABELS = ['from' => 'start date', 'to' => 'end date'];

    public function __construct(
        private readonly ReportService $reports,
        private readonly Validator $validator,
        private readonly View $view,
    ) {
    }

    /**
     * GET /audit/reports — oversight activity report for a date range (audited as report.view).
     */
    public function index(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), self::RULES, self::LABELS, '/audit/reports');
        $range = $this->reports->dateRange($data['from'], $data['to'], '/audit/reports');

        return $this->view->render('audit/reports', $this->reports->oversight($request->user(), $range), 'Activity reports');
    }

    /**
     * GET /audit/reports/export — the same report as CSV (audited as report.export).
     */
    public function export(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), self::RULES, self::LABELS, '/audit/reports');
        $range = $this->reports->dateRange($data['from'], $data['to'], '/audit/reports');
        $export = $this->reports->oversightExport($request->user(), $range);

        return Response::download($export['content'], $export['filename'], 'text/csv; charset=UTF-8');
    }
}
