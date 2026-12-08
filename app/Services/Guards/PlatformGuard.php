<?php

declare(strict_types=1);

namespace App\Services\Guards;

use App\Core\AuthUser;

/**
 * Record-level rules for platform-wide records that belong to no institution: the settings
 * table, the administrator's dashboard counts and the system health view (§5.14).
 *
 * Abilities: dashboard.view, settings.view, settings.update, system.view — platform
 * administrators only. Auditors read logs through the audit module, not through these pages.
 */
final class PlatformGuard extends Guard
{
    /**
     * @param array<string, mixed> $record settings row, or an empty array for aggregate views
     */
    public function can(AuthUser $user, string $ability, array $record): bool
    {
        return $user->isPlatformAdmin()
            && in_array($ability, ['dashboard.view', 'settings.view', 'settings.update', 'system.view'], true);
    }
}
