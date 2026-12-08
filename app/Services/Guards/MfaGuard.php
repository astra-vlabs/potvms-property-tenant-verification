<?php

declare(strict_types=1);

namespace App\Services\Guards;

use App\Core\AuthUser;

/**
 * Record-level rules for an account's second factor (§5.1 MFA, phase 2).
 *
 * Abilities (the record is a users row, or the MFA columns of one, with its id):
 *   manage_own   the account holder, on their own account only (status, new recovery codes)
 *   reset        a platform administrator, never on their own account (another administrator
 *                must do it, so one compromised administrator session cannot strip its own
 *                second factor)
 */
final class MfaGuard extends Guard
{
    /**
     * @param array<string, mixed> $record
     */
    public function can(AuthUser $user, string $ability, array $record): bool
    {
        $id = $record['id'] ?? null;

        return match ($ability) {
            'manage_own' => $id === $user->id,
            'reset' => $user->isPlatformAdmin() && $id !== null && $id !== $user->id,
            default => false,
        };
    }
}
