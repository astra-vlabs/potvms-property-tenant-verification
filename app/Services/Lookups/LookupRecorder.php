<?php

declare(strict_types=1);

namespace App\Services\Lookups;

use App\Core\AuthUser;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Hasher;
use App\Core\HttpException;
use App\Core\Reference;
use App\Core\RequestContext;
use App\Core\Uuid;
use App\Core\ValidationException;
use App\Repositories\InstitutionRepository;
use App\Repositories\LookupRecordRepository;
use App\Repositories\SettingsRepository;
use App\Services\Audit;
use App\Services\Guards\LookupGuard;
use App\Services\RateLimiter;

/**
 * The rules every stakeholder lookup shares (new-upgrade/LOOKUPS-PLAN.md "Rules for every lookup"):
 *
 * - **Gate first:** authorize() checks LookupGuard against the viewer's own institution row before anything is read.
 * - **Purpose:** a code from the role's controlled list plus optional free text ("other" requires it). The text is
 *   stored encrypted in lookup_records; the audit entry carries only reason_length and reason_digest.
 * - **Rate limits:** every search counts, matched or not, per user (`stakeholder_lookup`) and per institution
 *   (`stakeholder_lookup_institution`); once either is used up the next search is refused with 429 before anything
 *   is searched. Reaching a limit is audited as lookup.lockout in the search's transaction.
 * - **Audit:** record() writes one lookup_records row and one `lookup.<kind>.search` audit entry in the caller's
 *   transaction, whatever the outcome, with the keyed query digest only. The result is never logged or stored.
 */
final class LookupRecorder
{
    /** kind => the lawful gate it goes through. */
    public const GATES = [
        'landlord' => 'business_need',
        'zrp' => 'supervised_request',
        'verifier' => 'consent_history',
        'zimra' => 'tax_purpose',
        'council' => 'jurisdiction',
        'admin' => 'registry_duty',
    ];

    /** Controlled purposes per kind (the verifier's come from the verification purposes in settings). */
    public const PURPOSES = [
        'landlord' => ['tenant_vetting' => 'Tenant vetting'],
        'zrp' => [
            'criminal_investigation' => 'Criminal investigation',
            'missing_person' => 'Missing person',
            'warrant_execution' => 'Executing a warrant',
            'witness_tracing' => 'Tracing a witness',
            'other' => 'Other (state the purpose)',
        ],
        'zimra' => [
            'presumptive_rental_tax' => 'Presumptive rental income tax',
            'rental_income_audit' => 'Rental income audit',
            'tax_registration' => 'Landlord tax registration',
            'other' => 'Other (state the purpose)',
        ],
        'council' => [
            'endorsement_review' => 'Endorsement review',
            'planning' => 'Planning and services',
            'rates_valuation' => 'Rates and valuation',
            'building_compliance' => 'Occupancy and building compliance',
            'other' => 'Other (state the purpose)',
        ],
        'admin' => [
            'identity_review' => 'Identity review',
            'household_review' => 'Household review',
            'dispute_resolution' => 'Dispute resolution',
            'data_correction' => 'Data correction request',
            'other' => 'Other (state the purpose)',
        ],
    ];

    public const AUDIT_OUTCOMES = [
        'success' => Audit::OUTCOME_SUCCESS,
        'submitted' => Audit::OUTCOME_SUCCESS,
        'no_match' => Audit::OUTCOME_NO_MATCH,
        'denied' => Audit::OUTCOME_DENIED,
    ];

    public const BUCKET_USER = 'stakeholder_lookup';
    public const BUCKET_INSTITUTION = 'stakeholder_lookup_institution';

    public function __construct(
        private readonly LookupGuard $guard,
        private readonly InstitutionRepository $institutions,
        private readonly SettingsRepository $settings,
        private readonly LookupRecordRepository $records,
        private readonly RateLimiter $limiter,
        private readonly RequestContext $context,
        private readonly Hasher $hasher,
        private readonly Crypto $crypto,
        private readonly Audit $audit,
        private readonly Database $db,
    ) {
    }

    /**
     * Check the gate for a lookup and return the viewer's institution row ([] for the administrator).
     *
     * @return array<string, mixed>
     * @throws HttpException 403 (audited by the kernel)
     */
    public function authorize(AuthUser $user, string $ability): array
    {
        $institution = $user->institutionId === null ? [] : ($this->institutions->find($user->institutionId) ?? []);
        $this->guard->authorize($user, $ability, $institution);

        return $institution;
    }

    /**
     * The purposes a kind of lookup may state: list of code, label and whether free text is required.
     *
     * @return list<array{code: string, label: string, requires_text: bool}>
     */
    public function purposes(string $kind): array
    {
        if ($kind === 'verifier') {
            return array_map(static fn (array $p): array => [
                'code' => (string) $p['code'],
                'label' => (string) $p['label'],
                'requires_text' => (int) $p['requires_text'] === 1,
            ], $this->settings->activePurposes());
        }
        $out = [];
        foreach (self::PURPOSES[$kind] ?? [] as $code => $label) {
            $out[] = ['code' => $code, 'label' => $label, 'requires_text' => $code === 'other'];
        }

        return $out;
    }

