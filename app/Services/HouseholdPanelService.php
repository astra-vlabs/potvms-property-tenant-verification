<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AuthUser;
use App\Core\Crypto;
use App\Repositories\HouseholdPanelRepository;
use App\Services\Guards\HouseholdGuard;

/**
 * The household panel (app/Views/partials/household-panel.php; new-upgrade/LOOKUPS-NOTES.md "Household panel"): the
 * household a tenant belongs to now, shown on every stakeholder's view of that tenant or tenancy, at the detail that
 * role may see. It always answers, in one of five states:
 *
 *   none        no household (the tenant heads none and is an active member of none)
 *   pending     the household waits for an administrator's verification
 *   here        registered in the tenancy being viewed
 *   elsewhere   registered in another tenancy of the tenant (or of the household's head)
 *   registered  the person's household, on a page that is not about one tenancy (lookups, identity, ZRP case)
 *
 * Which household: the one the person heads in the tenancy being viewed (open first), else the open household they
 * head, else the open household they are an active member of, else the newest dissolved household they headed in
 * that tenancy (who lived there).
 *
 * Detail (HouseholdGuard panel_* abilities, checked here; the host page's own guard has already passed):
 *   full         head, platform administrator, or the landlord whose institution manages the household's tenancy:
 *                every member with name, relationship, age, identity document type and MASKED number, joined and
 *                left dates; former members in a fold. Delisting reasons: administrator only.
 *   member       a tenant who is a member but not the head: the household and their own membership (as /tenant/household)
 *   summary      any other landlord: reference, status, member count and city; no names, no address
 *   named        police in an approved case with the identity summary scope: as full, without delisting reasons
 *   unnamed      police without that scope: relationships, periods and counts; no names, ages or identity numbers
 *   composition  verifier (consented lookup) and landlord vetting a prospective tenant: size, relationships and age
 *                bands; never a name, a reference, an address, a date or an identity number
 *
 * Never a full identity number or a date of birth (ages only). Presentation only: no audit. Each host service adds
 * the returned household_id (never PII) to its own page's audit entry, in its own transaction.
 */
final class HouseholdPanelService
{
    public const DETAIL_FULL = 'full';
    public const DETAIL_MEMBER = 'member';
    public const DETAIL_SUMMARY = 'summary';
    public const DETAIL_NAMED = 'named';
    public const DETAIL_UNNAMED = 'unnamed';
    public const DETAIL_COMPOSITION = 'composition';

    public const AGE_BANDS = ['under_18' => 'Under 18', 'adult' => '18 to 59', 'senior' => '60 and over', 'unknown' => 'Age not recorded'];

    private const RELATIONSHIP_ORDER = ['head_of_household', 'spouse', 'child', 'extended_family', 'dependent'];

    public function __construct(
        private readonly HouseholdPanelRepository $panels,
        private readonly HouseholdGuard $guard,
        private readonly Crypto $crypto,
    ) {
    }

    /**
     * The landlord's tenancy page. $tenancy is a tenancies row (id, tenant_profile_id) the landlord may view.
     *
     * @param array<string, mixed> $tenancy
     * @return array<string, mixed>
     */
    public function forLandlordTenancy(AuthUser $landlord, array $tenancy): array
    {
        $profileId = $tenancy['tenant_profile_id'] ?? null;
        if (!is_string($profileId) || $profileId === '') {
            $this->guard->authorize($landlord, 'panel_summary', []);

            return $this->none('landlord', 'invited');
        }
        [$household] = $this->resolve($profileId, (string) $tenancy['id']);
        if ($household === null) {
            $this->guard->authorize($landlord, 'panel_summary', []);

            return $this->none('landlord');
        }
        if ($this->guard->can($landlord, 'panel_full', $household)) {
            return $this->panel($household, self::DETAIL_FULL, 'landlord', (string) $tenancy['id']);
        }
        $this->guard->authorize($landlord, 'panel_summary', $household);

        return $this->panel($household, self::DETAIL_SUMMARY, 'landlord', (string) $tenancy['id']);
    }

    /**
     * The tenant's own view (a tenancy page, the dashboard). $profileId is the signed-in tenant's own profile.
     *
     * @return array<string, mixed>
     */
    public function forTenant(AuthUser $tenant, string $profileId, ?string $tenancyId = null): array
    {
        [$household, $role] = $this->resolve($profileId, $tenancyId);
        if ($household === null) {
            return $this->none('tenant');
        }
        if ($role === 'head') {
            $this->guard->authorize($tenant, 'view', $household);

            return $this->panel($household, self::DETAIL_FULL, 'tenant', $tenancyId);
        }
        $this->guard->authorize($tenant, 'view_membership', ['member_profile_user_id' => $tenant->id]);

        return $this->panel($household, self::DETAIL_MEMBER, 'tenant', $tenancyId, (string) $household['membership_id']);
    }

