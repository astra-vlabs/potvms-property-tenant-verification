<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AuthUser;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\ValidationException;
use App\Repositories\ChainRecordRepository;
use App\Repositories\ChainTenancyIntentRepository;
use App\Services\Chain\AnchorRefusedException;
use App\Services\Chain\AnchorRequest;
use App\Services\Chain\AnchorService;
use App\Services\Chain\ChainActions;
use App\Services\Chain\ChainKeys;
use App\Services\Chain\ChainRecordBuilder;
use App\Services\Chain\ChainRecordFacts;
use App\Services\Chain\Effects\ChainEffectException;
use App\Services\Chain\ReasonCodes;

/**
 * The two-sided tenancy handshake on chain (chain-tenancy; docs/CHAIN-ARCHITECTURE.md §5.3, §6, §7, §12, §16;
 * TenancyAttestation). A landlord acting alone cannot create a residence record, and neither can a tenant:
 *
 *   landlord  proposeTenancy   once the invitation is sent, the property is endorsed on chain and the tenant
 *                              has a wallet holding TENANT (otherwise: "waiting for the tenant to link a wallet")
 *   tenant    confirmTenancy   the TC29 moment: the tenant's own wallet pins the proposal digest POTVMS computes
 *                              from its own row; ONLY then, once the indexer has confirmed the event and
 *                              ChainSyncService applies it, does MySQL make the tenancy active
 *   tenant    rejectTenancy    decline (the reason stays in MySQL, encrypted, until applied)
 *   landlord  rejectTenancy    withdraw
 *   either    endTenancy       with a reason code (1 lease completed, 2 terminated early, 3 dispute ended,
 *                              255 other); MySQL ends it (and revokes its certificates) when applied
 *   landlord  recommit         a renewal: saved in MySQL first (TenancyService::renew), then re-committed
 *
 * Every step is Path A (the person's wallet). This service authorises through TenancyService::checkChainStep()
 * (the same guard and lifecycle rules as the MySQL path), prepares the anchor through AnchorService (inside one
 * transaction with the step's details, chain_tenancy_intents) and never changes the tenancy row itself: the
 * apply*() methods do, from the confirmed anchors, through TenancyService. A step that cannot be prepared is
 * refused with plain words (no wallet, role not granted yet, proposal not on chain yet, layer off).
 */
final class TenancyChainService
{
    /** End reason codes a landlord may choose, by the tenancy's MySQL status. */
    public const LANDLORD_END_CODES = [
        'active' => [ReasonCodes::TENANCY_LEASE_COMPLETED, ReasonCodes::TENANCY_TERMINATED_EARLY, ReasonCodes::TENANCY_OTHER],
        'disputed' => [ReasonCodes::TENANCY_DISPUTE_ENDED, ReasonCodes::TENANCY_LEASE_COMPLETED, ReasonCodes::TENANCY_OTHER],
    ];

    /** End reason codes a tenant may choose. */
    public const TENANT_END_CODES = [ReasonCodes::TENANCY_LEASE_COMPLETED, ReasonCodes::TENANCY_OTHER];

    /** Plain words for the reason codes (contracts/REASON-CODES.md). */
    public const END_CODE_LABELS = [
        ReasonCodes::TENANCY_LEASE_COMPLETED => 'Lease completed: the tenant moved out',
        ReasonCodes::TENANCY_TERMINATED_EARLY => 'Terminated early',
        ReasonCodes::TENANCY_DISPUTE_ENDED => 'Dispute ended the tenancy',
        ReasonCodes::TENANCY_OTHER => 'Other reason',
    ];

    private const LANDLORD_STEPS = [
        ChainActions::PROPOSE_TENANCY, ChainActions::REJECT_TENANCY, ChainActions::END_TENANCY, ChainActions::RENEW_TENANCY,
    ];

    private const TENANT_STEPS = [ChainActions::CONFIRM_TENANCY, ChainActions::REJECT_TENANCY, ChainActions::END_TENANCY];

