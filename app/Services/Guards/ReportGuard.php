<?php

declare(strict_types=1);

namespace App\Services\Guards;

use App\Core\AuthUser;

/**
 * Record-level authorisation for reports and audit-log views (FR10, FR11; POTVMS.md §4.3, §5.12, §5.13).
 *
 * RoleMiddleware only proves the role class; this guard proves the scope:
 *
 * - audit.search / audit.export / report.oversight: platform administrators, and auditors whose
 *   institution holds the `oversight` access level. [Decision] An auditor attached to an institution
 *   without the oversight level (e.g. a bank's internal auditor) gets no platform-wide audit access
 *   until the administrator raises the institution's level (§4.3 "Oversight — audit bodies").
 * - report.management: platform administrators only (§5.12 management summary).
 * - report.institution: a verifier, for their own active institution only (record = institutions row).
 * - report.landlord: a landlord, for their own institution only (record = institutions row).
 * - report.landlord.property: a property currently managed by the landlord's institution.
 * - report.landlord.tenancy: a tenancy created under the landlord's institution
 *   (tenancies.landlord_institution_id). [Decision] Tenancies created by a previous managing
 *   institution are not disclosed to the new manager (minimum necessary disclosure, §1.3).
 * - report.tenant: the tenant's own identity profile (record = tenant_profiles row).
 */
final class ReportGuard extends Guard
{
    public const AUDIT_SEARCH = 'audit.search';
    public const AUDIT_EXPORT = 'audit.export';
    public const OVERSIGHT = 'report.oversight';
    public const MANAGEMENT = 'report.management';
    public const INSTITUTION = 'report.institution';
    public const LANDLORD = 'report.landlord';
    public const LANDLORD_PROPERTY = 'report.landlord.property';
    public const LANDLORD_TENANCY = 'report.landlord.tenancy';
    public const TENANT = 'report.tenant';

    /**
     * Decide whether the user may run a report or audit view over the given record.
     *
     * @param array<string, mixed> $record the row that scopes the report (see class docblock)
     */
    public function can(AuthUser $user, string $ability, array $record): bool
    {
        return match ($ability) {
            self::AUDIT_SEARCH, self::AUDIT_EXPORT, self::OVERSIGHT => $this->isOversight($user),
            self::MANAGEMENT => $user->isPlatformAdmin(),
            self::INSTITUTION => $user->isInstitution(AuthUser::INSTITUTION_VERIFIER)
                && $this->sameInstitution($user, $record['id'] ?? null)
                && ($record['status'] ?? null) === 'active',
            self::LANDLORD => $user->isLandlord() && $this->sameInstitution($user, $record['id'] ?? null),
            self::LANDLORD_PROPERTY => $user->isLandlord()
                && $this->sameInstitution($user, $record['managed_by_institution_id'] ?? null),
            self::LANDLORD_TENANCY => $user->isLandlord()
                && $this->sameInstitution($user, $record['landlord_institution_id'] ?? null),
            self::TENANT => $user->isTenant() && ($record['user_id'] ?? null) === $user->id,
            default => false,
        };
    }

    /**
     * Platform administrators and oversight-level auditors see the platform-wide audit trail.
     */
    private function isOversight(AuthUser $user): bool
    {
        return $user->isPlatformAdmin()
            || ($user->isInstitution(AuthUser::INSTITUTION_AUDITOR) && $user->accessLevel === 'oversight');
    }

    private function sameInstitution(AuthUser $user, mixed $institutionId): bool
    {
        return $user->institutionId !== null && is_string($institutionId) && hash_equals($user->institutionId, $institutionId);
    }
}
