<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AuthUser;
use App\Core\Database;
use App\Core\Hasher;
use App\Core\HttpException;
use App\Core\Reference;
use App\Core\RequestContext;
use App\Core\Uuid;
use App\Core\ValidationException;
use App\Repositories\CertificateRepository;
use App\Repositories\SettingsRepository;
use App\Repositories\VerificationRecordRepository;
use App\Services\Guards\CertificateGuard;

/**
 * Institutional verification (§4.3, §5.7, §6.2; FR7, FR8, FR9, TC07, TC15).
 *
 * Flow (security before retrieval, audit before response):
 *   role (route) → access level (guard) → required fields + controlled purpose → consent
 *   throttle → look up by certificate reference or QR token hash → outcome → verification
 *   record + audit entry in one transaction (also on no match) → output shaped by level.
 *
 * Levels:
 *   validity      certificate valid / expired / revoked / no match, reference and dates only.
 *   confirmation  the same, plus — with the customer's national ID and the tenant's consent
 *                 code — whether that person currently resides at the certified property.
 *   anything else (none, investigative, oversight) is refused with 403.
 *
 * Outcomes use the controlled list. [Decision — the list has no "certificate valid" value]
 * a Level 1 check of a currently valid certificate records `verified_current` (the
 * certificate is verified as current); screens label it "Certificate valid" when no consent
 * was used. With consent: tenancy active and certificate valid → verified_current; tenancy
 * ended or terminated → verified_historical; tenancy active but certificate revoked/expired
 * → certificate_revoked / certificate_expired; any consent or national ID mismatch →
 * not_verified, with no detail of which part failed. A tenancy whose start date is still in
 * the future is never current residence: not_verified.
 *
 * The address and city shown on a confirmation are those frozen on the certificate at issue,
 * never the property's current columns.
 */
final class InstitutionVerificationService
{
    public const LEVEL_VALIDITY = 'validity';
    public const LEVEL_CONFIRMATION = 'confirmation';

    private const PER_PAGE = 25;

    /** Applied to the upper-cased input with whitespace removed; hyphens optional. */
    private const REFERENCE_PATTERN = '/^POR-?(\d{4})-?([A-Z0-9]{4,12})$/';

    public function __construct(
        private readonly CertificateRepository $certificates,
        private readonly VerificationRecordRepository $records,
        private readonly SettingsRepository $settings,
        private readonly CertificateService $certificateService,
        private readonly ConsentService $consents,
        private readonly CertificateGuard $guard,
        private readonly RateLimiter $limiter,
        private readonly RequestContext $context,
        private readonly Hasher $hasher,
        private readonly Audit $audit,
        private readonly Database $db,
    ) {
    }

    /**
     * Institution dashboard: counts by outcome and the most recent checks (own institution only).
     *
     * @return array{counts: array<string, int>, total: int, recent: list<array<string, mixed>>, level: string}
     */
    public function dashboard(AuthUser $user): array
    {
        $this->authorizeWorkspace($user);

        return $this->db->transaction(function () use ($user): array {
            $institutionId = (string) $user->institutionId;
            $counts = $this->records->outcomeCounts($institutionId);
            $recent = $this->visible($user, $this->records->forInstitution($institutionId, null, 8, 0));
            $this->audit->record('verification_record.list', 'institution', $institutionId, context: [
                'view' => 'dashboard',
                'count' => count($recent),
            ]);

            return ['counts' => $counts, 'total' => array_sum($counts), 'recent' => $recent, 'level' => (string) $user->accessLevel];
        });
    }

    /**
     * What the verify form needs: the controlled purposes and this institution's level.
     *
     * @return array{purposes: list<array{code: string, label: string, requires_text: int}>, level: string}
     */
    public function form(AuthUser $user): array
    {
        $this->authorizeWorkspace($user);

        return ['purposes' => $this->settings->activePurposes(), 'level' => (string) $user->accessLevel];
    }

