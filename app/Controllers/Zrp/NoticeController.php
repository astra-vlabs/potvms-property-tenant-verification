<?php

declare(strict_types=1);

namespace App\Controllers\Zrp;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;
use App\Services\InvestigativeNoticeService;

/**
 * Supervisor view of the tenant notices of their institution's ended grants, with deferral
 * (§5.9 tenant notification policy; see InvestigativeNoticeService).
 */
final class NoticeController
{
    public function __construct(
        private readonly InvestigativeNoticeService $notices,
        private readonly Validator $validator,
        private readonly View $view,
        private readonly Session $session,
    ) {
    }

    /**
     * GET /zrp/notices — scheduled, deferred and sent notices of the institution.
     */
    public function index(Request $request): Response
    {
        return $this->view->render('zrp/notices/index', $this->notices->institutionNotices($request->user()), 'Tenant notices');
    }

    /**
     * POST /zrp/notices/{id}/defer — defer a notice to a later date with a legal reason.
     */
    public function defer(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'deferred_until' => 'required|date',
            'reason' => 'required|string|max:1000',
        ], ['deferred_until' => 'new release date', 'reason' => 'legal reason'], '/zrp/notices');
        $result = $this->notices->defer($request->user(), $request->param('id'), (string) $data['deferred_until'], (string) $data['reason']);
        $this->session->flash('success', sprintf(
            'Tenant notice for %s deferred until %s (deferral %d).',
            $result['reference'],
            format_date($result['deferred_until']),
            $result['deferral_count'],
        ));

        return Response::redirect('/zrp/notices');
    }
}
