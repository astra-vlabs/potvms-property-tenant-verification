<?php

declare(strict_types=1);

namespace App\Controllers\Tenant;

use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\InvestigativeNoticeService;

/**
 * Tenant workspace: notices that an investigating institution accessed the tenant's record
 * (§5.9 tenant notification policy). Only notices already sent are ever shown.
 */
final class NoticeController
{
    public function __construct(
        private readonly InvestigativeNoticeService $notices,
        private readonly View $view,
    ) {
    }

    /**
     * GET /tenant/notices — the signed-in tenant's notices.
     */
    public function index(Request $request): Response
    {
        return $this->view->render('tenant/notices/index', $this->notices->tenantNotices($request->user()), 'Notices');
    }

    /**
     * GET /tenant/notices/{id} — one notice (the first opening is recorded).
     */
    public function show(Request $request): Response
    {
        $notice = $this->notices->tenantNotice($request->user(), $request->param('id'));

        return $this->view->render('tenant/notices/show', ['notice' => $notice], 'Notice ' . $notice['request_reference']);
    }
}
