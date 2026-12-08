<?php

declare(strict_types=1);

namespace App\Controllers\Audit;

use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Core\View;
use App\Services\AuditQueryService;

/**
 * Audit log search and CSV export for auditors and platform administrators (FR10, §5.13).
 * Read-only: there is no route that changes an audit entry.
 */
final class AuditLogController
{
    private const RULES = [
        'action' => 'nullable|string|max:64|regex:/^[a-z0-9_.]+$/i',
        'match' => 'nullable|in:exact,prefix',
        'outcome' => 'nullable|in:success,denied,failed,no_match',
        'actor' => 'nullable|string|max:190',
        'institution' => 'nullable|string|max:20|regex:/^[A-Za-z0-9_-]+$/',
        'subject_type' => 'nullable|string|max:40|regex:/^[a-z_]+$/',
        'subject_reference' => 'nullable|string|max:190',
        'from' => 'nullable|date',
        'to' => 'nullable|date|after_or_equal:from',
    ];

    private const LABELS = [
        'action' => 'action code',
        'actor' => 'actor identifier',
        'institution' => 'institution',
        'subject_type' => 'record type',
        'subject_reference' => 'record reference',
        'from' => 'start date',
        'to' => 'end date',
    ];

    public function __construct(
        private readonly AuditQueryService $audit,
        private readonly Validator $validator,
        private readonly View $view,
    ) {
    }

    /**
     * GET /audit — filtered, paginated audit log (audited as audit.search).
     */
    public function index(Request $request): Response
    {
        [$filters, $page] = $this->input($request);
        $result = $this->audit->search($request->user(), $filters, $page);

        return $this->view->render('audit/index', $result + ['filters' => $filters], 'Audit log');
    }

    /**
     * GET /audit/export — CSV of the current filter (audited as audit.export).
     */
    public function export(Request $request): Response
    {
        [$filters] = $this->input($request);
        $export = $this->audit->export($request->user(), $filters);

        return Response::download($export['content'], $export['filename'], 'text/csv; charset=UTF-8');
    }

    /**
     * Validated filters (as strings) and the page number.
     *
     * @return array{0: array<string, string|null>, 1: int}
     */
    private function input(Request $request): array
    {
        $data = $this->validator->validate($request->all(), self::RULES + ['page' => 'nullable|integer|min:1'], self::LABELS, '/audit');
        if ($data['subject_reference'] !== null && $data['subject_type'] === null) {
            throw ValidationException::withMessage('subject_type', 'Choose the record type of the reference you entered.', '/audit');
        }
        $page = (int) ($data['page'] ?? 1);
        unset($data['page']);

        return [array_map(static fn (mixed $v): ?string => $v === null ? null : (string) $v, $data), $page];
    }
}
