<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AuthUser;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Uuid;
use App\Core\ValidationException;
use App\Repositories\ChainAccountRepository;
use App\Repositories\ChainRecordRepository;
use App\Repositories\PropertyRepository;
use App\Services\Chain\AnchorRefusedException;
use App\Services\Chain\AnchorRequest;
use App\Services\Chain\AnchorService;
use App\Services\Chain\ChainActions;
use App\Services\Chain\ChainRecordFacts;
use App\Services\Chain\IntegrityPanelService;
use App\Services\Chain\Effects\ChainEffectException;
use App\Services\Chain\ReasonCodes;
use App\Services\Chain\StandHasher;
use App\Services\Dashboards\LandlordPortfolioService;
use App\Services\Guards\PropertyGuard;

/**
 * Properties on chain (chain-tenancy; docs/CHAIN-ARCHITECTURE.md §5.2, §6, §7, §12, §16): the landlord anchors a
 * property it registered (PropertyAnchor.anchorProperty, Path A: its own wallet) and re-commits it after an edit
 * (recommit, while the council has not endorsed it on chain), and the pages show where each property stands.
 *
 * MySQL first (§7): a registration or an edit always saves as today (PropertyService); the chain step follows
 * and the page says honestly what the chain holds meanwhile. The commitment is the salted RCS-1 hash of the
 * stored row (AnchorService re-reads it by id); no address, stand or name leaves MySQL, only the unsalted stand
 * hash (§2 C4) and the salted commitment.
 *
 * Re-commit rules (§12 and PropertyAnchor.recommit): the manager may re-commit only while the property is not
 * endorsed on chain. Once the council has endorsed it there, the contract locks it for the manager: an edit
 * after that endorsement stays visible as "changed since endorsed" (tamper-evidence doing its job) until the
 * platform administrator re-commits it; POTVMS does not offer the landlord a transaction that would revert.
 *
 * The administrator's chain steps (CHAIN-ARCHITECTURE.md §18, second review): Path A, signed in MetaMask with the
 * administrator's own linked wallet, the deployer, which the contract treats as admin:
 *   adminRecommit()  PropertyAnchor.recommit of an edited property, endorsed or not. resetEndorsement mirrors
 *                    MySQL: true exactly when the chain holds the property as endorsed and the register no longer
 *                    does (an address or city edit reset it), so the chain never keeps vouching for an address
 *                    the council did not see;
 *   adminTransfer()  PropertyAnchor.transferManagement to the wallet of a landlord of the institution that manages
 *                    the property in MySQL (after PropertyService::transfer, or when a colleague or an import left
 *                    another manager on chain). afterTransfer() prepares it at once when the new institution has
 *                    exactly one eligible wallet.
 * The bridge's allow-list stays without either: they change what the chain vouches for, so a person signs them.
 *
 * Effects (ChainEffects): PropertyCommitEffect (anchor, recommit: nothing changes in MySQL, the content saved
 * first) and PropertyEndorsedEffect (the endorsement fields, through PropertyService::applyChainEndorsement).
 */
final class PropertyChainService
{
    public function __construct(
        private readonly PropertyService $properties,
        private readonly LandlordPortfolioService $portfolio,
        private readonly PropertyRepository $propertyRows,
        private readonly ChainRecordRepository $records,
        private readonly PropertyGuard $guard,
        private readonly AnchorService $anchors,
        private readonly ChainRecordFacts $facts,
        private readonly Database $db,
        private readonly StandHasher $stands,
        private readonly ChainAccountRepository $accounts,
        private readonly IntegrityPanelService $integrity,
    ) {
    }

    /**
     * The landlord's property page: LandlordPortfolioService::property() (guarded, audited) plus 'onChain', the
     * chain panel (null while the layer is off).
     *
     * @return array<string, mixed>
     */
    public function landlordPage(AuthUser $user, string $propertyId): array
    {
        $data = $this->portfolio->property($user, $propertyId);

        return $data + ['onChain' => $this->facts->enabled() ? $this->landlordPanel($user, $data['property']) : null];
    }

