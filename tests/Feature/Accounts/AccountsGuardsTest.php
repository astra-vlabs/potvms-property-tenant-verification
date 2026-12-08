<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Core\AuthUser;
use App\Core\HttpException;
use App\Services\Guards\AccountGuard;
use App\Services\Guards\InstitutionGuard;
use App\Services\Guards\PlatformGuard;
use App\Services\Guards\TenantProfileGuard;
use PHPUnit\Framework\TestCase;

/**
 * Record-level guard decisions of the Accounts module (§8.3 layer 2, TC15): right role,
 * wrong record is refused. Pure decisions, no database.
 */
final class AccountsGuardsTest extends TestCase
{
    private function user(string $id, string $role, ?string $institutionId = null, ?string $institutionRole = null): AuthUser
    {
        return new AuthUser($id, $id . '@test.local', 'Test', $role, $institutionId, $institutionRole, null, null, null);
    }

    public function testTenantProfileGuard(): void
    {
        $guard = new TenantProfileGuard();
        $profile = ['id' => 'p-1', 'user_id' => 'tenant-a'];
        $owner = $this->user('tenant-a', 'tenant');
        $other = $this->user('tenant-b', 'tenant');
        $admin = $this->user('admin', 'platform_admin');
        $landlord = $this->user('landlord', 'landlord', 'inst-1');

        $this->assertTrue($guard->can($owner, 'view', $profile));
        $this->assertTrue($guard->can($owner, 'request_change', $profile));
        $this->assertFalse($guard->can($owner, 'review', $profile));
        $this->assertFalse($guard->can($other, 'view', $profile));
        $this->assertFalse($guard->can($other, 'request_change', $profile));
        $this->assertTrue($guard->can($admin, 'view', $profile));
        $this->assertTrue($guard->can($admin, 'review', $profile));
        $this->assertFalse($guard->can($admin, 'request_change', $profile));
        $this->assertFalse($guard->can($landlord, 'view', $profile));
        $this->assertFalse($guard->can($owner, 'delete', $profile));
    }

    public function testInstitutionGuardKeepsMembersToTheirOwnInstitution(): void
    {
        $guard = new InstitutionGuard();
        $a = ['id' => 'inst-a'];
        $b = ['id' => 'inst-b'];
        $memberA = $this->user('l-1', 'landlord', 'inst-a');
        $verifierA = $this->user('v-1', 'institution', 'inst-a', 'verifier');
        $admin = $this->user('admin', 'platform_admin');

        $this->assertTrue($guard->can($memberA, 'view', $a));
        $this->assertFalse($guard->can($memberA, 'view', $b));
        $this->assertFalse($guard->can($memberA, 'update', $a));
        $this->assertFalse($guard->can($verifierA, 'suspend', $a));
        $this->assertFalse($guard->can($this->user('t', 'tenant'), 'view', $a));
        foreach (['view', 'create', 'update', 'suspend', 'reactivate', 'manage_users'] as $ability) {
            $this->assertTrue($guard->can($admin, $ability, $b));
        }
        $this->expectException(HttpException::class);
        $guard->authorize($memberA, 'view', $b);
    }

    public function testAccountGuardForbidsSelfStatusChanges(): void
    {
        $guard = new AccountGuard();
        $admin = $this->user('admin-1', 'platform_admin');
        $self = ['id' => 'admin-1'];
        $other = ['id' => 'user-9'];

        $this->assertTrue($guard->can($admin, 'change_status', $other));
        $this->assertFalse($guard->can($admin, 'change_status', $self));
        $this->assertTrue($guard->can($admin, 'view', $self));
        $this->assertTrue($guard->can($admin, 'issue_reset', $other));
        $this->assertFalse($guard->can($this->user('l', 'landlord', 'i'), 'view', $other));
        $this->assertFalse($guard->can($this->user('a', 'institution', 'i', 'auditor'), 'view', $other));
    }

    public function testPlatformGuardIsAdministratorsOnly(): void
    {
        $guard = new PlatformGuard();
        $this->assertTrue($guard->can($this->user('admin', 'platform_admin'), 'settings.update', []));
        $this->assertFalse($guard->can($this->user('auditor', 'institution', 'i', 'auditor'), 'system.view', []));
        $this->assertFalse($guard->can($this->user('admin', 'platform_admin'), 'settings.delete', []));
    }
}