    /**
     * The administrator's view of a person (identity review, person history): by profile, or for a person with no
     * account (a child) by the identity hashes of their memberships.
     *
     * @param list<string> $identityHashes
     * @return array<string, mixed>
     */
    public function forAdmin(AuthUser $admin, ?string $profileId, array $identityHashes = []): array
    {
        $this->guard->authorize($admin, 'search', []);
        $household = null;
        if ($profileId !== null) {
            [$household] = $this->resolve($profileId, null);
        }
        foreach ($identityHashes as $hash) {
            if ($household !== null) {
                break;
            }
            $id = $this->panels->activeHouseholdIdOfIdentity($hash);
            $household = $id === null ? null : $this->panels->find($id);
        }
        if ($household === null) {
            return $this->none('admin');
        }
        $this->guard->authorize($admin, 'panel_full', $household);

        return $this->panel($household, self::DETAIL_FULL, 'admin', null, null, true);
    }

    /**
     * The administrator's household page: that household in full, delisting reasons included.
     *
     * @return array<string, mixed>
     */
    public function forAdminHousehold(AuthUser $admin, string $householdId): array
    {
        $household = $this->panels->find($householdId);
        if ($household === null) {
            return $this->none('admin');
        }
        $this->guard->authorize($admin, 'view', $household);

        // On the household's own page the panel is its member list, not "this person's household".
        return ['subject' => 'household'] + $this->panel($household, self::DETAIL_FULL, 'admin', null, null, true);
    }

    /**
     * A subject of an approved ZRP case, inside its approved residence scope (InvestigativeCaseService decides that
     * and re-resolves the subject every view). Members are named only with the identity summary scope.
     *
     * @return array<string, mixed>
     */
    public function forInvestigation(AuthUser $officer, string $profileId, bool $withNames): array
    {
        $this->guard->authorize($officer, 'panel_investigative', []);
        [$household] = $this->resolve($profileId, null);
        if ($household === null) {
            return $this->none('zrp');
        }

        return $this->panel($household, $withNames ? self::DETAIL_NAMED : self::DETAIL_UNNAMED, 'zrp', null);
    }

    /**
     * Composition only (size, relationships, age bands): a verifier's consented customer lookup ($audience
     * 'verifier') or a landlord vetting a prospective tenant ('landlord_lookup').
     *
     * @return array<string, mixed>
     */
    public function composition(AuthUser $user, string $profileId, string $audience): array
    {
        $this->guard->authorize($user, 'panel_composition', []);
        [$household] = $this->resolve($profileId, null);
        if ($household === null) {
            return $this->none($audience);
        }

        return $this->panel($household, self::DETAIL_COMPOSITION, $audience, null);
    }

    /**
     * The person's household and their part in it ('head' or 'member').
     *
     * @return array{0: array<string, mixed>|null, 1: string|null}
     */
    private function resolve(string $profileId, ?string $tenancyId): array
    {
        if ($tenancyId !== null && ($row = $this->panels->headedInTenancy($profileId, $tenancyId, true)) !== null) {
            return [$row, 'head'];
        }
        if (($row = $this->panels->openHeadedBy($profileId)) !== null) {
            return [$row, 'head'];
        }
        if (($row = $this->panels->openMembershipOf($profileId)) !== null) {
            return [$row, 'member'];
        }
        if ($tenancyId !== null && ($row = $this->panels->headedInTenancy($profileId, $tenancyId, false)) !== null) {
            return [$row, 'head'];
        }

        return [null, null];
    }

