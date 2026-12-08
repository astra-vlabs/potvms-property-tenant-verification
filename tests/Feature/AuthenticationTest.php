<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\AuthService;
use Tests\Support\Factory;
use Tests\Support\FeatureTestCase;
use Tests\Support\MfaFactory;

/**
 * FR1 / TC01–TC03, TC11–TC12: login, generic failures, logout, session termination. The
 * second factor for administrators and supervisors (§5.1 MFA) is covered in Tests\Feature\Mfa.
 */
final class AuthenticationTest extends FeatureTestCase
{
    public function testLoginPageRenders(): void
    {
        $this->get('/login')->assertOk()->assertSee('Sign in')->assertSeeRaw('name="_token"');
    }

    /**
     * Platform administrators and ZRP supervisors pass the second factor (§5.1 MFA) between
     * the password and their workspace; see Tests\Feature\Mfa\MfaLoginTest for that flow.
     */
    public function testEachRoleLandsInItsWorkspace(): void
    {
        $cases = [
            'tenant' => ['tenant', '/tenant'],
            'landlord' => ['landlord', '/landlord'],
            'platform_admin' => ['platform_admin', '/admin'],
            'institution.verifier' => ['institution', '/institution'],
            'institution.officer' => ['institution', '/zrp'],
            'institution.supervisor' => ['institution', '/zrp'],
            'institution.auditor' => ['institution', '/audit'],
        ];
        $mfa = new MfaFactory($this->factory);
        foreach ($cases as $roleKey => [$loginRole, $home]) {
            $this->asGuest();
            $id = $this->factory->user($roleKey);
            $identifier = (string) $this->db->fetchValue('SELECT identifier FROM users WHERE id = ?', [$id]);
            if (in_array($roleKey, ['platform_admin', 'institution.supervisor'], true)) {
                $secret = $mfa->enrol($id);
                $this->post('/login', ['identifier' => $identifier, 'password' => Factory::PASSWORD, 'role' => $loginRole])
                    ->assertRedirect('/login/mfa');
                $this->post('/login/mfa', ['one_time_password' => MfaFactory::code($secret)])->assertRedirect($home);
            } else {
                $this->post('/login', ['identifier' => $identifier, 'password' => Factory::PASSWORD, 'role' => $loginRole])
                    ->assertRedirect($home);
            }
            $this->assertAudited('auth.login', 'success', $id);
            $this->get('/dashboard')->assertRedirect($home);
        }
    }

    public function testRegistryNumberCanBeUsedToSignIn(): void
    {
        $this->factory->user('institution.officer', ['registry_number' => 'ZRP-9001']);
        $this->post('/login', ['identifier' => 'zrp-9001', 'password' => Factory::PASSWORD, 'role' => 'institution'])
            ->assertRedirect('/zrp');
    }

    public function testFailuresShowOneGenericMessage(): void
    {
        $this->factory->user('tenant', ['identifier' => 'generic@test.local']);
        $attempts = [
            ['identifier' => 'generic@test.local', 'password' => 'wrong-password', 'role' => 'tenant'],
            ['identifier' => 'nobody-here@test.local', 'password' => Factory::PASSWORD, 'role' => 'tenant'],
            ['identifier' => 'generic@test.local', 'password' => Factory::PASSWORD, 'role' => 'landlord'],
        ];
        foreach ($attempts as $attempt) {
            $this->post('/login', $attempt)->assertRedirect('/login')->follow()->assertSee(AuthService::GENERIC_FAILURE);
        }
        $reasons = $this->auditEntries('auth.login_failed');
        $this->assertCount(3, $reasons);
        $this->assertStringContainsString('bad_password', (string) $reasons[0]['context']);
        $this->assertStringContainsString('unknown_identifier', (string) $reasons[1]['context']);
        $this->assertStringContainsString('role_mismatch', (string) $reasons[2]['context']);
    }

    public function testSuspendedAccountIsRefusedEvenWithCorrectPassword(): void
    {
        $this->factory->user('tenant', ['identifier' => 'suspended@test.local', 'status' => 'suspended']);
        $this->post('/login', ['identifier' => 'suspended@test.local', 'password' => Factory::PASSWORD, 'role' => 'tenant'])
            ->assertRedirect('/login');
        $this->assertSame(0, $this->auditCount('auth.login'));
    }

    public function testSuspendedInstitutionBlocksItsUsers(): void
    {
        $institution = $this->factory->institution('bank', 'confirmation', ['status' => 'suspended']);
        $this->factory->user('institution.verifier', ['identifier' => 'bank-staff@test.local', 'institution_id' => $institution]);
        $this->post('/login', ['identifier' => 'bank-staff@test.local', 'password' => Factory::PASSWORD, 'role' => 'institution'])
            ->assertRedirect('/login');
    }

    public function testLogoutEndsTheSessionAndIsAudited(): void
    {
        $id = $this->factory->user('tenant');
        $this->actingAs($id);
        $this->post('/logout')->assertRedirect('/login');
        $this->assertAudited('auth.logout', 'success', $id);
        $this->get('/dashboard')->assertRedirect('/login');
    }

    public function testGuestsAreSentToLogin(): void
    {
        $this->get('/dashboard')->assertRedirect('/login');
    }

    public function testDeactivationEndsAnActiveSessionImmediately(): void
    {
        $id = $this->factory->user('tenant');
        $this->actingAs($id);
        $this->get('/dashboard')->assertRedirect('/tenant');

        $this->db->run("UPDATE users SET status = 'deactivated' WHERE id = ?", [$id]);
        $this->get('/dashboard')->assertRedirect('/login');
        $this->assertAudited('auth.session_terminated', 'denied', $id);
        // The session is gone, not just blocked once.
        $this->db->run("UPDATE users SET status = 'active' WHERE id = ?", [$id]);
        $this->get('/dashboard')->assertRedirect('/login');
    }

    public function testSessionVersionBumpForcesLogout(): void
    {
        $id = $this->factory->user('landlord');
        $this->actingAs($id);
        $this->db->run('UPDATE users SET session_version = session_version + 1 WHERE id = ?', [$id]);
        $this->get('/dashboard')->assertRedirect('/login');
    }

    public function testLoginRotatesSessionIdAndCsrfToken(): void
    {
        $this->factory->user('tenant', ['identifier' => 'rotate@test.local']);
        $this->get('/login');
        $idBefore = $this->sessionId;
        $tokenBefore = $this->csrfToken();
        $this->post('/login', ['identifier' => 'rotate@test.local', 'password' => Factory::PASSWORD, 'role' => 'tenant'])
            ->assertRedirect('/tenant');
        $this->assertNotSame($idBefore, $this->sessionId);
        $this->assertNotSame($tokenBefore, $this->csrfToken());
    }

    public function testIntendedUrlIsHonouredOnlyInsideOwnWorkspace(): void
    {
        $this->factory->user('tenant', ['identifier' => 'intended@test.local']);
        $this->get('/admin/users'); // guest → remembered as intended
        $this->post('/login', ['identifier' => 'intended@test.local', 'password' => Factory::PASSWORD, 'role' => 'tenant'])
            ->assertRedirect('/tenant');

        $this->factory->user('landlord', ['identifier' => 'intended-landlord@test.local']);
        $this->asGuest()->get('/landlord/properties')->assertRedirect('/login');
        $this->post('/login', ['identifier' => 'intended-landlord@test.local', 'password' => Factory::PASSWORD, 'role' => 'landlord'])
            ->assertRedirect('/landlord/properties');
    }
}
