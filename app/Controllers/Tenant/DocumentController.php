<?php

declare(strict_types=1);

namespace App\Controllers\Tenant;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;
use App\Services\DocumentService;

/**
 * Tenant workspace: identity documents, certificate-request evidence and lease agreements (§5.11).
 */
final class DocumentController
{
    public function __construct(
        private readonly DocumentService $documents,
        private readonly Validator $validator,
        private readonly View $view,
        private readonly Session $session,
    ) {
    }

    /**
     * GET /tenant/documents — documents list and upload form.
     */
    public function index(Request $request): Response
    {
        return $this->view->render('tenant/documents/index', $this->documents->workspace($request->user()), 'Documents');
    }

    /**
     * POST /tenant/documents — upload an ID copy, utility bill or other evidence (multipart).
     */
    public function store(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'owner' => ['required', 'regex:/^(tenant_profile|verification_request):[0-9a-fA-F-]{36}$/'],
            'document_type' => 'required|in:national_id,passport,utility_bill,other',
        ], ['owner' => 'record', 'document_type' => 'document type'], '/tenant/documents');

        [$ownerType, $ownerId] = explode(':', (string) $data['owner'], 2);
        $document = $this->documents->upload($request->user(), $ownerType, $ownerId, (string) $data['document_type'], $request->file('file'));
        $this->session->flash('success', 'Uploaded ' . $document['original_name'] . ' to ' . $document['owner_label']
            . ' (fingerprint ' . $document['fingerprint'] . ') on ' . format_date($document['created_at'], true) . '.');

        return Response::redirect('/tenant/documents');
    }

    /**
     * GET /tenant/documents/{id} — download (attachment only).
     */
    public function download(Request $request): Response
    {
        $file = $this->documents->download($request->user(), $request->param('id'));

        return Response::file($file['path'], $file['name'], $file['mime']);
    }
}
