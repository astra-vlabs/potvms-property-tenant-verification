<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Core\View;
use App\Services\DocumentService;

/**
 * Platform admin: read-only access to supporting documents for identity and certificate
 * review (§5.11). GET /admin/documents/{id} is linked from the identity-review and
 * certificate-request screens.
 */
final class DocumentController
{
    public function __construct(
        private readonly DocumentService $documents,
        private readonly Validator $validator,
        private readonly View $view,
    ) {
    }

    /**
     * GET /admin/documents — all documents, newest first, optionally filtered by owner type.
     */
    public function index(Request $request): Response
    {
        $filters = $this->validator->validate($request->all(), [
            'owner_type' => 'nullable|in:' . implode(',', array_keys(DocumentService::TYPES_BY_OWNER)),
            'page' => 'nullable|integer|min:1',
        ], [], '/admin/documents');

        $data = $this->documents->adminIndex(
            $request->user(),
            $filters['owner_type'] === null ? null : (string) $filters['owner_type'],
            (int) ($filters['page'] ?? 1),
        );

        return $this->view->render('admin/documents/index', $data + ['ownerTypes' => array_keys(DocumentService::TYPES_BY_OWNER)], 'Documents');
    }

    /**
     * GET /admin/documents/{id} — download any document (attachment only).
     */
    public function download(Request $request): Response
    {
        $file = $this->documents->download($request->user(), $request->param('id'));

        return Response::file($file['path'], $file['name'], $file['mime']);
    }
}