    /**
     * @return array<string, mixed>
     */
    private function none(string $audience, string $reason = 'none'): array
    {
        return [
            'state' => 'none',
            'reason' => $reason,
            'audience' => $audience,
            'detail' => null,
            'household_id' => null,
            'household' => null,
            'members' => [],
            'former' => [],
            'composition' => null,
            'cta' => $audience === 'tenant' ? ['label' => 'Register your household', 'href' => '/tenant/household'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $h HouseholdPanelRepository row
     * @return array<string, mixed>
     */
    private function panel(
        array $h,
        string $detail,
        string $audience,
        ?string $tenancyId,
        ?string $ownMembershipId = null,
        bool $admin = false,
    ): array {
        $today = date('Y-m-d');
        $rows = $this->panels->members((string) $h['id']);
        $active = array_values(array_filter($rows, static fn (array $m): bool => $m['status'] === 'active'));
        $former = array_values(array_filter($rows, static fn (array $m): bool => $m['status'] !== 'active'));
        $where = $tenancyId === null ? null : ((string) $h['tenancy_id'] === $tenancyId ? 'here' : 'elsewhere');
        $state = $h['status'] === 'pending_verification' ? 'pending' : ($where ?? 'registered');

        $named = in_array($detail, [self::DETAIL_FULL, self::DETAIL_NAMED, self::DETAIL_MEMBER], true);
        $placed = in_array($detail, [self::DETAIL_FULL, self::DETAIL_NAMED, self::DETAIL_UNNAMED], true);
        $household = [
            'reference' => $detail === self::DETAIL_COMPOSITION ? null : (string) $h['reference'],
            'status' => (string) $h['status'],
            'where' => $where,
            'verified_at' => $h['verified_at'] ?? null,
            'suspension_reason' => $h['status'] === 'suspended' ? ($h['suspension_reason'] ?? null) : null,
            'member_count' => count($active),
            'former_count' => count($former),
            'city' => $detail === self::DETAIL_COMPOSITION ? null : (string) $h['city'],
            'locality' => $placed && $h['locality'] !== null ? (string) $h['locality'] : null,
            'address' => $placed ? $this->address($h) : null,
            'tenancy_reference' => in_array($detail, [self::DETAIL_FULL, self::DETAIL_NAMED], true) ? (string) $h['tenancy_reference'] : null,
            'head_name' => $named ? $this->crypto->decrypt((string) $h['head_name_encrypted']) : null,
            'head_reference' => in_array($detail, [self::DETAIL_FULL, self::DETAIL_NAMED], true) ? (string) $h['head_tvms_reference'] : null,
            'proof' => $this->proof($h, $detail),
        ];

        $members = [];
        $formerOut = [];
        $composition = null;
        if ($detail === self::DETAIL_COMPOSITION) {
            $composition = $this->compositionOf($active, $today);
        } elseif ($detail === self::DETAIL_MEMBER) {
            foreach ($active as $m) {
                if ((string) $m['id'] === $ownMembershipId) {
                    $members[] = ['is_you' => true] + $this->member($m, self::DETAIL_MEMBER, false, $today);
                }
            }
        } elseif ($detail !== self::DETAIL_SUMMARY) {
            $members = array_map(fn (array $m): array => $this->member($m, $detail, $admin, $today), $active);
            $formerOut = array_map(fn (array $m): array => $this->member($m, $detail, $admin, $today), $former);
        }

        return [
            'state' => $state,
            'reason' => null,
            'audience' => $audience,
            'detail' => $detail,
            'admin' => $admin,
            'household_id' => (string) $h['id'],
            'household' => $household,
            'members' => $members,
            'former' => $formerOut,
            'composition' => $composition,
            'cta' => $audience === 'tenant' ? ['label' => 'Open your household', 'href' => '/tenant/household'] : null,
        ];
    }

    /**
     * One membership at a detail level.
     *
     * @param array<string, mixed> $m
     * @return array<string, mixed>
     */
    private function member(array $m, string $detail, bool $admin, string $today): array
    {
        $named = $detail !== self::DETAIL_UNNAMED;
        $age = null;
        if ($named && is_string($m['date_of_birth_encrypted'] ?? null) && $m['date_of_birth_encrypted'] !== '') {
            $age = self::age($this->crypto->decrypt((string) $m['date_of_birth_encrypted']), $today);
        }
        $out = [
            'name' => $named ? $this->crypto->decrypt((string) $m['full_name_encrypted']) : null,
            'relationship' => (string) $m['relationship'],
            'relationship_label' => HouseholdPresenter::relationshipLabel((string) $m['relationship'], $m['dependent_role'] ?? null),
            'is_head' => $m['relationship'] === 'head_of_household',
            'age' => $age,
            'age_known' => $named ? $age !== null : null,
            'id_type_label' => $named ? (HouseholdPresenter::ID_TYPES[(string) $m['identity_kind']] ?? label((string) $m['identity_kind'])) : null,
            'id_masked' => $named ? TenantProfileService::mask($this->crypto->decrypt((string) $m['identity_number_encrypted'])) : null,
            'has_account' => $named && ($m['person_type'] === 'tenant_profile' || ($m['person_profile_id'] ?? null) !== null),
            'status' => (string) $m['status'],
            'joined' => substr((string) $m['registered_at'], 0, 10),
            'left' => $m['delisted_at'] === null ? null : substr((string) $m['delisted_at'], 0, 10),
            'is_you' => false,
            'ended_by' => null,
            'reason' => null,
            'member_id' => $admin ? (string) $m['id'] : null,
        ];
        if ($admin && $m['status'] !== 'active') {
            $out['ended_by'] = match ((string) ($m['delisted_by_role'] ?? '')) {
                'admin' => 'an administrator' . (($m['delisted_by_name'] ?? null) !== null ? ' (' . $m['delisted_by_name'] . ')' : ''),
                'system' => 'the system',
                default => 'the head of household',
            };
            $out['reason'] = is_string($m['delisting_reason_encrypted'] ?? null) && $m['delisting_reason_encrypted'] !== ''
                ? $this->crypto->decrypt((string) $m['delisting_reason_encrypted'])
                : null;
        }

        return $out;
    }

    /**
     * Size, relationships and age bands of the active members: no names, dates or numbers.
     *
     * @param list<array<string, mixed>> $active
     * @return array{size: int, relationships: list<array{label: string, count: int}>, ages: list<array{label: string, count: int}>}
     */
    private function compositionOf(array $active, string $today): array
    {
        $relationships = array_fill_keys(self::RELATIONSHIP_ORDER, 0);
        $ages = array_fill_keys(array_keys(self::AGE_BANDS), 0);
        foreach ($active as $m) {
            $relationships[(string) $m['relationship']] = ($relationships[(string) $m['relationship']] ?? 0) + 1;
            $age = is_string($m['date_of_birth_encrypted'] ?? null) && $m['date_of_birth_encrypted'] !== ''
                ? self::age($this->crypto->decrypt((string) $m['date_of_birth_encrypted']), $today)
                : null;
            $ages[self::ageBand($age)]++;
        }
        $rel = [];
        foreach ($relationships as $code => $count) {
            if ($count > 0) {
                $rel[] = ['label' => HouseholdPresenter::relationshipLabel((string) $code), 'count' => $count];
            }
        }
        $bands = [];
        foreach ($ages as $code => $count) {
            if ($count > 0) {
                $bands[] = ['label' => self::AGE_BANDS[$code], 'count' => $count];
            }
        }

        return ['size' => count($active), 'relationships' => $rel, 'ages' => $bands];
    }

    /**
     * @param array<string, mixed> $h
     * @return array{state: string, until: string|null, reference: string|null}
     */
    private function proof(array $h, string $detail): array
    {
        $row = $this->panels->bestProof((string) $h['id']);
        if ($row === null) {
            return ['state' => 'none', 'until' => null, 'reference' => null];
        }
        $live = HouseholdPresenter::liveStatus($row, (string) $h['status']);

        return [
            'state' => $live,
            'until' => (string) $row['valid_to'],
            'reference' => in_array($detail, [self::DETAIL_FULL, self::DETAIL_NAMED], true) ? (string) $row['reference'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $h
     */
    private function address(array $h): string
    {
        $unit = is_string($h['unit_label'] ?? null) && $h['unit_label'] !== '' ? $h['unit_label'] . ', ' : '';

        return $unit . $this->crypto->decrypt((string) $h['address_encrypted']);
    }

    /**
     * Whole years between a date of birth (Y-m-d) and today, or null when the date is not readable.
     */
    public static function age(?string $dateOfBirth, string $today): ?int
    {
        if ($dateOfBirth === null || preg_match('/^\d{4}-\d{2}-\d{2}$/', substr(trim($dateOfBirth), 0, 10)) !== 1) {
            return null;
        }
        $born = \DateTimeImmutable::createFromFormat('!Y-m-d', substr(trim($dateOfBirth), 0, 10));
        $now = \DateTimeImmutable::createFromFormat('!Y-m-d', $today);
        if ($born === false || $now === false || $born > $now) {
            return null;
        }

        return $born->diff($now)->y;
    }

    public static function ageBand(?int $age): string
    {
        return match (true) {
            $age === null => 'unknown',
            $age < 18 => 'under_18',
            $age < 60 => 'adult',
            default => 'senior',
        };
    }
}
