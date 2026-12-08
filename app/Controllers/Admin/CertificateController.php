<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Core\View;
use App\Services\CertificateService;

/**
 * Platform administrator: every issued certificate, with status filter and reference search
 * (FR8, FR11). Each row opens the request screen, where a valid certificate can be revoked.
 */
final class CertificateController
{
    public function __construct(
        private readonly CertificateService $certificates,
        private readonly Validator $validator,
        private readonly View $view,
    ) {
    }

    /**
     * GET /admin/certificates — all certificates, newest first.
     */
    public function index(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'status' => 'nullable|in:' . implode(',', CertificateService::LIST_FILTERS),
            'q' => 'nullable|string|max:40',
            'page' => 'nullable|integer|min:1',
        ], ['q' => 'reference'], '/admin/certificates');

        $list = $this->certificates->adminList(
            $request->user(),
            (string) ($data['status'] ?? 'all'),
            $data['q'] === null ? null : (string) $data['q'],
            (int) ($data['page'] ?? 1),
        );

        return $this->view->render('admin/certificates/index', $list, 'Certificates');
    }
}
