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
use App\Repositories\HouseholdMemberPorRepository;
use App\Repositories\HouseholdPorRepository;
use App\Repositories\HouseholdRepository;
use App\Repositories\TenantProfileRepository;
use App\Services\Guards\HouseholdGuard;

/**
 * Households for the head of household and for members with an account
 * (new-upgrade/IMPLEMENTATION-PLAN.md; TC36–TC40, TC44).
 *
 *  pending_verification ──► active ──► suspended ──► (moved to a new tenancy) pending_verification
 *          │                   │            │
 *          └───────────────────┴────────────┴──► dissolved (final)
 *
 * Rules enforced here (plan §3):
 * - TC36: only an identity-checked tenant (trust tier above pending) with a CURRENT tenancy
 *   (active or disputed, started) creates a household, and only in that tenancy (A3, A5).
 * - TC37 / rule 1: one active household per identity, the head included: an application check,
 *   then the household_active_identities primary key. The refusal (DUPLICATE_ACTIVE_TENANCY) never
 *   says which household or who: every well-formed attempt gets the same answer, each attempt
 *   counts against the household_member rate limit, and each refusal is audited
 *   (household.member.duplicate_attempt, the identity only as a keyed digest) for the administrator.
 * - TC38: delisting keeps the membership row (delisted or transferred) and frees the identity.
 * - TC39: at most one active spouse, counted under the household row lock.
 * - TC40: the head cannot be delisted; the household is dissolved by its head only once every
 *   other member has been delisted (the head's own membership then ends too).
 * - Members added while the household is pending or active are active at once; the administrator
 *   sees additions made after verification in the households queue (A10).
 * - Free-text reasons are stored encrypted in their own column; the audit context gets only
 *   reason_length and reason_digest (A9). Names never enter an audit entry.
 */
final class HouseholdService
{
    public const PAGE = '/tenant/household';

    /** Birth certificate (entry) number after normalisation: 5–15 letters and digits. */
    private const BIRTH_CERTIFICATE_PATTERN = '/^[A-Z0-9]{5,15}$/';

    public const DUPLICATE_MESSAGE = 'This person is already registered as an active member of a household. They must be '
        . 'delisted from that household before they can join yours. (DUPLICATE_ACTIVE_TENANCY)';

    public function __construct(
        private readonly HouseholdRepository $households,
        private readonly HouseholdPorRepository $proofs,
        private readonly TenantProfileRepository $profiles,
        private readonly HouseholdGuard $guard,
        private readonly HouseholdPresenter $presenter,
        private readonly Audit $audit,
        private readonly Database $db,
        private readonly Crypto $crypto,
        private readonly Hasher $hasher,
        private readonly RateLimiter $limiter,
        private readonly RequestContext $context,
        private readonly HouseholdMemberPorRepository $memberProofs,
        private readonly HouseholdMemberPorService $memberProofList,
    ) {
    }