    /**
     * Validate a stated purpose against the kind's list.
     *
     * @return array{code: string, label: string, text: string|null}
     * @throws ValidationException
     */
    public function purpose(string $kind, string $code, ?string $text, string $redirect): array
    {
        $text = $text === null || trim($text) === '' ? null : trim($text);
        foreach ($this->purposes($kind) as $purpose) {
            if ($purpose['code'] !== $code) {
                continue;
            }
            if ($purpose['requires_text'] && $text === null) {
                throw ValidationException::withMessage('lookup_reason', 'State the purpose of this lookup.', $redirect);
            }

            return ['code' => $code, 'label' => $purpose['label'], 'text' => $text];
        }

        throw ValidationException::withMessage('purpose_code', 'Choose a purpose from the list.', $redirect);
    }

    /**
     * Refuse (429) before any search when this user or this institution has used up its lookups.
     *
     * @throws HttpException 429, naming the bucket for the kernel's security.throttled entry
     */
    public function assertNotThrottled(AuthUser $user): void
    {
        foreach ($this->keys($user) as $bucket => $key) {
            if ($this->limiter->tooManyAttempts($bucket, $key)) {
                $retry = $this->limiter->retryAfter($bucket, $key);
                throw new HttpException(
                    429,
                    'Too many lookups. Please wait ' . (int) ceil($retry / 60) . ' minute(s) and try again.',
                    ['Retry-After' => (string) $retry, 'X-Throttle-Bucket' => $bucket],
                );
            }
        }
    }

    /**
     * Record one lookup, matched or not: count it against the limits, store the lookup_records row and write the
     * `lookup.<kind>.search` audit entry. Call inside the caller's transaction.
     *
     * @param array{code: string, label: string, text: string|null} $purpose
     * @param string $outcome success | submitted | no_match | denied
     * @param array<string, scalar|null> $context extra non-PII context (ids, counts, codes)
     * @return string the lookup reference (LK-XXXX-XXXX) shown on the result screen
     */
    public function record(
        AuthUser $user,
        string $kind,
        string $by,
        array $purpose,
        string $outcome,
        string $digest,
        ?string $subjectType = null,
        ?string $subjectId = null,
        array $context = [],
        ?string $requestId = null,
    ): string {
        $this->count($user, $kind);
        $reference = Reference::make('LK');
        $this->records->insert([
            'id' => Uuid::v4(),
            'reference' => $reference,
            'lookup_kind' => $kind,
            'actor_user_id' => $user->id,
            'actor_institution_id' => $user->institutionId,
            'actor_role' => $user->roleKey(),
            'gate' => self::GATES[$kind],
            'search_by' => $by,
            'purpose_code' => $purpose['code'],
            'purpose_text_encrypted' => $purpose['text'] === null ? null : $this->crypto->encrypt($purpose['text']),
            'outcome' => $outcome,
            'query_digest' => $digest,
            'request_id' => $requestId,
        ]);
        $reason = $purpose['text'] === null ? [] : [
            'reason_length' => mb_strlen($purpose['text']),
            'reason_digest' => $this->hasher->digest(['reason' => $purpose['text']]),
        ];
        $this->audit->record(
            'lookup.' . $kind . '.search',
            $subjectType,
            $subjectId,
            self::AUDIT_OUTCOMES[$outcome],
            $purpose['code'],
            $digest,
            ['lookup_reference' => $reference, 'by' => $by, 'gate' => self::GATES[$kind], 'result' => $outcome] + $reason + $context,
        );

        return $reference;
    }

    /**
     * The current database time (shown on result screens).
     */
    public function now(): string
    {
        return $this->db->now();
    }

    /**
     * Count one search against both limits; audits the lockout when this search used up a limit.
     */
    private function count(AuthUser $user, string $kind): void
    {
        if ($kind === 'landlord') {
            return; // the landlord lookup keeps its own buckets (TenantLookupService::countLookup)
        }
        $ip = $this->context->ip();
        foreach ($this->keys($user) as $bucket => $key) {
            if ($this->limiter->hit($bucket, $key, $ip)) {
                $this->audit->record('lookup.lockout', 'user', $user->id, Audit::OUTCOME_DENIED, context: [
                    'bucket' => $bucket,
                    'kind' => $kind,
                ]);
            }
        }
    }

    /**
     * @return array<string, string> bucket => key
     */
    private function keys(AuthUser $user): array
    {
        $keys = [self::BUCKET_USER => $this->limiter->keyGlobal('lookup-user:' . $user->id)];
        if ($user->institutionId !== null) {
            $keys[self::BUCKET_INSTITUTION] = $this->limiter->keyGlobal('lookup-institution:' . $user->institutionId);
        }

        return $keys;
    }
}
