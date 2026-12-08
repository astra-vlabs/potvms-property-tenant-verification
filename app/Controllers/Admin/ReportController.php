<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Core\View;
use App\Services\ReportService;

/**
 * Management summary for platform administrators (§5.12): volumes, turnaround time,
 * rejection reasons and verification outcomes, with an audited CSV export.
 */
final class ReportController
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
     * GET /admin/reports — management summary for a date range (audited as report.view).
     */
    public function index(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), self::RULES, self::LABELS, '/admin/reports');
        $range = $this->reports->dateRange($data['from'], $data['to'], '/admin/reports');

        return $this->view->render('admin/reports/index', $this->reports->management($request->user(), $range), 'Management reports');
    }

    /**
     * GET /admin/reports/export — the summary as CSV (audited as report.export).
     */
    public function export(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), self::RULES, self::LABELS, '/admin/reports');
        $range = $this->reports->dateRange($data['from'], $data['to'], '/admin/reports');
        $export = $this->reports->managementExport($request->user(), $range);

        return Response::download($export['content'], $export['filename'], 'text/csv; charset=UTF-8');
    }
}
