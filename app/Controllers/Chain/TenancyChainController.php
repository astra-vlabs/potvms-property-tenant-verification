<?php

declare(strict_types=1);

namespace App\Controllers\Chain;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Uuid;
use App\Core\Validator;
use App\Services\Chain\AnchorRequest;
use App\Services\Chain\ChainAutostart;
use App\Services\TenancyChainService;

/**
 * The two-sided tenancy handshake on chain (chain-tenancy; docs/CHAIN-ARCHITECTURE.md §5.3, §12; TC29). Each
 * action prepares one step that the person signs on the tenancy page with their own wallet; MySQL changes only
 * once the chain has confirmed it. Record-level checks and lifecycle rules live in TenancyChainService (through
 * TenancyService::checkChainStep).
 */
final class TenancyChainController
{
    private const LABELS = [
        'withdraw_reason' => 'reason',
        'rejection_reason' => 'reason',
        'end_code' => 'reason for the end',
        'end_moved_out_on' => 'move-out date',
        'end_reason' => 'explanation',
        'moved_out_on' => 'move-out date',
        'move_out_note' => 'note',
    ];

    public function __construct(
        private readonly TenancyChainService $tenancies,
        private readonly Validator $validator,
        private readonly Session $session,
        private readonly ChainAutostart $autostart,
    ) {
    }

    // ------------------------------------------------------------------ landlord

    /**
     * POST /landlord/tenancies/{id}/chain/propose
     */
    public function propose(Request $request): Response
    {
        $id = $request->param('id');
        $step = $this->tenancies->propose($request->user(), $id);

        return $this->ready(
            $step,
            $this->landlordPage($id),
            'The proposal is ready. Sign it with your wallet below; the tenant confirms it with theirs.',
        );
    }

    /**
     * POST /landlord/tenancies/{id}/chain/withdraw
     */
    public function withdraw(Request $request): Response
    {
        $id = $request->param('id');
        $data = $this->validator->validate($request->all(), [
            'withdraw_reason' => 'required|string|min:5|max:200',
        ], self::LABELS, $this->landlordPage($id));
        $step = $this->tenancies->withdraw($request->user(), $id, (string) $data['withdraw_reason']);

        return $this->ready($step, $this->landlordPage($id), 'The withdrawal is ready. Sign it with your wallet below.');
    }

    /**
     * POST /landlord/tenancies/{id}/chain/end
     */
    public function landlordEnd(Request $request): Response
    {
        $id = $request->param('id');
        $data = $this->validator->validate($request->all(), [
            'end_code' => 'required|in:1,2,3,255',
            'end_moved_out_on' => 'nullable|date|before_or_equal:today',
            'end_reason' => 'nullable|string|max:200',
        ], self::LABELS, $this->landlordPage($id));
        $step = $this->tenancies->landlordEnd($request->user(), $id, [
            'code' => (int) $data['end_code'],
            'moved_out_on' => $data['end_moved_out_on'],
            'reason' => $data['end_reason'],
        ]);

        return $this->ready($step, $this->landlordPage($id), 'The end of the tenancy is ready. Sign it with your wallet below.');
    }

    /**
     * POST /landlord/tenancies/{id}/chain/renew: re-commit a renewal already saved in POTVMS.
     */
    public function recommit(Request $request): Response
    {
        $id = $request->param('id');
        $step = $this->tenancies->recommit($request->user(), $id);

        return $this->ready($step, $this->landlordPage($id), 'The renewal commitment is ready. Sign it with your wallet below.');
    }

    // ------------------------------------------------------------------ tenant

    /**
     * POST /tenant/tenancies/{id}/chain/confirm
     */
    public function confirm(Request $request): Response
    {
        $id = $request->param('id');
        $step = $this->tenancies->confirm($request->user(), $id);

        return $this->ready($step, $this->tenantPage($id), 'Your confirmation is ready. Check the terms, then sign it with your wallet below.');
    }

    /**
     * POST /tenant/tenancies/{id}/chain/reject
     */
    public function reject(Request $request): Response
    {
        $id = $request->param('id');
        $data = $this->validator->validate($request->all(), [
            'rejection_reason' => 'required|string|min:5|max:200',
        ], self::LABELS, $this->tenantPage($id));
        $step = $this->tenancies->reject($request->user(), $id, (string) $data['rejection_reason']);

        return $this->ready($step, $this->tenantPage($id), 'Your decline is ready. Sign it with your wallet below.');
    }

    /**
     * POST /tenant/tenancies/{id}/chain/end
     */
    public function tenantEnd(Request $request): Response
    {
        $id = $request->param('id');
        $data = $this->validator->validate($request->all(), [
            'end_code' => 'required|in:1,255',
            'moved_out_on' => 'required|date|before_or_equal:today',
            'move_out_note' => 'nullable|string|max:200',
        ], self::LABELS, $this->tenantPage($id));
        $step = $this->tenancies->tenantEnd($request->user(), $id, [
            'code' => (int) $data['end_code'],
            'moved_out_on' => (string) $data['moved_out_on'],
            'note' => $data['move_out_note'],
        ]);

        return $this->ready($step, $this->tenantPage($id), 'Your move-out is ready. Sign it with your wallet below.');
    }

    // ------------------------------------------------------------------ internals

    /**
     * The step is prepared: back to the record's page, which opens MetaMask with it at once (ChainAutostart, §20).
     */
    private function ready(AnchorRequest $step, string $page, string $message): Response
    {
        $this->session->flash('success', $message);
        $this->autostart->mark($step->id);

        return Response::redirect($page);
    }

    private function landlordPage(string $id): string
    {
        return Uuid::isValid($id) ? '/landlord/tenancies/' . $id : '/landlord/tenancies';
    }

    private function tenantPage(string $id): string
    {
        return Uuid::isValid($id) ? '/tenant/tenancies/' . $id : '/tenant/tenancies';
    }
}
