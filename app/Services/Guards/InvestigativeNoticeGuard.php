<?php

declare(strict_types=1);

namespace App\Services\Guards;

use App\Core\AuthUser;

/**
 * Record-level policy for tenant notices after ZRP investigative access (§5.9, migration 010).
 *
 * The record is an investigative_access_notices row joined with its request's
 * `institution_id` and `officer_user_id` (supervisor abilities) or its tenant profile's
 * `tenant_user_id` (tenant abilities). List abilities take `['institution_id' => ...]` or `[]`.
 *
 * - list-institution, defer: a supervisor of the request's own institution (investigative
 *   access level). Officers never defer — the people who used the access do not decide when
 *   the tenant learns about it — and nobody cancels a notice (there is no such ability).
 * - list-own, view: a tenant, and for `view` only a notice about their own profile.
 *
 * Abilities: list-institution, defer, list-own, view.
 */
final class InvestigativeNoticeGuard extends Guard
{
    /**
     * @param array<string, mixed> $record
     */
    public function can(AuthUser $user, string $ability, array $record): bool
    {
        return match ($ability) {
            'list-institution' => $this->isSupervisorOf($user, $record),
            'defer' => $this->isSupervisorOf($user, $record) && ($record['officer_user_id'] ?? null) !== $user->id,
            'list-own' => $user->isTenant(),
            'view' => $user->isTenant() && isset($record['tenant_user_id']) && (string) $record['tenant_user_id'] === $user->id,
            default => false,
        };
    }

    /**
     * @param array<string, mixed> $record
     */
    private function isSupervisorOf(AuthUser $user, array $record): bool
    {
        return $user->isInstitution(AuthUser::INSTITUTION_SUPERVISOR)
            && $user->accessLevel === 'investigative'
            && $user->institutionId !== null
            && ($record['institution_id'] ?? null) === $user->institutionId;
    }
}