    public function __construct(
        private readonly TenancyService $tenancies,
        private readonly AnchorService $anchors,
        private readonly ChainRecordFacts $facts,
        private readonly ChainRecordRepository $records,
        private readonly ChainTenancyIntentRepository $intents,
        private readonly Crypto $crypto,
        private readonly Database $db,
    ) {
    }

    // ------------------------------------------------------------------ pages

    /**
     * The landlord's tenancy page: TenancyService::showForLandlord() (guarded, audited) plus 'onChain', the chain
     * panel (null while the layer is off).
     *
     * @return array<string, mixed>
     */
    public function landlordPage(AuthUser $user, string $tenancyId): array
    {
        $data = $this->tenancies->showForLandlord($user, $tenancyId);

        return $data + ['onChain' => $this->facts->enabled() ? $this->landlordPanel($user, $data['tenancy']) : null];
    }

    /**
     * The tenant's tenancy page: TenancyService::showForTenant() (guarded, audited) plus 'onChain'.
     *
     * @return array<string, mixed>
     */
    public function tenantPage(AuthUser $user, string $tenancyId): array
    {
        $data = $this->tenancies->showForTenant($user, $tenancyId);

        return $data + ['onChain' => $this->facts->enabled() ? $this->tenantPanel($user, $data['tenancy']) : null];
    }

    // ------------------------------------------------------------------ landlord steps

    /**
     * The landlord proposes the sent invitation on chain.
     */
    public function propose(AuthUser $user, string $tenancyId): AnchorRequest
    {
        $back = '/landlord/tenancies/' . $tenancyId;
        $tenancy = $this->check($user, $tenancyId, 'propose', $back);
        $this->assertStage($tenancyId, ['none'], 'This tenancy is already on chain.', $back);
        $property = $this->facts->property((string) $tenancy['property_id']);
        if (!$property['endorsed'] || $property['matches'] !== true) {
            throw ValidationException::withMessage('chain', self::propertyBlocker($property), $back);
        }
        $managerBlocker = self::managerBlocker($property, $this->facts->wallet($user->id, ReasonCodes::ROLE_LANDLORD));
        if ($managerBlocker !== null) {
            throw ValidationException::withMessage('chain', $managerBlocker, $back);
        }

        return $this->prepare(ChainActions::PROPOSE_TENANCY, $tenancyId, $user, [], null, $back);
    }

    /**
     * The landlord withdraws its proposal on chain; the reason stays in MySQL.
     */
    public function withdraw(AuthUser $user, string $tenancyId, string $reason): AnchorRequest
    {
        $back = '/landlord/tenancies/' . $tenancyId;
        $this->check($user, $tenancyId, 'withdraw', $back);
        $this->assertStage($tenancyId, ['proposed'], 'Only a proposal recorded on chain is withdrawn on chain.', $back);

        return $this->prepare(ChainActions::REJECT_TENANCY, $tenancyId, $user, [], [
            'kind' => 'withdraw', 'reason' => $reason, 'reason_code' => null, 'moved_out_on' => null,
        ], $back);
    }

    /**
     * The landlord ends an active (or disputed) tenancy on chain with a reason code.
     *
     * @param array{code: int, moved_out_on: string|null, reason: string|null} $data
     */
    public function landlordEnd(AuthUser $user, string $tenancyId, array $data): AnchorRequest
    {
        $back = '/landlord/tenancies/' . $tenancyId;
        $code = $data['code'];
        $kind = match ($code) {
            ReasonCodes::TENANCY_TERMINATED_EARLY => 'terminate',
            ReasonCodes::TENANCY_DISPUTE_ENDED => 'dispute_end',
            default => 'move_out',
        };
        $tenancy = $this->check($user, $tenancyId, $kind, $back, $data['moved_out_on'], 'end_moved_out_on');
        if (!in_array($code, self::LANDLORD_END_CODES[(string) $tenancy['status']] ?? [], true)) {
            throw ValidationException::withMessage('end_code', 'Choose one of the reasons offered for this tenancy.', $back);
        }
        if (in_array($kind, ['terminate', 'dispute_end'], true) && ($data['reason'] === null || mb_strlen($data['reason']) < 5)) {
            throw ValidationException::withMessage('end_reason', 'Say why, in at least 5 characters.', $back);
        }
        $this->assertStage($tenancyId, ['active'], 'Only a tenancy that is active on chain is ended on chain.', $back);

        return $this->prepare(ChainActions::END_TENANCY, $tenancyId, $user, ['reason_code' => $code], [
            'kind' => $kind, 'reason' => $data['reason'], 'reason_code' => $code, 'moved_out_on' => $data['moved_out_on'],
        ], $back);
    }

