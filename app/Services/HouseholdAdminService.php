<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AuthUser;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Hasher;
use App\Core\HttpException;
use App\Core\Uuid;
use App\Core\ValidationException;
use App\Repositories\HouseholdPorRepository;
use App\Repositories\HouseholdRepository;
use App\Services\Guards\HouseholdGuard;

/**
 * The platform administrator as household verification and registry officer (plan §1 A6, §3 rule 6):
 * the queue of households waiting for verification, verification, mandated delisting, search
 * by identity number or household reference, and a person's full household history.
 *
 * - Verification checks, under the household lock, that the head's identity is checked and the
 *   tenancy is still the head's current tenancy; then pending_verification → active.
 * - A mandated delisting needs a written reason (kept encrypted; the audit gets its length and
 *   digest) and never removes the head.
 * - A search by identity number goes by its lookup hash only and is audited like other identity
 *   lookups (household.search: the query as a keyed digest, outcome success or no_match).
 *   Identity numbers stay masked on every screen.
 */
final class HouseholdAdminService
{
    public const QUEUE = '/admin/households';

    public const PER_PAGE = 20;

    public function __construct(
        private readonly HouseholdRepository $households,
        private readonly HouseholdPorRepository $proofs,
        private readonly HouseholdService $service,
        private readonly HouseholdGuard $guard,
        private readonly HouseholdPresenter $presenter,
        private readonly Audit $audit,
        private readonly Database $db,
        private readonly Crypto $crypto,
        private readonly Hasher $hasher,
        private readonly HouseholdPanelService $panel,
        private readonly HouseholdMemberPorService $memberProofs,
    ) {
    }

    /**
     * Households waiting for verification (oldest first), the status counts, recently changed
     * households and the members added to verified households since their verification.
     *
     * @return array<string, mixed>
     */
    public function queue(AuthUser $admin, int $page): array
    {
        $this->guard->authorize($admin, 'list', []);

        return $this->db->transaction(function () use ($page): array {
            $counts = $this->households->countByStatus();
            $pending = array_map(fn (array $h): array => [
                'id' => (string) $h['id'],
                'reference' => (string) $h['reference'],
                'head_name' => $this->crypto->decrypt((string) $h['head_name_encrypted']),
                'head_tvms_reference' => (string) $h['head_tvms_reference'],
                'tenancy_reference' => (string) $h['tenancy_reference'],
                'city' => (string) $h['city'],
                'active_members' => (int) $h['active_members'],
                'created_at' => (string) $h['created_at'],
            ], $this->households->pendingQueue(self::PER_PAGE, (max(1, $page) - 1) * self::PER_PAGE));
            $recent = array_map(fn (array $h): array => [
                'id' => (string) $h['id'],
                'reference' => (string) $h['reference'],
                'status' => (string) $h['status'],
                'head_name' => $this->crypto->decrypt((string) $h['head_name_encrypted']),
                'tenancy_reference' => (string) $h['tenancy_reference'],
                'city' => (string) $h['city'],
                'active_members' => (int) $h['active_members'],
                'updated_at' => (string) $h['updated_at'],
            ], $this->households->recent(8));
            $this->audit->record('household.queue.view', context: ['pending' => $counts['pending_verification']]);

            return [
                'pending' => $pending,
                'counts' => $counts,
                'recent' => $recent,
                'additions' => $this->households->additionsAfterVerification(8),
                'attempts' => $this->households->recentDuplicateAttemptCount(30),
                'page' => max(1, $page),
                'perPage' => self::PER_PAGE,
            ];
        });
    }