    /**
     * Everything /tenant/household shows, by who is looking:
     *   head    the household, its active members, former members, proofs and what can be done now
     *   member  the limited view: the household reference, the head's name and one's own membership
     *   none    whether the tenant can create a household, and in which current tenancy
     *
     * @return array<string, mixed>
     */
    public function page(AuthUser $tenant): array
    {
        $profile = $this->profiles->findByUserId($tenant->id);
        if ($profile === null) {
            return ['mode' => 'no_profile'];
        }
        $profileId = (string) $profile['id'];

        $household = $this->households->findOpenForHead($profileId);
        if ($household !== null) {
            $this->guard->authorize($tenant, 'view', $household);

            return $this->db->transaction(function () use ($household, $profileId): array {
                $id = (string) $household['id'];
                $detailed = $this->households->findDetailed($id) ?? throw HttpException::notFound();
                $members = $this->households->members($id);
                $active = array_values(array_filter($members, static fn (array $m): bool => $m['status'] === 'active'));
                $former = array_values(array_filter($members, static fn (array $m): bool => $m['status'] !== 'active'));
                $proofs = array_map(
                    static fn (array $p): array => HouseholdPresenter::proof($p, (string) $household['status']),
                    $this->proofs->forHousehold($id),
                );
                $this->audit->record('household.view', 'household', $id, context: ['as' => 'head', 'members' => count($active)]);

                return [
                    'mode' => 'head',
                    'household' => $this->presenter->household($detailed),
                    'members' => $this->presenter->members($active, true),
                    'former' => $this->presenter->members($former),
                    'proofs' => $proofs,
                    // Individual proofs of residence (HouseholdMemberPorService), one per member, newest first.
                    'member_proofs' => $this->memberProofList->listForHousehold($id),
                    'spouse_taken' => in_array('spouse', array_column($active, 'relationship'), true),
                    'relink_options' => $household['status'] === 'suspended'
                        ? $this->presenter->tenancies($this->households->currentTenancies($profileId))
                        : [],
                ];
            });
        }

        $membership = $this->households->activeMembershipOfProfile($profileId);
        if ($membership !== null) {
            $this->guard->authorize($tenant, 'view_membership', ['member_profile_user_id' => $profile['user_id']]);

            return $this->db->transaction(function () use ($membership): array {
                $this->audit->record('household.membership.view', 'household_member', (string) $membership['id']);

                return [
                    'mode' => 'member',
                    // The member's own individual proofs of residence (they may generate their own).
                    'own_proofs' => $this->memberProofList->listForMember((string) $membership['id']),
                    'membership' => [
                        'id' => (string) $membership['id'],
                        'household_id' => (string) $membership['household_id'],
                        'household_reference' => (string) $membership['household_reference'],
                        'household_status' => (string) $membership['household_status'],
                        'head_name' => $this->crypto->decrypt((string) $membership['head_name_encrypted']),
                        'relationship_label' => HouseholdPresenter::relationshipLabel(
                            (string) $membership['relationship'],
                            $membership['dependent_role'] ?? null,
                        ),
                        'registered_at' => (string) $membership['registered_at'],
                        'city' => (string) $membership['city'],
                        'verified_at' => $membership['verified_at'] ?? null,
                    ],
                ];
            });
        }

        return [
            'mode' => 'none',
            'identity_pending' => $profile['trust_tier'] === 'pending',
            'tenancies' => $this->presenter->tenancies($this->households->currentTenancies($profileId)),
        ];
    }

    /**
     * Create a household in one of the tenant's current tenancies, with the tenant as its head
     * (TC36). Audited as household.create (a refusal because the tenant is already active in
     * another household is audited as failed and committed).
     *
     * @return array{id: string, reference: string}
     * @throws ValidationException
     */
    public function create(AuthUser $tenant, string $tenancyId): array
    {
        $profile = $this->profiles->findByUserId($tenant->id) ?? throw HttpException::notFound('No identity profile is linked to this account.');
        $this->guard->authorize($tenant, 'create', $profile);
        if ($profile['trust_tier'] === 'pending') {
            throw ValidationException::withMessage(
                'tenancy_id',
                'An administrator must check your identity before you can register a household.',
                self::PAGE,
            );
        }
        [$kind, $hash, $numberEncrypted] = $this->profileIdentity($profile);
        $profileId = (string) $profile['id'];

        $outcome = $this->db->transaction(function () use ($tenant, $profile, $profileId, $tenancyId, $kind, $hash, $numberEncrypted): array {
            if (!Uuid::isValid($tenancyId) || !$this->households->lockCurrentTenancyOf($tenancyId, $profileId)) {
                throw ValidationException::withMessage('tenancy_id', 'Choose a tenancy you live in now.', self::PAGE);
            }
            if ($this->households->findOpenForHead($profileId) !== null) {
                throw ValidationException::withMessage('tenancy_id', 'You already head a household.', self::PAGE);
            }
            if ($this->households->identityIsActive($hash)) {
                $this->audit->record('household.create', 'tenant_profile', $profileId, Audit::OUTCOME_FAILED, context: [
                    'reason' => 'identity_active_elsewhere',
                    'tenancy_id' => $tenancyId,
                ]);

                return ['error' => 'You are registered as a member of another household. Ask its head of household to delist you '
                    . 'before you register your own. (DUPLICATE_ACTIVE_TENANCY)'];
            }
            $id = Uuid::v4();
            $reference = $this->newReference();
            $this->households->insert([
                'id' => $id,
                'reference' => $reference,
                'head_tenant_profile_id' => $profileId,
                'tenancy_id' => $tenancyId,
                'status' => 'pending_verification',
                'created_by' => $tenant->id,
            ]);
            $memberId = Uuid::v4();
            $this->households->insertMember([
                'id' => $memberId,
                'household_id' => $id,
                'person_type' => 'tenant_profile',
                'tenant_profile_id' => $profileId,
                'relationship' => 'head_of_household',
                'full_name_encrypted' => (string) $profile['full_name_encrypted'],
                'identity_kind' => $kind,
                'identity_number_encrypted' => $numberEncrypted,
                'identity_hash' => $hash,
                'status' => 'active',
                'registered_by' => $tenant->id,
            ]);
            if (!$this->households->reserveIdentity($hash, $id, $memberId)) {
                throw ValidationException::withMessage(
                    'tenancy_id',
                    'You are registered as a member of another household. (DUPLICATE_ACTIVE_TENANCY)',
                    self::PAGE
                );
            }
            $this->audit->record('household.create', 'household', $id, context: ['tenancy_id' => $tenancyId, 'head_member_id' => $memberId]);

            return ['id' => $id, 'reference' => $reference];
        });
        if (isset($outcome['error'])) {
            throw ValidationException::withMessage('tenancy_id', (string) $outcome['error'], self::PAGE);
        }

        return $outcome;
    }