    /**
     * The landlord re-commits a renewal already saved in MySQL (the new end date) on chain.
     */
    public function recommit(AuthUser $user, string $tenancyId): AnchorRequest
    {
        $back = '/landlord/tenancies/' . $tenancyId;
        $this->check($user, $tenancyId, 'renew', $back);
        $facts = $this->assertStage($tenancyId, ['active'], 'Only a tenancy that is active on chain is re-committed.', $back);
        if ($facts['matches'] !== false) {
            throw ValidationException::withMessage('chain', 'The chain already holds this tenancy as it is stored now.', $back);
        }

        return $this->prepare(ChainActions::RENEW_TENANCY, $tenancyId, $user, [], null, $back);
    }

    // ------------------------------------------------------------------ after a save (ChainAutostart, §20)

    /**
     * After the invitation was sent in MySQL (create-and-send, or send): the landlord's proposal on chain, prepared
     * for their wallet so the page opens MetaMask with it. Null when there is nothing to propose now (layer off, not
     * sent, already on chain or on its way). While the tenant has no usable wallet it is refused with the honest
     * waiting state (the tenancy page keeps saying it, and offers the proposal once the wallet is there).
     *
     * @throws ValidationException why the proposal cannot be prepared yet
     */
    public function afterSend(AuthUser $user, string $tenancyId): ?AnchorRequest
    {
        if (!$this->facts->enabled()) {
            return null;
        }
        $row = $this->records->tenancy($tenancyId);
        $facts = $this->facts->tenancy($tenancyId);
        if ($row === null || $row['status'] !== 'awaiting_tenant_confirmation' || $facts['stage'] !== 'none' || $facts['sent'] !== []) {
            return null;
        }
        $back = '/landlord/tenancies/' . $tenancyId;
        $tenantUser = $row['tenant_user_id'] === null ? null : (string) $row['tenant_user_id'];
        $tenantWallet = $tenantUser === null ? 'unbound' : $this->facts->wallet($tenantUser, ReasonCodes::ROLE_TENANT)['state'];
        $waiting = match (true) {
            $tenantUser === null => 'The tenant has not registered yet. The proposal names the tenant\'s own wallet, so it waits until '
                . 'they register and link one; this page offers it then.',
            $tenantWallet === 'unbound' => 'Waiting for the tenant to link a wallet. The proposal names the tenant\'s own wallet; this '
                . 'page offers it as soon as they have linked one.',
            $tenantWallet !== 'ready' => 'The tenant has linked a wallet, but its tenant role is not on chain yet (it follows the '
                . 'identity check). Propose it from this page shortly.',
            default => null,
        };
        if ($waiting !== null) {
            throw ValidationException::withMessage('chain', $waiting, $back);
        }

        return $this->propose($user, $tenancyId);
    }

    /**
     * After a renewal saved in MySQL: the re-commit of the new end date, when the tenancy is active on chain and the
     * chain now holds an older version. Null otherwise (not on chain: the renewal is MySQL only, as before).
     *
     * @throws ValidationException why the re-commit cannot be prepared
     */
    public function afterRenew(AuthUser $user, string $tenancyId): ?AnchorRequest
    {
        if (!$this->facts->enabled()) {
            return null;
        }
        $facts = $this->facts->tenancy($tenancyId);
        if ($facts['stage'] !== 'active' || $facts['matches'] !== false || $facts['sent'] !== []) {
            return null;
        }

        return $this->recommit($user, $tenancyId);
    }

