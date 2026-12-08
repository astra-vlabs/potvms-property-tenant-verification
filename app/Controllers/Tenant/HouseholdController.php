<?php

declare(strict_types=1);

namespace App\Controllers\Tenant;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;
use App\Services\HouseholdMemberPorService;
use App\Services\HouseholdPorService;
use App\Services\HouseholdPresenter;
use App\Services\HouseholdService;

/**
 * Tenant workspace: the household (new-upgrade/IMPLEMENTATION-PLAN.md §4). The head of
 * household manages members and proofs of residence; a member with an account sees the limited
 * view; any other tenant can register a household in a current tenancy.
 */
final class HouseholdController
{
    public function __construct(
        private readonly HouseholdService $households,
        private readonly HouseholdPorService $proofs,
        private readonly Validator $validator,
        private readonly View $view,
        private readonly Session $session,
        private readonly HouseholdMemberPorService $memberProofs,
    ) {
    }

    /**
     * GET /tenant/household — the household page (head, member or none).
     */
    public function index(Request $request): Response
    {
        return $this->view->render('tenant/household/index', $this->households->page($request->user()) + [
            'relationships' => HouseholdPresenter::RELATIONSHIPS,
            'idTypes' => HouseholdPresenter::ID_TYPES,
        ], 'Household');
    }

    /**
     * POST /tenant/household — register a household in a current tenancy.
     */
    public function store(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), ['tenancy_id' => 'required|uuid'], ['tenancy_id' => 'tenancy'], HouseholdService::PAGE);
        $household = $this->households->create($request->user(), (string) $data['tenancy_id']);
        $this->session->flash('success', 'Household ' . $household['reference'] . ' registered. Add the people who live with you; '
            . 'an administrator will verify the household.');

        return Response::redirect(HouseholdService::PAGE);
    }

    /**
     * POST /tenant/household/{id}/members — register a member.
     */
    public function addMember(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'id_type' => 'required|string|max:20',
            'identity_number' => 'required|string|max:40',
            'full_name' => 'required|string|max:150',
            'date_of_birth' => 'nullable|date',
            'relationship' => 'required|string|max:24',
            'dependent_role' => 'nullable|string|max:60',
        ], [
            'id_type' => 'identity document',
            'identity_number' => 'identity number',
            'full_name' => 'full name',
            'date_of_birth' => 'date of birth',
            'dependent_role' => 'role in the household',
        ], HouseholdService::PAGE);
        $member = $this->households->addMember($request->user(), $request->param('id'), $data);
        $this->session->flash('success', $member['name'] . ' is now a member of your household.');

        return Response::redirect(HouseholdService::PAGE);
    }

    /**
     * POST /tenant/household/{id}/members/{member}/delist — delist a member with a reason.
     */
    public function delist(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'reason' => 'required|string|min:3|max:255',
            'outcome' => 'required|in:delisted,transferred',
        ], ['reason' => 'reason', 'outcome' => 'why they are leaving'], HouseholdService::PAGE);
        $this->households->delist($request->user(), $request->param('id'), $request
            ->param('member'), (string) $data['reason'], (string) $data['outcome']);
        $this->session->flash('success', 'Member delisted. They can now be registered in another household; your history keeps the record.');

        return Response::redirect(HouseholdService::PAGE);
    }

    /**
     * POST /tenant/household/{id}/dissolve — dissolve the household (every other member delisted first).
     */
    public function dissolve(Request $request): Response
    {
        $this->households->dissolve($request->user(), $request->param('id'));
        $this->session->flash('success', 'Household dissolved. Its history and proofs are kept.');

        return Response::redirect(HouseholdService::PAGE);
    }

    /**
     * POST /tenant/household/{id}/relink — move a suspended household to another current tenancy.
     */
    public function relink(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), ['tenancy_id' => 'required|uuid'], ['tenancy_id' => 'tenancy'], HouseholdService::PAGE);
        $this->households->relink($request->user(), $request->param('id'), (string) $data['tenancy_id']);
        $this->session->flash('success', 'Household moved to your current tenancy. An administrator will verify it again.');

        return Response::redirect(HouseholdService::PAGE);
    }

    /**
     * POST /tenant/household/{id}/proofs — generate a household proof of residence.
     */
    public function generate(Request $request): Response
    {
        $proof = $this->proofs->generate($request->user(), $request->param('id'));
        $this->session->flash('success', 'Proof of residence ' . $proof['reference'] . ' generated for ' . $proof['member_count'] . ' members.');

        return Response::redirect(HouseholdService::PAGE);
    }

    /**
     * GET /tenant/household/proofs/{id}/download — the PDF (counted and audited).
     */
    public function download(Request $request): Response
    {
        $file = $this->proofs->download($request->user(), $request->param('id'));

        return Response::file($file['path'], $file['name'], 'application/pdf');
    }

    /**
     * POST /tenant/household/{id}/members/{member}/proofs — an individual proof of residence for one member
     * (the head: any active member; a member with a linked account: themself only).
     */
    public function generateMemberProof(Request $request): Response
    {
        $proof = $this->memberProofs->generate($request->user(), $request->param('id'), $request->param('member'));
        $this->session->flash('success', 'Individual proof of residence ' . $proof['reference'] . ' generated for ' . $proof['name'] . '.');

        return Response::redirect(HouseholdService::PAGE . '#member-proofs');
    }

    /**
     * GET /tenant/household/member-proofs/{id}/download — the PDF (counted and audited); ?print=1 opens it inline to print.
     */
    public function downloadMemberProof(Request $request): Response
    {
        $print = $request->query('print') === '1';
        $file = $this->memberProofs->download($request->user(), $request->param('id'), $print);

        return Response::file($file['path'], $file['name'], 'application/pdf', $print);
    }
}
