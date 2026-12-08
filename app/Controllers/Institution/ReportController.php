<?php

declare(strict_types=1);

namespace App\Controllers\Institution;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Core\View;
use App\Services\ReportService;

/**
 * The verifier's own institution's verification activity (§5.12) by date range, outcome and
 * purpose, with an audited CSV export. Another institution's data is never reachable.
 */
final class ReportController
{
    private const LABELS = ['from' => 'start date', 'to' => 'end date'];

    public function __construct(
        private readonly ReportService $reports,
        private readonly Validator $validator,
        private readonly View $view,
    ) {
    }

    /**
     * GET /institution/reports — verification activity report (audited as report.view).
     */
    public function index(Request $request): Response
    {
        [$range, $outcome, $purpose] = $this->input($request);
        $report = $this->reports->institutionVerification($request->user(), $range, $outcome, $purpose);

        return $this->view->render('institution/reports/index', $report, 'Verification reports');
    }

    /**
     * GET /institution/reports/export — the same report as CSV (audited as report.export).
     */
    public function export(Request $request): Response
    {
        [$range, $outcome, $purpose] = $this->input($request);
        $export = $this->reports->institutionVerificationExport($request->user(), $range, $outcome, $purpose);

        return Response::download($export['content'], $export['filename'], 'text/csv; charset=UTF-8');
    }

    /**
     * @return array{0: array{from: string, to: string, start: string, end: string, days: int}, 1: string|null, 2: string|null}
     */
    private function input(Request $request): array
    {
        $data = $this->validator->validate($request->all(), [
            'from' => 'nullable|date',
            'to' => 'nullable|date|after_or_equal:from',
            'outcome' => 'nullable|in:' . implode(',', ReportService::OUTCOMES),
            'purpose' => 'nullable|string|max:32|regex:/^[a-z_]+$/',
        ], self::LABELS, '/institution/reports');

        return [
            $this->reports->dateRange($data['from'], $data['to'], '/institution/reports'),
            $data['outcome'] !== null ? (string) $data['outcome'] : null,
            $data['purpose'] !== null ? (string) $data['purpose'] : null,
        ];
    }
}