    // ------------------------------------------------------------------ tenant steps

    /**
     * The tenant confirms the proposal with their own wallet (TC29).
     */
    public function confirm(AuthUser $user, string $tenancyId): AnchorRequest
    {
        $back = '/tenant/tenancies/' . $tenancyId;
        $this->check($user, $tenancyId, 'confirm', $back);
        $this->assertStage(
            $tenancyId,
            ['proposed'],
            'Your landlord has not proposed this tenancy on chain yet, so there is nothing to confirm there.',
            $back,
        );

        return $this->prepare(ChainActions::CONFIRM_TENANCY, $tenancyId, $user, [], null, $back);
    }

    /**
     * The tenant declines the proposal on chain; the reason stays in MySQL.
     */
    public function reject(AuthUser $user, string $tenancyId, string $reason): AnchorRequest
    {
        $back = '/tenant/tenancies/' . $tenancyId;
        $this->check($user, $tenancyId, 'reject', $back);
        $this->assertStage($tenancyId, ['proposed'], 'Only a proposal recorded on chain is declined on chain.', $back);

        return $this->prepare(ChainActions::REJECT_TENANCY, $tenancyId, $user, [], [
            'kind' => 'reject', 'reason' => $reason, 'reason_code' => null, 'moved_out_on' => null,
        ], $back);
    }

    /**
     * The tenant records their move-out on chain.
     *
     * @param array{code: int, moved_out_on: string, note: string|null} $data
     */
    public function tenantEnd(AuthUser $user, string $tenancyId, array $data): AnchorRequest
    {
        $back = '/tenant/tenancies/' . $tenancyId;
        if (!in_array($data['code'], self::TENANT_END_CODES, true)) {
            throw ValidationException::withMessage('end_code', 'Choose one of the reasons offered.', $back);
        }
        $this->check($user, $tenancyId, 'move_out', $back, $data['moved_out_on'], 'moved_out_on');
        $this->assertStage($tenancyId, ['active'], 'Only a tenancy that is active on chain is ended on chain.', $back);

        return $this->prepare(ChainActions::END_TENANCY, $tenancyId, $user, ['reason_code' => $data['code']], [
            'kind' => 'move_out', 'reason' => $data['note'], 'reason_code' => $data['code'], 'moved_out_on' => $data['moved_out_on'],
        ], $back);
    }

    // ------------------------------------------------------------------ effects (ChainSyncService)

    /**
     * TenancyProposed / TenancyRecommitted confirmed: the content was saved in MySQL first, nothing changes.
     *
     * @param array<string, mixed> $anchor
     */
    public function applyCommit(array $anchor): void
    {
        if ($this->records->tenancy((string) $anchor['record_id']) === null) {
            throw new ChainEffectException('record_missing');
        }
    }

    /**
     * TenancyConfirmed confirmed: the tenant's own wallet confirmed; the tenancy becomes active in MySQL.
     *
     * @param array<string, mixed> $anchor
     * @param array<string, mixed> $event
     */
    public function applyConfirmation(array $anchor, array $event, ?AuthUser $tenant): void
    {
        if ($tenant === null) {
            throw new ChainEffectException('actor_missing');
        }
        // Defence in depth (the indexer already checked the sender against the binding, §15 F6): the event must
        // name the wallet the confirmation was prepared for.
        $named = strtolower((string) ($event['args']['tenant'] ?? ''));
        $expected = strtolower((string) ($anchor['signer_address'] ?? ''));
        if ($named !== '' && $expected !== '' && $named !== $expected) {
            throw new ChainEffectException('sender_mismatch');
        }
        $this->apply(fn (): bool => $this->tenancies->applyChainConfirmation($tenant, (string) $anchor['record_id'], (string) $anchor['id']));
    }

