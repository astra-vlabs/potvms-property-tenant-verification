<?php

declare(strict_types=1);

namespace App\Services\Guards;

use App\Core\AuthUser;

/**
 * Record-level policy for certificate (verification) requests (§5.6).
 *
 * Abilities:
 *   create    a tenant, on a tenancy in which they are the tenant (record: tenancy row with tenant_user_id)
 *   view      the requesting tenant or a platform administrator
 *   respond   the requesting tenant (answering a request for more information)
 *   list, review, decide   platform administrator only
 */
final class VerificationRequestGuard extends Guard
{
    /**
     * @param array<string, mixed> $record
     */
    public function can(AuthUser $user, string $ability, array $record): bool
    {
        return match ($ability) {
            'create', 'respond' => $this->isOwner($user, $record),
            'view' => $user->isPlatformAdmin() || $this->isOwner($user, $record),
            'list', 'review', 'decide' => $user->isPlatformAdmin(),
            default => false,
        };
    }

    /**
     * @param array<string, mixed> $record
     */
    private function isOwner(AuthUser $user, array $record): bool
    {
        return $user->isTenant() && isset($record['tenant_user_id']) && $record['tenant_user_id'] === $user->id;
    }
}
