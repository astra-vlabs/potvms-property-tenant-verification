<?php

declare(strict_types=1);

namespace App\Controllers\Landlord;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;
use App\Services\DocumentService;

/**
 * Landlord workspace: documents on the institution's properties and tenancies (§5.11).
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
     * GET /landlord/documents — documents list and upload form.
     */
    public function index(Request $request): Response
    {
        return $this->view->render('landlord/documents/index', $this->documents->workspace($request->user()), 'Documents');
    }

    /**
     * POST /landlord/documents — upload a council endorsement, lease agreement or other evidence (multipart).
     */
    public function store(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'owner' => ['required', 'regex:/^(property|tenancy):[0-9a-fA-F-]{36}$/'],
            'document_type' => 'required|in:council_endorsement,lease_agreement,other',
        ], ['owner' => 'property or tenancy', 'document_type' => 'document type'], '/landlord/documents');

        [$ownerType, $ownerId] = explode(':', (string) $data['owner'], 2);
        $document = $this->documents->upload($request->user(), $ownerType, $ownerId, (string) $data['document_type'], $request->file('file'));
        $this->session->flash('success', 'Uploaded ' . $document['original_name'] . ' to ' . $document['owner_label']
            . ' (fingerprint ' . $document['fingerprint'] . ') on ' . format_date($document['created_at'], true) . '.');

        return Response::redirect('/landlord/documents');
    }

    /**
     * GET /landlord/documents/{id} — download (attachment only).
     */
    public function download(Request $request): Response
    {
        $file = $this->documents->download($request->user(), $request->param('id'));

        return Response::file($file['path'], $file['name'], $file['mime']);
    }
}