    /**
     * The administrator's review page: PropertyService::reviewDetail() plus 'onChain' (null while off): in chain
     * mode the endorsement is the council's, on chain, so the page shows its state instead of an endorse button.
     *
     * @return array<string, mixed>
     */
    public function adminPage(AuthUser $user, string $propertyId): array
    {
        $data = $this->properties->reviewDetail($user, $propertyId);

        return $data + [
            'onChain' => $this->facts->enabled() ? $this->adminPanel($user, $data['property']) : null,
            // integrity-viz: the property's tamper-detection panel (null while the layer is off or it was never anchored).
            'integrityPanel' => $this->integrity->embed($user, 'property', $propertyId),
        ];
    }

    /**
     * The administrator re-commits an edited property on chain (§18): prepares PropertyAnchor.recommit, signed with the
     * administrator's own wallet on the review page.
     *
     * @throws ValidationException nothing to re-commit, a re-commit already on its way, or the step cannot be prepared
     */
    public function adminRecommit(AuthUser $admin, string $propertyId): AnchorRequest
    {
        $property = $this->lockable($propertyId);
        $this->guard->authorize($admin, 'recommit', $property);
        $back = '/admin/properties/' . $propertyId;
        $this->assertEnabled($back);
        $facts = $this->facts->property($propertyId);
        if (!in_array($facts['stage'], ['changed', 'endorsed_changed'], true)) {
            throw ValidationException::withMessage(
                'chain',
                'The chain already holds this property as the register does, or it is not anchored yet.',
                $back,
            );
        }
        if ($facts['committing'] !== null) {
            throw ValidationException::withMessage('chain', 'A re-commit of this property is already on its way to the chain.', $back);
        }

        return $this->prepare(ChainActions::RECOMMIT_PROPERTY, $propertyId, $admin, [
            'reset_endorsement' => self::resetsEndorsement($facts, $property),
        ], $back);
    }

    /**
     * The administrator moves management on chain to the wallet of a landlord of the institution that manages the
     * property in MySQL (§18). $wallet may be null when that institution has exactly one eligible wallet.
     *
     * @throws ValidationException not anchored, already that manager, no or an ineligible wallet, or not preparable
     */
    public function adminTransfer(AuthUser $admin, string $propertyId, ?string $wallet): AnchorRequest
    {
        $property = $this->lockable($propertyId);
        $this->guard->authorize($admin, 'transfer', $property);
        $back = '/admin/properties/' . $propertyId;
        $this->assertEnabled($back);
        $facts = $this->facts->property($propertyId);
        if (!$facts['anchored']) {
            throw ValidationException::withMessage(
                'chain',
                'The property is not on chain yet: its landlord anchors it, and becomes its manager there.',
                $back,
            );
        }
        if ($facts['transferring'] !== null) {
            throw ValidationException::withMessage('chain', 'A management transfer of this property is already on its way to the chain.', $back);
        }
        $eligible = array_column($this->managerWallets((string) $property['managed_by_institution_id']), 'address');
        $target = $wallet === null ? (count($eligible) === 1 ? $eligible[0] : null) : strtolower(trim($wallet));
        if ($target === null || !in_array($target, $eligible, true)) {
            throw ValidationException::withMessage('chain', $eligible === []
                ? 'No landlord of the managing institution has a wallet with the landlord role on chain yet. They link one first.'
                : 'Choose the wallet of a landlord of the managing institution.', $back);
        }
        if ($facts['manager'] === $target) {
            throw ValidationException::withMessage('chain', 'The chain already holds that wallet as the property\'s manager.', $back);
        }

        return $this->prepare(ChainActions::TRANSFER_MANAGEMENT, $propertyId, $admin, ['new_manager' => $target], $back);
    }

