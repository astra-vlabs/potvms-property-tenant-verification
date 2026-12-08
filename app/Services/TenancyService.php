<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AuthUser;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Hasher;
use App\Core\HttpException;
use App\Core\Reference;
use App\Core\RequestContext;
use App\Core\Uuid;
use App\Core\ValidationException;
use App\Repositories\ChainRecordStateRepository;
use App\Repositories\RatingRepository;
use App\Repositories\TenancyRepository;
use App\Repositories\TenantProfileRepository;
use App\Services\Chain\ChainRecordFacts;
use App\Services\Guards\TenancyGuard;

/**
 * Tenancy lifecycle (§5.5, FR6, O2). Owned by the Tenancy module.
 *
 *  draft ──► awaiting_tenant_confirmation ──► active ──► ended
 *                     │                          │
 *                     ▼                          ├──► terminated (early)
 *                  rejected                      └──► disputed ──► active / ended
 *
 * Every transition is checked against TRANSITIONS (illegal ones throw ValidationException),
 * appended to tenancy_status_history and audited in the same transaction. Every public
 * method that touches a record authorises it with TenancyGuard first.
 *
 * Business rules enforced here:
 * - Two-sided confirmation: only the managing landlord creates; only the tenant confirms.
 * - End date never precedes the start date.
 * - TC14: a single-occupancy property (unit_id NULL) or 'single' unit never has two
 *   overlapping tenancies in awaiting_tenant_confirmation/active/disputed (NULL end date =
 *   open-ended). Checked under a lock on the property row when an invite is sent, when the
 *   tenant confirms and when an active tenancy is renewed.
 * - Ending or terminating a tenancy revokes its certificates in the same transaction (§6.3), and
 *   suspends a household living in it (HouseholdLifecycleService::suspendForTenancy).
 * - §12.3 "Tenant must confirm with their own verified identity": a tenant whose trust tier
 *   is still `pending` cannot confirm (audited tenancy.confirm / failed, reason
 *   identity_pending); declining an invitation stays allowed.
 * - Identifying the tenant by national ID reveals the matched name on the next screen, so it
 *   is throttled and counted like a tenant lookup (TenantLookupService, `lookup` buckets).
 *   The count shares the create transaction: a creation that fails validation reveals
 *   nothing and is not counted.
 *
 * [Blueprint decisions — POTVMS.md is silent]
 * - Date ranges are inclusive: a tenancy ending on 31 May overlaps one starting on 31 May.
 * - A 'shared' unit may hold several tenancies at once, but not two overlapping ones for
 *   the same tenant (duplicate invitation).
 * - Drafts do not occupy the property and cannot be cancelled (the lifecycle has no
 *   cancelled state and history is never deleted); they can be edited until sent.
 * - The landlord may withdraw an unanswered invitation: awaiting → rejected, with the
 *   reason recorded as "Withdrawn by landlord", audited as tenancy.withdraw.
 * - Marking a tenancy disputed does NOT revoke its certificates: revocation is permanent
 *   and a dispute may resolve back to active. Verifiers see the disputed tenancy status.
 *   Resolving a dispute as ended revokes them.
 * - A move-out date may not be in the future nor before the start date; end_date keeps
 *   the agreed lease end and moved_out_on records the actual move-out.
 * - Renewal applies to active fixed-term tenancies only; leaving the new end date blank
 *   converts the lease to open-ended.
 * - A confirmed (active/disputed) tenancy whose start date is still in the future is
 *   upcoming, not current: screens label it "Starts <date>" and it is not counted as where
 *   the tenant lives now.
 *
 * Chain mode (docs/CHAIN-ARCHITECTURE.md §6, §7, §16; ChainMode::enabled(), off by default and then
 * nothing below applies). Records still save in MySQL first, but the steps the chain carries as a
 * person's attestation are signed with that person's wallet (TenancyChainService) and reach MySQL only
 * when ChainSyncService applies the CONFIRMED anchor, through the apply*() methods here (TC29):
 * - confirm() is refused: a tenancy becomes active only through the tenant's own on-chain confirmation;
 * - reject() and withdraw() are refused once the tenancy is on chain (a proposal there, or a step sent);
 * - recordMoveOut(), terminate() and resolveDispute(…, 'ended') are refused while the tenancy is active
 *   on chain (or an end is being sent);
 * - each refusal is audited (outcome failed, reason chain_required) and committed; a step done in MySQL
 *   alone closes the tenancy's prepared, never-sent chain steps.
 * Create, send, renew (a re-commit follows), dispute and resolve-to-active are unchanged: the chain
 * carries no attestation for them, or re-commits the content after MySQL.
 */
final class TenancyService
{
    public const PER_PAGE = 20;

    public const IDENTITY_PENDING_MESSAGE = 'Your identity must be checked by an administrator before you can confirm this tenancy.';

    /** Chain mode: why a step cannot be done in MySQL alone (shown to the user, audited as chain_required). */
    public const CHAIN_REQUIRED_MESSAGES = [
        'confirm' => 'With the blockchain layer on, a tenancy is confirmed on chain with your own wallet. Use “Confirm on chain” on this page.',
        'reject' => 'This tenancy is recorded on chain, so it is declined on chain with your own wallet. Use “Decline on chain” on this page.',
        'withdraw' => 'This proposal is recorded on chain, so it is withdrawn on chain with your own wallet. Use “Withdraw on chain” on this page.',
        'end' => 'This tenancy is active on chain, so its end is recorded on chain with your own wallet. Use “End on chain” on this page.',
    ];

    public const STATUSES = [
        'draft', 'awaiting_tenant_confirmation', 'active', 'ended', 'terminated', 'disputed', 'rejected',
    ];

    /** Legal status transitions (§5.5). active → active is a renewal. */
    private const TRANSITIONS = [
        'draft' => ['awaiting_tenant_confirmation'],
        'awaiting_tenant_confirmation' => ['active', 'rejected'],
        'active' => ['active', 'ended', 'terminated', 'disputed'],
        'disputed' => ['active', 'ended'],
        'ended' => [],
        'terminated' => [],
        'rejected' => [],
    ];

    public function __construct(
        private readonly TenancyRepository $tenancies,
        private readonly Audit $audit,
        private readonly Database $db,
        private readonly TenantProfileRepository $profiles,
        private readonly TenancyGuard $guard,
        private readonly CertificateService $certificates,
        private readonly TenantProfileService $tenantProfiles,
        private readonly Crypto $crypto,
        private readonly Hasher $hasher,
        private readonly RequestContext $context,
        private readonly TenantLookupService $lookups,
        private readonly RatingRepository $ratings,
        private readonly ChainRecordFacts $chainFacts,
        private readonly ChainRecordStateRepository $chainSteps,
        private readonly HouseholdLifecycleService $households,
        private readonly HouseholdPanelService $householdPanel,
    ) {
    }

    /**
     * CONTRACT (called by IdentityReviewService, inside its transaction, when an administrator
     * checks a tenant's identity or approves an identity-number change): a landlord may invite a
     * tenant by national ID before the tenant registers or before their identity is checked.
     * Once the identity is checked, attach the profile to every unclaimed invitation for that
     * national ID hash so the tenant can confirm.
     *
     * @return int number of invitations linked
     */
    public function linkInvitesForNewTenant(string $tenantProfileId, string $nationalIdHash): int
    {
        return $this->db->transaction(function () use ($tenantProfileId, $nationalIdHash): int {
            $invites = $this->tenancies->unclaimedInvitesForNationalIdHash($nationalIdHash);
            foreach ($invites as $tenancy) {
                $this->tenancies->attachTenant((string) $tenancy['id'], $tenantProfileId);
                $this->audit->record(
                    'tenancy.invite_linked',
                    'tenancy',
                    (string) $tenancy['id'],
                    context: ['tenant_profile_id' => $tenantProfileId],
                );
            }

            return count($invites);
        });
    }

