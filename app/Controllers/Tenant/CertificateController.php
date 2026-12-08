<?php

declare(strict_types=1);

namespace App\Controllers\Tenant;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;
use App\Services\CertificateService;
use App\Services\Chain\ProvenanceService;
use App\Services\ConsentService;
use App\Services\Dashboards\TenantCertificatePageService;
use App\Services\VerificationRequestService;

/**
 * Tenant workspace: certificate requests, certificates, PDF download and consent codes (FR8, FR11, O3).
 */
final class CertificateController
{
    public function __construct(
        private readonly CertificateService $certificates,
        private readonly VerificationRequestService $requests,
        private readonly ConsentService $consents,
        private readonly TenantCertificatePageService $page,
        private readonly ProvenanceService $provenance,
        private readonly Validator $validator,
        private readonly View $view,
        private readonly Session $session,
    ) {
    }

    /**
     * GET /tenant/certificates — my certificates and certificate requests.
     */
    public function index(Request $request): Response
    {
        // CertificateService::tenantOverview (guard + audit) plus the current certificate and what blocks a request.
        return $this->view->render('tenant/certificates/index', $this->page->overview($request->user()), 'Certificates');
    }

    /**
     * GET /tenant/certificates/new — choose an active tenancy to request a certificate for.
     */
    public function create(Request $request): Response
    {
        return $this->view->render('tenant/certificates/create', $this->requests->eligibleTenancies($request->user()), 'Request a certificate');
    }

    /**
     * POST /tenant/certificates/requests — submit a certificate request.
     */
    public function store(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'tenancy_id' => 'required|uuid',
            'disclose_address' => 'nullable|boolean',
            'note' => 'nullable|string|max:500',
        ], ['tenancy_id' => 'tenancy', 'disclose_address' => 'print my address', 'note' => 'note to the reviewer'], '/tenant/certificates/new');

        $created = $this->requests->submit(
            $request->user(),
            (string) $data['tenancy_id'],
            (bool) $data['disclose_address'],
            $data['note'] === null ? null : (string) $data['note'],
        );
        $this->session->flash(
            'success',
            'Certificate request ' . $created['reference'] . ' submitted. It will be reviewed by the platform administrator.',
        );

        return Response::redirect('/tenant/certificates/requests/' . $created['id']);
    }

    /**
     * GET /tenant/certificates/requests/{id} — one of my requests.
     */
    public function showRequest(Request $request): Response
    {
        $data = $this->requests->tenantRequest($request->user(), $request->param('id'));

        return $this->view->render('tenant/certificates/request', $data, 'Certificate request ' . $data['request']['reference']);
    }

    /**
     * POST /tenant/certificates/requests/{id}/respond — answer a request for more information.
     */
    public function respond(Request $request): Response
    {
        $id = $request->param('id');
        $data = $this->validator->validate($request->all(), [
            'response' => 'required|string|max:400',
        ], ['response' => 'your answer'], '/tenant/certificates/requests/' . $id);

        $updated = $this->requests->respond($request->user(), $id, (string) $data['response']);
        $this->session->flash('success', 'Thank you. Request ' . $updated['reference'] . ' has been sent back for review.');

        return Response::redirect('/tenant/certificates/requests/' . $id);
    }

    /**
     * GET /tenant/certificates/{id} — one of my certificates with its QR code, verify link and consent codes.
     */
    public function show(Request $request): Response
    {
        $data = $this->page->show($request->user(), $request->param('id'));
        $data['new_consent'] = $this->session->getFlash('consent_code');
        // Its chain of custody while the chain layer is on (null otherwise): the Certificate Provenance Timeline.
        $data['provenance'] = $this->provenance->certificate($request->user(), (string) $data['certificate']['id']);

        return $this->view->render('tenant/certificates/show', $data, 'Certificate ' . $data['certificate']['reference']);
    }

    /**
     * GET /tenant/certificates/{id}/download — the PDF of a valid certificate.
     */
    public function download(Request $request): Response
    {
        $file = $this->certificates->download($request->user(), $request->param('id'));

        return Response::file($file['path'], $file['name'], 'application/pdf');
    }

    /**
     * POST /tenant/certificates/{id}/consents — create a one-time consent code (shown once), scoped to the current
     * residence or, if the tenant chooses, to the residence history too (new-upgrade/LOOKUPS-PLAN.md).
     */
    public function issueConsent(Request $request): Response
    {
        $id = $request->param('id');
        $data = $this->validator->validate($request->all(), [
            'institution_id' => 'nullable|uuid',
            'scope' => 'nullable|in:' . implode(',', ConsentService::SCOPES),
        ], ['institution_id' => 'institution', 'scope' => 'what the code allows'], '/tenant/certificates/' . $id);

        $consent = $this->consents->issue(
            $request->user(),
            $id,
            $data['institution_id'] === null ? null : (string) $data['institution_id'],
            (string) ($data['scope'] ?? 'current'),
        );
        $this->session->flash('consent_code', $consent);
        $this->session->flash('success', 'Consent code created. Give it to the bank or authority now: it is shown only once.');

        return Response::redirect('/tenant/certificates/' . $id);
    }

    /**
     * POST /tenant/certificates/consents/{id}/revoke — withdraw an unused consent code.
     */
    public function revokeConsent(Request $request): Response
    {
        $consent = $this->consents->revoke($request->user(), $request->param('id'));
        $this->session->flash('success', 'The consent code has been revoked and can no longer be used.');

        return Response::redirect('/tenant/certificates/' . $consent['certificate_id']);
    }
}
