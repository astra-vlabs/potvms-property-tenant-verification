<?php

declare(strict_types=1);

namespace App\Services\Guards;

use App\Core\AuthUser;

/**
 * Record-level policy for properties and their units (POTVMS.md §4.2, §5.3, §8.3).
 *
 * Abilities:
 *   list      a landlord lists their own institution's portfolio (the record passed is
 *             ['managed_by_institution_id' => <institution being listed>]); an admin lists all
 *   create    a landlord registers a property for their own institution
 *   view      the managing institution's landlords, or a platform administrator
 *   update    the managing institution's landlords only ("only the managing institution's
 *             landlords can edit a property"; administrators manage accounts, not portfolios)
 *   manage_units  same as update
 *   review    platform administrator only (endorsement queue)
 *   endorse / reject / transfer  platform administrator only (prototype stand-in for the council)
 *   recommit  platform administrator only: re-commits an edited property on chain with the administrator's own
 *             wallet (the contract locks an endorsed property for its manager; CHAIN-ARCHITECTURE.md §18)
 *   council_list / council_view / council_endorse  a council endorser (institution role 'endorser',
 *             docs/CHAIN-ARCHITECTURE.md §2 C9): the queue, one property's attested facts, and the
 *             endorsement it signs on chain with its own wallet. Register-wide: the register has no
 *             jurisdiction data, so a council sees every property awaiting endorsement.
 *
 * The comparison is always against the property's CURRENT managed_by_institution_id, so a
 * management transfer immediately removes the previous institution's access.
 */
final class PropertyGuard extends Guard
{
    private const LANDLORD_ABILITIES = ['list', 'create', 'view', 'update', 'manage_units'];
    private const ADMIN_ABILITIES = ['list', 'view', 'review', 'endorse', 'reject', 'transfer', 'recommit'];
    private const COUNCIL_ABILITIES = ['council_list', 'council_view', 'council_endorse'];

    /**
     * @param array<string, mixed> $record a properties row (or a stub carrying managed_by_institution_id)
     */
    public function can(AuthUser $user, string $ability, array $record): bool
    {
        if ($user->isPlatformAdmin()) {
            return in_array($ability, self::ADMIN_ABILITIES, true);
        }

        if ($user->isInstitution(AuthUser::INSTITUTION_ENDORSER)) {
            return $user->institutionId !== null && in_array($ability, self::COUNCIL_ABILITIES, true);
        }

        if ($user->isLandlord() && in_array($ability, self::LANDLORD_ABILITIES, true)) {
            $managedBy = $record['managed_by_institution_id'] ?? null;

            return $user->institutionId !== null
                && is_string($managedBy)
                && hash_equals($managedBy, $user->institutionId);
        }

        return false;
    }
}
