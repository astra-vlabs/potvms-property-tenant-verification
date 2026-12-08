<?php

declare(strict_types=1);

namespace App\Services\Lookups;

use App\Core\AuthUser;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Hasher;
use App\Core\ValidationException;
use App\Repositories\PersonHistoryRepository;
use App\Repositories\TenantProfileRepository;
use App\Services\Guards\LookupGuard;
use App\Services\HouseholdPanelService;
use App\Services\HouseholdPresenter;
use App\Services\HouseholdService;
use App\Services\TenantProfileService;

/**
 * The administrator's unified "Person history" (/admin/lookup; new-upgrade/LOOKUPS-PLAN.md): one timeline of a
 * person's tenancies, household memberships, certificates and household proofs of residence, found by national ID,
 * passport, birth certificate or POTVMS reference. Registry duty: every profile counts (checked or not), and a
 * person known only as a household member (a child by birth certificate) is found by the membership's identity
 * hash. Purpose-bound and audited as lookup.admin.search (digest only), matched or not, and rate limited like
 * every lookup. The household queue's identity search (/admin/households/search) stays as it was.
 */
final class PersonHistoryService
{
    public const TYPES = ['national_id', 'passport', 'birth_certificate', 'reference'];
    public const REDIRECT = '/admin/lookup';

    private const REFERENCE_PATTERN = '/^TV-?([A-Z0-9]{4})-?([A-Z0-9]{4})$/';

    public function __construct(
        private readonly LookupRecorder $recorder,
        private readonly PersonHistoryRepository $history,
        private readonly TenantProfileRepository $profiles,
        private readonly Crypto $crypto,
        private readonly Hasher $hasher,
        private readonly Database $db,
        private readonly HouseholdPanelService $panel,
    ) {
    }

    /**
     * @return array{purposes: list<array{code: string, label: string, requires_text: bool}>}
     */
    public function form(AuthUser $admin): array
    {
        $this->recorder->authorize($admin, LookupGuard::ADMIN);

        return ['purposes' => $this->recorder->purposes('admin')];
    }

    /**
     * @param array{by: string, query: string, purpose_code: string, lookup_reason: string|null} $input
     * @return array<string, mixed>
     */
    public function lookup(AuthUser $admin, array $input): array
    {
        $this->recorder->authorize($admin, LookupGuard::ADMIN);
        $by = in_array($input['by'], self::TYPES, true) ? $input['by'] : 'national_id';
        $purpose = $this->recorder->purpose('admin', $input['purpose_code'], $input['lookup_reason'], self::REDIRECT);
        $query = trim($input['query']);
        if ($by === 'reference') {
            $compact = strtoupper((string) preg_replace('/\s+/', '', $query));
            if (preg_match(self::REFERENCE_PATTERN, $compact, $parts) !== 1) {
                throw ValidationException::withMessage('query', 'A POTVMS reference looks like TV-7K3Q-9XPA.', self::REDIRECT);
            }
            $normalised = 'TV-' . $parts[1] . '-' . $parts[2];
        } else {
            if (!HouseholdService::isValidIdentityNumber($by, $query)) {
                throw ValidationException::withMessage('query', 'Enter a well-formed number for the document type you chose.', self::REDIRECT);
            }
            $normalised = Hasher::normalise($query, HouseholdService::hashKind($by));
        }
        $this->recorder->assertNotThrottled($admin);
        $digest = $this->hasher->digest(['by' => $by, 'query' => $normalised]);

        return $this->db->transaction(function () use ($admin, $by, $query, $normalised, $digest, $purpose): array {
            $at = $this->db->now();
            $profileId = null;
            $hashes = [];
            if ($by === 'reference') {
                $profile = $this->profiles->findByReference($normalised);
                $profileId = $profile === null ? null : (string) $profile['id'];
            } else {
                $hash = $this->hasher->lookup($query, HouseholdService::hashKind($by));
                $hashes[] = $hash;
                if ($by !== 'birth_certificate') {
                    $profileId = $this->history->profileIdByIdentityHash($by === 'passport' ? 'passport_hash' : 'national_id_hash', $hash);
                }
            }
            $profile = $profileId === null ? null : $this->history->profile($profileId);
            foreach (['national_id_hash', 'passport_hash'] as $column) {
                if ($profile !== null && is_string($profile[$column] ?? null)) {
                    $hashes[] = (string) $profile[$column];
                }
            }
            $memberships = $this->history->memberships($profileId, array_values(array_unique($hashes)));
            $base = ['at' => $at, 'by' => $by, 'purpose' => $purpose['label']];
            if ($profile === null && $memberships === []) {
                return ['found' => false, 'reference' => $this->recorder->record($admin, 'admin', $by, $purpose, 'no_match', $digest)] + $base;
            }
            $result = $this->build($profile, $memberships, substr($at, 0, 10));
            // The person's household now, in full (HouseholdPanelService; registry duty).
            $personId = $profile === null ? null : (string) $profile['id'];
            $result['household'] = $this->panel->forAdmin($admin, $personId, array_values(array_unique($hashes)));
            $reference = $this->recorder->record(
                $admin,
                'admin',
                $by,
                $purpose,
                'success',
                $digest,
                $profile === null ? null : 'tenant_profile',
                $profile === null ? null : (string) $profile['id'],
                ['events' => count($result['timeline']), 'household_id' => $result['household']['household_id']],
            );

            return ['found' => true, 'reference' => $reference] + $result + $base;
        });
    }

