<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AuthUser;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Hasher;
use App\Core\HttpException;
use App\Core\RequestContext;
use App\Repositories\PersonHistoryRepository;
use App\Repositories\TenancyRepository;
use App\Repositories\TenantProfileRepository;
use App\Services\Guards\TenancyGuard;
use App\Services\Lookups\LookupRecorder;
use App\Services\Lookups\Periods;

/**
 * Landlord-side tenant lookup before letting (§5.5 "/landlord/tenant-lookup", §5.10).
 *
 * Minimum necessary disclosure: the result carries ONLY the tenant's name, POTVMS
 * reference, trust tier, the number of past (ended/terminated) tenancies, whether they are
 * currently housed under a tenancy (yes/no, or the start date of a confirmed tenancy that
 * has not begun yet) and the structured rating summary from RatingService (counts and
 * averages, disputed ratings flagged). Never addresses, national IDs, other landlords'
 * names, rating comments or internal IDs. Since the lookups upgrade it also carries a tenancy-history
 * summary: ended tenancies, total time under confirmed tenancies, tenancies ever disputed and whether a
 * proof of residence is valid now (counts only), and the household composition (size, relationships and age bands;
 * HouseholdPanelService::composition, no names).
 *
 * Security before retrieval, audit before response: the landlord is authorised first and
 * every search is audited as `lookup.landlord.search` (LookupRecorder, new-upgrade/LOOKUPS-PLAN.md; it
 * also writes the lookup_records row the auditor's Lookup activity reads) with purpose `tenant_vetting` and a
 * keyed digest of the normalised query, INCLUDING searches with no match (outcome
 * `no_match`, TC07 style). Each lookup gets a human reference (LK-XXXX-XXXX) stored in the
 * audit context and shown on the result screen.
 *
 * Throttled (§12.3 "fishing through records"): a lookup turns a national ID into a name, so
 * EVERY lookup counts against the `lookup` bucket (per landlord user and IP) and the
 * `lookup_ip` bucket (per IP). Once either is used up the request is refused with 429
 * before anything is searched. TenancyService counts creating a tenancy for a tenant
 * identified by national ID against the same buckets (it reveals the matched name too).
 *
 * A national ID resolves only to a profile whose identity a platform administrator has
 * checked (TenantProfileRepository::findCheckedByNationalIdHash): any unchecked registration
 * is answered like an unknown number — otherwise whoever self-registered someone else's
 * number would be named in lookups — and a number held only as an identity-conflict claim
 * (RegistrationService) is never matched to the claimant.
 *
 * [Blueprint decision] "Currently in a tenancy" counts active AND disputed tenancies as yes
 * (the tenant still occupies the property) without revealing that a dispute exists. A
 * confirmed tenancy whose start date is still in the future is upcoming, not current.
 */
final class TenantLookupService
{
    public const BY_REFERENCE = 'reference';
    public const BY_NATIONAL_ID = 'national_id';

    public const PURPOSE = 'tenant_vetting';

    public function __construct(
        private readonly TenantProfileRepository $profiles,
        private readonly TenancyRepository $tenancies,
        private readonly RatingService $ratings,
        private readonly TenancyGuard $guard,
        private readonly Audit $audit,
        private readonly Database $db,
        private readonly Crypto $crypto,
        private readonly Hasher $hasher,
        private readonly RateLimiter $limiter,
        private readonly RequestContext $context,
        private readonly LookupRecorder $recorder,
        private readonly PersonHistoryRepository $history,
        private readonly HouseholdPanelService $householdPanel,
    ) {
    }

