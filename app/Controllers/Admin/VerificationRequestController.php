<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;
use App\Services\CertificateService;
use App\Services\Chain\ProvenanceService;
use App\Services\VerificationRequestService;

/**
 * Platform administrator: certificate request queue, review decisions and certificate revocation (FR8, FR11).
 */
final class VerificationRequestController
{
    private const FILTERS = 'open,requested,under_review,more_info_requested,approved,rejected,all';

    public function __construct(
        private readonly VerificationRequestService $requests,
        private readonly CertificateService $certificates,
        private readonly ProvenanceService $provenance,
        private readonly Validator $validator,
        private readonly View $view,
        private readonly Session $session,
    ) {
    }

    /**
     * GET /admin/verification-requests — the review queue.
     */
    public function index(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'status' => 'nullable|in:' . self::FILTERS,
            'page' => 'nullable|integer|min:1',
        ], [], '/admin/verification-requests');

        $queue = $this->requests->queue($request->user(), (string) ($data['status'] ?? 'open'), (int) ($data['page'] ?? 1));

        return $this->view->render('admin/verification-requests/index', $queue, 'Certificate requests');
    }

    /**
     * GET /admin/verification-requests/{id} — everything needed to decide one request.
     */
    public function show(Request $request): Response
    {
        $data = $this->requests->adminDetail($request->user(), $request->param('id'));
        // The issued certificate's chain of custody while the chain layer is on (null otherwise).
        $data['provenance'] = ($data['certificate'] ?? null) !== null
            ? $this->provenance->certificate($request->user(), (string) $data['certificate']['id'])
            : null;

        return $this->view->render('admin/verification-requests/show', $data, 'Request ' . $data['request']['reference']);
    }

    /**
     * POST /admin/verification-requests/{id}/review — requested → under review.
     */
    public function startReview(Request $request): Response
    {
        $updated = $this->requests->startReview($request->user(), $request->param('id'));
        $this->session->flash('success', 'Request ' . $updated['reference'] . ' is now under review.');

        return Response::redirect('/admin/verification-requests/' . $updated['id']);
    }

    /**
     * POST /admin/verification-requests/{id}/approve — approve and issue the certificate.
     */
    public function approve(Request $request): Response
    {
        $result = $this->requests->approve($request->user(), $request->param('id'));
        $this->session->flash('success', 'Request approved. Certificate ' . $result['certificate']['reference'] . ' has been issued.');

        return Response::redirect('/admin/verification-requests/' . $result['request']['id']);
    }

    /**
     * POST /admin/verification-requests/{id}/reject — reject with a reason.
     */
    public function reject(Request $request): Response
    {
        $id = $request->param('id');
        $data = $this->validator->validate($request->all(), [
            'reason' => 'required|string|min:5|max:500',
        ], ['reason' => 'reason for rejection'], '/admin/verification-requests/' . $id);

        $updated = $this->requests->reject($request->user(), $id, (string) $data['reason']);
        $this->session->flash('success', 'Request ' . $updated['reference'] . ' has been rejected.');

        return Response::redirect('/admin/verification-requests/' . $id);
    }

    /**
     * POST /admin/verification-requests/{id}/more-info — ask the tenant for more information.
     */
    public function requestMoreInfo(Request $request): Response
    {
        $id = $request->param('id');
        $data = $this->validator->validate($request->all(), [
            'note' => 'required|string|min:5|max:500',
        ], ['note' => 'what the tenant must provide'], '/admin/verification-requests/' . $id);

        $updated = $this->requests->requestMoreInfo($request->user(), $id, (string) $data['note']);
        $this->session->flash('success', 'The tenant has been asked for more information on request ' . $updated['reference'] . '.');

        return Response::redirect('/admin/verification-requests/' . $id);
    }

    /**
     * POST /admin/certificates/{id}/revoke — revoke an issued certificate (fraud, admin action).
     */
    public function revokeCertificate(Request $request): Response
    {
        $id = $request->param('id');
        $data = $this->validator->validate($request->all(), [
            'reason' => 'required|string|min:5|max:255',
        ], ['reason' => 'reason for revocation']);

        $certificate = $this->certificates->revokeByAdmin($request->user(), $id, (string) $data['reason']);
        $this->session->flash(
            'success',
            'Certificate ' . $certificate['reference'] . ' has been revoked. The public verification page now shows it as revoked.',
        );

        return Response::redirect('/admin/verification-requests/' . $certificate['verification_request_id']);
    }
}
