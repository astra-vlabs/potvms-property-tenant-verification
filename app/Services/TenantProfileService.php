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
use App\Repositories\IdentityChangeRequestRepository;
use App\Repositories\TenantProfileRepository;
use App\Services\Guards\TenantProfileGuard;

/**
 * Tenant identity profile and trust tiers (§5.4). Owned by the Accounts & Identity module.
 *
 * Trust tiers only move up through defined events:
 *   pending → identity_checked            admin reviews the identity document
 *   identity_checked → tenancy_confirmed  a tenancy becomes active (both sides confirmed)
 *   * → biometric_verified                phase 3 national-registry integration
 *
 * A tenant can never edit an identity field directly; every change is a request that an
 * administrator approves or rejects (IdentityReviewService).
 */
final class TenantProfileService
{
    public const TIER_ORDER = ['pending' => 0, 'identity_checked' => 1, 'tenancy_confirmed' => 2, 'biometric_verified' => 3];

    /** §5.4 trust tier table: meaning and how each tier is reached. */
    public const TIERS = [
        'pending' => ['Account exists, identity not yet confirmed', 'Registration'],
        'identity_checked' => ['National ID or passport reviewed against the uploaded document', 'Administrator review of your uploaded ID'],
        'tenancy_confirmed' => [
            'Identity checked and at least one active tenancy confirmed by both parties',
            'Your landlord creates a tenancy and you confirm it',
        ],
        'biometric_verified' => ['Identity matched biometrically with the national registry', 'Future national registry integration'],
    ];

    /** Identity fields a tenant may ask to change, with display labels. */
    public const CHANGE_FIELDS = ['full_name' => 'Full name', 'national_id' => 'National ID number', 'passport' => 'Passport number'];

    /** Zimbabwean national ID after normalisation, e.g. "63-123456 A 42" → 63123456A42. */
    private const NATIONAL_ID_PATTERN = '/^\d{8,9}[A-Z]\d{2}$/';

    /** Passport number after normalisation: 6–12 letters and digits. */
    private const PASSPORT_PATTERN = '/^[A-Z0-9]{6,12}$/';

    public function __construct(
        private readonly TenantProfileRepository $profiles,
        private readonly Audit $audit,
        private readonly Database $db,
        private readonly IdentityChangeRequestRepository $changes,
        private readonly TenantProfileGuard $guard,
        private readonly Crypto $crypto,
        private readonly Hasher $hasher,
    ) {
    }

    /**
     * CONTRACT (called by TenancyService when a tenant confirms a tenancy, inside its
     * transaction): raise identity_checked → tenancy_confirmed. A 'pending' identity is not
     * raised (the identity must be checked first); higher tiers are never lowered.
     */
    public function markTenancyConfirmed(string $tenantProfileId): void
    {
        $this->db->transaction(function () use ($tenantProfileId): void {
            $profile = $this->profiles->findForUpdate($tenantProfileId);
            if ($profile === null || $profile['trust_tier'] !== 'identity_checked') {
                return;
            }
            $this->profiles->updateTrustTier($tenantProfileId, 'tenancy_confirmed');
            $this->audit->record(
                'tenant.trust_tier_changed',
                'tenant_profile',
                $tenantProfileId,
                context: ['from' => 'identity_checked', 'to' => 'tenancy_confirmed', 'trigger' => 'tenancy_confirmed'],
            );
        });
    }

    /**
     * The signed-in tenant's own profile (FR5): decrypted name, masked identity numbers, trust
     * tier and change-request history. Audited as tenant.profile.view.
     *
     * @return array{profile: array<string, mixed>, requests: list<array<string, mixed>>}
     */
    public function ownProfile(AuthUser $tenant): array
    {
        $profile = $this->profileOf($tenant);
        $this->guard->authorize($tenant, 'view', $profile);

        return $this->db->transaction(function () use ($profile): array {
            $requests = $this->changes->forProfile((string) $profile['id']);
            $this->audit->record('tenant.profile.view', 'tenant_profile', (string) $profile['id']);

            return ['profile' => $this->present($profile), 'requests' => $requests];
        });
    }

