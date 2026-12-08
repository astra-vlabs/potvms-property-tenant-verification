<?php

declare(strict_types=1);

namespace App\Services\Lookups;

use App\Core\AuthUser;
use App\Core\Database;
use App\Core\Hasher;
use App\Core\HttpException;
use App\Core\RequestContext;
use App\Repositories\CertificateRepository;
use App\Repositories\ConsentTokenRepository;
use App\Repositories\PersonHistoryRepository;
use App\Repositories\TenantProfileRepository;
use App\Services\Audit;
use App\Services\HouseholdPanelService;
use App\Services\Guards\LookupGuard;
use App\Services\RateLimiter;

/**
 * "Customer lookup" for banks and other confirmation-level verifiers (new-upgrade/LOOKUPS-PLAN.md): the
 * customer's residence history, behind the customer's own consent.
 *
 * Gate: a consent code the tenant generated with the **history** scope on /tenant/certificates, still active, bound
 * to no institution or to this one, for the person searched (by certificate reference: issued for that
 * certificate; by national ID: held by that identity-checked person on an active account). The code is single use
 * and consumed on success.
 *
 * No oracle: an unknown certificate or number, a wrong, used, expired, revoked or current-scope code, a code of
 * someone else and an unchecked profile all get the same answer ("no history can be shown"), counted against the
 * consent failure buckets. lookup_records and the audit entry tell no_match (nobody found) from denied (found, but
 * the consent did not open the history) for oversight only.
 *
 * Minimum disclosure: the history is at city/locality level (period, duration, city, locality, whether a
 * proof of residence was issued for that residence), the number of distinct addresses in 5 years, the current
 * household size and whether a proof of residence is current. Never a street address, a landlord's name, a name
 * of the customer's household members, a dispute or a rating.
 */
final class CustomerLookupService
{
    public const BY_CERTIFICATE = 'certificate';
    public const BY_NATIONAL_ID = 'national_id';
    public const REDIRECT = '/institution/lookup';

    /** Applied to the upper-cased input with whitespace removed; hyphens optional (as InstitutionVerificationService). */
    private const REFERENCE_PATTERN = '/^POR-?(\d{4})-?([A-Z0-9]{4,12})$/';

    public function __construct(
        private readonly LookupRecorder $recorder,
        private readonly ConsentTokenRepository $consents,
        private readonly CertificateRepository $certificates,
        private readonly TenantProfileRepository $profiles,
        private readonly PersonHistoryRepository $history,
        private readonly RateLimiter $limiter,
        private readonly RequestContext $context,
        private readonly Hasher $hasher,
        private readonly Audit $audit,
        private readonly Database $db,
        private readonly HouseholdPanelService $householdPanel,
    ) {
    }

    /**
     * The form: the controlled purposes.
     *
     * @return array{purposes: list<array{code: string, label: string, requires_text: bool}>}
     */
    public function form(AuthUser $user): array
    {
        $this->recorder->authorize($user, LookupGuard::VERIFIER);

        return ['purposes' => $this->recorder->purposes('verifier')];
    }

    /**
     * Run one customer lookup. Always recorded and audited, whatever the outcome.
     *
     * @param array{by: string, query: string, consent_code: string, purpose_code: string, lookup_reason: string|null} $input
     * @return array<string, mixed>
     */
    public function lookup(AuthUser $user, array $input): array
    {
        $this->recorder->authorize($user, LookupGuard::VERIFIER);
        $by = $input['by'] === self::BY_CERTIFICATE ? self::BY_CERTIFICATE : self::BY_NATIONAL_ID;
        $purpose = $this->recorder->purpose('verifier', $input['purpose_code'], $input['lookup_reason'], self::REDIRECT);
        $this->recorder->assertNotThrottled($user);
        $this->assertConsentNotThrottled($user);
        $query = $by === self::BY_CERTIFICATE ? $this->certificateReference($input['query']) : Hasher::normalise(
            $input['query'],
            Hasher::KIND_NATIONAL_ID,
        );
        $codeHash = $this->hasher->lookup($input['consent_code'], Hasher::KIND_TOKEN);
        $digest = $this->hasher->digest(['by' => $by, 'query' => $query, 'consent' => $codeHash]);

        return $this->db->transaction(function () use ($user, $by, $query, $codeHash, $digest, $purpose): array {
            $consent = $this->consents->findByHashForUpdate($codeHash);
            $certificateId = null;
            if ($by === self::BY_CERTIFICATE) {
                $certificate = $this->certificates->findDetailedByReference($query);
                $profileId = $certificate === null ? null : (string) $certificate['tenant_profile_id'];
                $certificateId = $certificate === null ? null : (string) $certificate['id'];
            } else {
                $profile = $this->profiles->findCheckedByNationalIdHash($this->hasher->lookup($query, Hasher::KIND_NATIONAL_ID));
                $profileId = $profile === null ? null : (string) $profile['id'];
            }
            $opened = $profileId !== null
                && $consent !== null
                && $consent['state'] === 'active'
                && ($consent['scope'] ?? 'current') === 'history'
                && hash_equals((string) $consent['tenant_profile_id'], $profileId)
                && ($certificateId === null || hash_equals((string) $consent['certificate_id'], $certificateId))
                && ($consent['institution_id'] === null || $consent['institution_id'] === $user->institutionId)
                && $this->history->isCheckedAndActive($profileId)
                && $this->consents->consume((string) $consent['id']);
            $at = $this->db->now();

            if (!$opened) {
                if ($this->limiter->hitFailure('consent', $this->context->ip(), $user->id)) {
                    $this->audit->record(
                        'verification.consent_lockout',
                        'institution',
                        (string) $user->institutionId,
                        Audit::OUTCOME_DENIED,
                        context: ['bucket' => 'consent', 'via' => 'lookup'],
                    );
                }
                $outcome = $profileId === null ? 'no_match' : 'denied';
                $reference = $this->recorder->record($user, 'verifier', $by, $purpose, $outcome, $digest);

                return ['found' => false, 'reference' => $reference, 'at' => $at, 'by' => $by, 'purpose' => $purpose['label']];
            }

            /** @var array<string, mixed> $consent */
            $this->audit->record('consent.use', 'consent_token', (string) $consent['id'], context: [
                'certificate_id' => (string) $consent['certificate_id'],
                'scope' => 'history',
                'via' => 'lookup',
            ]);
            $result = $this->build((string) $profileId, substr($at, 0, 10));
            // Household composition only: the consent is the customer's, not their household members'.
            $result['household'] = $this->householdPanel->composition($user, (string) $profileId, 'verifier');
            $reference = $this->recorder->record($user, 'verifier', $by, $purpose, 'success', $digest, 'tenant_profile', $profileId, [
                'consent_id' => (string) $consent['id'],
                'residences' => count($result['timeline']),
                'household_id' => $result['household']['household_id'],
            ]);

            return ['found' => true, 'reference' => $reference, 'at' => $at, 'by' => $by, 'purpose' => $purpose['label']] + $result;
        });
    }

