<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Password;
use Tests\Support\Factory;
use Tests\Support\FeatureTestCase;
use Tests\Support\MfaFactory;

/**
 * §5.1 / FR1: self-service password change, and admin-issued initial passwords that must be
 * replaced before the account can do anything else — for MFA roles, after the second factor
 * has been set up (§5.1 MFA, phase 2).
 */
final class AccountPasswordTest extends FeatureTestCase
{
    public function testInitialPasswordForcesAChangeBeforeAnythingElse(): void
    {
        $id = $this->factory->user('institution.verifier', ['must_change_password' => 1]);
        $this->actingAs($id);

        $this->get('/institution')->assertRedirect('/account/password');
        $this->get('/dashboard')->assertRedirect('/account/password');
        $this->get('/account/password')->assertOk()->assertSee('initial password');

        $this->post('/account/password', [
            'current_password' => Factory::PASSWORD,
            'password' => 'Brand-New-Pass-77',
            'password_confirmation' => 'Brand-New-Pass-77',
        ])->assertRedirect('/institution');

        $row = $this->db->fetchOne('SELECT must_change_password, password_hash FROM users WHERE id = ?', [$id]);
        $this->assertSame(0, (int) $row['must_change_password']);
        $this->assertTrue(Password::verify('Brand-New-Pass-77', (string) $row['password_hash']));
        $this->assertAudited('auth.password_change', 'success', $id);
        // Still signed in (fresh session) and no longer redirected.
        $this->get('/dashboard')->assertRedirect('/institution');
    }

    public function testLogoutRemainsReachableWithAnInitialPassword(): void
    {
        $id = $this->factory->user('landlord', ['must_change_password' => 1]);
        $this->actingAs($id)->post('/logout')->assertRedirect('/login');
    }

    public function testWrongCurrentPasswordIsRejectedAuditedAndThrottled(): void
    {
        $id = $this->factory->user('tenant');
        $this->actingAs($id);
        for ($i = 0; $i < 5; $i++) {
            $this->post('/account/password', [
                'current_password' => 'not-my-password-' . $i,
                'password' => 'Brand-New-Pass-77',
                'password_confirmation' => 'Brand-New-Pass-77',
            ])->assertRedirect('/account/password');
        }
        $this->assertSame(5, $this->auditCount('auth.password_change'));
        $this->post('/account/password', [
            'current_password' => Factory::PASSWORD,
            'password' => 'Brand-New-Pass-77',
            'password_confirmation' => 'Brand-New-Pass-77',
        ])->assertStatus(429);
    }

    public function testPolicyConfirmationAndReuseAreEnforced(): void
    {
        $this->actingAs($this->factory->user('tenant'));
        $cases = [
            ['password' => 'short1', 'password_confirmation' => 'short1'],
            ['password' => 'Brand-New-Pass-77', 'password_confirmation' => 'different-Pass-77'],
            ['password' => Factory::PASSWORD, 'password_confirmation' => Factory::PASSWORD],
        ];
        foreach ($cases as $case) {
            $this->post('/account/password', ['current_password' => Factory::PASSWORD] + $case)->assertRedirect('/account/password');
        }
        $this->assertSame(0, $this->auditCount('auth.password_change'));
    }

    public function testChangingPasswordEndsOtherSessions(): void
    {
        $id = $this->factory->user('landlord');
        $this->actingAs($id);
        $otherSession = $this->sessionId;

        $this->actingAs($id);
        $this->post('/account/password', [
            'current_password' => Factory::PASSWORD,
            'password' => 'Brand-New-Pass-77',
            'password_confirmation' => 'Brand-New-Pass-77',
        ])->assertRedirect('/landlord');

        $this->sessionId = $otherSession;
        $this->get('/dashboard')->assertRedirect('/login');
    }

    public function testSensitiveFieldsAreNeverFlashedAsOldInput(): void
    {
        $this->actingAs($this->factory->user('tenant'));
        $this->post('/account/password', ['current_password' => 'x', 'password' => '', 'national_id' => '63-123456 A 42', 'note' => 'kept'])
            ->assertRedirect('/account/password');
        $old = \App\Core\ArraySessionStore::read($this->sessionId, '_flash_new')['_old_input'] ?? [];
        $this->assertArrayNotHasKey('national_id', $old);
        $this->assertArrayNotHasKey('current_password', $old);
        $this->assertSame('kept', $old['note'] ?? null);
    }

    public function testMfaRoleWithAnInitialPasswordSetsUpMfaFirstThenChangesItsPassword(): void
    {
        $id = $this->factory->user('platform_admin', ['identifier' => 'first-admin@test.local', 'must_change_password' => 1]);
        $this->post('/login', ['identifier' => 'first-admin@test.local', 'password' => Factory::PASSWORD, 'role' => 'platform_admin'])
            ->assertRedirect('/login/mfa/setup');
        // Not signed in yet: the password page is out of reach too.
        $this->get('/account/password')->assertRedirect('/login');

        $page = $this->get('/login/mfa/setup')->assertOk();
        $this->assertSame(1, preg_match('/<span class="ref">([A-Z2-7 ]+)<\/span>/', $page->body(), $m));
        $this->post('/login/mfa/setup', ['one_time_password' => MfaFactory::code(str_replace(' ', '', $m[1]))])
            ->assertOk()->assertSee('Recovery codes');

        $this->get('/admin')->assertRedirect('/account/password');
        $this->post('/account/password', [
            'current_password' => Factory::PASSWORD,
            'password' => 'Brand-New-Pass-77',
            'password_confirmation' => 'Brand-New-Pass-77',
        ])->assertRedirect('/admin');
        // The two-step session continues under a new ID, and MFA stays on.
        $this->get('/admin')->assertOk();
        $this->assertNotNull($this->db->fetchValue('SELECT mfa_secret_encrypted FROM users WHERE id = ?', [$id]));
        $this->assertAudited('auth.password_change', 'success', $id);
    }
}