    /**
     * Register a person in the household (head only). $data: id_type, identity_number, full_name,
     * date_of_birth (optional, Y-m-d), relationship, dependent_role (dependants only).
     *
     * @param array<string, mixed> $data
     * @return array{member_id: string, name: string}
     * @throws ValidationException SPOUSE_ALREADY_REGISTERED, DUPLICATE_ACTIVE_TENANCY, HOUSEHOLD_NOT_ACTIVE, ...
     */
    public function addMember(AuthUser $head, string $householdId, array $data): array
    {
        $household = $this->findHousehold($householdId);
        $this->guard->authorize($head, 'manage', $household);
        $clean = $this->validMember($data);
        $this->assertNotThrottled($head);
        // Counted before the work, so a refused attempt (any refusal) still counts.
        if ($this->limiter->hitFailure('household_member', $this->context->ip(), $head->id)) {
            $this->audit
                ->record('household.member.lockout', 'household', $householdId, Audit::OUTCOME_DENIED, context: ['bucket' => 'household_member']);
        }
        $hash = $this->hasher->lookup($clean['number'], $clean['kind']);
        $digest = $this->hasher->digest(['identity_hash' => $hash]);

        $outcome = $this->db->transaction(function () use ($head, $householdId, $clean, $hash, $digest): array {
            $locked = $this->households->findForUpdate($householdId) ?? throw HttpException::notFound();
            if (!in_array($locked['status'], ['pending_verification', 'active'], true)) {
                throw ValidationException::withMessage('identity_number', 'Members can be added only while the household is pending '
                    . 'verification or active. (HOUSEHOLD_NOT_ACTIVE)', self::PAGE);
            }
            if ($clean['relationship'] === 'spouse' && $this->households->countActive($householdId, 'spouse') > 0) {
                throw ValidationException::withMessage('relationship', 'This household already has a registered spouse. '
                    . '(SPOUSE_ALREADY_REGISTERED)', self::PAGE);
            }
            if ($this->households->identityIsActive($hash)) {
                $here = $this->households->activeHouseholdIdOf($hash) === $householdId;
                $this->audit->record(
                    'household.member.duplicate_attempt',
                    'household',
                    $householdId,
                    Audit::OUTCOME_FAILED,
                    queryDigest: $digest,
                    context: ['id_type' => $clean['kind'], 'relationship' => $clean['relationship']],
                );

                return ['error' => $here ? 'This person is already a member of your household.' : self::DUPLICATE_MESSAGE];
            }

            $personId = $this->personFor($head, $clean, $hash);
            $memberId = Uuid::v4();
            $this->households->insertMember([
                'id' => $memberId,
                'household_id' => $householdId,
                'person_type' => 'household_person',
                'household_person_id' => $personId,
                'relationship' => $clean['relationship'],
                'dependent_role' => $clean['dependent_role'],
                'full_name_encrypted' => $this->crypto->encrypt($clean['name']),
                'date_of_birth_encrypted' => $clean['dob'] !== null ? $this->crypto->encrypt($clean['dob']) : null,
                'identity_kind' => $clean['kind'],
                'identity_number_encrypted' => $this->crypto->encrypt($clean['number']),
                'identity_hash' => $hash,
                'status' => 'active',
                'registered_by' => $head->id,
            ]);
            if (!$this->households->reserveIdentity($hash, $householdId, $memberId)) {
                // Lost a race with another registration of the same identity: nothing is kept.
                throw ValidationException::withMessage('identity_number', self::DUPLICATE_MESSAGE, self::PAGE);
            }
            $this->audit->record('household.member.add', 'household', $householdId, queryDigest: $digest, context: [
                'member_id' => $memberId,
                'relationship' => $clean['relationship'],
                'id_type' => $clean['kind'],
                'after_verification' => $locked['status'] === 'active',
            ]);

            return ['member_id' => $memberId, 'name' => $clean['name']];
        });
        if (isset($outcome['error'])) {
            throw ValidationException::withMessage('identity_number', (string) $outcome['error'], self::PAGE);
        }

        return $outcome;
    }