    /**
     * After a management transfer in MySQL (chain mode): prepares the on-chain transfer for the administrator to sign
     * when the property is on chain and the new institution has exactly one eligible wallet. Never undoes the
     * transfer: when the step cannot be prepared the review page says what is missing.
     */
    public function afterTransfer(AuthUser $admin, string $propertyId): ?AnchorRequest
    {
        if (!$this->facts->enabled()) {
            return null;
        }
        try {
            return $this->adminTransfer($admin, $propertyId, null);
        } catch (ValidationException) {
            return null;
        }
    }

    /**
     * The landlord anchors the property on chain, or re-commits it after an edit: prepares the Path A step its
     * wallet signs (AnchorService), which the property page then shows with its lifecycle indicator.
     *
     * @throws ValidationException when there is nothing to anchor, or the chain step cannot be prepared (the
     *                             user sees why: no wallet, role not granted yet, layer off …)
     */
    public function commit(AuthUser $user, string $propertyId): AnchorRequest
    {
        $property = $this->lockable($propertyId);
        $this->guard->authorize($user, 'update', $property);
        $back = '/landlord/properties/' . $propertyId;
        $this->assertEnabled($back);
        $facts = $this->facts->property($propertyId);
        $action = match ($facts['stage']) {
            'none' => ChainActions::ANCHOR_PROPERTY,
            'changed' => ChainActions::RECOMMIT_PROPERTY,
            'endorsed_changed' => throw ValidationException::withMessage(
                'chain',
                'The council has endorsed this property on chain, so the contract no longer lets its manager re-commit it. '
                    . 'The platform administrator re-commits an endorsed property.',
                $back,
            ),
            'anchoring' => throw ValidationException::withMessage('chain', 'This property is already being anchored.', $back),
            default => throw ValidationException::withMessage('chain', 'The chain already holds this property as it is stored now.', $back),
        };

        return $this->prepare($action, $propertyId, $user, [], $back);
    }

    /**
     * After a registration or an edit saved in MySQL (chain mode; ChainAutostart, §20): the landlord's step that puts
     * what was just saved on chain (anchor, or re-commit after an edit), prepared for their wallet. Null when there
     * is nothing to do: the layer is off, the chain already holds the property as stored, or a step is already on its
     * way (sent, or a colleague's). The landlord's own anchor that was prepared but never sent is prepared afresh, so
     * it commits what was just saved (AnchorService supersedes the older one).
     *
     * @throws ValidationException why the step cannot be prepared (e.g. an endorsed property the administrator re-commits)
     */
    public function afterSave(AuthUser $user, string $propertyId): ?AnchorRequest
    {
        if (!$this->facts->enabled()) {
            return null;
        }
        $facts = $this->facts->property($propertyId);
        $committing = $facts['committing'];
        if ($committing !== null) {
            if ($committing['tx_hash'] !== null || $committing['actor_user_id'] !== $user->id || $committing['status'] !== 'pending') {
                return null;
            }
            $property = $this->lockable($propertyId);
            $this->guard->authorize($user, 'update', $property);

            return $this->prepare($committing['action'], $propertyId, $user, [], '/landlord/properties/' . $propertyId);
        }
        if (!in_array($facts['stage'], ['none', 'changed', 'endorsed_changed'], true)) {
            return null;
        }

        return $this->commit($user, $propertyId);
    }

    // ------------------------------------------------------------------ effects (ChainSyncService)

    /**
     * PropertyAnchored / PropertyRecommitted confirmed: the content was saved in MySQL before it was committed,
     * so nothing changes; the property must still exist.
     *
     * @param array<string, mixed> $anchor
     */
    public function applyCommit(array $anchor): void
    {
        if ($this->records->property((string) $anchor['record_id']) === null) {
            throw new ChainEffectException('record_missing');
        }
    }