    /**
     * Run one verification. Always creates a verification record and an audit entry (TC07).
     *
     * @param array{certificate: string, purpose_code: string, purpose_text: string|null,
     *     national_id: string|null, consent_code: string|null} $input
     * @return array<string, mixed> the result to display (reference, timestamp, outcome and
     *     only the fields this institution's level may see)
     */
    public function verify(AuthUser $user, array $input): array
    {
        // 1. Security checks before any search (§5.7).
        $this->authorizeWorkspace($user);
        [$purposeCode, $purposeText, $purposeLabel] = $this->purpose($input['purpose_code'], $input['purpose_text'] ?? null);
        $withConsent = $this->wantsConsent($user, $input);
        if ($withConsent) {
            $this->guard->authorize($user, 'confirm_residence', ['institution_id' => $user->institutionId]);
            $this->assertConsentNotThrottled($user);
        }
        $identifier = $this->parseIdentifier($input['certificate']);

        return $this->db->transaction(function () use ($user, $input, $withConsent, $identifier, $purposeCode, $purposeText, $purposeLabel): array {
            // 2. Look up by an approved identifier only.
            $certificate = $identifier['type'] === 'certificate_reference'
                ? $this->certificates->findDetailedByReference($identifier['value'])
                : $this->certificates->findDetailedByTokenHash($identifier['value']);
            $digest = ['lookup' => $identifier['type'], 'value' => $identifier['value']];

            // 3. Decide the outcome.
            if ($withConsent) {
                $digest['national_id_hash'] = $this->hasher->lookup((string) $input['national_id'], Hasher::KIND_NATIONAL_ID);
                $digest['consent_hash'] = $this->hasher->lookup((string) $input['consent_code'], Hasher::KIND_TOKEN);
                $outcome = $this->confirmationOutcome($user, $certificate, (string) $input['consent_code'], (string) $input['national_id']);
            } else {
                $outcome = $this->validityOutcome($certificate);
            }

            // 4. Verification record + audit entry, whatever the outcome.
            $recordId = Uuid::v4();
            $reference = Reference::make('VF');
            $queryDigest = $this->hasher->digest($digest);
            $lookupType = $withConsent ? 'consent' : $identifier['type'];
            $this->records->insert([
                'id' => $recordId,
                'reference' => $reference,
                'certificate_id' => $certificate === null ? null : (string) $certificate['id'],
                'tenant_profile_id' => $certificate === null ? null : (string) $certificate['tenant_profile_id'],
                'requester_user_id' => $user->id,
                'institution_id' => (string) $user->institutionId,
                'purpose_code' => $purposeCode,
                'purpose_text' => $purposeText,
                'lookup_type' => $lookupType,
                'query_digest' => $queryDigest,
                'outcome' => $outcome,
            ]);
            $this->audit->record(
                'verification.lookup',
                'verification_record',
                $recordId,
                match ($outcome) {
                    'no_match' => Audit::OUTCOME_NO_MATCH,
                    'not_verified' => Audit::OUTCOME_FAILED,
                    default => Audit::OUTCOME_SUCCESS,
                },
                $purposeCode . ($purposeText !== null ? ': ' . $purposeText : ''),
                $queryDigest,
                [
                    'outcome' => $outcome,
                    'lookup_type' => $lookupType,
                    'access_level' => $user->accessLevel,
                    'certificate_id' => $certificate === null ? null : (string) $certificate['id'],
                ],
            );

            // 5. Only the fields this level (and this outcome) may see.
            return $this->shape($reference, $outcome, $lookupType, $purposeLabel, $purposeText, $withConsent, $certificate);
        });
    }

    /**
     * The institution's verification history (never another institution's).
     *
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, per_page: int, outcome: string|null}
     */
    public function history(AuthUser $user, ?string $outcome, int $page): array
    {
        $this->authorizeWorkspace($user);
        if ($outcome !== null && !in_array($outcome, VerificationRecordRepository::OUTCOMES, true)) {
            $outcome = null;
        }
        $page = max(1, $page);

        return $this->db->transaction(function () use ($user, $outcome, $page): array {
            $institutionId = (string) $user->institutionId;
            $rows = $this->visible($user, $this->records->forInstitution($institutionId, $outcome, self::PER_PAGE, ($page - 1) * self::PER_PAGE));
            $total = $this->records->countForInstitution($institutionId, $outcome);
            $this->audit->record('verification_record.list', 'institution', $institutionId, context: [
                'view' => 'history',
                'outcome' => $outcome,
                'page' => $page,
                'count' => count($rows),
            ]);

            return ['rows' => $rows, 'total' => $total, 'page' => $page, 'per_page' => self::PER_PAGE, 'outcome' => $outcome];
        });
    }

    /**
     * Only verifiers of institutions with the validity or confirmation level may use the workspace.
     */
    private function authorizeWorkspace(AuthUser $user): void
    {
        $this->guard->authorize($user, 'verify', ['institution_id' => $user->institutionId]);
    }

    /**
     * Defence in depth: every listed record must pass the record-level rule, so a scoping bug
     * becomes a 403 instead of a leak.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function visible(AuthUser $user, array $rows): array
    {
        foreach ($rows as $row) {
            $this->guard->authorize($user, 'view_record', $row);
        }

        return $rows;
    }

    /**
     * Validate the stated purpose against the controlled list; "other" needs text.
     *
     * @return array{0: string, 1: string|null, 2: string} [code, text, label]
     */
    private function purpose(string $code, ?string $text): array
    {
        foreach ($this->settings->activePurposes() as $purpose) {
            if ($purpose['code'] !== $code) {
                continue;
            }
            if ((int) $purpose['requires_text'] === 1) {
                if ($text === null || trim($text) === '') {
                    throw ValidationException::withMessage('purpose_text', 'State the purpose of this check.', '/institution/verify');
                }

                return [$code, trim($text), (string) $purpose['label']];
            }

            return [$code, null, (string) $purpose['label']];
        }

        throw ValidationException::withMessage('purpose_code', 'Choose a purpose from the list.', '/institution/verify');
    }