    /**
     * Delist a member (head only): the membership ends as delisted or transferred, the reason
     * is kept encrypted, and the identity is free to join another household (TC38). The head
     * cannot be delisted (TC40). Audited as household.member.delist.
     *
     * @throws ValidationException CANNOT_DELIST_HOH, MEMBER_NOT_FOUND_IN_HOUSEHOLD
     */
    public function delist(AuthUser $head, string $householdId, string $memberId, string $reason, string $outcome): void
    {
        $household = $this->findHousehold($householdId);
        $this->guard->authorize($head, 'manage', $household);
        if (!in_array($outcome, ['delisted', 'transferred'], true)) {
            throw ValidationException::withMessage('outcome', 'Choose why the member is leaving.', self::PAGE);
        }

        $this->db->transaction(function () use ($head, $householdId, $memberId, $reason, $outcome): void {
            $this->households->findForUpdate($householdId) ?? throw HttpException::notFound();
            $this->endMembership($head, $householdId, $memberId, $reason, $outcome, 'head', self::PAGE);
        });
    }

    /**
     * Dissolve the household (head only), once every other member has been delisted (TC40).
     * The head's membership ends, the identity is freed, proofs are archived.
     */
    public function dissolve(AuthUser $head, string $householdId): void
    {
        $household = $this->findHousehold($householdId);
        $this->guard->authorize($head, 'manage', $household);

        $this->db->transaction(function () use ($head, $householdId): void {
            $locked = $this->households->findForUpdate($householdId) ?? throw HttpException::notFound();
            if ($locked['status'] === 'dissolved') {
                throw ValidationException::withMessage('household', 'This household is already dissolved.', self::PAGE);
            }
            $active = $this->households->members($householdId, 'active');
            if (count($active) > 1) {
                throw ValidationException::withMessage('household', 'Delist every other member before you dissolve the household. '
                    . '(CANNOT_DELIST_HOH)', self::PAGE);
            }
            foreach ($active as $member) {
                $this->households->endMember((string) $member['id'], 'delisted', $head->id, 'head', null);
                $this->households->releaseIdentity((string) $member['id']);
            }
            $this->households->update($householdId, [
                'status' => 'dissolved',
                'dissolved_at' => $this->db->now(),
                'dissolved_by' => $head->id,
            ]);
            $archived = $this->proofs->archiveForHousehold($householdId);
            $revoked = $this->memberProofs->revokeForHousehold($householdId, 'household_dissolved');
            $this->audit->record('household.dissolve', 'household', $householdId, context: [
                'from' => $locked['status'],
                'proofs_archived' => $archived,
                'member_proofs_revoked' => $revoked,
            ]);
        });
    }

    /**
     * Move a suspended household to another current tenancy of its head (the family moved). It
     * waits for verification again, since the address changed. Audited as household.relink.
     */
    public function relink(AuthUser $head, string $householdId, string $tenancyId): void
    {
        $household = $this->findHousehold($householdId);
        $this->guard->authorize($head, 'manage', $household);

        $this->db->transaction(function () use ($householdId, $tenancyId, $household): void {
            $headProfileId = (string) $household['head_tenant_profile_id'];
            if (!Uuid::isValid($tenancyId) || !$this->households->lockCurrentTenancyOf($tenancyId, $headProfileId)) {
                throw ValidationException::withMessage('tenancy_id', 'Choose a tenancy you live in now.', self::PAGE);
            }
            $locked = $this->households->findForUpdate($householdId) ?? throw HttpException::notFound();
            if ($locked['status'] !== 'suspended') {
                throw ValidationException::withMessage('tenancy_id', 'Only a suspended household can move to another tenancy.', self::PAGE);
            }
            $this->households->update($householdId, [
                'tenancy_id' => $tenancyId,
                'status' => 'pending_verification',
                'verified_by' => null,
                'verified_at' => null,
                'suspended_at' => null,
                'suspension_reason' => null,
            ]);
            $this->audit->record('household.relink', 'household', $householdId, context: [
                'from_tenancy_id' => $locked['tenancy_id'],
                'tenancy_id' => $tenancyId,
            ]);
        });
    }

