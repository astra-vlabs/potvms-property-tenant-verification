<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;
use App\Services\Chain\ChainAutostart;
use App\Services\PropertyChainService;
use App\Services\PropertyService;

/**
 * Platform administration of the property registry (§5.3, §5.14): the endorsement queue
 * (prototype stand-in for council endorsement) and management transfers. With the chain layer on, also the
 * administrator's own chain steps on a property: re-commit and management transfer (CHAIN-ARCHITECTURE.md §18).
 */
final class PropertyController
{
    private const PER_PAGE = 25;

    public function __construct(
        private readonly PropertyService $properties,
        private readonly PropertyChainService $chain,
        private readonly Validator $validator,
        private readonly View $view,
        private readonly Session $session,
        private readonly ChainAutostart $autostart,
    ) {
    }

    /**
     * GET /admin/properties — endorsement queue, pending first, with filters.
     */
    public function index(Request $request): Response
    {
        $filters = $this->validator->validate($request->all(), [
            'status' => 'nullable|in:' . implode(',', PropertyService::ENDORSEMENT_STATUSES),
            'city' => 'nullable|string|max:80',
            'q' => 'nullable|string|max:60',
            'page' => 'nullable|integer|min:1',
        ], ['q' => 'search'], '/admin/properties');
        $page = (int) ($filters['page'] ?? 1);
        $result = $this->properties->reviewQueue($request->user(), $filters, $page, self::PER_PAGE);

        return $this->view->render('admin/properties/index', $result + ['filters' => $filters], 'Property endorsement');
    }

    /**
     * GET /admin/properties/{id} — review screen with endorsement and transfer actions (with the chain
     * layer on, the council endorses on chain: the page shows that state instead of an endorse button).
     */
    public function show(Request $request): Response
    {
        $data = $this->chain->adminPage($request->user(), $request->param('id'));

        return $this->view->render('admin/properties/show', $data, 'Review ' . $data['property']['stand_number']);
    }

    /**
     * POST /admin/properties/{id}/endorse — note optional.
     */
    public function endorse(Request $request): Response
    {
        $id = $request->param('id');
        $data = $this->validator->validate($request->all(), [
            'note' => 'nullable|string|max:255',
        ], ['note' => 'endorsement note'], '/admin/properties/' . $id);
        $result = $this->properties->endorse($request->user(), $id, $data['note']);
        $this->flashDecision($result);

        return Response::redirect('/admin/properties/' . $id);
    }

    /**
     * POST /admin/properties/{id}/reject — a note explaining the rejection is required.
     */
    public function reject(Request $request): Response
    {
        $id = $request->param('id');
        $data = $this->validator->validate($request->all(), [
            'note' => 'required|string|min:5|max:255',
        ], ['note' => 'rejection note'], '/admin/properties/' . $id);
        $result = $this->properties->reject($request->user(), $id, (string) $data['note']);
        $this->flashDecision($result);

        return Response::redirect('/admin/properties/' . $id);
    }

    /**
     * POST /admin/properties/{id}/transfer — move management to another landlord institution.
     */
    public function transfer(Request $request): Response
    {
        $id = $request->param('id');
        $data = $this->validator->validate($request->all(), [
            'institution_code' => 'required|string|max:20',
            'reason' => 'required|string|min:10|max:255',
        ], ['institution_code' => 'new managing institution', 'reason' => 'reason for the transfer'], '/admin/properties/' . $id);
        $result = $this->properties->transfer($request->user(), $id, (string) $data['institution_code'], (string) $data['reason']);
        // With the chain layer on, the transfer on chain is prepared for the administrator's wallet when it can be.
        $onChain = $this->chain->afterTransfer($request->user(), $id);
        // …and the review page opens MetaMask with it at once (ChainAutostart, §20).
        $this->autostart->mark($onChain?->id);
        $this->session->flash('success', sprintf(
            'Management of %s moved to %s at %s.%s',
            $result['stand_number'],
            $result['institution_name'],
            format_date($result['transferred_at'], true),
            $onChain !== null ? ' Sign the transfer on chain below, so the contract names the new manager too.' : '',
        ));

        return Response::redirect('/admin/properties/' . $id);
    }

    /**
     * POST /admin/properties/{id}/chain/recommit — the administrator re-commits an edited property on chain
     * (CHAIN-ARCHITECTURE.md §18); the step is signed on the review page with the administrator's own wallet.
     */
    public function chainRecommit(Request $request): Response
    {
        $id = $request->param('id');
        $this->autostart->mark($this->chain->adminRecommit($request->user(), $id)->id);
        $this->session->flash('success', 'The re-commit is ready. Sign it with your wallet below.');

        return Response::redirect('/admin/properties/' . $id);
    }

    /**
     * POST /admin/properties/{id}/chain/transfer — the administrator moves management on chain to a landlord wallet of
     * the managing institution (CHAIN-ARCHITECTURE.md §18).
     */
    public function chainTransfer(Request $request): Response
    {
        $id = $request->param('id');
        $data = $this->validator->validate($request->all(), [
            'wallet' => 'nullable|string|max:42',
        ], ['wallet' => 'new manager\'s wallet'], '/admin/properties/' . $id);
        $wallet = isset($data['wallet']) && $data['wallet'] !== '' ? (string) $data['wallet'] : null;
        $step = $this->chain->adminTransfer($request->user(), $id, $wallet);
        $this->autostart->mark($step->id);
        $this->session->flash('success', 'The management transfer is ready. Sign it with your wallet below.');

        return Response::redirect('/admin/properties/' . $id);
    }

    /**
     * @param array{stand_number: string, status: string, decided_at: string} $result
     */
    private function flashDecision(array $result): void
    {
        $this->session->flash('success', sprintf(
            'Property %s %s at %s.',
            $result['stand_number'],
            $result['status'],
            format_date($result['decided_at'], true),
        ));
    }
}