    /**
     * One household in full for the administrator: head, tenancy, every membership (masked
     * identity numbers), proofs and refused duplicate registrations. Audited as household.view.
     *
     * @return array<string, mixed>
     */
    public function show(AuthUser $admin, string $householdId): array
    {
        $household = (Uuid::isValid($householdId) ? $this->households
            ->find($householdId) : null) ?? throw HttpException::notFound('Household not found.');
        $this->guard->authorize($admin, 'view', $household);

        return $this->db->transaction(function () use ($admin, $householdId, $household): array {
            $detailed = $this->households->findDetailed($householdId) ?? throw HttpException::notFound();
            $members = $this->households->members($householdId);
            $presented = [];
            foreach ($members as $member) {
                $row = $this->presenter->member($member, true);
                $row['reason'] = $member['delisting_reason_encrypted'] !== null
                    ? $this->crypto->decrypt((string) $member['delisting_reason_encrypted']) : null;
                $presented[] = $row;
            }
            $this->audit->record('household.view', 'household', $householdId, context: ['as' => 'admin', 'members' => count($members)]);

            return [
                'household' => $this->presenter->household($detailed),
                'tenancy_current' => $this->households
                    ->tenancyIsCurrent((string) $household['tenancy_id'], (string) $household['head_tenant_profile_id']),
                'members' => array_values(array_filter($presented, static fn (array $m): bool => $m['status'] === 'active')),
                'former' => array_values(array_filter($presented, static fn (array $m): bool => $m['status'] !== 'active')),
                'proofs' => array_map(
                    static fn (array $p): array => HouseholdPresenter::proof($p, (string) $household['status']),
                    $this->proofs->forHousehold($householdId),
                ),
                'attempts' => $this->households->duplicateAttempts($householdId, null),
                // Individual proofs of residence, one per member (HouseholdMemberPorService).
                'member_proofs' => $this->memberProofs->listForHousehold($householdId),
                // The shared household panel (members with ages and masked numbers, former members with reasons).
                'panel' => $this->panel->forAdminHousehold($admin, $householdId),
            ];
        });
    }

    /**
     * Verify a household: pending_verification → active. Audited as household.verify.
     *
     * @throws ValidationException when it is not pending, the head's identity is not checked or the tenancy is not current
     */
    public function verify(AuthUser $admin, string $householdId): void
    {
        $household = (Uuid::isValid($householdId) ? $this->households
            ->find($householdId) : null) ?? throw HttpException::notFound('Household not found.');
        $this->guard->authorize($admin, 'verify', $household);
        $back = self::QUEUE . '/' . $householdId;

        $this->db->transaction(function () use ($admin, $householdId, $back): void {
            $locked = $this->households->findForUpdate($householdId) ?? throw HttpException::notFound();
            if ($locked['status'] !== 'pending_verification') {
                throw ValidationException::withMessage('household', 'Only a household waiting for verification can be verified.', $back);
            }
            $detailed = $this->households->findDetailed($householdId) ?? throw HttpException::notFound();
            if ($detailed['head_trust_tier'] === 'pending') {
                throw ValidationException::withMessage('household', 'The head of household\'s identity has not been checked yet.', $back);
            }
            if (!$this->households->tenancyIsCurrent((string) $locked['tenancy_id'], (string) $locked['head_tenant_profile_id'])) {
                throw ValidationException::withMessage('household', 'The household\'s tenancy is no longer the head\'s current tenancy.', $back);
            }
            $this->households->update($householdId, ['status' => 'active', 'verified_by' => $admin->id, 'verified_at' => $this->db->now()]);
            $this->audit->record('household.verify', 'household', $householdId, context: [
                'tenancy_id' => $locked['tenancy_id'],
                'members' => $this->households->countActive($householdId),
            ]);
        });
    }

    /**
     * Mandate a member's delisting (an irregular membership). Audited as household.member.mandate_delist.
     */
    public function mandateDelist(AuthUser $admin, string $householdId, string $memberId, string $reason): void
    {
        $household = (Uuid::isValid($householdId) ? $this->households
            ->find($householdId) : null) ?? throw HttpException::notFound('Household not found.');
        $this->guard->authorize($admin, 'mandate_delist', $household);
        $back = self::QUEUE . '/' . $householdId;

        $this->db->transaction(function () use ($admin, $householdId, $memberId, $reason, $back): void {
            $locked = $this->households->findForUpdate($householdId) ?? throw HttpException::notFound();
            if ($locked['status'] === 'dissolved') {
                throw ValidationException::withMessage('member', 'This household is dissolved.', $back);
            }
            $this->service->endMembership($admin, $householdId, $memberId, $reason, 'delisted', 'admin', $back);
        });
    }