    /**
     * CONTRACT (HouseholdAdminService::mandateDelist and delist(), inside the caller's transaction
     * with the household locked): end one active, non-head membership of the household.
     */
    public function endMembership(
        AuthUser $actor,
        string $householdId,
        string $memberId,
        string $reason,
        string $outcome,
        string $role,
        string $back
    ): void {
        $member = Uuid::isValid($memberId) ? $this->households->findMemberForUpdate($memberId) : null;
        if ($member === null || $member['household_id'] !== $householdId || $member['status'] !== 'active') {
            throw ValidationException::withMessage('member', 'This person is not an active member of this household. '
                . '(MEMBER_NOT_FOUND_IN_HOUSEHOLD)', $back);
        }
        if ($member['relationship'] === 'head_of_household') {
            throw ValidationException::withMessage('member', 'The head of household cannot be delisted. Dissolve the household '
                . 'instead, once every other member has left. (CANNOT_DELIST_HOH)', $back);
        }
        $reason = trim($reason);
        $this->households->endMember($memberId, $outcome, $actor->id, $role, $this->crypto->encrypt($reason));
        $this->households->releaseIdentity($memberId);
        // The member's individual proofs of residence stop being valid with the membership (they read "revoked").
        $revoked = $this->memberProofs->revokeForMember($memberId, 'member_' . $outcome);
        $this->audit->record(
            $role === 'admin' ? 'household.member.mandate_delist' : 'household.member.delist',
            'household',
            $householdId,
            context: [
                'member_id' => $memberId,
                'outcome' => $outcome,
                'by' => $role,
                'reason_length' => mb_strlen($reason),
                'reason_digest' => $this->hasher->digest(['reason' => $reason]),
                'member_proofs_revoked' => $revoked,
            ],
        );
    }

    /**
     * Whether an identity number is well formed for its document type (after normalisation).
     */
    public static function isValidIdentityNumber(string $kind, string $number): bool
    {
        return match ($kind) {
            'national_id' => TenantProfileService::isValidNationalId($number),
            'passport' => TenantProfileService::isValidPassport($number),
            'birth_certificate' => preg_match(self::BIRTH_CERTIFICATE_PATTERN, Hasher::normalise($number, Hasher::KIND_BIRTH_CERTIFICATE)) === 1,
            default => false,
        };
    }

    /**
     * The Hasher kind of an identity document type.
     */
    public static function hashKind(string $idType): string
    {
        return match ($idType) {
            'passport' => Hasher::KIND_PASSPORT,
            'birth_certificate' => Hasher::KIND_BIRTH_CERTIFICATE,
            default => Hasher::KIND_NATIONAL_ID,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function findHousehold(string $householdId): array
    {
        return (Uuid::isValid($householdId) ? $this->households->find($householdId) : null)
            ?? throw HttpException::notFound('Household not found.');
    }

    /**
     * The identity a head holds the household with: the national ID when the profile has one,
     * otherwise the passport, as [kind, lookup hash, encrypted number].
     *
     * @param array<string, mixed> $profile
     * @return array{0: string, 1: string, 2: string}
     */
    private function profileIdentity(array $profile): array
    {
        foreach (
            [['national_id', 'national_id_hash', 'national_id_encrypted'], ['passport', 'passport_hash', 'passport_encrypted']] as [$kind,
            $hash, $source]
        ) {
            if (($profile[$hash] ?? null) !== null && ($profile[$source] ?? null) !== null) {
                return [$kind, (string) $profile[$hash], (string) $profile[$source]];
            }
        }
        throw ValidationException::withMessage(
            'tenancy_id',
            'Your identity record is incomplete. Ask an administrator to check it again.',
            self::PAGE
        );
    }

    /**
     * Check and normalise a member registration.
     *
     * @param array<string, mixed> $data
     * @return array{kind: string, number: string, name: string, dob: string|null, relationship: string, dependent_role: string|null}
     */
    private function validMember(array $data): array
    {
        $kind = (string) ($data['id_type'] ?? '');
        $relationship = (string) ($data['relationship'] ?? '');
        $number = trim((string) ($data['identity_number'] ?? ''));
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) ($data['full_name'] ?? '')));
        $role = trim((string) ($data['dependent_role'] ?? ''));
        $dob = ($data['date_of_birth'] ?? null) !== null && $data['date_of_birth'] !== '' ? (string) $data['date_of_birth'] : null;
        $errors = [];
        if (!isset(HouseholdPresenter::ID_TYPES[$kind])) {
            $errors['id_type'] = ['Choose the identity document. (INVALID_NATIONAL_ID)'];
        } elseif (!self::isValidIdentityNumber($kind, $number)) {
            $errors['identity_number'] = [match ($kind) {
                'national_id' => 'Enter a national ID in the format 63-123456 A 42. (INVALID_NATIONAL_ID)',
                'passport' => 'Enter a passport number of 6 to 12 letters and digits. (INVALID_NATIONAL_ID)',
                default => 'Enter a birth certificate number of 5 to 15 letters and digits. (INVALID_NATIONAL_ID)',
            }];
        }
        if (!isset(HouseholdPresenter::RELATIONSHIPS[$relationship])) {
            $errors['relationship'] = ['Choose a relationship: spouse, child, extended family or dependent. (INVALID_RELATIONSHIP)'];
        }
        if (mb_strlen($name) < 3 || mb_strlen($name) > 150) {
            $errors['full_name'] = ['Enter the full name as it appears on the identity document.'];
        }
        if ($relationship === 'dependent' && (mb_strlen($role) < 2 || mb_strlen($role) > 60)) {
            $errors['dependent_role'] = ['Say what the dependant does in the household, for example maid or caregiver.'];
        }
        if ($dob !== null && ($dob > date('Y-m-d') || $dob < '1900-01-01')) {
            $errors['date_of_birth'] = ['Enter a date of birth in the past.'];
        }
        if ($errors !== []) {
            throw new ValidationException($errors, self::PAGE);
        }

