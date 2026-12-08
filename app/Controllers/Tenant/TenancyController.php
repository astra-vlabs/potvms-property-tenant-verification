<?php

declare(strict_types=1);

namespace App\Controllers\Tenant;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Uuid;
use App\Core\Validator;
use App\Core\View;
use App\Services\Dashboards\TenantDashboardService;
use App\Services\TenancyChainService;
use App\Services\TenancyService;

/**
 * The tenant's side of the two-sided handshake (§5.5, §6.1, §6.3; FR6): list and view own
 * tenancies, confirm or reject an invitation, and record their own move-out.
 */
final class TenancyController
{
    private const LABELS = [
        'rejection_reason' => 'reason',
        'moved_out_on' => 'move-out date',
        'move_out_note' => 'note',
    ];

    public function __construct(
        private readonly TenancyService $tenancies,
        private readonly TenantDashboardService $home,
        private readonly TenancyChainService $chain,
        private readonly Validator $validator,
        private readonly View $view,
        private readonly Session $session,
    ) {
    }

    /**
     * GET /tenant/tenancies — all of the tenant's tenancies.
     */
    public function index(Request $request): Response
    {
        // TenancyService::listForTenant (guard + audit) plus the places lived, for the timeline.
        return $this->view->render('tenant/tenancies/index', $this->home->tenancies($request->user()), 'My tenancies');
    }

    /**
     * GET /tenant/tenancies/{id} — one tenancy with property address and history (and, with the chain
     * layer on, the on-chain confirmation: TenancyChainService wraps showForTenant).
     */
    public function show(Request $request): Response
    {
        $data = $this->chain->tenantPage($request->user(), $request->param('id'));

        return $this->view->render('tenant/tenancies/show', $data, 'Tenancy ' . $data['tenancy']['reference']);
    }

    /**
     * POST /tenant/tenancies/{id}/confirm — confirm the invitation (tenancy becomes active).
     */
    public function confirm(Request $request): Response
    {
        $tenancy = $this->tenancies->confirm($request->user(), $request->param('id'));

        return $this->done($tenancy, 'You confirmed tenancy %s at %s. It is now active and counts for proof of residence.');
    }

    /**
     * POST /tenant/tenancies/{id}/reject — reject the invitation with a reason.
     */
    public function reject(Request $request): Response
    {
        $id = $request->param('id');
        $data = $this->validator->validate($request->all(), [
            'rejection_reason' => 'required|string|min:5|max:200',
        ], self::LABELS, $this->back($id));
        $tenancy = $this->tenancies->reject($request->user(), $id, (string) $data['rejection_reason']);

        return $this->done($tenancy, 'You rejected tenancy %s at %s.');
    }

    /**
     * POST /tenant/tenancies/{id}/move-out — record the tenant's own move-out (tenancy ends).
     */
    public function moveOut(Request $request): Response
    {
        $id = $request->param('id');
        $data = $this->validator->validate($request->all(), [
            'moved_out_on' => 'required|date|before_or_equal:today',
            'move_out_note' => 'nullable|string|max:200',
        ], self::LABELS, $this->back($id));
        $tenancy = $this->tenancies->recordMoveOut($request->user(), $id, (string) $data['moved_out_on'], $data['move_out_note']);

        return $this->done($tenancy, 'Move-out recorded: tenancy %s ended at %s. Certificates based on it were revoked.');
    }

    /**
     * Tenancy page to return to (the list when the id is not even a well-formed UUID).
     */
    private function back(string $id): string
    {
        return Uuid::isValid($id) ? '/tenant/tenancies/' . $id : '/tenant/tenancies';
    }

    /**
     * @param array<string, mixed> $tenancy
     */
    private function done(array $tenancy, string $message): Response
    {
        $this->session->flash('success', sprintf($message, $tenancy['reference'], format_date((string) $tenancy['updated_at'], true)));

        return Response::redirect($this->back((string) $tenancy['id']));
    }
}