    /**
     * The consented, city-level history.
     *
     * @return array{timeline: list<array<string, mixed>>, summary: array<string, mixed>}
     */
    private function build(string $profileId, string $today): array
    {
        $timeline = [];
        $fiveYearsAgo = (new \DateTimeImmutable($today))->modify('-5 years')->format('Y-m-d');
        $recent = [];
        $months = 0;
        foreach ($this->history->tenancies($profileId) as $tenancy) {
            $state = Periods::stateOf($tenancy, $today);
            $end = Periods::endOf($tenancy, $today);
            $span = $state === 'upcoming' ? 0 : Periods::months((string) $tenancy['start_date'], $end, $today);
            if ($state !== 'upcoming') {
                $months += $span;
                if ($end === null || $end >= $fiveYearsAgo) {
                    $recent[(string) $tenancy['property_id']] = true;
                }
            }
            $place = $tenancy['locality'] !== null && $tenancy['locality'] !== ''
                ? $tenancy['locality'] . ', ' . $tenancy['city']
                : (string) $tenancy['city'];
            $verified = (int) $tenancy['has_certificate'] === 1;
            $timeline[] = Timeline::event([
                'kind' => 'tenancy',
                'icon' => 'home',
                'label' => 'Residence',
                'title' => $place,
                'from' => (string) $tenancy['start_date'],
                'to' => $end,
                'state' => $state,
                'duration' => $state === 'upcoming' ? null : Periods::words($span),
                'badge' => match ($state) {
                    'current' => ['tenancy', 'active', 'Current'],
                    'upcoming' => ['tenancy', 'awaiting_tenant_confirmation', 'Upcoming'],
                    default => ['tenancy', 'ended', 'Past'],
                },
                'facts' => [
                    ['Verified', $verified ? 'Yes — a proof of residence was issued' : 'No proof of residence issued'],
                ],
            ]);
        }
        $certificateUntil = $this->history->validCertificateUntil($profileId);
        $proofUntil = null;
        $activeHouseholds = [];
        foreach ($this->history->memberships($profileId, []) as $membership) {
            if ($membership['status'] === 'active' && $membership['household_status'] === 'active') {
                $activeHouseholds[] = (string) $membership['household_id'];
            }
        }
        foreach ($this->history->householdProofs($activeHouseholds) as $proof) {
            if ($proof['live'] === 'valid' && ($proofUntil === null || (string) $proof['valid_to'] > $proofUntil)) {
                $proofUntil = (string) $proof['valid_to'];
            }
        }

        return [
            'timeline' => Timeline::sort($timeline),
            'summary' => [
                'residences' => count($timeline),
                'addresses_5y' => count($recent),
                'verified_months' => $months,
                'verified_words' => Periods::words($months),
                'household_size' => $this->history->currentHouseholdSize($profileId),
                'certificate_until' => $certificateUntil,
                'household_proof_until' => $proofUntil,
            ],
        ];
    }

    /**
     * Refuse (429) while this verifier or this IP has too many failed consent checks (shared with Level 2 checks).
     */
    private function assertConsentNotThrottled(AuthUser $user): void
    {
        $ip = $this->context->ip();
        $keys = ['consent' => $this->limiter->key($ip, $user->id), 'consent_ip' => $this->limiter->key($ip)];
        foreach ($keys as $bucket => $key) {
            if ($this->limiter->tooManyAttempts($bucket, $key)) {
                $retry = $this->limiter->retryAfter($bucket, $key);
                throw new HttpException(
                    429,
                    'Too many failed consent checks. Please wait ' . (int) ceil($retry / 60) . ' minute(s) and try again.',
                    ['Retry-After' => (string) $retry, 'X-Throttle-Bucket' => $bucket],
                );
            }
        }
    }

    private function certificateReference(string $raw): string
    {
        $compact = strtoupper((string) preg_replace('/\s+/', '', trim($raw)));
        if (preg_match(self::REFERENCE_PATTERN, $compact, $parts) === 1) {
            return 'POR-' . $parts[1] . '-' . $parts[2];
        }

        return $compact;
    }
}