    /**
     * TenancyRejected confirmed: declined by the tenant or withdrawn by the landlord.
     *
     * @param array<string, mixed> $anchor
     */
    public function applyRejection(array $anchor, ?AuthUser $actor): void
    {
        if ($actor === null) {
            throw new ChainEffectException('actor_missing');
        }
        $intent = $this->intents->forAnchor((string) $anchor['id']);
        $kind = (string) ($intent['kind'] ?? ($actor->isLandlord() ? 'withdraw' : 'reject'));
        $reason = $this->reasonOf($intent) ?? ($kind === 'withdraw' ? 'Withdrawn on chain' : 'Declined on chain');
        $this->apply(fn (): bool => $this->tenancies->applyChainRejection(
            $actor,
            (string) $anchor['record_id'],
            $kind,
            $reason,
            (string) $anchor['id'],
        ));
    }

    /**
     * TenancyEnded confirmed: the tenancy ends in MySQL (its certificates are revoked as with the layer off).
     *
     * @param array<string, mixed> $anchor
     * @param array<string, mixed> $event
     */
    public function applyEnd(array $anchor, array $event, ?AuthUser $actor): void
    {
        if ($actor === null) {
            throw new ChainEffectException('actor_missing');
        }
        $intent = $this->intents->forAnchor((string) $anchor['id']);
        $code = (int) ($intent['reason_code'] ?? ($event['args']['reasonCode'] ?? ReasonCodes::TENANCY_LEASE_COMPLETED));
        $kind = (string) ($intent['kind'] ?? match ($code) {
            ReasonCodes::TENANCY_TERMINATED_EARLY => 'terminate',
            ReasonCodes::TENANCY_DISPUTE_ENDED => 'dispute_end',
            default => 'move_out',
        });
        $movedOutOn = $intent['moved_out_on'] ?? null;
        $this->apply(fn (): bool => $this->tenancies->applyChainEnd(
            $actor,
            (string) $anchor['record_id'],
            $kind,
            $movedOutOn === null ? null : substr((string) $movedOutOn, 0, 10),
            $this->reasonOf($intent),
            (string) $anchor['id'],
        ));
    }

    // ------------------------------------------------------------------ panels

