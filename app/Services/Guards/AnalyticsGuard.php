<?php

declare(strict_types=1);

namespace App\Services\Guards;

use App\Core\AuthUser;

/**
 * Who may open which insight dashboard (new-upgrade/ANALYTICS-IMPLEMENTATION-PLAN.md §2 rule 5; TC48).
 * RoleMiddleware proves the role class; this guard proves the institution and its scope. The record is the
 * viewer's institutions row (or ['scope' => 'platform'] for the platform-wide pages).
 *
 * - landlord:     a landlord, for their own institution only (live figures about their own portfolio).
 * - bank:         a verifier at an active BANK institution: platform-wide area aggregates.
 * - zimra:        a verifier at an active ZIMRA institution: property and rented-unit aggregates only (no
 *                 tenant or household data).
 * - council:      a council endorser at an active COUNCIL institution: its own jurisdiction city only.
 * - zrp:          a ZRP supervisor at an active ZRP institution: resident and turnover aggregates by area.
 * - platform:     platform administrators, and auditors whose institution holds the oversight level.
 * - refresh:      platform administrators only (recompute the snapshot on demand).
 *
 * [Decision] Other institution types (a school, an MNO, "other") get no insight dashboard: they verify a
 * certificate for one person with that person's consent and have no analytic purpose the plan names, so
 * minimum disclosure (§1.3) says 403. Their menu does not show the entry (config/navigation.php
 * 'institution_types').
 */
final class AnalyticsGuard extends Guard
{
    public const LANDLORD = 'insights.landlord';
    public const BANK = 'insights.bank';
    public const ZIMRA = 'insights.zimra';
    public const COUNCIL = 'insights.council';
    public const ZRP = 'insights.zrp';
    public const PLATFORM = 'insights.platform';
    public const REFRESH = 'insights.refresh';

    /** Institution types with a verifier insight dashboard, and which one. */
    public const VERIFIER_TYPES = ['bank' => self::BANK, 'zimra' => self::ZIMRA];

    /**
     * @param array<string, mixed> $record the viewer's institutions row, or ['scope' => 'platform']
     */
    public function can(AuthUser $user, string $ability, array $record): bool
    {
        return match ($ability) {
            self::LANDLORD => $user->isLandlord() && $this->own($user, $record),
            self::BANK => $this->institution($user, AuthUser::INSTITUTION_VERIFIER, 'bank', $record),
            self::ZIMRA => $this->institution($user, AuthUser::INSTITUTION_VERIFIER, 'zimra', $record),
            self::COUNCIL => $this->institution($user, AuthUser::INSTITUTION_ENDORSER, 'council', $record),
            self::ZRP => $this->institution($user, AuthUser::INSTITUTION_SUPERVISOR, 'zrp', $record),
            self::PLATFORM => $user->isPlatformAdmin()
                || ($user->isInstitution(AuthUser::INSTITUTION_AUDITOR) && $user->accessLevel === 'oversight'),
            self::REFRESH => $user->isPlatformAdmin(),
            default => false,
        };
    }

    /**
     * @param array<string, mixed> $record
     */
    private function institution(AuthUser $user, string $role, string $type, array $record): bool
    {
        return $user->isInstitution($role)
            && $this->own($user, $record)
            && ($record['type'] ?? null) === $type
            && ($record['status'] ?? null) === 'active';
    }

    /**
     * @param array<string, mixed> $record
     */
    private function own(AuthUser $user, array $record): bool
    {
        $id = $record['id'] ?? null;

        return $user->institutionId !== null && is_string($id) && hash_equals($user->institutionId, $id);
    }
}