    /**
     * PropertyEndorsed confirmed: record the council's endorsement in MySQL, only if the stored row is still the
     * one the council pinned (its commitment on chain); an already endorsed property is left as it is.
     *
     * @param array<string, mixed> $anchor
     * @param array<string, mixed> $event
     */
    public function applyEndorsement(array $anchor, array $event, ?AuthUser $endorser): void
    {
        if ($endorser === null) {
            throw new ChainEffectException('actor_missing');
        }
        $propertyId = (string) $anchor['record_id'];
        $row = $this->records->property($propertyId) ?? throw new ChainEffectException('record_missing');
        if ($row['endorsement_status'] === 'endorsed') {
            return;
        }
        $pinned = strtolower((string) $anchor['content_hash']);
        $endorsed = strtolower((string) ($event['args']['contentHash'] ?? $pinned));
        $facts = $this->facts->property($propertyId);
        if ($endorsed !== $pinned || ($facts['commit']['content_hash'] ?? null) !== $pinned || $facts['matches'] !== true) {
            throw new ChainEffectException('record_changed');
        }
        try {
            $this->properties->applyChainEndorsement($endorser, $propertyId, (string) $anchor['id']);
        } catch (ValidationException) {
            throw new ChainEffectException('state_conflict');
        }
    }

    // ------------------------------------------------------------------ internals

    /**
     * The administrator's chain panel for one property (see admin/properties/_chain.php).
     *
     * @param array<string, mixed> $property the property as the review page shows it
     * @return array<string, mixed>
     */
    private function adminPanel(AuthUser $admin, array $property): array
    {
        $id = (string) $property['id'];
        $facts = $this->facts->property($id);
        $row = $this->propertyRows->find($id) ?? $property;
        $managers = $this->managerWallets((string) $row['managed_by_institution_id']);
        $managerOk = in_array($facts['manager'], array_column($managers, 'address'), true);
        $step = $this->facts->viewerStep('property', $id, [ChainActions::RECOMMIT_PROPERTY, ChainActions::TRANSFER_MANAGEMENT], $admin->id);
        $action = null;
        if ($step !== null && ($request = $this->anchors->request($step['id'])) !== null) {
            $transfer = $step['action'] === ChainActions::TRANSFER_MANAGEMENT;
            $action = $this->anchors->viewData($request, [
                'title' => $transfer ? 'Move management on chain' : 'Re-commit the register\'s details',
                'lead' => $transfer
                    ? 'Your administrator wallet signs PropertyAnchor.transferManagement: the landlord wallet named in the call '
                        . 'becomes the only one the contract lets propose tenancies on this property.'
                    : 'Your administrator wallet signs PropertyAnchor.recommit with a new salted commitment of the property as '
                        . 'the register holds it now. If the register reset the endorsement, the chain resets it too.',
                'button' => 'Sign with MetaMask',
                'done_url' => url('/admin/properties/' . $id),
                'return_url' => '/admin/properties/' . $id,
            ]);
        }
        // Wallets management can move to: the managing institution's landlords, the current manager excepted.
        $candidates = array_values(array_filter($managers, static fn (array $m): bool => $m['address'] !== $facts['manager']));
        $offers = [];
        if ($action === null && $facts['anchored']) {
            if ((!$managerOk || $candidates !== []) && $facts['transferring'] === null) {
                $offers[] = 'transfer';
            }
            if (in_array($facts['stage'], ['changed', 'endorsed_changed'], true) && $facts['committing'] === null) {
                $offers[] = 'recommit';
            }
        }

        return [
            'facts' => $facts,
            'wallet' => $this->facts->wallet($admin->id, ReasonCodes::ROLE_PLATFORM_ADMIN),
            'action' => $action,
            'offers' => $offers,
            'managers' => $managers,
            'candidates' => $candidates,
            'manager_ok' => $managerOk,
            'resets_endorsement' => self::resetsEndorsement($facts, $row),
            'recommit_url' => '/admin/properties/' . $id . '/chain/recommit',
            'transfer_url' => '/admin/properties/' . $id . '/chain/transfer',
        ];
    }