    /**
     * @param array<string, mixed>|null $profile
     * @param list<array<string, mixed>> $memberships
     * @return array<string, mixed>
     */
    private function build(?array $profile, array $memberships, string $today): array
    {
        $events = [];
        $counts = ['tenancies' => 0, 'households' => 0, 'certificates' => 0, 'proofs' => 0];
        if ($profile !== null) {
            foreach ($this->history->tenancies((string) $profile['id']) as $t) {
                $end = Periods::endOf($t, $today);
                $state = Periods::stateOf($t, $today);
                $counts['tenancies']++;
                $events[] = Timeline::event([
                    'kind' => 'tenancy', 'icon' => 'home', 'label' => 'Tenancy · ' . $t['reference'],
                    'title' => ($t['unit_label'] !== null ? $t['unit_label'] . ', ' : '') . $this->crypto->decrypt((string) $t['address_encrypted']),
                    'from' => (string) $t['start_date'], 'to' => $end, 'state' => $state,
                    'duration' => $state === 'upcoming' ? null : Periods::words(Periods::months((string) $t['start_date'], $end, $today)),
                    'badge' => ['tenancy', (string) $t['status'], null],
                    'facts' => [
                        ['City', trim(($t['locality'] ?? '') . ', ' . $t['city'], ', ')],
                        ['Landlord', (string) $t['landlord_name']],
                        ['Stand', (string) $t['stand_number'], true],
                    ],
                ]);
            }
            foreach ($this->history->certificates((string) $profile['id']) as $c) {
                $counts['certificates']++;
                $facts = [['Valid until', format_date((string) $c['expires_at'])], ['Tenancy', (string) $c['tenancy_reference'], true]];
                if ($c['revoked_reason'] !== null) {
                    $facts[] = ['Revoked because', (string) $c['revoked_reason']];
                }
                $events[] = Timeline::event([
                    'kind' => 'certificate', 'icon' => 'certificate', 'label' => 'Certificate',
                    'title' => (string) $c['reference'],
                    'from' => substr((string) $c['issued_at'], 0, 10),
                    'to' => $c['live_status'] === 'valid' ? null : substr((string) ($c['revoked_at'] ?? $c['expires_at']), 0, 10),
                    'state' => $c['live_status'] === 'valid' ? 'current' : 'past',
                    'badge' => ['certificate', (string) $c['live_status'], null],
                    'facts' => $facts,
                ]);
            }
        }
        $householdIds = [];
        $seen = [];
        $name = null;
        foreach ($memberships as $m) {
            if (isset($seen[(string) $m['id']])) {
                continue;
            }
            $seen[(string) $m['id']] = true;
            $counts['households']++;
            $householdIds[(string) $m['household_id']] = true;
            $name ??= $this->crypto->decrypt((string) $m['full_name_encrypted']);
            $left = $m['delisted_at'] === null ? null : substr((string) $m['delisted_at'], 0, 10);
            $joined = substr((string) $m['registered_at'], 0, 10);
            $facts = [
                ['Head of household', $this->crypto->decrypt((string) $m['head_name_encrypted'])],
                ['Home', $this->crypto->decrypt((string) $m['address_encrypted']) . ', ' . $m['city']],
                ['Tenancy', (string) $m['tenancy_reference'], true],
            ];
            if ($m['delisted_by_role'] !== null) {
                $facts[] = ['Ended by', match ((string) $m['delisted_by_role']) {
                    'admin' => 'An administrator',
                    'system' => 'The system',
                    default => 'The head of household',
                }];
            }
            $events[] = Timeline::event([
                'kind' => 'household', 'icon' => 'users', 'label' => 'Household membership',
                'title' => HouseholdPresenter::relationshipLabel(
                    (string) $m['relationship'],
                    $m['dependent_role'] ?? null,
                ) . ' · ' . $m['household_reference'],
                'from' => $joined, 'to' => $left, 'state' => $m['status'] === 'active' ? 'current' : 'past',
                'duration' => Periods::words(Periods::months($joined, $left, $today)),
                'badge' => ['member', (string) $m['status'], null],
                'facts' => $facts,
            ]);
        }
        foreach ($this->history->householdProofs(array_keys($householdIds)) as $p) {
            $counts['proofs']++;
            $events[] = Timeline::event([
                'kind' => 'proof', 'icon' => 'home-check', 'label' => 'Household proof of residence',
                'title' => (string) $p['reference'],
                'from' => (string) $p['valid_from'], 'to' => $p['live'] === 'valid' ? null : (string) $p['valid_to'],
                'state' => $p['live'] === 'valid' ? 'current' : 'past',
                'badge' => ['household_por', (string) $p['live'], null],
                'facts' => [
                    ['Household', (string) $p['household_reference'], true],
                    ['Valid until', format_date((string) $p['valid_to'])],
                    ['Members certified', (string) $p['member_count']],
                ],
            ]);
        }

        return [
            'person' => [
                'name' => $profile !== null ? $this->crypto->decrypt((string) $profile['full_name_encrypted']) : (string) $name,
                'tvms_reference' => $profile === null ? null : (string) $profile['tvms_reference'],
                'trust_tier' => $profile === null ? null : (string) $profile['trust_tier'],
                'account_status' => $profile === null ? null : (string) $profile['account_status'],
                'id_masked' => $profile === null ? null : TenantProfileService::mask(
                    $this->crypto->decryptNullable($profile['national_id_encrypted'] ?? null)
                        ?? $this->crypto->decryptNullable($profile['passport_encrypted'] ?? null),
                ),
                'has_account' => $profile !== null,
            ],
            'counts' => $counts,
            'timeline' => Timeline::sort($events),
        ];
    }
}
