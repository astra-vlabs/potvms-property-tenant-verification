<?php

declare(strict_types=1);

namespace App\Services\Guards;

use App\Core\AuthUser;

/**
 * Record-level rules for tenant conduct ratings (§5.10, §12.3 "Malicious bad rating").
 *
 * Abilities and the record each one expects:
 *   list_given        landlord workspace list (record ignored): a landlord bound to an institution
 *   list_own          tenant workspace list (record ignored): a tenant
 *   list_queue        moderation / dispute queues (record ignored): platform admin
 *   create            a tenancies row: only the landlord institution that was party to the
 *                     tenancy (tenancies.landlord_institution_id) may rate it
 *   view              a ratings row joined with tenant_user_id: the rating institution, the
 *                     rated tenant, or a platform admin
 *   reply, dispute    a ratings row joined with tenant_user_id: only the rated tenant
 *   moderate,
 *   resolve_dispute   a ratings row: platform admin only
 *
 * [Blueprint decision] The rating belongs to the institution recorded on the tenancy, not to
 * the property's current manager: after a management change the new manager did not have the
 * relationship with that tenant and so may neither rate nor read the old rating.
 */
final class RatingGuard extends Guard
{
    /**
     * @param array<string, mixed> $record
     */
    public function can(AuthUser $user, string $ability, array $record): bool
    {
        return match ($ability) {
            'list_given' => $this->isLandlordWithInstitution($user),
            'list_own' => $user->isTenant(),
            'list_queue', 'moderate', 'resolve_dispute' => $user->isPlatformAdmin(),
            'create' => $this->isRatingInstitution($user, $record),
            'view' => $user->isPlatformAdmin() || $this->isRatingInstitution($user, $record) || $this->isRatedTenant($user, $record),
            'reply', 'dispute' => $this->isRatedTenant($user, $record),
            default => false,
        };
    }

    private function isLandlordWithInstitution(AuthUser $user): bool
    {
        return $user->isLandlord() && $user->institutionId !== null;
    }

    /**
     * @param array<string, mixed> $record
     */
    private function isRatingInstitution(AuthUser $user, array $record): bool
    {
        return $this->isLandlordWithInstitution($user)
            && isset($record['landlord_institution_id'])
            && (string) $record['landlord_institution_id'] === $user->institutionId;
    }

    /**
     * @param array<string, mixed> $record
     */
    private function isRatedTenant(AuthUser $user, array $record): bool
    {
        return $user->isTenant()
            && isset($record['tenant_user_id'])
            && (string) $record['tenant_user_id'] === $user->id;
    }
}
