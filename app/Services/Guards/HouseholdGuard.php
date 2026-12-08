<?php

declare(strict_types=1);

namespace App\Services\Guards;

use App\Core\AuthUser;

/**
 * Record-level rules for households, memberships and household proofs of residence
 * (new-upgrade/IMPLEMENTATION-PLAN.md §1 A6, §5 TC44).
 *
 * Abilities (the record is a households row carrying head_user_id, unless stated):
 *   create           the tenant creating a household for themselves (record: their tenant_profiles row)
 *   view             the head of household, or a platform administrator
 *   manage           the head only: add and delist members, dissolve, move to a new tenancy, generate a proof
 *   download_por     the head, or a platform administrator (record: a household_por row with head_user_id)
 *   view_membership  a tenant looking at their own membership in someone else's household
 *                    (record: ['member_profile_user_id' => ...]; the limited view)
 *   verify, mandate_delist, search, list   platform administrator only
 *   generate_member_por  an individual proof of residence for one member (record: a households row with head_user_id
 *                    plus member_user_id, the account linked to that membership or null): the head (any member), a
 *                    platform administrator, or the member's own linked tenant account (themself only)
 *   download_member_por  the same people (record: a household_member_por row with head_user_id and member_user_id)
 *
 * The household panel shown on other records' pages (HouseholdPanelService; the host page's own guard has already
 * passed). The record is a HouseholdPanelRepository row (head_user_id, landlord_institution_id):
 *   panel_full         every member in full (names, ages, masked identity numbers, periods): the head, a platform
 *                      administrator, or a landlord whose institution manages the tenancy the household is registered in
 *   panel_summary      reference, member count and city only: any other landlord (the tenant's household lives in a
 *                      tenancy another landlord manages)
 *   panel_investigative  a police officer inside an approved, in-scope case (InvestigativeCaseService decides the scope)
 *   panel_composition  size, relationships and age bands, never a name: a verifier (consented lookup) or a landlord
 *                      vetting a prospective tenant
 *
 * Landlords, institutions and other tenants reach nothing here (403, audited by the kernel).
 */
final class HouseholdGuard extends Guard
{
    /**
     * @param array<string, mixed> $record
     */
    public function can(AuthUser $user, string $ability, array $record): bool
    {
        $isHead = $user->isTenant() && isset($record['head_user_id']) && $record['head_user_id'] === $user->id;

        return match ($ability) {
            'create' => $user->isTenant() && isset($record['user_id']) && $record['user_id'] === $user->id,
            'view' => $isHead || $user->isPlatformAdmin(),
            'manage' => $isHead,
            'download_por' => $isHead || $user->isPlatformAdmin(),
            'view_membership' => $user->isTenant() && isset($record['member_profile_user_id']) && $record['member_profile_user_id'] === $user->id,
            'verify', 'mandate_delist', 'search', 'list' => $user->isPlatformAdmin(),
            'generate_member_por', 'download_member_por' => $isHead || $user->isPlatformAdmin()
                || ($user->isTenant() && isset($record['member_user_id']) && $record['member_user_id'] === $user->id),
            'panel_full' => $isHead || $user->isPlatformAdmin() || ($user->isLandlord() && $user->institutionId !== null
                && isset($record['landlord_institution_id']) && $record['landlord_institution_id'] === $user->institutionId),
            'panel_summary' => $user->isLandlord(),
            'panel_investigative' => $user->isInstitution('officer'),
            'panel_composition' => $user->isLandlord() || $user->isInstitution('verifier'),
            default => false,
        };
    }
}
