<?php

declare(strict_types=1);

namespace App\Services\Guards;

use App\Core\AuthUser;

/**
 * Record-level rules for user accounts managed by the platform administrator (§4.2, §5.2).
 *
 * Abilities (the record is a users row):
 *   view, create, issue_reset,
 *   change_role, confirm_access   a platform administrator
 *   change_status                 a platform administrator, but never on their own account
 *                                 (an administrator cannot suspend or deactivate themselves)
 *
 * Only platform administrators manage accounts; everyone else is refused.
 */
final class AccountGuard extends Guard
{
    /**
     * @param array<string, mixed> $record users row (an empty array for "create")
     */
    public function can(AuthUser $user, string $ability, array $record): bool
    {
        if (!$user->isPlatformAdmin()) {
            return false;
        }

        return match ($ability) {
            'view', 'create', 'issue_reset', 'change_role', 'confirm_access' => true,
            'change_status' => ($record['id'] ?? null) !== $user->id,
            default => false,
        };
    }
}
