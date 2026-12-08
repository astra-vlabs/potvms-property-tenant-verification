<?php

declare(strict_types=1);

namespace App\Services\Lookups;

use App\Core\AuthUser;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Hasher;
use App\Core\ValidationException;
use App\Repositories\TenantProfileRepository;
use App\Services\Guards\LookupGuard;
use App\Services\InvestigativeAccessService;
use App\Services\InvestigativeCaseService;

/**
 * ZRP "Person lookup" (/zrp/lookup; new-upgrade/LOOKUPS-PLAN.md). It shows nothing by itself: it **starts** the
 * existing supervised investigative request (FR13–FR16), pre-filled for one person with the full residence scope,
 * and the officer then sees the request awaiting a different supervisor. Once approved, the case view shows the full
 * residence timeline, household memberships included (InvestigativeCaseService, tenancy_history scope). Urgent
 * lookups raise the existing `urgent` flag on the request.
 *
 * The person is named by national ID, passport or POTVMS reference. A reference is turned into the identity number
 * of the profile that holds it, so the subject is re-resolved by its hash on every case view like any other (the
 * identity-checked, active-account rule still applies there). An unknown reference is stored as a subject that can
 * never match: the officer gets the same answer either way (no oracle before approval), and the case reads "No
 * POTVMS record" once approved.
 *
 * Audited twice in effect: zrp.request.submit by InvestigativeAccessService (the request), and lookup.zrp.search here
 * (the lookup, outcome success with result `submitted`), with the query as a keyed digest only.
 */
final class ZrpLookupService
{
    public const TYPES = ['national_id', 'passport', 'reference'];
    public const REDIRECT = '/zrp/lookup';

    private const REFERENCE_PATTERN = '/^TV-?([A-Z0-9]{4})-?([A-Z0-9]{4})$/';

    public function __construct(
        private readonly LookupRecorder $recorder,
        private readonly InvestigativeAccessService $access,
        private readonly InvestigativeCaseService $cases,
        private readonly TenantProfileRepository $profiles,
        private readonly Crypto $crypto,
        private readonly Hasher $hasher,
        private readonly Database $db,
    ) {
    }

    /**
     * The lookup form: purposes, scopes and the expiry limits of a request.
     *
     * @return array<string, mixed>
     */
    public function form(AuthUser $officer): array
    {
        $this->recorder->authorize($officer, LookupGuard::ZRP);

        return ['purposes' => $this->recorder->purposes('zrp')] + $this->access->formDefaults($officer);
    }

    /**
     * Start a supervised request for one person.
     *
     * @param array<string, mixed> $input validated fields (Zrp\LookupController::store)
     * @return array{id: string, reference: string, submitted_at: string, lookup_reference: string, urgent: bool,
     *     chain: array{prepared: bool, anchor_id: string|null, reason: string|null, message: string|null}}
     */
    public function start(AuthUser $officer, array $input): array
    {
        $this->recorder->authorize($officer, LookupGuard::ZRP);
        $purpose = $this->recorder->purpose('zrp', (string) $input['purpose_code'], (string) ($input['lawful_purpose'] ?? ''), self::REDIRECT);
        $this->recorder->assertNotThrottled($officer);
        $type = (string) $input['subject_type'];
        if (!in_array($type, self::TYPES, true)) {
            throw ValidationException::withMessage('subject_type', 'Choose national ID, passport or POTVMS reference.', self::REDIRECT);
        }
        [$subject, $normalised] = $this->subject($type, (string) $input['subject_identifier']);
        $subject['label'] = trim((string) ($input['subject_label'] ?? '')) === ''
            ? ($type === 'reference' ? 'Person by POTVMS reference' : 'Person of interest')
            : (string) $input['subject_label'];
        $digest = $this->hasher->digest(['by' => $type, 'query' => $normalised]);

        $request = $this->access->submit($officer, $input, [$subject], self::REDIRECT);
        $urgent = (bool) ($input['urgent'] ?? false);
        if ($urgent) {
            $this->cases->raiseFlag($officer, $request['id'], 'urgent', 'Marked urgent on the person lookup.');
        }
        $lookupReference = $this->db->transaction(fn (): string => $this->recorder->record(
            $officer,
            'zrp',
            $type,
            ['code' => $purpose['code'], 'label' => $purpose['label'], 'text' => null],
            'submitted',
            $digest,
            InvestigativeAccessService::AUDIT_SUBJECT,
            $request['id'],
            ['request_reference' => $request['reference'], 'urgent' => $urgent],
            $request['id'],
        ));

        return $request + ['lookup_reference' => $lookupReference, 'urgent' => $urgent];
    }

    /**
     * Resolve the typed identifier into a request subject (InvestigativeAccessService::resolveSubject shape).
     *
     * @return array{0: array<string, mixed>, 1: string} [subject, normalised query for the digest]
     */
    private function subject(string $type, string $identifier): array
    {
        if ($type !== 'reference') {
            $error = $this->access->subjectIdentifierError($type, $identifier);
            if ($error !== null) {
                throw ValidationException::withMessage('subject_identifier', $error, self::REDIRECT);
            }
            $resolved = $this->access->resolveSubject($type, $identifier);

            return [$resolved, $resolved['normalised']];
        }
        $compact = strtoupper((string) preg_replace('/\s+/', '', trim($identifier)));
        if (preg_match(self::REFERENCE_PATTERN, $compact, $parts) !== 1) {
            throw ValidationException::withMessage('subject_identifier', 'A POTVMS reference looks like TV-7K3Q-9XPA.', self::REDIRECT);
        }
        $reference = 'TV-' . $parts[1] . '-' . $parts[2];
        $profile = $this->profiles->findByReference($reference);
        if ($profile !== null && $profile['national_id_encrypted'] !== null) {
            return [$this->access->resolveSubject('national_id', $this->crypto->decrypt((string) $profile['national_id_encrypted'])), $reference];
        }
        if ($profile !== null && $profile['passport_encrypted'] !== null) {
            return [$this->access->resolveSubject('passport', $this->crypto->decrypt((string) $profile['passport_encrypted'])), $reference];
        }
        // No profile holds this reference: a subject whose hash can never match a national ID (a reference is not one).
        $normalised = Hasher::normalise($reference, Hasher::KIND_NATIONAL_ID);

        return [[
            'type' => 'national_id',
            'normalised' => $normalised,
            'national_id_hash' => $this->hasher->lookup($normalised, Hasher::KIND_NATIONAL_ID),
            'passport_hash' => null,
            'profile_id' => null,
            'digest' => $this->hasher->digest(['subject' => Hasher::KIND_NATIONAL_ID . ':' . $normalised]),
        ], $reference];
    }
}
