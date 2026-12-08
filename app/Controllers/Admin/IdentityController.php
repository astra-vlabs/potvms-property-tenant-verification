<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;
use App\Services\IdentityReviewService;
use App\Services\TenantProfileService;

/**
 * Identity checks and identity change requests (FR5, §5.4).
 */
final class IdentityController
{
    public function __construct(
        private readonly IdentityReviewService $reviews,
        private readonly Validator $validator,
        private readonly View $view,
        private readonly Session $session,
    ) {
    }

    /**
     * GET /admin/identity — pending identity checks and change requests.
     */
    public function index(Request $request): Response
    {
        $page = $this->validator->validate($request->all(), ['page' => 'nullable|integer|min:1'], [], '/admin/identity');
        $data = $this->reviews->queue($request->user(), (int) ($page['page'] ?? 1));

        return $this->view->render('admin/identity/index', $data + ['fields' => TenantProfileService::CHANGE_FIELDS], 'Identity reviews');
    }

    /**
     * GET /admin/identity/{id} — review one pending profile against its documents.
     */
    public function show(Request $request): Response
    {
        $profile = $this->reviews->show($request->user(), $request->param('id'));

        return $this->view->render('admin/identity/show', [
            'profile' => $profile,
            'fields' => TenantProfileService::CHANGE_FIELDS,
        ], 'Identity review ' . $profile['tvms_reference']);
    }

    /**
     * POST /admin/identity/{id}/check — mark the identity checked.
     */
    public function check(Request $request): Response
    {
        $id = $request->param('id');
        $tier = $this->reviews->markChecked($request->user(), $id);
        $this->session->flash('success', 'Identity marked as checked. Trust tier is now: ' . str_replace('_', ' ', $tier) . '.');

        return Response::redirect('/admin/identity/' . $id);
    }

    /**
     * POST /admin/identity/{id}/reject — send the identity back with a note for the tenant.
     */
    public function reject(Request $request): Response
    {
        $id = $request->param('id');
        $data = $this->validator->validate($request->all(), [
            'note' => 'required|string|min:10|max:255',
        ], ['note' => 'note to the tenant'], '/admin/identity/' . $id);

        $this->reviews->reject($request->user(), $id, (string) $data['note']);
        $this->session->flash('success', 'Identity sent back to the tenant; the profile stays pending.');

        return Response::redirect('/admin/identity');
    }

    /**
     * POST /admin/identity/{id}/conflict/reject — reject an identity-conflict claim; the
     * registrant is emailed that the identity could not be confirmed.
     */
    public function rejectConflict(Request $request): Response
    {
        $id = $request->param('id');
        $notice = $this->reviews->rejectConflict($request->user(), $id);
        $this->session->flash('success', 'Claim rejected; the profile stays pending. ' . match ($notice) {
            'sent' => 'The registrant has been emailed that the identity could not be confirmed.',
            'suppressed' => 'The registrant\'s address is a reserved (test) domain, so no email was delivered.',
            'no_email' => 'The account has no email address, so the registrant only sees the note on their profile.',
            default => 'The email to the registrant could not be delivered; they still see the note on their profile.',
        });

        return Response::redirect('/admin/identity/' . $id);
    }

    /**
     * POST /admin/identity/{id}/conflict/resolve — give the registrant the claimed number once
     * no other profile holds it.
     */
    public function resolveConflict(Request $request): Response
    {
        $id = $request->param('id');
        $this->reviews->resolveConflict($request->user(), $id);
        $this->session->flash(
            'success',
            'Identity conflict resolved: the profile now holds the number. Check the identity against the document next.',
        );

        return Response::redirect('/admin/identity/' . $id);
    }

    /**
     * GET /admin/identity/changes/{id} — one change request.
     */
    public function showChange(Request $request): Response
    {
        $change = $this->reviews->showChange($request->user(), $request->param('id'));

        return $this->view->render('admin/identity/change', [
            'change' => $change,
            'fields' => TenantProfileService::CHANGE_FIELDS,
            'inUseNote' => IdentityReviewService::IN_USE_NOTE,
        ], 'Identity change request');
    }

    /**
     * POST /admin/identity/changes/{id}/approve
     */
    public function approveChange(Request $request): Response
    {
        $id = $request->param('id');
        $this->reviews->approveChange($request->user(), $id);
        $this->session->flash('success', 'Change approved; the profile now holds the new value.');

        return Response::redirect('/admin/identity/changes/' . $id);
    }

    /**
     * POST /admin/identity/changes/{id}/reject
     */
    public function rejectChange(Request $request): Response
    {
        $id = $request->param('id');
        $data = $this->validator->validate($request->all(), [
            'note' => 'required|string|min:10|max:255',
        ], ['note' => 'note to the tenant'], '/admin/identity/changes/' . $id);

        $this->reviews->rejectChange($request->user(), $id, (string) $data['note']);
        $this->session->flash('success', 'Change request rejected; the profile is unchanged.');

        return Response::redirect('/admin/identity/changes/' . $id);
    }
}
