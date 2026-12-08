<?php

declare(strict_types=1);

namespace App\Services\Guards;

use App\Core\AuthUser;

/**
 * Record-level rules for tenant identity profiles (§5.4, §8.3).
 *
 * Abilities (the record is a tenant_profiles row):
 *   view            the tenant who owns the profile, or a platform administrator reviewing it
 *   request_change  only the owning tenant (a change request is always the tenant's own act)
 *   review          only a platform administrator (identity checks and change decisions)
 *
 * Nobody else — landlords, institutions, other tenants — reaches a profile through this module.
 */
final class TenantProfileGuard extends Guard
{
    /**
     * @param array<string, mixed> $record tenant_profiles row
     */
    public function can(AuthUser $user, string $ability, array $record): bool
    {
        $owns = $user->isTenant() && isset($record['user_id']) && $record['user_id'] === $user->id;

        return match ($ability) {
            'view' => $owns || $user->isPlatformAdmin(),
            'request_change' => $owns,
            'review' => $user->isPlatformAdmin(),
            default => false,
        };
    }
}