    /**
     * A person's household history by identity number: every membership (current first),
     * where, when, who delisted it and why; plus refused registrations of the same identity.
     * Audited as household.search (query as a keyed digest).
     *
     * @return array{found: bool, id_type: string, id_masked: string, current: array<string, mixed>|null,
     *     history: list<array<string, mixed>>, attempts: list<array<string, mixed>>}
     */
    public function searchIdentity(AuthUser $admin, string $idType, string $number): array
    {
        $this->guard->authorize($admin, 'search', []);
        if (!isset(HouseholdPresenter::ID_TYPES[$idType]) || !HouseholdService::isValidIdentityNumber($idType, $number)) {
            throw ValidationException::withMessage('query', 'Enter a well-formed identity number for the document type you chose.', self::QUEUE);
        }
        $hash = $this->hasher->lookup($number, HouseholdService::hashKind($idType));
        $digest = $this->hasher->digest(['identity_hash' => $hash]);

        return $this->db->transaction(function () use ($idType, $number, $hash, $digest): array {
            $history = [];
            foreach ($this->households->historyByIdentity($hash) as $row) {
                $history[] = [
                    'household_id' => (string) $row['household_id'],
                    'household_reference' => (string) $row['household_reference'],
                    'household_status' => (string) $row['household_status'],
                    'name' => $this->crypto->decrypt((string) $row['full_name_encrypted']),
                    'head_name' => $this->crypto->decrypt((string) $row['head_name_encrypted']),
                    'relationship_label' => HouseholdPresenter::relationshipLabel((string) $row['relationship'], $row['dependent_role'] ?? null),
                    'status' => (string) $row['status'],
                    'registered_at' => (string) $row['registered_at'],
                    'delisted_at' => $row['delisted_at'] ?? null,
                    'delisted_by_role' => $row['delisted_by_role'] ?? null,
                    'delisted_by_name' => $row['delisted_by_name'] ?? null,
                    'reason' => $row['delisting_reason_encrypted'] !== null ? $this->crypto
                        ->decrypt((string) $row['delisting_reason_encrypted']) : null,
                    'tenancy_reference' => (string) $row['tenancy_reference'],
                    'city' => (string) $row['city'],
                ];
            }
            $current = null;
            foreach ($history as $row) {
                if ($row['status'] === 'active') {
                    $current = $row;
                    break;
                }
            }
            $attempts = $this->households->duplicateAttempts(null, $digest);
            $this->audit->record(
                'household.search',
                outcome: $history === [] ? Audit::OUTCOME_NO_MATCH : Audit::OUTCOME_SUCCESS,
                queryDigest: $digest,
                context: ['by' => 'identity', 'id_type' => $idType, 'memberships' => count($history)],
            );

            return [
                'found' => $history !== [],
                'id_type' => $idType,
                'id_masked' => TenantProfileService::mask($number),
                'current' => $current,
                'history' => $history,
                'attempts' => $attempts,
            ];
        });
    }

    /**
     * Find a household by its reference (HH-XXXX-XXXX). Audited as household.search.
     */
    public function findByReference(AuthUser $admin, string $reference): ?string
    {
        $this->guard->authorize($admin, 'search', []);

        return $this->db->transaction(function () use ($reference): ?string {
            $household = $this->households->findByReference($reference);
            $this->audit->record(
                'household.search',
                $household === null ? null : 'household',
                $household === null ? null : (string) $household['id'],
                $household === null ? Audit::OUTCOME_NO_MATCH : Audit::OUTCOME_SUCCESS,
                queryDigest: $this->hasher->digest(['reference' => strtoupper(trim($reference))]),
                context: ['by' => 'reference'],
            );

            return $household === null ? null : (string) $household['id'];
        });
    }
}
