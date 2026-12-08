<?php

declare(strict_types=1);

namespace Tests\Unit\Chain;

use App\Services\Chain\ChainErrorText;
use App\Services\Chain\ChainRoles;
use App\Services\Chain\ReasonCodes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The one POTVMS role → on-chain role mapping (docs/CHAIN-ARCHITECTURE.md §10, §16.7), shared by wallet binding,
 * role reconciliation and the demo seed plan, and the plain words for chain failures.
 */
final class ChainRolesTest extends TestCase
{
    private const INSTITUTION = '5c2b0e44-1d7a-4b8e-9d6f-2f1a3b4c5d6e';

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function account(string $role, ?string $institutionRole = null, array $overrides = []): array
    {
        return $overrides + [
            'role' => $role,
            'institution_role' => $institutionRole,
            'institution_id' => $role === 'tenant' || $role === 'platform_admin' ? null : self::INSTITUTION,
            'user_status' => 'active',
            'institution_status' => 'active',
            'access_level' => 'none',
            'tenant_profile_id' => $role === 'tenant' ? 'profile' : null,
            'trust_tier' => $role === 'tenant' ? 'identity_checked' : null,
        ];
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: int, 2: string|null, 3: int}>
     */
    public static function mapping(): iterable
    {
        yield 'tenant' => [self::account('tenant'), ReasonCodes::ROLE_TENANT, null, 0];
        yield 'landlord' => [self::account('landlord'), ReasonCodes::ROLE_LANDLORD, self::INSTITUTION, 0];
        yield 'council endorser' => [self::account('institution', 'endorser'), ReasonCodes::ROLE_COUNCIL, self::INSTITUTION, 0];
        yield 'verifier, validity' => [
            self::account('institution', 'verifier', ['access_level' => 'validity']),
            ReasonCodes::ROLE_INSTITUTION,
            self::INSTITUTION,
            1,
        ];
        yield 'verifier, confirmation' => [
            self::account('institution', 'verifier', ['access_level' => 'confirmation']), ReasonCodes::ROLE_INSTITUTION, self::INSTITUTION, 2,
        ];
        yield 'ZRP officer' => [self::account('institution', 'officer'), ReasonCodes::ROLE_ZRP_OFFICER, self::INSTITUTION, 3];
        yield 'ZRP supervisor' => [self::account('institution', 'supervisor'), ReasonCodes::ROLE_ZRP_SUPERVISOR, self::INSTITUTION, 3];
        yield 'auditor' => [self::account('institution', 'auditor'), ReasonCodes::ROLE_AUDITOR, self::INSTITUTION, 4];
    }

    /**
     * @param array<string, mixed> $account
     */
    #[DataProvider('mapping')]
    public function testEachPotvmsRoleMapsToItsRegistryRole(array $account, int $role, ?string $institution, int $level): void
    {
        $this->assertSame(
            ['role' => $role, 'institution_id' => $institution, 'access_level' => $level, 'reason' => null],
            ChainRoles::derive($account),
        );
    }

    public function testAccountsThatHoldNoRole(): void
    {
        $none = [
            'the platform admin (the deployer wallet)' => self::account('platform_admin'),
            'a pending tenant (§12.3)' => self::account('tenant', null, ['trust_tier' => 'pending']),
            'a tenant without a profile' => self::account('tenant', null, ['tenant_profile_id' => null]),
            'a suspended account' => self::account('landlord', null, ['user_status' => 'suspended']),
            'a suspended institution' => self::account('institution', 'officer', ['institution_status' => 'suspended']),
            'a verifier institution with investigative access' => self::account('institution', 'verifier', ['access_level' => 'investigative']),
            'an unknown institution role' => self::account('institution', 'janitor'),
        ];
        foreach ($none as $what => $account) {
            $derived = ChainRoles::derive($account);
            $this->assertSame(0, $derived['role'], $what);
            $this->assertNotNull($derived['reason'], $what);
        }
    }

    public function testNamesAndLabels(): void
    {
        $this->assertSame('ZRP_SUPERVISOR', ChainRoles::name(ReasonCodes::ROLE_ZRP_SUPERVISOR));
        $this->assertSame('NONE', ChainRoles::name(null));
        $this->assertSame('Council endorser', ChainRoles::label(ReasonCodes::ROLE_COUNCIL));
        $this->assertSame('No role', ChainRoles::label(0));
    }

    public function testChainFailuresAreSaidInPlainWords(): void
    {
        $this->assertSame('Another active tenancy already occupies this space for these dates.', ChainErrorText::for('TenancyOverlap'));
        $this->assertSame('The contract refused this (SomethingNew). Nothing was changed.', ChainErrorText::for('SomethingNew'));
        $this->assertSame('This did not go through (odd_code).', ChainErrorText::for('odd_code'));
        $this->assertNull(ChainErrorText::for(null));
        $this->assertNull(ChainErrorText::for(''));
    }
}