        return [
            'kind' => $kind,
            'number' => Hasher::normalise($number, self::hashKind($kind)),
            'name' => $name,
            'dob' => $dob,
            'relationship' => $relationship,
            'dependent_role' => $relationship === 'dependent' ? $role : null,
        ];
    }

    /**
     * The household_persons row for an identity (created, or refreshed with the latest name),
     * linked to a tenant account whose identity was checked with the same number. The link is
     * never shown to the head: the head only ever sees the name they typed.
     *
     * @param array{kind: string, number: string, name: string, dob: string|null} $clean
     */
    private function personFor(AuthUser $head, array $clean, string $hash): string
    {
        $holder = $clean['kind'] === 'birth_certificate' ? null : $this->profiles->findHolderOfIdentity($clean['kind'], $hash);
        $linkedProfile = $holder !== null && $holder['trust_tier'] !== 'pending' && $holder['account_status'] === 'active'
            ? (string) $holder['id'] : null;
        $person = $this->households->findPersonByHash($hash);
        if ($person !== null) {
            $changes = ['full_name_encrypted' => $this->crypto->encrypt($clean['name'])];
            if ($clean['dob'] !== null) {
                $changes['date_of_birth_encrypted'] = $this->crypto->encrypt($clean['dob']);
            }
            if ($person['tenant_profile_id'] === null && $linkedProfile !== null) {
                $changes['tenant_profile_id'] = $linkedProfile;
            }
            $this->households->updatePerson((string) $person['id'], $changes);

            return (string) $person['id'];
        }
        $id = Uuid::v4();
        $this->households->insertPerson([
            'id' => $id,
            'full_name_encrypted' => $this->crypto->encrypt($clean['name']),
            'date_of_birth_encrypted' => $clean['dob'] !== null ? $this->crypto->encrypt($clean['dob']) : null,
            'id_type' => $clean['kind'],
            'id_number_encrypted' => $this->crypto->encrypt($clean['number']),
            'id_hash' => $hash,
            'tenant_profile_id' => $linkedProfile,
            'created_by' => $head->id,
        ]);

        return $id;
    }

    /**
     * Refuse (429) once this head (from this IP) or this IP has used up its registration attempts.
     */
    private function assertNotThrottled(AuthUser $head): void
    {
        $ip = $this->context->ip();
        foreach (['household_member' => $this->limiter->key($ip, $head->id), 'household_member_ip' => $this->limiter->key($ip)] as $bucket => $key) {
            if ($this->limiter->tooManyAttempts($bucket, $key)) {
                $retry = $this->limiter->retryAfter($bucket, $key);
                throw new HttpException(
                    429,
                    'Too many member registrations. Please wait ' . (int) ceil($retry / 60) . ' minute(s) and try again.',
                    ['Retry-After' => (string) $retry, 'X-Throttle-Bucket' => $bucket],
                );
            }
        }
    }

    private function newReference(): string
    {
        do {
            $reference = Reference::make('HH');
        } while ($this->households->referenceExists($reference));

        return $reference;
    }
}
