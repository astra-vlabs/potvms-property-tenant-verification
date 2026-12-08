<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AuthUser;
use App\Core\Database;
use App\Core\Hasher;
use App\Core\HttpException;
use App\Core\Uuid;
use App\Core\ValidationException;
use App\Repositories\CertificateRepository;
use App\Repositories\ConsentTokenRepository;
use App\Services\Guards\CertificateGuard;

/**
 * Tenant consent codes for Level 2 (confirmation) checks (§4.3, §5.7, §6.2).
 *
 * - A code is issued only for a currently valid certificate, by its holder.
 * - 8 characters from the unambiguous alphabet (Hasher::randomCode), shown to the tenant ONCE;
 *   only its HMAC (Hasher::KIND_TOKEN) is stored.
 * - Lifetime: Settings `consent_token_hours`; single use (max_uses 1).
 * - Optionally bound to one active confirmation-level institution; a bound code works only there.
 * - The holder can revoke a code that is still unused and unexpired.
 * - A scope the holder chooses (migration 195, new-upgrade/LOOKUPS-PLAN.md): `current` lets a Level 2 institution
 *   confirm current residence (as before); `history` also opens the city-level residence timeline of the customer
 *   lookup (/institution/lookup, CustomerLookupService). A history code works for a current check too.
 */
final class ConsentService
{
    public const CODE_LENGTH = 8;
    public const SCOPES = ['current', 'history'];

    public function __construct(
        private readonly ConsentTokenRepository $consents,
        private readonly CertificateRepository $certificates,
        private readonly CertificateGuard $guard,
        private readonly Hasher $hasher,
        private readonly Settings $settings,
        private readonly Audit $audit,
        private readonly Database $db,
    ) {
    }

    /**
     * Issue a consent code for one of the tenant's valid certificates.
     *
     * @return array{code: string, expires_at: string, institution_name: string|null, scope: string}
     */
    public function issue(AuthUser $user, string $certificateId, ?string $institutionId, string $scope = 'current'): array
    {
        if (!in_array($scope, self::SCOPES, true)) {
            throw ValidationException::withMessage('scope', 'Choose what the code allows.', '/tenant/certificates/' . $certificateId);
        }
        $outcome = $this->db->transaction(function () use ($user, $certificateId, $institutionId, $scope): array {
            $certificate = $this->certificates->findDetailed($certificateId) ?? throw HttpException::notFound('Certificate not found.');
            $this->guard->authorize($user, 'manage_consent', $certificate);
            if ($certificate['live_status'] !== 'valid') {
                $this->audit->record('consent.issue', 'certificate', $certificateId, Audit::OUTCOME_FAILED, context: [
                    'reason' => 'certificate_not_valid',
                ]);

                return ['error' => 'certificate', 'message' => 'A consent code can only be created for a valid certificate.'];
            }
            $institutionName = null;
            if ($institutionId !== null) {
                foreach ($this->consents->confirmationInstitutions() as $institution) {
                    if ($institution['id'] === $institutionId) {
                        $institutionName = $institution['name'];
                    }
                }
                if ($institutionName === null) {
                    $this->audit->record('consent.issue', 'certificate', $certificateId, Audit::OUTCOME_FAILED, context: [
                        'reason' => 'institution_not_eligible',
                    ]);

                    return [
                        'error' => 'institution_id',
                        'message' => 'Choose an institution from the list, or leave it open to any bank or authority.',
                    ];
                }
            }

            $code = Hasher::randomCode(self::CODE_LENGTH);
            $id = Uuid::v4();
            $expiresAt = date('Y-m-d H:i:s', time() + 3600 * $this->settings->int('consent_token_hours'));
            $this->consents->insert([
                'id' => $id,
                'tenant_profile_id' => (string) $certificate['tenant_profile_id'],
                'certificate_id' => $certificateId,
                'token_hash' => $this->hasher->lookup($code, Hasher::KIND_TOKEN),
                'institution_id' => $institutionId,
                'scope' => $scope,
                'expires_at' => $expiresAt,
                'max_uses' => 1,
            ]);
            $this->audit->record('consent.issue', 'consent_token', $id, context: [
                'certificate_id' => $certificateId,
                'bound_to_institution' => $institutionId !== null,
                'scope' => $scope,
                'expires_at' => $expiresAt,
            ]);

            return ['code' => self::format($code), 'expires_at' => $expiresAt, 'institution_name' => $institutionName, 'scope' => $scope];
        });
        if (isset($outcome['error'])) {
            throw ValidationException::withMessage(
                (string) $outcome['error'],
                (string) $outcome['message'],
                '/tenant/certificates/' . $certificateId,
            );
        }

        return $outcome;
    }

    /**
     * Holder revokes an unused, unexpired consent code.
     *
     * @return array<string, mixed> the consent row (for the redirect back to its certificate)
     */
    public function revoke(AuthUser $user, string $consentId): array
    {
        $outcome = $this->db->transaction(function () use ($user, $consentId): array {
            $consent = $this->consents->find($consentId) ?? throw HttpException::notFound('Consent code not found.');
            $this->guard->authorize($user, 'manage_consent', $consent);
            if (!$this->consents->revoke($consentId)) {
                $this->audit->record('consent.revoke', 'consent_token', $consentId, Audit::OUTCOME_FAILED, context: [
                    'reason' => 'consent_' . $consent['state'],
                ]);

                return ['error' => (string) $consent['state'], 'consent' => $consent];
            }
            $this->audit->record('consent.revoke', 'consent_token', $consentId, context: ['certificate_id' => (string) $consent['certificate_id']]);

            return ['consent' => $consent];
        });
        if (isset($outcome['error'])) {
            throw ValidationException::withMessage(
                'consent',
                'This consent code is ' . $outcome['error'] . ' and can no longer be revoked.',
                '/tenant/certificates/' . $outcome['consent']['certificate_id'],
            );
        }

        return $outcome['consent'];
    }

    /**
     * Level 2 check, called by InstitutionVerificationService inside its transaction: the code
     * must be active, issued for THIS certificate, bound to the verifier's institution (if bound
     * at all), and the national ID supplied must hash to the holder's. On success one use is
     * consumed. The caller learns only true/false, never which part failed.
     *
     * @param array<string, mixed> $certificate detailed certificate row (with tenant_national_id_hash)
     */
    public function consumeForVerification(AuthUser $verifier, array $certificate, string $code, string $nationalId): bool
    {
        $this->guard->authorize($verifier, 'confirm_residence', ['institution_id' => $verifier->institutionId]);
        $consent = $this->consents->findByHashForUpdate($this->hasher->lookup($code, Hasher::KIND_TOKEN));
        $consentOk = $consent !== null
            && $consent['state'] === 'active'
            && $consent['certificate_id'] === $certificate['id']
            && ($consent['institution_id'] === null || $consent['institution_id'] === $verifier->institutionId);
        $holderHash = (string) ($certificate['tenant_national_id_hash'] ?? '');
        $identityOk = $holderHash !== '' && hash_equals($holderHash, $this->hasher->lookup($nationalId, Hasher::KIND_NATIONAL_ID));
        if (!$consentOk || !$identityOk || $consent === null || !$this->consents->consume((string) $consent['id'])) {
            return false;
        }
        $this->audit->record('consent.use', 'consent_token', (string) $consent['id'], context: ['certificate_id' => (string) $certificate['id']]);

        return true;
    }

    /**
     * Display form of a code: ABCD-EFGH (the hyphen is ignored when it is typed back).
     */
    public static function format(string $code): string
    {
        return implode('-', str_split($code, 4));
    }
}