    /**
     * A Level 2 institution asks the residence question when it supplies the national ID and
     * consent code (both, or neither). Level 1 institutions never do: any such fields they
     * send are ignored, so the output cannot rise above their level (TC15).
     *
     * @param array<string, mixed> $input
     */
    private function wantsConsent(AuthUser $user, array $input): bool
    {
        if ($user->accessLevel !== self::LEVEL_CONFIRMATION) {
            return false;
        }
        $nationalId = $input['national_id'] ?? null;
        $code = $input['consent_code'] ?? null;
        if ($nationalId === null && $code === null) {
            return false;
        }
        if ($nationalId === null || $code === null) {
            throw ValidationException::withMessage(
                $nationalId === null ? 'national_id' : 'consent_code',
                "To confirm residence enter both the customer's national ID and their consent code (or neither for a validity check).",
                '/institution/verify',
            );
        }

        return true;
    }

    /**
     * Refuse (429, audited by the kernel) while this verifier or this IP has too many failed consent checks.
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

    /**
     * Certificate reference (POR-YYYY-XXXXXX, typed in any case, with or without the hyphens,
     * spaces ignored) or a QR link / verify token (searched by its hash only).
     *
     * @return array{type: string, value: string}
     */
    private function parseIdentifier(string $raw): array
    {
        $value = trim($raw);
        $compact = strtoupper((string) preg_replace('/\s+/', '', $value));
        if (preg_match(self::REFERENCE_PATTERN, $compact, $parts) === 1) {
            return ['type' => 'certificate_reference', 'value' => 'POR-' . $parts[1] . '-' . $parts[2]];
        }

        return ['type' => 'qr_token', 'value' => $this->hasher->lookup(CertificateService::extractToken($value), Hasher::KIND_TOKEN)];
    }

    /**
     * @param array<string, mixed>|null $certificate
     */
    private function validityOutcome(?array $certificate): string
    {
        return match ($certificate['live_status'] ?? null) {
            null => 'no_match',
            'valid' => 'verified_current',
            'expired' => 'certificate_expired',
            default => 'certificate_revoked',
        };
    }

    /**
     * @param array<string, mixed>|null $certificate
     */
    private function confirmationOutcome(AuthUser $user, ?array $certificate, string $code, string $nationalId): string
    {
        if ($certificate === null) {
            return 'no_match';
        }
        if (!$this->consents->consumeForVerification($user, $certificate, $code, $nationalId)) {
            if ($this->limiter->hitFailure('consent', $this->context->ip(), $user->id)) {
                $this->audit->record('verification.consent_lockout', 'institution', (string) $user->institutionId, Audit::OUTCOME_DENIED, context: [
                    'bucket' => 'consent',
                ]);
            }

            return 'not_verified';
        }

        if ((int) ($certificate['tenancy_not_started'] ?? 0) === 1) {
            // Start date still in the future: nobody lives there under this tenancy yet.
            return 'not_verified';
        }

        return match ($certificate['tenancy_status']) {
            'ended', 'terminated' => 'verified_historical',
            'active' => match ($certificate['live_status']) {
                'valid' => 'verified_current',
                'expired' => 'certificate_expired',
                default => 'certificate_revoked',
            },
            default => 'not_verified',
        };
    }

    /**
     * Output shaped by level and outcome: no match and not verified reveal nothing; the
     * certified address appears only for a consented, current confirmation of a certificate
     * whose holder chose to disclose it.
     *
     * @param array<string, mixed>|null $certificate
     * @return array<string, mixed>
     */
    private function shape(
        string $reference,
        string $outcome,
        string $lookupType,
        string $purposeLabel,
        ?string $purposeText,
        bool $withConsent,
        ?array $certificate,
    ): array {
        $result = [
            'reference' => $reference,
            'checked_at' => date('Y-m-d H:i:s'),
            'outcome' => $outcome,
            'lookup_type' => $lookupType,
            'with_consent' => $withConsent,
            'purpose_label' => $purposeLabel,
            'purpose_text' => $purposeText,
            'certificate' => null,
            'residence' => null,
        ];
        if ($certificate === null || in_array($outcome, ['no_match', 'not_verified'], true)) {
            return $result;
        }
        $result['certificate'] = [
            'reference' => (string) $certificate['reference'],
            'issued_at' => (string) $certificate['issued_at'],
            'expires_at' => (string) $certificate['expires_at'],
            'status' => (string) $certificate['live_status'],
        ];
        if ($withConsent && $outcome === 'verified_current') {
            $disclosed = (int) $certificate['disclose_address'] === 1;
            $result['residence'] = [
                'disclosed' => $disclosed,
                'address' => $disclosed ? $this->certificateService->certifiedAddress($certificate) : null,
                'city' => (string) $certificate['certified_city'],
            ];
        }

        return $result;
    }
}