    /**
     * Whether the §5.5 lifecycle allows moving from one status to another.
     */
    public static function canTransition(string $from, string $to): bool
    {
        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    // ------------------------------------------------------------------ landlord: reads

    /**
     * The landlord institution's tenancies, filtered by status and/or property (audited).
     *
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, perPage: int,
     *     properties: list<array<string, mixed>>, retrievedAt: string}
     */
    public function listForLandlord(AuthUser $user, ?string $status, ?string $propertyId, int $page): array
    {
        $this->guard->authorize($user, 'list_landlord', []);
        $institutionId = (string) $user->institutionId;
        $page = max(1, $page);

        return $this->db->transaction(function () use ($institutionId, $status, $propertyId, $page): array {
            $total = $this->tenancies->countForInstitution($institutionId, $status, $propertyId);
            $rows = $this->tenancies->searchForInstitution(
                $institutionId,
                $status,
                $propertyId,
                self::PER_PAGE,
                ($page - 1) * self::PER_PAGE,
            );
            $this->audit->record('tenancy.list', context: [
                'scope' => 'landlord',
                'status' => $status,
                'property_id' => $propertyId,
                'page' => $page,
                'count' => count($rows),
            ]);

            return [
                'rows' => array_map(fn (array $row): array => $this->withTenantName($row), $rows),
                'total' => $total,
                'page' => $page,
                'perPage' => self::PER_PAGE,
                'properties' => $this->tenancies->propertiesManagedBy($institutionId),
                'retrievedAt' => $this->db->now(),
            ];
        });
    }

    /**
     * Options for the "new tenancy" form: the institution's properties and their active units
     * (a data-returning request, so audited as tenancy.create_form). $propertyId (from the
     * property page's "New tenancy" link) is pre-selected only when it is one of those
     * properties; anything else is ignored.
     *
     * @return array{properties: list<array<string, mixed>>, units: list<array<string, mixed>>, preselect: string|null}
     */
    public function formOptions(AuthUser $user, ?string $propertyId = null): array
    {
        $this->guard->authorize($user, 'list_landlord', []);
        $institutionId = (string) $user->institutionId;

        return $this->db->transaction(function () use ($institutionId, $propertyId): array {
            $properties = $this->tenancies->propertiesManagedBy($institutionId);
            $preselect = in_array($propertyId, array_column($properties, 'id'), true) ? $propertyId : null;
            $options = [
                'properties' => $properties,
                'units' => $this->tenancies->activeUnitsManagedBy($institutionId),
                'preselect' => $preselect,
            ];
            $this->audit->record('tenancy.create_form', context: [
                'properties' => count($options['properties']),
                'units' => count($options['units']),
                'preselected_property_id' => $preselect,
            ]);

            return $options;
        });
    }

    /**
     * One tenancy with its history, for the managing landlord (audited as tenancy.view).
     * `rateable` is true when the Ratings module accepts a rating for it (§5.10: confirmed by
     * the tenant, active, ended or terminated, and not yet rated by this institution); `rated`
     * is true when this institution has already rated it. `household` is the household panel
     * (HouseholdPanelService::forLandlordTenancy; its household_id goes into the tenancy.view entry).
     *
     * @return array{tenancy: array<string, mixed>, history: list<array<string, mixed>>, rateable: bool, rated: bool,
     *     household: array<string, mixed>, retrievedAt: string}
     */
    public function showForLandlord(AuthUser $user, string $tenancyId): array
    {
        $row = $this->detailed($tenancyId);
        $this->guard->authorize($user, 'view', $row);

        return $this->db->transaction(function () use ($row, $user): array {
            $history = $this->tenancies->history((string) $row['id']);
            $household = $this->householdPanel->forLandlordTenancy($user, $row);
            $this->audit->record('tenancy.view', 'tenancy', (string) $row['id'], context: [
                'scope' => 'landlord',
                'household_id' => $household['household_id'],
                'household_state' => $household['state'],
            ]);

            $rated = $this->ratings->existsForTenancy((string) $row['id'], (string) $user->institutionId);

            return [
                'tenancy' => $this->present($row),
                'history' => $this->presentHistory($history, $user, false),
                'rateable' => !$rated && $row['confirmed_at'] !== null && $row['tenant_profile_id'] !== null
                    && in_array($row['status'], RatingRepository::RATEABLE_TENANCY_STATUSES, true),
                'rated' => $rated,
                'household' => $household,
                'retrievedAt' => $this->db->now(),
            ];
        });
    }

    /**
     * A draft and the unit options of its property, for the edit form. Only drafts are editable.
     *
     * @return array{tenancy: array<string, mixed>, units: list<array<string, mixed>>}
     */
    public function draftForEdit(AuthUser $user, string $tenancyId): array
    {
        $row = $this->detailed($tenancyId);
        $this->guard->authorize($user, 'update', $row);
        $this->assertStatus($row, ['draft'], 'Only a draft can be edited.');

        return $this->db->transaction(function () use ($row, $user): array {
            $units = array_values(array_filter(
                $this->tenancies->activeUnitsManagedBy((string) $user->institutionId),
                static fn (array $unit): bool => $unit['property_id'] === $row['property_id'],
            ));
            $this->audit->record('tenancy.view', 'tenancy', (string) $row['id'], context: ['scope' => 'landlord_edit']);

            return ['tenancy' => $this->present($row), 'units' => $units];
        });
    }

    /**
     * The institution's tenants (active or disputed tenancies), audited. A row whose start
     * date is still in the future has `upcoming` = 1: that tenant has not moved in yet.
     *
     * @return array{rows: list<array<string, mixed>>, retrievedAt: string}
     */
    public function currentTenants(AuthUser $user): array
    {
        $this->guard->authorize($user, 'list_landlord', []);
        $institutionId = (string) $user->institutionId;

        return $this->db->transaction(function () use ($institutionId): array {
            $rows = $this->tenancies->currentForInstitution($institutionId);
            $this->audit->record('tenancy.tenant_list', context: [
                'count' => count($rows),
                'upcoming' => count(array_filter($rows, static fn (array $r): bool => (int) $r['upcoming'] === 1)),
            ]);

            return [
                'rows' => array_map(fn (array $row): array => $this->withTenantName($row), $rows),
                'retrievedAt' => $this->db->now(),
            ];
        });
    }

    // ------------------------------------------------------------------ landlord: writes

    /**
     * Create a tenancy on a property (or unit) the landlord's institution manages, for a tenant
     * identified by POTVMS reference or national ID. An unmatched national ID becomes an
     * invitation by national ID hash, linked when that person registers. With intent "send"
     * the invitation goes out at once (draft → awaiting_tenant_confirmation, TC14 checked).
     *
     * @param array{property_id: string, unit_id: ?string, identify_by: string, tenant_identifier: string,
     *     start_date: string, end_date: ?string, intent: string} $data
     * @return array<string, mixed> the new tenancy row
     * @throws HttpException 429 when a national ID is given and the landlord's lookups are used up
     */
    public function create(AuthUser $user, array $data): array
    {
        if ($data['identify_by'] === 'national_id') {
            $this->lookups->assertNotThrottled($user);
        }

        return $this->db->transaction(function () use ($user, $data): array {
            $property = $this->tenancies->lockProperty($data['property_id']);
            if ($property === null) {
                throw ValidationException::withMessage('property_id', 'Choose one of the properties your institution manages.');
            }
            $this->guard->authorize($user, 'create', $property);
            $unit = $this->resolveUnit($property, $data['unit_id']);
            [$profileId, $inviteHash, $inviteEncrypted] = $this->resolveTenant($user, $data['identify_by'], $data['tenant_identifier']);
            $this->assertDates($data['start_date'], $data['end_date']);
            $send = $data['intent'] === 'send';
            if ($send) {
                $this->assertNoOverlap($user, $property, $unit, $data['start_date'], $data['end_date'], $profileId, $inviteHash, null);
            }

            $id = Uuid::v4();
            $this->tenancies->insert([
                'id' => $id,
                'reference' => Reference::make('TN'),
                'property_id' => $property['id'],
                'unit_id' => $unit['id'] ?? null,
                'tenant_profile_id' => $profileId,
                'invited_national_id_hash' => $inviteHash,
                'invited_national_id_encrypted' => $inviteEncrypted,
                'landlord_institution_id' => $property['managed_by_institution_id'],
                'created_by' => $user->id,
                'start_date' => $data['start_date'],
                'end_date' => $data['end_date'],
                'status' => 'draft',
            ]);
            $this->tenancies->addHistory($id, null, 'draft', $user->id, 'Tenancy created');
            $this->audit->record('tenancy.create', 'tenancy', $id, context: [
                'property_id' => (string) $property['id'],
                'unit_id' => $unit['id'] ?? null,
                'identified_by' => $data['identify_by'],
                'tenant_registered' => $profileId !== null,
                'open_ended' => $data['end_date'] === null,
            ]);
            if ($send) {
                $this->moveTo($id, 'draft', 'awaiting_tenant_confirmation', $user->id, 'Invitation sent to tenant');
                $this->audit->record('tenancy.invite', 'tenancy', $id, context: ['tenant_registered' => $profileId !== null]);
            }

            return (array) $this->tenancies->find($id);
        });
    }

    /**
     * Edit a draft's unit and dates (the property and tenant are fixed once created).
     *
     * @param array{unit_id: ?string, start_date: string, end_date: ?string} $data
     * @return array<string, mixed>
     */
    public function updateDraft(AuthUser $user, string $tenancyId, array $data): array
    {
        return $this->db->transaction(function () use ($user, $tenancyId, $data): array {
            [$tenancy, $property] = $this->lockTenancyWithProperty($user, $tenancyId, 'update');
            $this->assertStatus($tenancy, ['draft'], 'Only a draft can be edited.');
            $unit = $this->resolveUnit($property, $data['unit_id']);
            $this->assertDates($data['start_date'], $data['end_date']);
            $this->tenancies->update($tenancyId, [
                'unit_id' => $unit['id'] ?? null,
                'start_date' => $data['start_date'],
                'end_date' => $data['end_date'],
            ]);
            $this->audit->record('tenancy.update', 'tenancy', $tenancyId, context: ['status' => 'draft']);

            return (array) $this->tenancies->find($tenancyId);
        });
    }

    /**
     * Send a draft to the tenant: draft → awaiting_tenant_confirmation (TC14 checked under lock).
     *
     * @return array<string, mixed>
     */
    public function send(AuthUser $user, string $tenancyId): array
    {
        return $this->db->transaction(function () use ($user, $tenancyId): array {
            [$tenancy, $property] = $this->lockTenancyWithProperty($user, $tenancyId, 'send');
            $this->assertTransition($tenancy, 'awaiting_tenant_confirmation');
            $this->assertNoOverlapFor($user, $tenancy, $property, (string) $tenancy['start_date'], $this->nullableDate($tenancy['end_date']));
            $this->moveTo($tenancyId, 'draft', 'awaiting_tenant_confirmation', $user->id, 'Invitation sent to tenant');
            $this->audit->record('tenancy.invite', 'tenancy', $tenancyId, context: [
                'tenant_registered' => $tenancy['tenant_profile_id'] !== null,
            ]);

            return (array) $this->tenancies->find($tenancyId);
        });
    }

    /**
     * Withdraw an unanswered invitation: awaiting_tenant_confirmation → rejected (by landlord).
     *
     * @return array<string, mixed>
     */
    public function withdraw(AuthUser $user, string $tenancyId, string $reason): array
    {
        return $this->outcome($this->db->transaction(function () use ($user, $tenancyId, $reason): array {
            $tenancy = $this->lockTenancy($user, $tenancyId, 'withdraw');
            $this->assertTransition($tenancy, 'rejected');
            if ($this->chainRequired($tenancyId, 'withdraw')) {
                return $this->refuseOffChain('tenancy.withdraw', $tenancyId);
            }
            $this->markWithdrawn($user, $tenancy, $reason, $this->closeChainSteps($tenancyId));

            return ['tenancy' => (array) $this->tenancies->find($tenancyId)];
        }), 'withdraw');
    }

    /**
     * Renew/extend an active fixed-term tenancy: the new end date must not precede the current
     * one (null = becomes open-ended). The extended range is checked for overlap (TC14).
     *
     * @return array<string, mixed>
     */
    public function renew(AuthUser $user, string $tenancyId, ?string $newEndDate, ?string $note): array
    {
        return $this->db->transaction(function () use ($user, $tenancyId, $newEndDate, $note): array {
            [$tenancy, $property] = $this->lockTenancyWithProperty($user, $tenancyId, 'renew');
            // Renewal is the active → active transition; awaiting → active is the tenant's confirmation.
            $this->assertStatus($tenancy, ['active'], 'Only an active tenancy can be renewed.');
            $currentEnd = $this->nullableDate($tenancy['end_date']);
            if ($currentEnd === null) {
                throw ValidationException::withMessage('renew_end_date', 'This tenancy is open-ended, so there is no end date to extend.');
            }
            if ($newEndDate !== null && $newEndDate < $currentEnd) {
                throw ValidationException::withMessage(
                    'renew_end_date',
                    'The new end date must not be before the current end date (' . $currentEnd . ').',
                );
            }
            $this->assertNoOverlapFor($user, $tenancy, $property, (string) $tenancy['start_date'], $newEndDate);
            $this->tenancies->update($tenancyId, ['end_date' => $newEndDate]);
            $reason = 'Renewed: end date ' . $currentEnd . ' → ' . ($newEndDate ?? 'open-ended')
                . ($note !== null ? '. ' . $note : '');
            $this->tenancies->addHistory($tenancyId, 'active', 'active', $user->id, mb_substr($reason, 0, 255));
            $this->audit->record('tenancy.renew', 'tenancy', $tenancyId, context: [
                'from_end_date' => $currentEnd,
                'to_end_date' => $newEndDate,
            ]);

            return (array) $this->tenancies->find($tenancyId);
        });
    }

    /**
     * Record a move-out: the tenancy becomes ended and its certificates are revoked (§6.3).
     * Landlords may end active or disputed tenancies; tenants only their own active ones.
     *
     * @return array<string, mixed>
     */
    public function recordMoveOut(AuthUser $user, string $tenancyId, string $movedOutOn, ?string $note): array
    {
        return $this->outcome($this->db->transaction(function () use ($user, $tenancyId, $movedOutOn, $note): array {
            $ability = $user->isTenant() ? 'move_out' : 'end';
            $tenancy = $this->lockTenancy($user, $tenancyId, $ability);
            if ($user->isTenant() && $tenancy['status'] !== 'active') {
                throw ValidationException::withMessage('moved_out_on', 'You can only record a move-out on an active tenancy.');
            }
            $this->assertTransition($tenancy, 'ended');
            $this->assertMoveOutDate($tenancy, $movedOutOn, 'moved_out_on');
            if ($this->chainRequired($tenancyId, 'end')) {
                return $this->refuseOffChain('tenancy.end', $tenancyId);
            }
            $this->markMovedOut($user, $tenancy, $movedOutOn, $note, $this->closeChainSteps($tenancyId));

            return ['tenancy' => (array) $this->tenancies->find($tenancyId)];
        }), 'end');
    }

    /**
     * Terminate an active tenancy early (reason required); its certificates are revoked.
     *
     * @return array<string, mixed>
     */
    public function terminate(AuthUser $user, string $tenancyId, string $reason, ?string $movedOutOn): array
    {
        return $this->outcome($this->db->transaction(function () use ($user, $tenancyId, $reason, $movedOutOn): array {
            $tenancy = $this->lockTenancy($user, $tenancyId, 'terminate');
            $this->assertTransition($tenancy, 'terminated');
            if ($movedOutOn !== null) {
                $this->assertMoveOutDate($tenancy, $movedOutOn, 'terminate_moved_out_on');
            }
            if ($this->chainRequired($tenancyId, 'end')) {
                return $this->refuseOffChain('tenancy.terminate', $tenancyId);
            }
            $this->markTerminated($user, $tenancy, $reason, $movedOutOn, $this->closeChainSteps($tenancyId));

            return ['tenancy' => (array) $this->tenancies->find($tenancyId)];
        }), 'end');
    }

    /**
     * Mark an active tenancy as disputed (reason required). Certificates stay as they are.
     *
     * @return array<string, mixed>
     */
    public function dispute(AuthUser $user, string $tenancyId, string $reason): array
    {
        return $this->db->transaction(function () use ($user, $tenancyId, $reason): array {
            $tenancy = $this->lockTenancy($user, $tenancyId, 'dispute');
            $this->assertTransition($tenancy, 'disputed');
            $this->moveTo($tenancyId, 'active', 'disputed', $user->id, 'Disputed: ' . $reason);
            $this->audit->record('tenancy.dispute', 'tenancy', $tenancyId);

            return (array) $this->tenancies->find($tenancyId);
        });
    }

    /**
     * Resolve a dispute: back to active, or ended (move-out date required; certificates revoked).
     *
     * @return array<string, mixed>
     */
    public function resolveDispute(AuthUser $user, string $tenancyId, string $outcome, string $reason, ?string $movedOutOn): array
    {
        return $this->outcome($this->db->transaction(function () use ($user, $tenancyId, $outcome, $reason, $movedOutOn): array {
            $tenancy = $this->lockTenancy($user, $tenancyId, 'resolve');
            if ($tenancy['status'] !== 'disputed') {
                throw ValidationException::withMessage('resolve_outcome', 'Only a disputed tenancy can be resolved.');
            }
            $this->assertTransition($tenancy, $outcome);
            $closed = [];
            if ($outcome === 'ended') {
                if ($movedOutOn === null) {
                    throw ValidationException::withMessage('resolve_moved_out_on', 'Enter the move-out date when the dispute ends the tenancy.');
                }
                $this->assertMoveOutDate($tenancy, $movedOutOn, 'resolve_moved_out_on');
                if ($this->chainRequired($tenancyId, 'end')) {
                    return $this->refuseOffChain('tenancy.dispute_resolved', $tenancyId);
                }
                $closed = $this->closeChainSteps($tenancyId);
            }
            $this->markResolved($user, $tenancy, $outcome, $reason, $movedOutOn, $closed);

            return ['tenancy' => (array) $this->tenancies->find($tenancyId)];
        }), 'end');
    }

    // ------------------------------------------------------------------ tenant

    /**
     * Tenant dashboard: profile summary, invitations awaiting confirmation, current tenancies
     * (active or disputed and already started), upcoming ones (confirmed, start date in the
     * future), whether confirming is blocked by an unchecked identity (§12.3) and the number
     * of valid certificates (audited as tenancy.dashboard).
     *
     * @return array{profile: array<string, mixed>|null, pending: list<array<string, mixed>>,
     *     current: list<array<string, mixed>>, upcoming: list<array<string, mixed>>,
     *     identityPending: bool, validCertificates: int, retrievedAt: string}
     */
    public function tenantDashboard(AuthUser $user): array
    {
        $this->guard->authorize($user, 'list_tenant', []);
        $profileId = $this->guard->tenantProfileId($user);

        return $this->db->transaction(function () use ($profileId): array {
            $profile = $profileId !== null ? $this->profiles->find($profileId) : null;
            $rows = $profileId !== null ? $this->tenancies->forTenant($profileId) : [];
            $pending = array_values(array_filter($rows, static fn (array $r): bool => $r['status'] === 'awaiting_tenant_confirmation'));
            $confirmed = array_filter($rows, static fn (array $r): bool => in_array($r['status'], ['active', 'disputed'], true));
            $current = array_values(array_filter($confirmed, static fn (array $r): bool => (int) $r['upcoming'] === 0));
            $upcoming = array_values(array_filter($confirmed, static fn (array $r): bool => (int) $r['upcoming'] === 1));
            $certificates = $profileId !== null ? $this->tenancies->countValidCertificatesForTenant($profileId) : 0;
            $this->audit->record('tenancy.dashboard', $profileId !== null ? 'tenant_profile' : null, $profileId, context: [
                'pending' => count($pending),
                'current' => count($current),
                'upcoming' => count($upcoming),
                'valid_certificates' => $certificates,
            ]);

            return [
                'profile' => $profile === null ? null : [
                    'tvms_reference' => (string) $profile['tvms_reference'],
                    'trust_tier' => (string) $profile['trust_tier'],
                    'full_name' => $this->crypto->decrypt((string) $profile['full_name_encrypted']),
                ],
                'pending' => $pending,
                'current' => $current,
                'upcoming' => $upcoming,
                'identityPending' => $profile !== null && $profile['trust_tier'] === 'pending',
                'validCertificates' => $certificates,
                'retrievedAt' => $this->db->now(),
            ];
        });
    }

    /**
     * Every tenancy of the signed-in tenant (audited).
     *
     * @return array{rows: list<array<string, mixed>>, hasProfile: bool, retrievedAt: string}
     */
    public function listForTenant(AuthUser $user): array
    {
        $this->guard->authorize($user, 'list_tenant', []);
        $profileId = $this->guard->tenantProfileId($user);

        return $this->db->transaction(function () use ($profileId): array {
            $rows = $profileId !== null ? $this->tenancies->forTenant($profileId) : [];
            $this->audit->record(
                'tenancy.list',
                $profileId !== null ? 'tenant_profile' : null,
                $profileId,
                context: ['scope' => 'tenant', 'count' => count($rows)],
            );

            return ['rows' => $rows, 'hasProfile' => $profileId !== null, 'retrievedAt' => $this->db->now()];
        });
    }

    /**
     * One of the tenant's own tenancies with property address and history (audited).
     * `identityPending` is true while the tenant's identity is unchecked, so the screen explains
     * why the invitation cannot be confirmed yet (§12.3).
     *
     * `household` is the tenant's own household panel (HouseholdPanelService::forTenant).
     *
     * @return array{tenancy: array<string, mixed>, household: array<string, mixed>, history: list<array<string, mixed>>,
     *     identityPending: bool, retrievedAt: string}
     */
    public function showForTenant(AuthUser $user, string $tenancyId): array
    {
        $row = $this->detailed($tenancyId);
        $this->guard->authorize($user, 'view', $row);

        return $this->db->transaction(function () use ($row, $user): array {
            $history = $this->tenancies->history((string) $row['id']);
            $household = $this->householdPanel->forTenant($user, (string) $row['tenant_profile_id'], (string) $row['id']);
            $this->audit->record('tenancy.view', 'tenancy', (string) $row['id'], context: [
                'scope' => 'tenant',
                'household_id' => $household['household_id'],
                'household_state' => $household['state'],
            ]);

            return [
                'tenancy' => $this->present($row),
                'household' => $household,
                'history' => $this->presentHistory($history, $user, true),
                'identityPending' => $row['trust_tier'] === 'pending',
                'retrievedAt' => $this->db->now(),
            ];
        });
    }

    /**
     * Tenant confirms: awaiting_tenant_confirmation → active (TC14 re-checked under lock);
     * the trust tier is raised through TenantProfileService::markTenancyConfirmed.
     * §12.3: refused while the tenant's identity is unchecked (trust tier `pending`); the
     * refusal is audited and committed before the ValidationException is thrown.
     *
     * @return array<string, mixed>
     */
    public function confirm(AuthUser $user, string $tenancyId): array
    {
        $outcome = $this->db->transaction(function () use ($user, $tenancyId): array {
            [$tenancy, $property] = $this->lockTenancyWithProperty($user, $tenancyId, 'confirm');
            // Only an invitation can be confirmed (disputed → active is the landlord's resolution).
            $this->assertStatus($tenancy, ['awaiting_tenant_confirmation'], 'Only a tenancy awaiting your confirmation can be confirmed.');
            $this->assertTransition($tenancy, 'active');
            if ($this->chainRequired($tenancyId, 'confirm')) {
                return $this->refuseOffChain('tenancy.confirm', $tenancyId);
            }
            $profile = $this->profiles->find((string) $tenancy['tenant_profile_id']);
            if (($profile['trust_tier'] ?? 'pending') === 'pending') {
                $this->audit->record('tenancy.confirm', 'tenancy', $tenancyId, Audit::OUTCOME_FAILED, context: [
                    'reason' => 'identity_pending',
                ]);

                return ['error' => 'identity_pending'];
            }
            $this->assertNoOverlapFor($user, $tenancy, $property, (string) $tenancy['start_date'], $this->nullableDate($tenancy['end_date']));
            $this->tenancies->transition($tenancyId, 'active', 'confirmed_at');
            $this->tenancies->addHistory($tenancyId, 'awaiting_tenant_confirmation', 'active', $user->id, 'Confirmed by tenant');
            $this->tenantProfiles->markTenancyConfirmed((string) $tenancy['tenant_profile_id']);
            $this->audit->record('tenancy.confirm', 'tenancy', $tenancyId);

            return ['tenancy' => (array) $this->tenancies->find($tenancyId)];
        });
        if (($outcome['error'] ?? null) === 'identity_pending') {
            throw ValidationException::withMessage('status', self::IDENTITY_PENDING_MESSAGE);
        }

        return $this->outcome($outcome, 'confirm');
    }

    /**
     * Tenant rejects an invitation with a reason: awaiting_tenant_confirmation → rejected.
     *
     * @return array<string, mixed>
     */
    public function reject(AuthUser $user, string $tenancyId, string $reason): array
    {
        return $this->outcome($this->db->transaction(function () use ($user, $tenancyId, $reason): array {
            $tenancy = $this->lockTenancy($user, $tenancyId, 'reject');
            $this->assertTransition($tenancy, 'rejected');
            if ($this->chainRequired($tenancyId, 'reject')) {
                return $this->refuseOffChain('tenancy.reject', $tenancyId);
            }
            $this->markDeclined($user, $tenancyId, $reason, $this->closeChainSteps($tenancyId));

            return ['tenancy' => (array) $this->tenancies->find($tenancyId)];
        }), 'reject');
    }

    // ------------------------------------------------------------------ system

    /**
     * Scheduled job path (EndExpiredTenanciesJob): end every active tenancy whose fixed end
     * date has passed, as the system actor (history changed_by NULL), revoking certificates.
     * Refuses to run outside the CLI so no web request can act as the system.
     *
     * @return int number of tenancies ended
     */
    public function endExpired(): int
    {
        if ($this->context->channel() !== 'cli' || $this->context->user() !== null) {
            throw new \LogicException('endExpired() is a scheduled-job action and runs only from the CLI.');
        }
        $ended = 0;
        foreach ($this->tenancies->expiredActiveIds() as $tenancyId) {
            $ended += $this->db->transaction(function () use ($tenancyId): int {
                $tenancy = $this->tenancies->findForUpdate($tenancyId);
                $today = substr($this->db->now(), 0, 10);
                $endDate = $tenancy !== null ? $this->nullableDate($tenancy['end_date']) : null;
                if ($tenancy === null || $tenancy['status'] !== 'active' || $endDate === null || $endDate >= $today) {
                    return 0;
                }
                $revoked = $this->finish($tenancy, 'ended', null, 'Lease end date passed', $endDate);
                $this->audit->record('tenancy.end', 'tenancy', $tenancyId, context: [
                    'from' => 'active',
                    'by' => 'system',
                    'trigger' => 'lease_expired',
                    'certificates_revoked' => $revoked,
                ]);

                return 1;
            });
        }

        return $ended;
    }

    // ------------------------------------------------------------------ chain mode (TenancyChainService)

    /**
     * CONTRACT (TenancyChainService, before it prepares a Path A step): authorise $user for $step on the tenancy
     * and check that the lifecycle allows it now, exactly as the MySQL path would, without writing anything.
     * Steps: propose (the landlord's send ability), confirm, reject, withdraw, move_out (tenant or landlord),
     * terminate, dispute_end, renew.
     *
     * @return array<string, mixed> the tenancy row
     * @throws ValidationException when the step is not possible now; HttpException 403/404
     */
    public function checkChainStep(AuthUser $user, string $tenancyId, string $step, ?string $movedOutOn = null, string $field = 'moved_out_on'): array
    {
        $ability = match ($step) {
            'propose' => 'send',
            'move_out' => $user->isTenant() ? 'move_out' : 'end',
            'dispute_end' => 'resolve',
            'confirm', 'reject', 'withdraw', 'terminate', 'renew' => $step,
            default => throw new \InvalidArgumentException('Unknown chain step "' . $step . '".'),
        };
        $tenancy = Uuid::isValid($tenancyId) ? $this->tenancies->find($tenancyId) : null;
        if ($tenancy === null) {
            throw HttpException::notFound('Tenancy not found.');
        }
        $this->guard->authorize($user, $ability, $tenancy);
        switch ($step) {
            case 'propose':
                $this->assertStatus($tenancy, ['awaiting_tenant_confirmation'], 'Only an invitation that has been sent can be proposed on chain.');
                break;
            case 'confirm':
                $this->assertStatus($tenancy, ['awaiting_tenant_confirmation'], 'Only a tenancy awaiting your confirmation can be confirmed.');
                $profile = $this->profiles->find((string) $tenancy['tenant_profile_id']);
                if (($profile['trust_tier'] ?? 'pending') === 'pending') {
                    throw ValidationException::withMessage('status', self::IDENTITY_PENDING_MESSAGE);
                }
                break;
            case 'reject':
            case 'withdraw':
                $this->assertTransition($tenancy, 'rejected');
                break;
            case 'move_out':
                if ($user->isTenant() && $tenancy['status'] !== 'active') {
                    throw ValidationException::withMessage($field, 'You can only record a move-out on an active tenancy.');
                }
                $this->assertTransition($tenancy, 'ended');
                $this->assertMoveOutDate($tenancy, $this->requiredMoveOut($movedOutOn, $field), $field);
                break;
            case 'terminate':
                $this->assertTransition($tenancy, 'terminated');
                if ($movedOutOn !== null) {
                    $this->assertMoveOutDate($tenancy, $movedOutOn, $field);
                }
                break;
            case 'dispute_end':
                $this->assertStatus($tenancy, ['disputed'], 'Only a disputed tenancy can be resolved.');
                $this->assertMoveOutDate($tenancy, $this->requiredMoveOut($movedOutOn, $field), $field);
                break;
            case 'renew':
                $this->assertStatus($tenancy, ['active'], 'Only an active tenancy can be renewed.');
                break;
        }

        return $tenancy;
    }

    /**
     * CONTRACT (the TenancyConfirmed chain effect, inside ChainSyncService's transaction): the tenant's own
     * confirmation is CONFIRMED on chain, so apply it as confirm() does with the layer off: awaiting → active,
     * confirmed_at, history, the trust tier, audit tenancy.confirm (via chain). TC14 and §12.3 are checked
     * again against MySQL.
     *
     * @return bool false when the tenancy is already confirmed (idempotent)
     * @throws ValidationException when MySQL cannot take it (the effect records a conflict); HttpException 403
     */
    public function applyChainConfirmation(AuthUser $tenant, string $tenancyId, string $anchorId): bool
    {
        return $this->db->transaction(function () use ($tenant, $tenancyId, $anchorId): bool {
            [$tenancy, $property] = $this->lockTenancyWithProperty($tenant, $tenancyId, 'confirm');
            if ($tenancy['confirmed_at'] !== null && in_array($tenancy['status'], ['active', 'disputed', 'ended', 'terminated'], true)) {
                return false;
            }
            $this->assertStatus($tenancy, ['awaiting_tenant_confirmation'], 'The tenancy is no longer awaiting confirmation.');
            $profile = $this->profiles->find((string) $tenancy['tenant_profile_id']);
            if (($profile['trust_tier'] ?? 'pending') === 'pending') {
                throw ValidationException::withMessage('status', self::IDENTITY_PENDING_MESSAGE);
            }
            $this->assertNoOverlapFor($tenant, $tenancy, $property, (string) $tenancy['start_date'], $this->nullableDate($tenancy['end_date']));
            $this->tenancies->transition($tenancyId, 'active', 'confirmed_at');
            $this->tenancies->addHistory($tenancyId, 'awaiting_tenant_confirmation', 'active', $tenant->id, 'Confirmed by tenant on chain');
            $this->tenantProfiles->markTenancyConfirmed((string) $tenancy['tenant_profile_id']);
            $this->audit->record('tenancy.confirm', 'tenancy', $tenancyId, context: ['via' => 'chain', 'anchor_id' => $anchorId]);

            return true;
        });
    }

    /**
     * CONTRACT (the TenancyRejected chain effect): a proposal declined by the tenant ($kind 'reject') or withdrawn
     * by the landlord ('withdraw') is CONFIRMED on chain; apply it as reject() / withdraw() do.
     *
     * @return bool false when the tenancy is already rejected (idempotent)
     */
    public function applyChainRejection(AuthUser $actor, string $tenancyId, string $kind, string $reason, string $anchorId): bool
    {
        return $this->db->transaction(function () use ($actor, $tenancyId, $kind, $reason, $anchorId): bool {
            $tenancy = $this->lockTenancy($actor, $tenancyId, $kind === 'withdraw' ? 'withdraw' : 'reject');
            if ($tenancy['status'] === 'rejected') {
                return false;
            }
            $this->assertTransition($tenancy, 'rejected');
            $context = ['via' => 'chain', 'anchor_id' => $anchorId] + $this->closeChainSteps($tenancyId);
            if ($kind === 'withdraw') {
                $this->markWithdrawn($actor, $tenancy, $reason, $context);
            } else {
                $this->markDeclined($actor, $tenancyId, $reason, $context);
            }

            return true;
        });
    }

    /**
     * CONTRACT (the TenancyEnded chain effect): an end signed by the tenant or the landlord is CONFIRMED on chain;
     * apply it as recordMoveOut() ($kind move_out), terminate() (terminate) or resolveDispute(…, 'ended')
     * (dispute_end) do, certificate revocation included (§6.3).
     *
     * @return bool false when the tenancy has already ended (idempotent)
     */
    public function applyChainEnd(AuthUser $actor, string $tenancyId, string $kind, ?string $movedOutOn, ?string $reason, string $anchorId): bool
    {
        return $this->db->transaction(function () use ($actor, $tenancyId, $kind, $movedOutOn, $reason, $anchorId): bool {
            $ability = match ($kind) {
                'terminate' => 'terminate',
                'dispute_end' => 'resolve',
                default => $actor->isTenant() ? 'move_out' : 'end',
            };
            $tenancy = $this->lockTenancy($actor, $tenancyId, $ability);
            if (in_array($tenancy['status'], ['ended', 'terminated'], true)) {
                return false;
            }
            $context = ['via' => 'chain', 'anchor_id' => $anchorId];
            if ($kind === 'terminate') {
                $this->assertTransition($tenancy, 'terminated');
                $this->markTerminated($actor, $tenancy, $reason ?? 'Ended on chain', $movedOutOn, $context + $this->closeChainSteps($tenancyId));

                return true;
            }
            $this->assertTransition($tenancy, 'ended');
            $movedOutOn ??= max((string) $tenancy['start_date'], substr($this->db->now(), 0, 10));
            if ($kind === 'dispute_end' && $tenancy['status'] === 'disputed') {
                $context += $this->closeChainSteps($tenancyId);
                $this->markResolved($actor, $tenancy, 'ended', $reason ?? 'Ended on chain', $movedOutOn, $context);

                return true;
            }
            if ($actor->isTenant() && $tenancy['status'] !== 'active') {
                throw ValidationException::withMessage('moved_out_on', 'You can only record a move-out on an active tenancy.');
            }
            $this->markMovedOut($actor, $tenancy, $movedOutOn, $reason, $context + $this->closeChainSteps($tenancyId));

            return true;
        });
    }

    private function requiredMoveOut(?string $movedOutOn, string $field): string
    {
        if ($movedOutOn === null || $movedOutOn === '') {
            throw ValidationException::withMessage($field, 'Enter the move-out date.');
        }

        return $movedOutOn;
    }

    /**
     * Chain mode: whether $step must be signed on chain for this tenancy, so MySQL may not do it alone.
     */
    private function chainRequired(string $tenancyId, string $step): bool
    {
        if (!$this->chainFacts->enabled()) {
            return false;
        }
        if ($step === 'confirm') {
            return true;
        }
        $facts = $this->chainFacts->tenancy($tenancyId);

        return match ($step) {
            'reject', 'withdraw' => $facts['stage'] !== 'none' || $facts['sent'] !== [],
            'end' => in_array($facts['stage'], ['active', 'ended'], true) || $facts['sent'] !== [],
            default => false,
        };
    }

    /**
     * Audits a chain-mode refusal (it commits with the caller's transaction) and returns the marker outcome()
     * turns into the user's message.
     *
     * @return array{error: string}
     */
    private function refuseOffChain(string $action, string $tenancyId): array
    {
        $this->audit->record($action, 'tenancy', $tenancyId, Audit::OUTCOME_FAILED, context: ['reason' => 'chain_required']);

        return ['error' => 'chain_required'];
    }

    /**
     * @param array{tenancy?: array<string, mixed>, error?: string} $outcome
     * @return array<string, mixed>
     */
    private function outcome(array $outcome, string $step): array
    {
        if (($outcome['error'] ?? null) === 'chain_required') {
            throw ValidationException::withMessage('status', self::CHAIN_REQUIRED_MESSAGES[$step]);
        }

        return $outcome['tenancy'];
    }

    /**
     * Chain mode: MySQL finished the tenancy (or a step of it) alone, so its prepared, never-sent chain steps can
     * no longer apply: close them. Returns the audit-context addition ([] with the layer off).
     *
     * @return array<string, int>
     */
    private function closeChainSteps(string $tenancyId): array
    {
        if (!$this->chainFacts->enabled()) {
            return [];
        }

        return ['chain_steps_closed' => $this->chainSteps->closeUnsent('tenancy', $tenancyId, ChainRecordFacts::TENANCY_STEPS)];
    }

    /**
     * @param array<string, mixed> $tenancy
     * @param array<string, mixed> $context
     */
    private function markWithdrawn(AuthUser $user, array $tenancy, string $reason, array $context): void
    {
        $tenancyId = (string) $tenancy['id'];
        $recorded = mb_substr('Withdrawn by landlord: ' . $reason, 0, 255);
        $this->tenancies->transition($tenancyId, 'rejected', 'rejected_at', ['rejection_reason' => $recorded]);
        $this->tenancies->addHistory($tenancyId, (string) $tenancy['status'], 'rejected', $user->id, $recorded);
        $this->audit->record('tenancy.withdraw', 'tenancy', $tenancyId, context: ['from' => $tenancy['status']] + $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function markDeclined(AuthUser $user, string $tenancyId, string $reason, array $context): void
    {
        $this->tenancies->transition($tenancyId, 'rejected', 'rejected_at', ['rejection_reason' => mb_substr($reason, 0, 255)]);
        $this->tenancies->addHistory($tenancyId, 'awaiting_tenant_confirmation', 'rejected', $user->id, $reason);
        $this->audit->record('tenancy.reject', 'tenancy', $tenancyId, context: $context);
    }

    /**
     * @param array<string, mixed> $tenancy
     * @param array<string, mixed> $context
     */
    private function markMovedOut(AuthUser $user, array $tenancy, string $movedOutOn, ?string $note, array $context): void
    {
        $reason = $note ?? ($user->isTenant() ? 'Move-out recorded by tenant' : 'Move-out recorded by landlord');
        $revoked = $this->finish($tenancy, 'ended', $user->id, $reason, $movedOutOn);
        $this->audit->record('tenancy.end', 'tenancy', (string) $tenancy['id'], context: [
            'from' => $tenancy['status'],
            'by' => $user->isTenant() ? 'tenant' : 'landlord',
            'certificates_revoked' => $revoked,
        ] + $context);
    }

    /**
     * @param array<string, mixed> $tenancy
     * @param array<string, mixed> $context
     */
    private function markTerminated(AuthUser $user, array $tenancy, string $reason, ?string $movedOutOn, array $context): void
    {
        $revoked = $this->finish($tenancy, 'terminated', $user->id, 'Terminated early: ' . $reason, $movedOutOn);
        $this->audit->record('tenancy.terminate', 'tenancy', (string) $tenancy['id'], context: ['certificates_revoked' => $revoked] + $context);
    }

    /**
     * @param array<string, mixed> $tenancy
     * @param array<string, mixed> $context
     */
    private function markResolved(AuthUser $user, array $tenancy, string $outcome, string $reason, ?string $movedOutOn, array $context): void
    {
        $tenancyId = (string) $tenancy['id'];
        $revoked = 0;
        if ($outcome === 'ended') {
            $revoked = $this->finish($tenancy, 'ended', $user->id, 'Dispute resolved: ' . $reason, $movedOutOn);
        } else {
            $this->moveTo($tenancyId, 'disputed', 'active', $user->id, 'Dispute resolved: ' . $reason);
        }
        $this->audit->record('tenancy.dispute_resolved', 'tenancy', $tenancyId, context: [
            'outcome' => $outcome,
            'certificates_revoked' => $revoked,
        ] + $context);
    }

    // ------------------------------------------------------------------ internals

    /**
     * @return array<string, mixed>
     */
    private function detailed(string $tenancyId): array
    {
        $row = Uuid::isValid($tenancyId) ? $this->tenancies->findDetailed($tenancyId) : null;
        if ($row === null) {
            throw HttpException::notFound('Tenancy not found.');
        }

        return $row;
    }

    /**
     * Lock a tenancy row and authorise the ability on it.
     *
     * @return array<string, mixed>
     */
    private function lockTenancy(AuthUser $user, string $tenancyId, string $ability): array
    {
        $tenancy = Uuid::isValid($tenancyId) ? $this->tenancies->findForUpdate($tenancyId) : null;
        if ($tenancy === null) {
            throw HttpException::notFound('Tenancy not found.');
        }
        $this->guard->authorize($user, $ability, $tenancy);

        return $tenancy;
    }

    /**
     * Authorise, then lock the property row BEFORE the tenancy row (the same order as
     * create(), so concurrent invite/confirm/renew calls cannot deadlock).
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function lockTenancyWithProperty(AuthUser $user, string $tenancyId, string $ability): array
    {
        $peek = Uuid::isValid($tenancyId) ? $this->tenancies->find($tenancyId) : null;
        if ($peek === null) {
            throw HttpException::notFound('Tenancy not found.');
        }
        $this->guard->authorize($user, $ability, $peek);
        $property = $this->tenancies->lockProperty((string) $peek['property_id']) ?? throw HttpException::notFound();
        $tenancy = $this->lockTenancy($user, $tenancyId, $ability);

        return [$tenancy, $property];
    }

    /**
     * @param array<string, mixed> $tenancy
     * @throws ValidationException when the lifecycle does not allow the move
     */
    private function assertTransition(array $tenancy, string $to): void
    {
        $from = (string) $tenancy['status'];
        if (!self::canTransition($from, $to)) {
            $message = $from === $to
                ? 'This tenancy is already ' . self::statusLabel($from) . '.'
                : 'A tenancy that is ' . self::statusLabel($from) . ' cannot become ' . self::statusLabel($to) . '.';
            throw ValidationException::withMessage('status', $message);
        }
    }

    /**
     * @param array<string, mixed> $tenancy
     * @param list<string> $allowed
     */
    private function assertStatus(array $tenancy, array $allowed, string $message): void
    {
        if (!in_array($tenancy['status'], $allowed, true)) {
            throw ValidationException::withMessage('status', $message);
        }
    }

    private function assertDates(string $startDate, ?string $endDate): void
    {
        if ($endDate !== null && $endDate < $startDate) {
            throw ValidationException::withMessage('end_date', 'The end date must not be before the start date.');
        }
    }

    /**
     * @param array<string, mixed> $tenancy
     */
    private function assertMoveOutDate(array $tenancy, string $movedOutOn, string $field): void
    {
        if ($movedOutOn < (string) $tenancy['start_date']) {
            throw ValidationException::withMessage(
                $field,
                'The move-out date must not be before the tenancy start date (' . $tenancy['start_date'] . ').',
            );
        }
        if ($movedOutOn > substr($this->db->now(), 0, 10)) {
            throw ValidationException::withMessage($field, 'The move-out date must not be in the future.');
        }
    }

    /**
     * Unit rule: required (and must belong to the property) for 'multi' properties, forbidden
     * for 'single' ones.
     *
     * @param array<string, mixed> $property
     * @return array<string, mixed>|null the unit row
     */
    private function resolveUnit(array $property, ?string $unitId): ?array
    {
        if ($property['occupancy_type'] === 'single') {
            if ($unitId !== null) {
                throw ValidationException::withMessage('unit_id', 'This property is let as a whole; do not choose a unit.');
            }

            return null;
        }
        if ($unitId === null) {
            throw ValidationException::withMessage('unit_id', 'This property is let per unit; choose the unit (flat, room or cottage).');
        }
        $unit = $this->tenancies->findUnit($unitId);
        if ($unit === null || $unit['property_id'] !== $property['id'] || $unit['status'] !== 'active') {
            throw ValidationException::withMessage('unit_id', 'Choose an active unit of the selected property.');
        }

        return $unit;
    }

    /**
     * Find the tenant by POTVMS reference (must exist) or national ID (an unmatched ID becomes
     * an invitation by national ID hash). A national ID resolution counts as a tenant lookup.
     *
     * An invitation also keeps the normalised national ID encrypted (invited_national_id_encrypted),
     * so bin/rotate-keys.php can recompute the hash under a new pepper.
     *
     * A national ID resolves only to a profile whose account has finished registration (email
     * confirmed or created by an administrator). An unconfirmed self-registration — which the
     * purge job may still delete — and a registration whose number is only an identity-conflict
     * claim never hold the invitation: it waits, unclaimed, until an administrator marks that
     * identity checked (IdentityReviewService links it then).
     *
     * @return array{0: string|null, 1: string|null, 2: string|null}
     *     [tenant_profile_id, invited_national_id_hash, invited_national_id_encrypted]
     */
    private function resolveTenant(AuthUser $user, string $identifyBy, string $identifier): array
    {
        if ($identifyBy === 'reference') {
            $profile = $this->profiles->findByReference($identifier);
            if ($profile === null) {
                throw ValidationException::withMessage(
                    'tenant_identifier',
                    'No tenant has that POTVMS reference. Check it, or invite the tenant by national ID instead.',
                );
            }

            return [(string) $profile['id'], null, null];
        }
        $normalised = Hasher::normalise($identifier, Hasher::KIND_NATIONAL_ID);
        if (!preg_match('/^\d{8,9}[A-Z]\d{2}$/', $normalised)) {
            throw ValidationException::withMessage('tenant_identifier', 'Enter a national ID in the form 63-123456 A 42.');
        }
        $this->lookups->countLookup($user, 'tenancy_create');
        $hash = $this->hasher->lookup($identifier, Hasher::KIND_NATIONAL_ID);
        $profile = $this->profiles->findCheckedByNationalIdHash($hash);

        return $profile !== null ? [(string) $profile['id'], null, null] : [null, $hash, $this->crypto->encrypt($normalised)];
    }

    /**
     * @param array<string, mixed> $tenancy
     * @param array<string, mixed> $property
     */
    private function assertNoOverlapFor(AuthUser $user, array $tenancy, array $property, string $startDate, ?string $endDate): void
    {
        $unit = $tenancy['unit_id'] !== null ? $this->tenancies->findUnit((string) $tenancy['unit_id']) : null;
        $this->assertNoOverlap(
            $user,
            $property,
            $unit,
            $startDate,
            $endDate,
            $tenancy['tenant_profile_id'] !== null ? (string) $tenancy['tenant_profile_id'] : null,
            $tenancy['invited_national_id_hash'] !== null ? (string) $tenancy['invited_national_id_hash'] : null,
            (string) $tenancy['id'],
        );
    }

    /**
     * TC14. Call only after lockProperty() in the same transaction.
     *
     * @param array<string, mixed> $property
     * @param array<string, mixed>|null $unit
     */
    private function assertNoOverlap(
        AuthUser $user,
        array $property,
        ?array $unit,
        string $startDate,
        ?string $endDate,
        ?string $profileId,
        ?string $inviteHash,
        ?string $excludeId,
    ): void {
        $shared = $unit !== null && $unit['occupancy_type'] === 'shared';
        $rows = $this->tenancies->overlappingForUpdate((string) $property['id'], $unit['id'] ?? null, $startDate, $endDate, $excludeId);
        foreach ($rows as $row) {
            $sameTenant = ($profileId !== null && $row['tenant_profile_id'] === $profileId)
                || ($inviteHash !== null && $row['invited_national_id_hash'] === $inviteHash);
            if ($shared && !$sameTenant) {
                continue;
            }
            // Name the conflicting tenancy only to its own landlord (never to a tenant).
            $which = $user->isLandlord() && $row['landlord_institution_id'] === $user->institutionId
                ? 'tenancy ' . $row['reference'] . ' (' . self::statusLabel((string) $row['status']) . ')'
                : 'another tenancy';
            $message = $shared
                ? 'This tenant already has an overlapping tenancy in this unit: ' . $which . '.'
                : 'These dates overlap ' . $which . ' on this single-occupancy ' . ($unit !== null ? 'unit' : 'property')
                    . '. It cannot have two overlapping tenancies.';
            throw ValidationException::withMessage('start_date', $message);
        }
    }

    /**
     * Change status and append the history row.
     */
    private function moveTo(string $tenancyId, string $from, string $to, ?string $changedBy, string $reason): void
    {
        $this->tenancies->update($tenancyId, ['status' => $to]);
        $this->tenancies->addHistory($tenancyId, $from, $to, $changedBy, mb_substr($reason, 0, 255));
    }

    /**
     * End or terminate: status, ended_* columns, history and certificate revocation (§5.5, §6.3).
     *
     * @param array<string, mixed> $tenancy
     * @return int certificates revoked
     */
    private function finish(array $tenancy, string $status, ?string $userId, string $reason, ?string $movedOutOn): int
    {
        $tenancyId = (string) $tenancy['id'];
        $reason = mb_substr($reason, 0, 255);
        $this->tenancies->transition($tenancyId, $status, 'ended_at', [
            'ended_by' => $userId,
            'end_reason' => $reason,
            'moved_out_on' => $movedOutOn,
        ]);
        $this->tenancies->addHistory($tenancyId, (string) $tenancy['status'], $status, $userId, $reason);
        // A household living in this tenancy is suspended in the same transaction (households plan §3 rule 4).
        $this->households->suspendForTenancy($tenancyId);

        return $this->certificates->revokeForTenancy(
            $tenancyId,
            $status === 'terminated' ? 'Tenancy terminated' : 'Tenancy ended',
            $userId,
        );
    }

    private function nullableDate(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : substr((string) $value, 0, 10);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function withTenantName(array $row): array
    {
        $row['tenant_name'] = isset($row['full_name_encrypted'])
            ? $this->crypto->decrypt((string) $row['full_name_encrypted'])
            : null;
        unset($row['full_name_encrypted']);

        return $row;
    }

    /**
     * Decrypt and shape a detailed tenancy row for a view (no hashes, no ciphertext).
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function present(array $row): array
    {
        $row = $this->withTenantName($row);
        $row['address'] = $this->crypto->decrypt((string) $row['address_encrypted']);
        $row['invited_unregistered'] = $row['tenant_profile_id'] === null;
        unset($row['address_encrypted'], $row['invited_national_id_hash'], $row['invited_national_id_encrypted']);

        return $row;
    }

    /**
     * Shape history for the viewer: landlords see staff names; tenants see "You", "Landlord"
     * or "System" (minimum disclosure).
     *
     * @param list<array<string, mixed>> $history
     * @return list<array{from: ?string, to: string, reason: ?string, at: string, by: string}>
     */
    private function presentHistory(array $history, AuthUser $viewer, bool $forTenant): array
    {
        return array_map(static function (array $h) use ($viewer, $forTenant): array {
            $by = match (true) {
                $h['changed_by'] === null => 'System (scheduled job)',
                $h['changed_by'] === $viewer->id => 'You',
                $h['changed_by_role'] === 'tenant' => 'Tenant',
                $forTenant => 'Landlord',
                default => (string) $h['changed_by_name'],
            };

            return [
                'from' => $h['from_status'] !== null ? (string) $h['from_status'] : null,
                'to' => (string) $h['to_status'],
                'reason' => $h['reason'] !== null ? (string) $h['reason'] : null,
                'at' => (string) $h['created_at'],
                'by' => $by,
            ];
        }, $history);
    }

    private static function statusLabel(string $status): string
    {
        return str_replace('_', ' ', $status);
    }
}
