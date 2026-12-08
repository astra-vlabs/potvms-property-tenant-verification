<?php

declare(strict_types=1);

namespace App\Services\Chain;

/**
 * The on-chain role a POTVMS account's wallet holds (docs/CHAIN-ARCHITECTURE.md §5.1, §10, §16), the single
 * mapping used by wallet binding (WalletBindingService), role reconciliation and the demo seed plan
 * (ChainSeedPlanner). It mirrors the registry's role shapes (POTVMSRegistry._levelFits and its institution
 * rule) and InstitutionService::roleFits:
 *
 *   tenant (identity checked, §12.3)      TENANT          no institution, level 0
 *   landlord                              LANDLORD        its managing institution, level 0
 *   institution.endorser (§2 C9)          COUNCIL         its council, level 0
 *   institution.verifier                  INSTITUTION     its institution, level 1 (validity) or 2 (confirmation)
 *   institution.officer                   ZRP_OFFICER     its institution, level 3
 *   institution.supervisor                ZRP_SUPERVISOR  its institution, level 3
 *   institution.auditor                   AUDITOR         its institution, level 4
 *   platform_admin                        none: the admin's on-chain identity is the deployer wallet
 *
 * An account that is not active, or whose institution is suspended, holds no role.
 */
final class ChainRoles
{
    /**
     * @param array<string, mixed> $account role, institution_role, institution_id, user_status, institution_status,
     *                                      access_level, tenant_profile_id, trust_tier (ChainAccountRepository::accountFacts
     *                                      or ::bindings)
     * @return array{role: int, institution_id: string|null, access_level: int, reason: string|null} role 0 with the
     *                                                                                                   reason when none
     */
    public static function derive(array $account): array
    {
        $none = static fn (string $reason): array => ['role' => 0, 'institution_id' => null, 'access_level' => 0, 'reason' => $reason];
        $role = static fn (int $role, ?string $institution, int $level): array => [
            'role' => $role, 'institution_id' => $institution, 'access_level' => $level, 'reason' => null,
        ];

        if (($account['user_status'] ?? null) !== 'active') {
            return $none('the account is not active');
        }
        $institution = ($account['institution_id'] ?? null) === null ? null : (string) $account['institution_id'];
        if ($institution !== null && ($account['institution_status'] ?? null) !== 'active') {
            return $none('its institution is suspended');
        }
        switch ($account['role'] ?? null) {
            case 'platform_admin':
                return $none('only the deployer wallet holds PLATFORM_ADMIN on chain');
            case 'landlord':
                return $institution === null ? $none('the landlord has no managing institution') : $role(ReasonCodes::ROLE_LANDLORD, $institution, 0);
            case 'tenant':
                if (($account['tenant_profile_id'] ?? null) === null || ($account['trust_tier'] ?? null) === 'pending') {
                    return $none('the tenant identity is not checked yet (§12.3)');
                }

                return $role(ReasonCodes::ROLE_TENANT, null, 0);
            case 'institution':
                if ($institution === null) {
                    return $none('no institution');
                }
                $level = ReasonCodes::ACCESS_LEVELS[(string) ($account['access_level'] ?? 'none')] ?? 0;

                return match ($account['institution_role'] ?? null) {
                    'endorser' => $role(ReasonCodes::ROLE_COUNCIL, $institution, 0),
                    'verifier' => in_array($level, [1, 2], true)
                        ? $role(ReasonCodes::ROLE_INSTITUTION, $institution, $level)
                        : $none('a verifier institution needs access level validity or confirmation'),
                    'officer' => $role(ReasonCodes::ROLE_ZRP_OFFICER, $institution, 3),
                    'supervisor' => $role(ReasonCodes::ROLE_ZRP_SUPERVISOR, $institution, 3),
                    'auditor' => $role(ReasonCodes::ROLE_AUDITOR, $institution, 4),
                    default => $none('no chain role for this institution role'),
                };
        }

        return $none('no chain role for this account');
    }

    /**
     * The role's name ("TENANT"), or "NONE".
     */
    public static function name(?int $role): string
    {
        return ReasonCodes::ROLES[(int) $role] ?? 'NONE';
    }

    /**
     * The role in plain words for the pages.
     */
    public static function label(?int $role): string
    {
        return match ((int) $role) {
            ReasonCodes::ROLE_PLATFORM_ADMIN => 'Platform administrator',
            ReasonCodes::ROLE_ISSUER => 'System issuer',
            ReasonCodes::ROLE_COUNCIL => 'Council endorser',
            ReasonCodes::ROLE_LANDLORD => 'Landlord',
            ReasonCodes::ROLE_TENANT => 'Tenant',
            ReasonCodes::ROLE_INSTITUTION => 'Institution verifier',
            ReasonCodes::ROLE_ZRP_OFFICER => 'ZRP officer',
            ReasonCodes::ROLE_ZRP_SUPERVISOR => 'ZRP supervisor',
            ReasonCodes::ROLE_AUDITOR => 'Auditor',
            default => 'No role',
        };
    }
}