    /**
     * Ask for an identity field to be changed (§5.4: never a direct edit). One pending request
     * per field at a time; the new value must differ from the current one and be well formed.
     * [Decision] Whether another profile already holds a proposed identity number is NOT
     * checked here, so every well-formed request gets the same answer (no existence oracle);
     * the administrator sees the clash at review and rejects with a neutral note.
     *
     * @return array{tvms_reference: string, submitted_at: string, field: string}
     * @throws ValidationException
     */
    public function requestChange(AuthUser $tenant, string $field, string $newValue, string $reason): array
    {
        $profile = $this->profileOf($tenant);
        $this->guard->authorize($tenant, 'request_change', $profile);
        $back = '/tenant/profile';
        if (!isset(self::CHANGE_FIELDS[$field])) {
            throw ValidationException::withMessage('field', 'Choose which identity detail to change.', $back);
        }
        $newValue = trim((string) preg_replace('/\s+/u', ' ', $newValue));
        $profileId = (string) $profile['id'];

        $hash = null;
        if ($field === 'full_name') {
            if (mb_strlen($newValue) < 3) {
                throw ValidationException::withMessage('new_value', 'Enter the full name as it appears on your identity document.', $back);
            }
            if ($this->crypto->decrypt((string) $profile['full_name_encrypted']) === $newValue) {
                throw ValidationException::withMessage('new_value', 'The new value is the same as the one on your profile.', $back);
            }
        } else {
            $kind = $field === 'national_id' ? Hasher::KIND_NATIONAL_ID : Hasher::KIND_PASSPORT;
            $valid = $field === 'national_id' ? self::isValidNationalId($newValue) : self::isValidPassport($newValue);
            if (!$valid) {
                $message = $field === 'national_id'
                    ? 'Enter a national ID in the format 63-123456 A 42.'
                    : 'Enter a passport number of 6 to 12 letters and digits.';
                throw ValidationException::withMessage('new_value', $message, $back);
            }
            $hash = $this->hasher->lookup($newValue, $kind);
            $column = $field === 'national_id' ? 'national_id_hash' : 'passport_hash';
            // A number kept as an identity-conflict claim (RegistrationService) is "the one on
            // your profile" too, so this answer is the same whether or not it is in conflict.
            $current = $profile[$column] ?? (($profile['claimed_identity_kind'] ?? null) === $field ? $profile['claimed_identity_hash'] : null);
            if ($current === $hash) {
                throw ValidationException::withMessage('new_value', 'The new value is the same as the one on your profile.', $back);
            }
            // No "already registered to another profile" check here: that answer would let any
            // tenant test whether an identity number exists in POTVMS. The administrator's
            // approval refuses a number another profile holds (IdentityReviewService).
        }

        return $this->db->transaction(function () use ($profile, $profileId, $field, $newValue, $reason, $hash, $back): array {
            if ($this->changes->hasPendingForField($profileId, $field)) {
                throw ValidationException::withMessage(
                    'field',
                    'You already have a pending request for this detail. Wait for the administrator\'s decision.',
                    $back,
                );
            }
            $id = Uuid::v4();
            $this->changes->insert([
                'id' => $id,
                'tenant_profile_id' => $profileId,
                'field' => $field,
                'new_value_encrypted' => $this->crypto->encrypt($newValue),
                'reason' => mb_substr($reason, 0, 255),
                'status' => 'pending',
            ]);
            $this->audit->record(
                'identity.change.request',
                'identity_change_request',
                $id,
                queryDigest: $hash !== null ? $this->hasher->digest(['hash' => $hash]) : null,
                context: ['tenant_profile_id' => $profileId, 'field' => $field],
            );

            return ['tvms_reference' => (string) $profile['tvms_reference'], 'submitted_at' => $this->db->now(), 'field' => $field];
        });
    }

    /**
     * One of the tenant's own change requests (the proposed identity number is shown masked).
     * Another tenant's request is refused by the guard (403, audited by the kernel).
     *
     * @return array{request: array<string, mixed>, tvms_reference: string}
     */
    public function ownChangeRequest(AuthUser $tenant, string $requestId): array
    {
        $request = $this->changes->find($requestId) ?? throw HttpException::notFound();
        $profile = $this->profiles->find((string) $request['tenant_profile_id']) ?? throw HttpException::notFound();
        $this->guard->authorize($tenant, 'request_change', $profile);

        return $this->db->transaction(function () use ($request, $profile): array {
            $value = $this->crypto->decrypt((string) $request['new_value_encrypted']);
            unset($request['new_value_encrypted']);
            $request['new_value_display'] = $request['field'] === 'full_name' ? $value : self::mask($value);
            $this->audit->record('identity.change.view', 'identity_change_request', (string) $request['id']);

            return ['request' => $request, 'tvms_reference' => (string) $profile['tvms_reference']];
        });
    }

    /**
     * Whether a national ID is well formed (after normalisation).
     */
    public static function isValidNationalId(string $value): bool
    {
        return preg_match(self::NATIONAL_ID_PATTERN, Hasher::normalise($value, Hasher::KIND_NATIONAL_ID)) === 1;
    }

    /**
     * Whether a passport number is well formed (after normalisation).
     */
    public static function isValidPassport(string $value): bool
    {
        return preg_match(self::PASSPORT_PATTERN, Hasher::normalise($value, Hasher::KIND_PASSPORT)) === 1;
    }

    /**
     * Mask an identity number, keeping only the last characters: "63-123456 A 42" → "••••••••A42".
     */
    public static function mask(?string $value, int $visible = 3): string
    {
        if ($value === null || $value === '') {
            return '—';
        }
        $normalised = Hasher::normalise($value, Hasher::KIND_NATIONAL_ID);
        $length = strlen($normalised);
        if ($length <= $visible) {
            return str_repeat('•', $length);
        }

        return str_repeat('•', $length - $visible) . substr($normalised, -$visible);
    }

    /**
     * @return array<string, mixed>
     */
    private function profileOf(AuthUser $tenant): array
    {
        return $this->profiles->findByUserId($tenant->id) ?? throw HttpException::notFound('No identity profile is linked to this account.');
    }

    /**
     * Decrypt what the profile page shows; identity numbers are masked, ciphertext is dropped.
     *
     * @param array<string, mixed> $profile
     * @return array<string, mixed>
     */
    private function present(array $profile): array
    {
        return [
            'tvms_reference' => $profile['tvms_reference'],
            'full_name' => $this->crypto->decrypt((string) $profile['full_name_encrypted']),
            'national_id_masked' => $profile['national_id_encrypted'] !== null
                ? self::mask($this->crypto->decrypt((string) $profile['national_id_encrypted'])) : null,
            'passport_masked' => $profile['passport_encrypted'] !== null
                ? self::mask($this->crypto->decrypt((string) $profile['passport_encrypted'])) : null,
            'trust_tier' => $profile['trust_tier'],
            'identity_checked_at' => $profile['identity_checked_at'],
            'identity_review_note' => $profile['identity_review_note'] ?? null,
            'identity_reviewed_at' => $profile['identity_reviewed_at'] ?? null,
            'created_at' => $profile['created_at'],
        ];
    }
}
