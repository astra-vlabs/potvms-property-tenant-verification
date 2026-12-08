<?php

declare(strict_types=1);

namespace App\Services\Guards;

use App\Core\AuthUser;

/**
 * Record-level policy for certificates, their consent codes and the verification records
 * made against them (§4.3, §5.6, §5.7).
 *
 * Abilities:
 *   view, download   the holder (tenant) only; administrators see certificates through the
 *                    request they decided (VerificationRequestGuard)
 *   manage_consent   the holder only (record: certificate or consent row with tenant_user_id)
 *   issue, revoke, list   platform administrator (list: every certificate, references and statuses only)
 *   verify           an institution verifier whose institution has a verification access
 *                    level (validity or confirmation); investigative, oversight and none are
 *                    refused (record: ['institution_id' => ...] for the verifier's own institution)
 *   confirm_residence  as verify, but only the confirmation level (Level 2)
 *   view_record      a verifier of the institution that made the verification record
 */
final class CertificateGuard extends Guard
{
    /** Institution access levels that may use the verification workspace. */
    public const VERIFY_LEVELS = ['validity', 'confirmation'];

    /**
     * @param array<string, mixed> $record
     */
    public function can(AuthUser $user, string $ability, array $record): bool
    {
        return match ($ability) {
            'view', 'download', 'manage_consent' => $this->isHolder($user, $record),
            'issue', 'revoke', 'list' => $user->isPlatformAdmin(),
            'verify' => $this->isVerifier($user, $record) && in_array($user->accessLevel, self::VERIFY_LEVELS, true),
            'confirm_residence' => $this->isVerifier($user, $record) && $user->accessLevel === 'confirmation',
            'view_record' => $this->isVerifier($user, $record),
            default => false,
        };
    }

    /**
     * @param array<string, mixed> $record
     */
    private function isHolder(AuthUser $user, array $record): bool
    {
        return $user->isTenant() && isset($record['tenant_user_id']) && $record['tenant_user_id'] === $user->id;
    }

    /**
     * A verifier acting for the institution the record belongs to.
     *
     * @param array<string, mixed> $record
     */
    private function isVerifier(AuthUser $user, array $record): bool
    {
        return $user->isInstitution(AuthUser::INSTITUTION_VERIFIER)
            && $user->institutionId !== null
            && ($record['institution_id'] ?? null) === $user->institutionId;
    }
}