    /**
     * @param array<string, mixed> $tenancy TenancyService::present()
     * @return array<string, mixed>
     */
    private function landlordPanel(AuthUser $user, array $tenancy): array
    {
        $id = (string) $tenancy['id'];
        $facts = $this->facts->tenancy($id);
        $status = (string) $tenancy['status'];
        $tenantUser = $tenancy['tenant_profile_id'] === null ? null : $this->tenantUserId($id);
        $tenantWallet = $this->facts->wallet($tenantUser, ReasonCodes::ROLE_TENANT);
        $property = $this->facts->property((string) $tenancy['property_id']);
        $step = $this->step($user, $id, self::LANDLORD_STEPS, '/landlord/tenancies/' . $id);
        $sent = $facts['sent'] !== [];

        $proposeBlocker = match (true) {
            $status !== 'awaiting_tenant_confirmation' || $facts['stage'] !== 'none' => null,
            (bool) $tenancy['invited_unregistered'] => 'The tenant has not registered yet. The proposal names the tenant\'s wallet, '
                . 'so it waits until they register and link one.',
            $tenantWallet['state'] === 'unbound' => 'Waiting for the tenant to link a wallet. The proposal names the tenant\'s own wallet, '
                . 'and only that wallet can confirm it.',
            $tenantWallet['state'] !== 'ready' => 'The tenant has linked a wallet, but its tenant role is not on chain yet (it follows the '
                . 'identity check). Try again shortly.',
            !$property['endorsed'] || $property['matches'] !== true => self::propertyBlocker($property),
            default => self::managerBlocker($property, $this->facts->wallet($user->id, ReasonCodes::ROLE_LANDLORD)),
        };

        return [
            'facts' => $facts,
            'property' => ['stage' => $property['stage'], 'endorsed' => $property['endorsed'], 'id' => (string) $tenancy['property_id']],
            'wallet' => $this->facts->wallet($user->id, ReasonCodes::ROLE_LANDLORD),
            'tenant_wallet' => ['state' => $tenantWallet['state']],
            'action' => $step,
            'pins' => $this->pins($id, $facts),
            'offer' => [
                'propose' => $step === null && $status === 'awaiting_tenant_confirmation' && $facts['stage'] === 'none' && !$sent,
                'withdraw' => $step === null && $status === 'awaiting_tenant_confirmation' && $facts['stage'] === 'proposed' && !$sent,
                'end' => $step === null && in_array($status, ['active', 'disputed'], true) && $facts['stage'] === 'active' && !$sent,
                'recommit' => $step === null && $status === 'active' && $facts['stage'] === 'active' && $facts['matches'] === false && !$sent,
            ],
            // With the tenancy not on chain, MySQL still does these alone (TenancyService refuses them otherwise).
            'mysql' => [
                'withdraw' => $facts['stage'] === 'none' && !$sent,
                'end' => $facts['stage'] === 'none' && !$sent,
            ],
            'propose_blocker' => $proposeBlocker,
            'end_codes' => self::LANDLORD_END_CODES[$status] ?? [],
            'urls' => [
                'propose' => '/landlord/tenancies/' . $id . '/chain/propose',
                'withdraw' => '/landlord/tenancies/' . $id . '/chain/withdraw',
                'end' => '/landlord/tenancies/' . $id . '/chain/end',
                'recommit' => '/landlord/tenancies/' . $id . '/chain/renew',
            ],
        ];
    }

    /**
     * @param array<string, mixed> $tenancy TenancyService::present()
     * @return array<string, mixed>
     */
    private function tenantPanel(AuthUser $user, array $tenancy): array
    {
        $id = (string) $tenancy['id'];
        $facts = $this->facts->tenancy($id);
        $status = (string) $tenancy['status'];
        $step = $this->step($user, $id, self::TENANT_STEPS, '/tenant/tenancies/' . $id);
        $sent = $facts['sent'] !== [];

        return [
            'facts' => $facts,
            'wallet' => $this->facts->wallet($user->id, ReasonCodes::ROLE_TENANT),
            'action' => $step,
            'pins' => $this->pins($id, $facts),
            'offer' => [
                'confirm' => $step === null && $status === 'awaiting_tenant_confirmation' && $facts['stage'] === 'proposed' && !$sent,
                'reject' => $step === null && $status === 'awaiting_tenant_confirmation' && $facts['stage'] === 'proposed' && !$sent,
                'end' => $step === null && $status === 'active' && $facts['stage'] === 'active' && !$sent,
            ],
            'mysql' => [
                'reject' => $facts['stage'] === 'none' && !$sent,
                'end' => $facts['stage'] === 'none' && !$sent,
            ],
            'end_codes' => self::TENANT_END_CODES,
            'urls' => [
                'confirm' => '/tenant/tenancies/' . $id . '/chain/confirm',
                'reject' => '/tenant/tenancies/' . $id . '/chain/reject',
                'end' => '/tenant/tenancies/' . $id . '/chain/end',
            ],
        ];
    }

