<?php

declare(strict_types=1);

namespace Tests\Feature\Mfa;

use App\Core\Password;
use App\Services\AuthService;
use App\Services\MfaService;
use Tests\Support\Factory;
use Tests\Support\FeatureTestCase;
use Tests\Support\MfaFactory;

/**
 * §5.1 MFA (phase 2), TC15: the signed-in user's own two-step sign-in page. Every role sees
 * its status; enrolled MFA roles replace their recovery codes with a current TOTP code
 * (audited, throttled, shown once); nothing here can switch MFA off.
 *
 * actingAs() signs in directly and bypasses the second factor by design (as it bypasses the
 * password); the sign-in flow itself is covered by MfaLoginTest.
 */
final class MfaAccountTest extends FeatureTestCase
{
    private MfaFactory $mfa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mfa = new MfaFactory($this->factory);
    }

    public function testEveryRoleSeesItsStatus(): void
    {
        $roles = ['landlord', 'institution.verifier', 'institution.officer', 'institution.auditor', 'platform_admin', 'institution.supervisor'];
        foreach ($roles as $roleKey) {
            $this->actingAs($this->factory->user($roleKey));
            $page = $this->get('/account/mfa')->assertOk()->assertSee('Two-step sign-in')->assertSee('Not set up');
            if (in_array($roleKey, ['platform_admin', 'institution.supervisor'], true)) {
                $page->assertSee('You will be asked to link an authenticator app the next time you sign in.');
            } else {
                $page->assertSee('Your role signs in with a password only.')->assertDontSee('Generate new recovery codes');
            }
        }
        $this->actingAs($this->factory->tenant()['user_id']);
        $this->get('/account/mfa')->assertOk()->assertSee('Not set up');
        $this->get('/account/password')->assertOk()->assertSeeRaw('/account/mfa');

        $this->asGuest()->get('/account/mfa')->assertRedirect('/login');
    }

    public function testEnrolledAdminReplacesRecoveryCodesWithACurrentCode(): void
    {
        $admin = $this->factory->user('platform_admin');
        $secret = $this->mfa->enrol($admin, ['ABCD-EFGH', 'JKLM-NPQR']);
        $this->actingAs($admin);
        $this->get('/account/mfa')->assertOk()->assertSee('On')->assertSee('Generate new recovery codes')
            ->assertDontSee('Turn off')->assertDontSee('Disable');

        $response = $this->post('/account/mfa/recovery-codes', ['one_time_password' => MfaFactory::code($secret)])
            ->assertOk()->assertSee('New recovery codes')->assertSee('Shown once');
        $this->assertSame(10, preg_match_all('/<span class="token-box">([A-Z2-9]{4}-[A-Z2-9]{4})<\/span>/', $response->body(), $codes));

        $hashes = $this->db->fetchAll('SELECT code_hash FROM mfa_recovery_codes WHERE user_id = ?', [$admin]);
        $this->assertCount(10, $hashes, 'the old codes are gone');
        $first = str_replace('-', '', $codes[1][0]);
        $matches = array_filter($hashes, static fn (array $row): bool => Password::verify($first, (string) $row['code_hash']));
        $this->assertCount(1, $matches);
        $this->assertAudited('auth.mfa_recovery_regenerated', 'success', $admin);
        $this->assertStringContainsString('"recovery_codes":10', (string) $this->auditEntries('auth.mfa_recovery_regenerated')[0]['context']);
        $this->assertNotNull($this->db->fetchValue('SELECT mfa_secret_encrypted FROM users WHERE id = ?', [$admin]), 'MFA stays on');

        // An old code no longer signs in; a new one does.
        $this->post('/logout');
        $this->post('/login', ['identifier' => $this->mfa->identifier($admin), 'password' => Factory::PASSWORD, 'role' => 'platform_admin']);
        $this->post(AuthService::MFA_VERIFY_PATH, ['one_time_password' => 'ABCD-EFGH'])->assertRedirect(AuthService::MFA_VERIFY_PATH);
        $this->post(AuthService::MFA_VERIFY_PATH, ['one_time_password' => $codes[1][5]])->assertRedirect('/admin');
    }

    public function testReplacingCodesNeedsAValidUnusedTotpCode(): void
    {
        $supervisor = $this->factory->user('institution.supervisor');
        $secret = $this->mfa->enrol($supervisor, ['ABCD-EFGH']);
        $this->actingAs($supervisor);
        $good = MfaFactory::code($secret);

        foreach (['', 'ABCD-EFGH', $good === '000000' ? '111111' : '000000'] as $attempt) {
            $this->post('/account/mfa/recovery-codes', ['one_time_password' => $attempt])->assertRedirect('/account/mfa');
        }
        $this->assertSame(2, $this->auditCount('auth.mfa_failed'), 'the empty field fails validation before any check');
        $this->assertStringContainsString('"stage":"regenerate"', (string) $this->auditEntries('auth.mfa_failed')[0]['context']);
        $this->assertSame(0, $this->auditCount('auth.mfa_recovery_regenerated'));
        $this->assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM mfa_recovery_codes WHERE user_id = ?', [$supervisor]));

        $this->post('/account/mfa/recovery-codes', ['one_time_password' => $good])->assertOk();
        // The same code cannot be used twice.
        $this->post('/account/mfa/recovery-codes', ['one_time_password' => $good])->assertRedirect('/account/mfa')
            ->follow()->assertSee(MfaService::GENERIC_FAILURE);
        $this->assertSame(1, $this->auditCount('auth.mfa_recovery_regenerated'));
    }

    public function testReplacingCodesIsThrottled(): void
    {
        $admin = $this->factory->user('platform_admin');
        $secret = $this->mfa->enrol($admin);
        $this->actingAs($admin);
        for ($i = 0; $i < 5; $i++) {
            $this->post('/account/mfa/recovery-codes', ['one_time_password' => 'bad-' . $i])->assertRedirect('/account/mfa');
        }
        $this->assertSame(1, $this->auditCount('auth.lockout'));
        $this->post('/account/mfa/recovery-codes', ['one_time_password' => MfaFactory::code($secret)])->assertStatus(429);
        $this->assertSame(0, $this->auditCount('auth.mfa_recovery_regenerated'));
    }

    public function testNotEnrolledAccountsCannotReplaceCodes(): void
    {
        $admin = $this->factory->user('platform_admin');
        $this->actingAs($admin);
        $this->post('/account/mfa/recovery-codes', ['one_time_password' => '123456'])->assertRedirect('/account/mfa')
            ->follow()->assertSee('not set up');
        $this->assertSame(0, $this->auditCount('auth.mfa_failed'));
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM mfa_recovery_codes WHERE user_id = ?', [$admin]));
    }

    public function testOnlyMfaRolesCanPostToTheRecoveryCodeRoute(): void
    {
        foreach (['landlord', 'institution.verifier', 'institution.officer', 'institution.auditor'] as $roleKey) {
            $this->actingAs($this->factory->user($roleKey));
            $this->post('/account/mfa/recovery-codes', ['one_time_password' => '123456'])->assertForbidden();
        }
        $this->actingAs($this->factory->tenant()['user_id']);
        $this->post('/account/mfa/recovery-codes', ['one_time_password' => '123456'])->assertForbidden();
        $this->assertSame(5, $this->auditCount('security.access_denied'));

        $this->asGuest()->post('/account/mfa/recovery-codes', ['one_time_password' => '123456'])->assertRedirect('/login');
    }
}
