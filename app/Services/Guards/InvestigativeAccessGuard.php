<?php

declare(strict_types=1);

namespace App\Services\Guards;

use App\Core\AuthUser;

/**
 * Record-level policy for ZRP investigative access requests (§4.2, §5.9, FR13–FR16).
 *
 * The record is an investigative_access_requests row, or a subject / extension / flag row
 * joined with its request's `institution_id` and `officer_user_id`. List abilities take
 * `['institution_id' => <the user's institution>]`.
 *
 * - Only users of an institution with the `investigative` access level get anywhere.
 * - Officers reach only requests they submitted themselves (another officer of the same
 *   institution gets 403).
 * - Supervisors reach every request of their own institution, but never decide or revoke a
 *   request they submitted, nor a subject/extension they asked for (separation of duties,
 *   mirrored by the CHECK constraints in migration 007).
 * - Users of any other institution get 403 even with a valid id.
 *
 * Abilities: create, list-own, supervise, view, note, access, manage, decide, revoke,
 * decide-subject, decide-extension, resolve-flag.
 */
final class InvestigativeAccessGuard extends Guard
{
    /**
     * @param array<string, mixed> $record
     */
    public function can(AuthUser $user, string $ability, array $record): bool
    {
        if (!$user->isInstitution() || $user->institutionId === null || $user->accessLevel !== 'investigative') {
            return false;
        }
        $isOfficer = $user->isInstitution(AuthUser::INSTITUTION_OFFICER);
        $isSupervisor = $user->isInstitution(AuthUser::INSTITUTION_SUPERVISOR);

        if ($ability === 'create' || $ability === 'list-own') {
            return $isOfficer;
        }
        if (($record['institution_id'] ?? null) !== $user->institutionId) {
            return false;
        }
        $isOwner = ($record['officer_user_id'] ?? null) === $user->id;

        return match ($ability) {
            'supervise', 'resolve-flag' => $isSupervisor,
            'view', 'note' => ($isOfficer && $isOwner) || $isSupervisor,
            'access', 'manage' => $isOfficer && $isOwner,
            'decide', 'revoke' => $isSupervisor && !$isOwner,
            'decide-subject' => $isSupervisor && !$isOwner && ($record['added_by'] ?? null) !== $user->id,
            'decide-extension' => $isSupervisor && !$isOwner && ($record['requested_by'] ?? null) !== $user->id,
            default => false,
        };
    }
}
