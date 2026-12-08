<?php

declare(strict_types=1);

namespace App\Services\Guards;

use App\Core\AuthUser;

/**
 * Who may run which stakeholder lookup (new-upgrade/LOOKUPS-PLAN.md). RoleMiddleware proves the role class; this
 * guard proves the institution behind it. The record is the viewer's institutions row ([] for the administrator).
 *
 * - zrp:       an officer of an active ZRP institution holding the investigative level (the lookup only starts a
 *              supervised request; InvestigativeAccessGuard decides the rest).
 * - verifier:  a verifier of an active institution with the confirmation level that is not ZIMRA (a bank, a mobile
 *              operator, a government body…): the customer lookup, which still needs the customer's history consent.
 * - zimra:     a verifier of an active ZIMRA institution: property and landlord-entity history only.
 * - council:   an endorser of an active council: properties in its jurisdiction city only.
 * - admin:     platform administrators (registry duty).
 * - activity:  platform administrators and auditors of an institution with the oversight level.
 *
 * [Decision] A school or another validity-level verifier gets no lookup: it checks a certificate's validity and
 * has no purpose the plan names for a history (minimum disclosure, §1.3).
 */
final class LookupGuard extends Guard
{
    public const ZRP = 'lookup.zrp';
    public const VERIFIER = 'lookup.verifier';
    public const ZIMRA = 'lookup.zimra';
    public const COUNCIL = 'lookup.council';
    public const ADMIN = 'lookup.admin';
    public const ACTIVITY = 'lookup.activity';

    /**
     * @param array<string, mixed> $record the viewer's institutions row
     */
    public function can(AuthUser $user, string $ability, array $record): bool
    {
        return match ($ability) {
            self::ZRP => $this->member($user, AuthUser::INSTITUTION_OFFICER, $record)
                && ($record['type'] ?? null) === 'zrp' && ($record['access_level'] ?? null) === 'investigative',
            self::VERIFIER => $this->member($user, AuthUser::INSTITUTION_VERIFIER, $record)
                && ($record['type'] ?? null) !== 'zimra' && ($record['access_level'] ?? null) === 'confirmation',
            self::ZIMRA => $this->member($user, AuthUser::INSTITUTION_VERIFIER, $record)
                && ($record['type'] ?? null) === 'zimra' && in_array($record['access_level'] ?? null, ['validity', 'confirmation'], true),
            self::COUNCIL => $this->member($user, AuthUser::INSTITUTION_ENDORSER, $record) && ($record['type'] ?? null) === 'council',
            self::ADMIN => $user->isPlatformAdmin(),
            self::ACTIVITY => $user->isPlatformAdmin()
                || ($user->isInstitution(AuthUser::INSTITUTION_AUDITOR) && $user->accessLevel === 'oversight'),
            default => false,
        };
    }

    /**
     * @param array<string, mixed> $record
     */
    private function member(AuthUser $user, string $role, array $record): bool
    {
        $id = $record['id'] ?? null;

        return $user->isInstitution($role)
            && $user->institutionId !== null && is_string($id) && hash_equals($user->institutionId, $id)
            && ($record['status'] ?? null) === 'active';
    }
}
