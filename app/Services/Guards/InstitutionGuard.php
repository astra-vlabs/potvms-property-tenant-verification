<?php

declare(strict_types=1);

namespace App\Services\Guards;

use App\Core\AuthUser;

/**
 * Record-level rules for institutions (§4.2, §5.2, §8.3).
 *
 * Abilities (the record is an institutions row):
 *   view                        a platform administrator, or a member of that same institution
 *   create, update, suspend,
 *   reactivate, manage_users    a platform administrator only (institutions are never self-registered)
 *
 * A landlord or institution user of institution A is always refused institution B's record,
 * even with a valid identifier in the URL.
 */
final class InstitutionGuard extends Guard
{
    /**
     * @param array<string, mixed> $record institutions row (an empty array for "create")
     */
    public function can(AuthUser $user, string $ability, array $record): bool
    {
        if ($user->isPlatformAdmin()) {
            return in_array($ability, ['view', 'create', 'update', 'suspend', 'reactivate', 'manage_users'], true);
        }
        $member = $user->institutionId !== null && isset($record['id']) && $record['id'] === $user->institutionId;

        return $ability === 'view' && $member;
    }
}
