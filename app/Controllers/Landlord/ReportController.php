<?php

declare(strict_types=1);

namespace App\Controllers\Landlord;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;
use App\Services\ReportService;

/**
 * Landlord reports (§5.12): property occupancy and tenancy history, own institution only.
 */
final class ReportController
{
    public function __construct(
        private readonly ReportService $reports,
        private readonly Validator $validator,
        private readonly View $view,
        private readonly Session $session,
    ) {
    }

    /**
     * GET /landlord/reports — list of available reports (no data, so nothing to audit).
     */
    public function index(Request $request): Response
    {
        return $this->view->render('landlord/reports/index', [], 'Reports');
    }

    /**
     * GET /landlord/reports/occupancy — occupied/vacant per property and unit (audited as report.view).
     */
    public function occupancy(Request $request): Response
    {
        return $this->view->render('landlord/reports/occupancy', $this->reports->occupancy($request->user()), 'Occupancy report');
    }

    /**
     * GET /landlord/reports/tenancy-history?tenancy=<reference> or ?property=<stand number>
     * (audited as report.view; another institution's record is a 403).
     */
    public function tenancyHistory(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'tenancy' => 'nullable|string|max:20|regex:/^[A-Za-z0-9-]+$/',
            'property' => 'nullable|string|max:60',
        ], ['tenancy' => 'tenancy reference', 'property' => 'stand number'], '/landlord/reports/tenancy-history');

        $report = $this->reports->landlordTenancyHistory(
            $request->user(),
            $data['tenancy'] !== null ? (string) $data['tenancy'] : null,
            $data['tenancy'] === null && $data['property'] !== null ? (string) $data['property'] : null,
        );
        if ($report['mode'] === 'not_found') {
            $this->session->flash('error', $report['kind'] === 'tenancy'
                ? 'No tenancy was found with that reference.'
                : 'No property was found with that stand number.');

            return Response::redirect('/landlord/reports/tenancy-history');
        }

        return $this->view->render('landlord/reports/tenancy_history', $report, 'Tenancy history report');
    }
}
