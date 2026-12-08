<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;
use App\Services\HouseholdAdminService;
use App\Services\HouseholdMemberPorService;
use App\Services\HouseholdPorService;
use App\Services\HouseholdPresenter;

/**
 * Households for the platform administrator, acting as verification and registry officer
 * (new-upgrade/IMPLEMENTATION-PLAN.md §1 A6, §4).
 */
final class HouseholdController
{
    public function __construct(
        private readonly HouseholdAdminService $households,
        private readonly HouseholdPorService $proofs,
        private readonly Validator $validator,
        private readonly View $view,
        private readonly Session $session,
        private readonly HouseholdMemberPorService $memberProofs,
    ) {
    }

    /**
     * GET /admin/households — the verification queue, the search form and recent changes.
     */
    public function index(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), ['page' => 'nullable|integer|min:1'], [], HouseholdAdminService::QUEUE);

        return $this->view->render('admin/households/index', $this->households->queue($request->user(), (int) ($data['page'] ?? 1)) + [
            'idTypes' => HouseholdPresenter::ID_TYPES,
        ], 'Households');
    }

    /**
     * GET /admin/households/search — by identity number (id_type + query) or household reference.
     */
    public function search(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'by' => 'required|in:identity,reference',
            'id_type' => 'nullable|string|max:20',
            'query' => 'required|string|max:40',
        ], ['query' => 'identity number or reference', 'id_type' => 'identity document'], HouseholdAdminService::QUEUE);
        if ($data['by'] === 'reference') {
            $id = $this->households->findByReference($request->user(), (string) $data['query']);
            if ($id === null) {
                $this->session->flash('error', 'No household has that reference.');

                return Response::redirect(HouseholdAdminService::QUEUE);
            }

            return Response::redirect(HouseholdAdminService::QUEUE . '/' . $id);
        }
        $result = $this->households->searchIdentity($request->user(), (string) ($data['id_type'] ?? 'national_id'), (string) $data['query']);

        return $this->view->render('admin/households/person', ['result' => $result, 'idTypes' => HouseholdPresenter::ID_TYPES], 'Household history');
    }

    /**
     * GET /admin/households/{id} — one household in full.
     */
    public function show(Request $request): Response
    {
        $data = $this->households->show($request->user(), $request->param('id'));

        return $this->view->render('admin/households/show', $data, 'Household ' . $data['household']['reference']);
    }

    /**
     * POST /admin/households/{id}/verify — pending_verification → active.
     */
    public function verify(Request $request): Response
    {
        $id = $request->param('id');
        $this->households->verify($request->user(), $id);
        $this->session->flash('success', 'Household verified. The head of household can now generate a proof of residence.');

        return Response::redirect(HouseholdAdminService::QUEUE . '/' . $id);
    }

    /**
     * POST /admin/households/{id}/members/{member}/delist — mandate a delisting, with a reason.
     */
    public function mandateDelist(Request $request): Response
    {
        $id = $request->param('id');
        $data = $this->validator->validate($request->all(), [
            'reason' => 'required|string|min:10|max:255',
        ], ['reason' => 'reason for the delisting'], HouseholdAdminService::QUEUE . '/' . $id);
        $this->households->mandateDelist($request->user(), $id, $request->param('member'), (string) $data['reason']);
        $this->session->flash('success', 'Delisting recorded. The person can now be registered in another household.');

        return Response::redirect(HouseholdAdminService::QUEUE . '/' . $id);
    }

    /**
     * GET /admin/households/proofs/{id}/download — a proof's PDF (counted and audited).
     */
    public function download(Request $request): Response
    {
        $file = $this->proofs->download($request->user(), $request->param('id'));

        return Response::file($file['path'], $file['name'], 'application/pdf');
    }

    /**
     * POST /admin/households/{id}/member-proofs — an individual proof of residence for one active member (`member`).
     */
    public function generateMemberProof(Request $request): Response
    {
        $id = $request->param('id');
        $back = HouseholdAdminService::QUEUE . '/' . $id;
        $data = $this->validator->validate($request->all(), ['member' => 'required|uuid'], ['member' => 'member'], $back);
        $proof = $this->memberProofs->generate($request->user(), $id, (string) $data['member'], $back);
        $this->session->flash('success', 'Individual proof of residence ' . $proof['reference'] . ' generated.');

        return Response::redirect($back . '#hh-admin-member-proofs');
    }

    /**
     * GET /admin/households/member-proofs/{id}/download — an individual proof's PDF (counted and audited); ?print=1 inline.
     */
    public function downloadMemberProof(Request $request): Response
    {
        $print = $request->query('print') === '1';
        $file = $this->memberProofs->download($request->user(), $request->param('id'), $print, HouseholdAdminService::QUEUE);

        return Response::file($file['path'], $file['name'], 'application/pdf', $print);
    }
}