    /**
     * What a confirmation pins on chain (§12 F1), from the proposal as POTVMS holds it: keys, the content
     * commitment, the proposal digest, the two wallets and the dates as the contract takes them. Null before a
     * proposal is on chain. Hashes and pseudonymous addresses only.
     *
     * @param array<string, mixed> $facts
     * @return array<string, mixed>|null
     */
    private function pins(string $tenancyId, array $facts): ?array
    {
        $proposal = $facts['proposal'];
        $row = $proposal === null ? null : $this->records->tenancy($tenancyId);
        if ($proposal === null || $row === null) {
            return null;
        }
        [$start, $end] = ChainRecordBuilder::tenancyDates($row);

        return [
            'tenancy_key' => ChainKeys::tenancyKey($tenancyId),
            'property_key' => ChainKeys::propertyKey((string) $row['property_id']),
            'space_key' => ChainRecordBuilder::spaceKey($row),
            'content_hash' => $proposal['content_hash'],
            'digest' => $proposal['digest'],
            'landlord' => $proposal['signer'],
            'proposed_block' => $proposal['block_number'],
            'proposed_tx' => $proposal['tx_hash'],
            'start' => $start,
            'end' => $end,
            'start_date' => ChainKeys::chainToDate($start),
            'end_date' => ChainKeys::chainToDate($end),
            'matches' => $facts['matches'],
        ];
    }

    /**
     * The viewer's live step among $actions, as partials/chain-action.php renders it (with the step's words).
     *
     * @param list<string> $actions
     * @return array<string, mixed>|null
     */
    private function step(AuthUser $user, string $tenancyId, array $actions, string $page): ?array
    {
        $summary = $this->facts->viewerStep('tenancy', $tenancyId, $actions, $user->id);
        $request = $summary === null ? null : $this->anchors->request($summary['id']);
        if ($request === null) {
            return null;
        }
        [$title, $lead, $button] = match ($request->action) {
            ChainActions::PROPOSE_TENANCY => [
                'Propose this tenancy on chain',
                'Your wallet proposes the tenancy to the tenant\'s wallet. It is not a residence record until the tenant confirms it '
                    . 'with their own wallet.',
                'Sign the proposal',
            ],
            ChainActions::CONFIRM_TENANCY => [
                'Confirm with your wallet',
                'Your signature pins exactly the terms below. Only your wallet can make this tenancy active; nobody can do it for you.',
                'Sign the confirmation',
            ],
            ChainActions::REJECT_TENANCY => $user->isTenant()
                ? ['Decline on chain', 'Your wallet records that you decline this proposal. Your reason stays in POTVMS.', 'Sign to decline']
                : ['Withdraw on chain', 'Your wallet withdraws the proposal. Your reason stays in POTVMS.', 'Sign to withdraw'],
            ChainActions::END_TENANCY => [
                'End the tenancy on chain',
                'Your wallet records the end with its reason code; certificates on this tenancy stop being valid once POTVMS records it.',
                'Sign the end',
            ],
            ChainActions::RENEW_TENANCY => [
                'Re-commit the renewal',
                'The renewal is saved in POTVMS. Sign the new commitment so the chain holds the new end date too.',
                'Sign the renewal',
            ],
            default => ['Sign on chain', 'This step is signed with your own wallet.', 'Sign with MetaMask'],
        };

        return $this->anchors->viewData($request, [
            'title' => $title,
            'lead' => $lead,
            'button' => $button,
            'done_url' => url($page),
            'return_url' => $page,
        ]);
    }

    // ------------------------------------------------------------------ internals

    /**
     * Why this landlord's wallet cannot propose on the property: the contract lets only the manager it holds propose
     * (a colleague who anchored it, or the landlord the property was transferred from until the transfer is on
     * chain, §18). Null when the wallet is that manager, or not ready (the wallet state says why).
     *
     * @param array<string, mixed> $property ChainRecordFacts::property()
     * @param array{state: string, address: string|null} $wallet
     */
    private static function managerBlocker(array $property, array $wallet): ?string
    {
        if ($wallet['state'] !== 'ready' || $wallet['address'] === null || $property['manager'] === $wallet['address']) {
            return null;
        }

        return $property['manager'] === null
            ? 'The chain holds no manager for this property, so no wallet can propose a tenancy on it yet. The platform administrator'
                . ' moves management on chain to your wallet first.'
            : 'The chain holds another wallet as this property\'s manager (a colleague\'s, or the previous managing landlord\'s), and'
                . ' only that wallet can propose a tenancy on it. The platform administrator can move management on chain to your wallet.';
    }