    /**
     * Whether an administrator's re-commit must reset the on-chain endorsement: the chain holds the property as
     * endorsed and the register no longer does (PropertyService::update reset it after an address or city edit).
     *
     * @param array<string, mixed> $facts
     * @param array<string, mixed> $row the properties row
     */
    private static function resetsEndorsement(array $facts, array $row): bool
    {
        return $facts['endorsed'] === true && ($row['endorsement_status'] ?? null) !== 'endorsed';
    }

    /**
     * @return list<array{user_id: string, address: string, display_name: string}>
     */
    private function managerWallets(string $institutionId): array
    {
        return $this->accounts->landlordWallets($institutionId, ReasonCodes::ROLE_LANDLORD);
    }

    /**
     * The landlord's chain panel for one property (see landlord/properties/_chain.php).
     *
     * @param array<string, mixed> $property the property as the page shows it (id, stand_number)
     * @return array<string, mixed>
     */
    private function landlordPanel(AuthUser $user, array $property): array
    {
        $propertyId = (string) $property['id'];
        $facts = $this->facts->property($propertyId);
        $wallet = $this->facts->wallet($user->id, ReasonCodes::ROLE_LANDLORD);
        $step = $this->facts->viewerStep('property', $propertyId, [ChainActions::ANCHOR_PROPERTY, ChainActions::RECOMMIT_PROPERTY], $user->id);
        $action = null;
        if ($step !== null && ($request = $this->anchors->request($step['id'])) !== null) {
            $recommit = $step['action'] === ChainActions::RECOMMIT_PROPERTY;
            $page = url('/landlord/properties/' . $propertyId);
            $action = $this->anchors->viewData($request, [
                'title' => $recommit ? 'Re-commit the edited details' : 'Anchor this property on chain',
                'lead' => $recommit
                    ? 'The chain still holds the details as they were before your edit. Sign the new commitment so the council can '
                        . 'endorse what the register holds now.'
                    : 'Your wallet signs a salted commitment to this property: a hash of its details, never the details themselves. '
                        . 'It makes the register entry checkable by anyone, and lets the council endorse it on chain.',
                'button' => 'Sign with MetaMask',
                'done_url' => $page,
                'return_url' => '/landlord/properties/' . $propertyId,
            ]);
        }
        $colleague = $facts['committing'] !== null && $facts['committing']['actor_user_id'] !== $user->id && $action === null;
        $offer = $action === null && !$colleague ? match ($facts['stage']) {
            'none' => 'anchor',
            'changed' => 'recommit',
            default => null,
        } : null;

        return [
            'facts' => $facts,
            'wallet' => $wallet,
            'action' => $action,
            'offer' => $offer,
            'colleague' => $colleague,
            'stand_hash' => $this->stands->of((string) $property['stand_number']),
            'post_url' => '/landlord/properties/' . $propertyId . '/chain/anchor',
        ];
    }

    /**
     * @param array<string, mixed> $opts
     */
    private function prepare(string $action, string $propertyId, AuthUser $user, array $opts, string $back): AnchorRequest
    {
        try {
            return $this->db->transaction(fn (): AnchorRequest => $this->anchors->prepare($action, ['id' => $propertyId], $user, $opts));
        } catch (AnchorRefusedException $e) {
            throw ValidationException::withMessage('chain', $e->userMessage(), $back);
        }
    }

    private function assertEnabled(string $back): void
    {
        if (!$this->facts->enabled()) {
            throw ValidationException::withMessage('chain', AnchorRefusedException::MESSAGES['chain_disabled'], $back);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function lockable(string $propertyId): array
    {
        $property = Uuid::isValid($propertyId) ? $this->propertyRows->find($propertyId) : null;

        return $property ?? throw HttpException::notFound('Property not found.');
    }
}