    /**
     * Look a tenant up by POTVMS reference or national ID.
     *
     * @param string $by self::BY_REFERENCE or self::BY_NATIONAL_ID
     * @return array{found: bool, reference: string, at: string, by: string,
     *     tenant: array{name: string, tvms_reference: string, trust_tier: string, past_tenancies: int,
     *         currently_housed: bool, upcoming_start: string|null}|null,
     *     ratings: array{count: int, disputed: int, avg_rent_payment: float|null, avg_property_care: float|null,
     *         avg_lease_compliance: float|null}|null}
     * @throws HttpException 429 when this landlord or this IP has used up its lookups
     */
    public function lookup(AuthUser $user, string $by, string $query): array
    {
        $this->guard->authorize($user, 'tenant_lookup', []);
        if (!in_array($by, [self::BY_REFERENCE, self::BY_NATIONAL_ID], true)) {
            throw new \InvalidArgumentException('Unknown lookup type.');
        }
        $this->assertNotThrottled($user);
        $normalised = $by === self::BY_REFERENCE
            ? strtoupper(trim($query))
            : Hasher::normalise($query, Hasher::KIND_NATIONAL_ID);
        $digest = $this->hasher->digest(['by' => $by, 'query' => $normalised]);
        $purpose = ['code' => self::PURPOSE, 'label' => 'Tenant vetting', 'text' => null];

        return $this->db->transaction(function () use ($user, $by, $query, $digest, $purpose): array {
            $this->countLookup($user, 'tenant_lookup');
            $profile = $by === self::BY_REFERENCE
                ? $this->profiles->findByReference($query)
                : $this->profiles->findCheckedByNationalIdHash($this->hasher->lookup($query, Hasher::KIND_NATIONAL_ID));
            $result = ['found' => false, 'at' => $this->db->now(), 'by' => $by, 'tenant' => null, 'ratings' => null, 'history' => null];

            if ($profile === null) {
                return ['reference' => $this->recorder->record($user, 'landlord', $by, $purpose, 'no_match', $digest)] + $result;
            }

            $profileId = (string) $profile['id'];
            $stats = $this->tenancies->lookupStats($profileId);
            $summary = $this->ratings->summaryForTenant($profileId);
            $history = $this->historySummary($profileId, substr((string) $result['at'], 0, 10));
            // Who lives with the prospective tenant: size, relationships and age bands, never a name.
            $household = $this->householdPanel->composition($user, $profileId, 'landlord_lookup');
            $reference = $this->recorder->record($user, 'landlord', $by, $purpose, 'success', $digest, 'tenant_profile', $profileId, [
                'household_id' => $household['household_id'],
            ]);

            return [
                'found' => true,
                'reference' => $reference,
                'history' => $history,
                'household' => $household,
                'tenant' => [
                    'name' => $this->crypto->decrypt((string) $profile['full_name_encrypted']),
                    'tvms_reference' => (string) $profile['tvms_reference'],
                    'trust_tier' => (string) $profile['trust_tier'],
                    'past_tenancies' => $stats['past'],
                    'currently_housed' => $stats['current'],
                    'upcoming_start' => $stats['upcoming_start'],
                ],
                'ratings' => $summary,
            ] + $result;
        });
    }

    /**
     * The tenancy-history summary for a prospective tenant (new-upgrade/LOOKUPS-PLAN.md): how many confirmed
     * tenancies ended, how long the tenant has lived under confirmed tenancies in total, how many were ever disputed,
     * and whether a proof of residence is valid now. Counts only: no other landlord's name and no address.
     *
     * @return array{past_tenancies: int, verified_months: int, verified_words: string, disputes: int, current_proof: bool}
     */
    private function historySummary(string $profileId, string $today): array
    {
        $months = 0;
        $past = 0;
        $disputes = 0;
        foreach ($this->history->tenancies($profileId) as $tenancy) {
            $state = Periods::stateOf($tenancy, $today);
            if ($state === 'upcoming') {
                continue;
            }
            $months += Periods::months((string) $tenancy['start_date'], Periods::endOf($tenancy, $today), $today);
            $past += $state === 'past' ? 1 : 0;
            $disputes += (int) $tenancy['ever_disputed'] === 1 ? 1 : 0;
        }

        return [
            'past_tenancies' => $past,
            'verified_months' => $months,
            'verified_words' => Periods::words($months),
            'disputes' => $disputes,
            'current_proof' => $this->history->validCertificateUntil($profileId) !== null,
        ];
    }

    /**
     * Refuse (429) before any search when this landlord (from this IP) or this IP has used up
     * its identity lookups. Also called by TenancyService before it resolves a national ID.
     *
     * @throws HttpException 429, naming the bucket (lookup / lookup_ip) for the security.throttled entry
     */
    public function assertNotThrottled(AuthUser $user): void
    {
        $ip = $this->context->ip();
        $keys = ['lookup' => $this->limiter->key($ip, $user->id), 'lookup_ip' => $this->limiter->key($ip)];
        foreach ($keys as $bucket => $key) {
            if ($this->limiter->tooManyAttempts($bucket, $key)) {
                $retry = $this->limiter->retryAfter($bucket, $key);
                throw new HttpException(
                    429,
                    'Too many tenant lookups. Please wait ' . (int) ceil($retry / 60) . ' minute(s) and try again.',
                    ['Retry-After' => (string) $retry, 'X-Throttle-Bucket' => $bucket],
                );
            }
        }
    }

    /**
     * Count one identity resolution (a lookup, or a tenancy created for a tenant identified by
     * national ID) against the lookup buckets. Call inside the caller's transaction: the
     * lockout, when this resolution reaches the limit, is audited in it.
     *
     * @param string $via what resolved the identity: tenant_lookup or tenancy_create
     */
    public function countLookup(AuthUser $user, string $via): void
    {
        if ($this->limiter->hitFailure('lookup', $this->context->ip(), $user->id)) {
            $this->audit->record('tenancy.tenant_lookup_lockout', 'user', $user->id, Audit::OUTCOME_DENIED, context: [
                'bucket' => 'lookup',
                'via' => $via,
            ]);
        }
    }
}