    /**
     * @param array<string, mixed> $property ChainRecordFacts::property()
     */
    private static function propertyBlocker(array $property): string
    {
        return match (true) {
            !$property['anchored'] => 'Waiting for the property to be anchored on chain. Anchor it from the property page first.',
            $property['matches'] === false => 'The property changed after it was anchored. Re-commit it from the property page first.',
            default => 'Waiting for the council to endorse the property on chain. A tenancy can be proposed only on an endorsed property.',
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function check(
        AuthUser $user,
        string $tenancyId,
        string $step,
        string $back,
        ?string $movedOutOn = null,
        string $field = 'moved_out_on',
    ): array {
        if (!$this->facts->enabled()) {
            throw ValidationException::withMessage('chain', AnchorRefusedException::MESSAGES['chain_disabled'], $back);
        }
        try {
            return $this->tenancies->checkChainStep($user, $tenancyId, $step, $movedOutOn, $field);
        } catch (ValidationException $e) {
            throw new ValidationException($e->errors, $back);
        }
    }

    /**
     * @param list<string> $stages
     * @return array<string, mixed> the tenancy's chain facts
     */
    private function assertStage(string $tenancyId, array $stages, string $message, string $back): array
    {
        $facts = $this->facts->tenancy($tenancyId);
        if (!in_array($facts['stage'], $stages, true)) {
            throw ValidationException::withMessage('chain', $message, $back);
        }
        if ($facts['sent'] !== []) {
            throw ValidationException::withMessage(
                'chain',
                'A transaction for this tenancy is on its way to the chain. Wait until it settles.',
                $back,
            );
        }

        return $facts;
    }

    /**
     * Prepares the Path A anchor and, in the same transaction, the details the chain does not carry.
     *
     * @param array<string, mixed> $opts
     * @param array{kind: string, reason: string|null, reason_code: int|null, moved_out_on: string|null}|null $intent
     */
    private function prepare(string $action, string $tenancyId, AuthUser $user, array $opts, ?array $intent, string $back): AnchorRequest
    {
        try {
            return $this->db->transaction(function () use ($action, $tenancyId, $user, $opts, $intent): AnchorRequest {
                $request = $this->anchors->prepare($action, ['id' => $tenancyId], $user, $opts);
                if ($intent !== null) {
                    $this->intents->insert([
                        'anchor_id' => $request->id,
                        'tenancy_id' => $tenancyId,
                        'kind' => $intent['kind'],
                        'reason_code' => $intent['reason_code'],
                        'reason_encrypted' => $intent['reason'] === null || $intent['reason'] === ''
                            ? null
                            : $this->crypto->encrypt($intent['reason']),
                        'moved_out_on' => $intent['moved_out_on'],
                        'created_by' => $user->id,
                    ]);
                }

                return $request;
            });
        } catch (AnchorRefusedException $e) {
            throw ValidationException::withMessage('chain', $e->userMessage(), $back);
        }
    }

    /**
     * Runs an apply*() of TenancyService: a row that cannot take the chain's state is a permanent conflict.
     *
     * @param callable(): bool $work
     */
    private function apply(callable $work): void
    {
        try {
            $work();
        } catch (ValidationException) {
            throw new ChainEffectException('state_conflict');
        } catch (HttpException $e) {
            throw $e->status === 404 ? new ChainEffectException('record_missing') : $e;
        }
    }

    /**
     * @param array<string, mixed>|null $intent
     */
    private function reasonOf(?array $intent): ?string
    {
        $encrypted = $intent['reason_encrypted'] ?? null;

        return $encrypted === null ? null : $this->crypto->decrypt((string) $encrypted);
    }

    private function tenantUserId(string $tenancyId): ?string
    {
        $row = $this->records->tenancy($tenancyId);

        return $row === null || $row['tenant_user_id'] === null ? null : (string) $row['tenant_user_id'];
    }
}
