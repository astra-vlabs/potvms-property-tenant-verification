<?php

declare(strict_types=1);

namespace Tests\Feature\Mfa;

use App\Core\ArraySessionStore;
use App\Core\Router;
use App\Core\Totp;
use App\Services\AuthService;
use App\Services\MfaService;
use Tests\Support\Factory;
use Tests\Support\FeatureTestCase;
use Tests\Support\MfaFactory;
use Tests\Support\TestResponse;

/**
 * §5.1 "Multi-factor authentication for platform administrators and ZRP supervisors"
 * (phase 2), FR1, TC28: after a correct password the MFA roles are only "second factor
 * pending" — not signed in — until a TOTP code (RFC 6238) or a one-time recovery code is
 * accepted. Covers enrolment, replay, recovery codes, throttling, expiry, session ID
 * rotation, account changes during the pending step, and the roles that are unaffected.
 */
final class MfaLoginTest extends FeatureTestCase
{
    private MfaFactory $mfa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mfa = new MfaFactory($this->factory);
    }

    private function passwordStep(string $userId, string $roleKey): TestResponse
    {
        return $this->post('/login', [
            'identifier' => $this->mfa->identifier($userId),
            'password' => Factory::PASSWORD,
            'role' => MfaFactory::loginRole($roleKey),
        ]);
    }

    private function sessionValue(string $key): mixed
    {
        return ArraySessionStore::read($this->sessionId, $key);
    }

    public function testPasswordAloneDoesNotSignInAnMfaRole(): void
    {
        $ids = [];
        foreach (['platform_admin', 'institution.supervisor'] as $roleKey) {
            $this->asGuest();
            $id = $this->factory->user($roleKey);
            $ids[] = $id;
            $this->passwordStep($id, $roleKey)->assertRedirect(AuthService::MFA_SETUP_PATH);
            $this->assertNull($this->sessionValue('_user_id'), "{$roleKey}: the password step is not a login");
            $this->assertSame($id, $this->sessionValue(AuthService::PENDING_MFA_KEY)['user_id'] ?? null);

            $enrolled = $this->factory->user($roleKey);
            $ids[] = $enrolled;
            $this->mfa->enrol($enrolled);
            $this->asGuest();
            $this->passwordStep($enrolled, $roleKey)->assertRedirect(AuthService::MFA_VERIFY_PATH);
            $this->assertNull($this->sessionValue('_user_id'));
            $this->assertAudited('auth.password_ok', 'success', $enrolled);
        }

        $this->assertSame(0, $this->auditCount('auth.login'));
        $this->assertSame(4, $this->auditCount('auth.password_ok'));
        foreach ($this->auditEntries('auth.password_ok') as $entry) {
            $this->assertStringContainsString('"mfa_required":true', (string) $entry['context']);
        }
        foreach ($ids as $id) {
            $this->assertNull($this->db->fetchValue('SELECT last_login_at FROM users WHERE id = ?', [$id]));
        }
    }

    public function testPendingStateReachesNoSignedInPage(): void
    {
        $admin = $this->factory->user('platform_admin');
        $this->mfa->enrol($admin);
        $this->passwordStep($admin, 'platform_admin')->assertRedirect(AuthService::MFA_VERIFY_PATH);

        $router = new Router();
        (require self::BASE_PATH . '/config/routes.php')($router);
        $checked = 0;
        foreach ($router->routes() as $route) {
            if ($route['method'] !== 'GET' || !in_array('auth', $route['middleware'], true)) {
                continue;
            }
            $path = (string) preg_replace('/\{[a-z_]+\}/i', '00000000-0000-4000-8000-000000000000', $route['pattern']);
            $response = $this->get($path);
            $this->assertSame('/login', $response->redirectPath(), "GET {$route['pattern']} was reachable with only a password.");
            $checked++;
        }
        $this->assertGreaterThan(20, $checked);
        $this->post('/logout')->assertRedirect('/login');
        $this->assertSame(0, $this->auditCount('auth.logout'));
        // The pending step itself is still there: the sweep did not turn it into anything else.
        $this->get('/login/mfa')->assertOk()->assertSee('Two-step sign-in');
    }

    public function testEnrolmentEndToEnd(): void
    {
        $admin = $this->factory->user('platform_admin');
        $this->passwordStep($admin, 'platform_admin')->assertRedirect(AuthService::MFA_SETUP_PATH);
        $this->get(AuthService::MFA_VERIFY_PATH)->assertRedirect(AuthService::MFA_SETUP_PATH);

        $page = $this->get(AuthService::MFA_SETUP_PATH)->assertOk()
            ->assertSee('Set up two-step sign-in')->assertSeeRaw('src="data:image/png;base64,');
        $this->assertSame(1, preg_match('/<span class="ref">([A-Z2-7 ]+)<\/span>/', $page->body(), $m));
        $secret = str_replace(' ', '', $m[1]);
        $this->assertSame(32, strlen($secret), '160-bit secret');
        // Reloading the page keeps the same secret (the app may already have scanned it) ...
        $this->assertStringContainsString($m[1], $this->get(AuthService::MFA_SETUP_PATH)->body());
        // ... and the session holds it only encrypted.
        $stored = (array) $this->sessionValue('_mfa_setup');
        $this->assertSame($admin, $stored['user_id'] ?? null);
        $this->assertStringNotContainsString($secret, (string) ($stored['secret'] ?? ''));
        $this->assertSame($secret, $this->factory->crypto()->decrypt((string) $stored['secret']));

        // A wrong code does not enrol.
        $wrong = MfaFactory::code($secret) === '000000' ? '111111' : '000000';
        $this->post(AuthService::MFA_SETUP_PATH, ['one_time_password' => $wrong])->assertRedirect(AuthService::MFA_SETUP_PATH);
        $this->assertNull($this->db->fetchValue('SELECT mfa_secret_encrypted FROM users WHERE id = ?', [$admin]));
        $this->assertAudited('auth.mfa_failed', 'failed', $admin);

        $code = MfaFactory::code($secret);
        $response = $this->post(AuthService::MFA_SETUP_PATH, ['one_time_password' => $code])
            ->assertOk()->assertSee('Two-step sign-in is on')->assertSee('Shown once');
        $this->assertSame(10, preg_match_all('/<span class="token-box">([A-Z2-9]{4}-[A-Z2-9]{4})<\/span>/', $response->body(), $codes));
        $this->assertCount(10, array_unique($codes[1]));

        $row = $this->db->fetchOne('SELECT mfa_secret_encrypted, mfa_enabled_at, mfa_last_step, last_login_at FROM users WHERE id = ?', [$admin]);
        $this->assertSame($secret, $this->factory->crypto()->decrypt((string) $row['mfa_secret_encrypted']));
        $this->assertNotNull($row['mfa_enabled_at']);
        $this->assertNotNull($row['last_login_at']);
        $this->assertSame(Totp::verify($secret, $code), (int) $row['mfa_last_step']);
        $hashes = $this->db->fetchAll('SELECT code_hash FROM mfa_recovery_codes WHERE user_id = ? AND used_at IS NULL', [$admin]);
        $this->assertCount(10, $hashes);
        foreach ($hashes as $hash) {
            $this->assertStringNotContainsString(str_replace('-', '', $codes[1][0]), (string) $hash['code_hash']);
        }

        $this->assertAudited('auth.mfa_enrolled', 'success', $admin);
        $login = $this->auditEntries('auth.login');
        $this->assertCount(1, $login);
        $this->assertStringContainsString('"mfa":"totp"', (string) $login[0]['context']);
        $this->assertStringContainsString('"enrolled":true', (string) $login[0]['context']);

        // Signed in now; the next sign-in asks for a code, and a recovery code shown above works.
        $this->get('/admin')->assertOk();
        $this->post('/logout')->assertRedirect('/login');
        $this->passwordStep($admin, 'platform_admin')->assertRedirect(AuthService::MFA_VERIFY_PATH);
        $this->get(AuthService::MFA_SETUP_PATH)->assertRedirect(AuthService::MFA_VERIFY_PATH);
        $this->post(AuthService::MFA_VERIFY_PATH, ['one_time_password' => strtolower($codes[1][3])])->assertRedirect('/admin');
    }

    public function testTotpCodeCompletesTheSignIn(): void
    {
        $supervisor = $this->factory->user('institution.supervisor');
        $secret = $this->mfa->enrol($supervisor);
        $this->passwordStep($supervisor, 'institution.supervisor')->assertRedirect(AuthService::MFA_VERIFY_PATH);
        $this->get(AuthService::MFA_VERIFY_PATH)->assertOk()->assertSee('authenticator app');

        $code = MfaFactory::code($secret);
        $this->post(AuthService::MFA_VERIFY_PATH, ['one_time_password' => substr($code, 0, 3) . ' ' . substr($code, 3)])
            ->assertRedirect('/zrp');
        $this->assertSame($supervisor, $this->sessionValue('_user_id'));
        $this->assertNull($this->sessionValue(AuthService::PENDING_MFA_KEY));
        $this->get('/dashboard')->assertRedirect('/zrp');

        $row = $this->db->fetchOne('SELECT mfa_last_step, last_login_at FROM users WHERE id = ?', [$supervisor]);
        $this->assertSame(Totp::verify($secret, $code), (int) $row['mfa_last_step']);
        $this->assertNotNull($row['last_login_at']);
        $entry = $this->auditEntries('auth.login')[0] ?? null;
        $this->assertNotNull($entry);
        $this->assertSame($supervisor, $entry['actor_user_id']);
        $this->assertSame('institution.supervisor', $entry['actor_role']);
        $this->assertStringContainsString('"mfa":"totp"', (string) $entry['context']);
        $this->assertSame(0, $this->auditCount('auth.mfa_failed'));
    }

    public function testSessionIdChangesAtThePendingStepAndAtCompletion(): void
    {
        $admin = $this->factory->user('platform_admin');
        $secret = $this->mfa->enrol($admin);
        $this->get('/login');
        $anonymous = $this->sessionId;
        $anonymousToken = $this->csrfToken();

        $this->passwordStep($admin, 'platform_admin')->assertRedirect(AuthService::MFA_VERIFY_PATH);
        $pending = $this->sessionId;
        $pendingToken = $this->csrfToken();
        $this->assertNotSame($anonymous, $pending);
        $this->assertFalse(ArraySessionStore::exists($anonymous), 'the pre-password session ID is dead');
        $this->assertNotSame($anonymousToken, $pendingToken);

        $this->post(AuthService::MFA_VERIFY_PATH, ['one_time_password' => MfaFactory::code($secret)])->assertRedirect('/admin');
        $this->assertNotSame($pending, $this->sessionId);
        $this->assertFalse(ArraySessionStore::exists($pending), 'the pending session ID is dead');
        $this->assertNotSame($pendingToken, $this->csrfToken());

        $this->sessionId = $pending;
        $this->get('/admin')->assertRedirect('/login');
    }

    public function testReplayedCodeIsRejected(): void
    {
        $admin = $this->factory->user('platform_admin');
        $secret = $this->mfa->enrol($admin);
        $code = MfaFactory::code($secret);
        $this->passwordStep($admin, 'platform_admin');
        $this->post(AuthService::MFA_VERIFY_PATH, ['one_time_password' => $code])->assertRedirect('/admin');
        $this->post('/logout');

        $this->passwordStep($admin, 'platform_admin')->assertRedirect(AuthService::MFA_VERIFY_PATH);
        $this->post(AuthService::MFA_VERIFY_PATH, ['one_time_password' => $code])
            ->assertRedirect(AuthService::MFA_VERIFY_PATH)->follow()->assertSee(MfaService::GENERIC_FAILURE);
        $this->assertNull($this->sessionValue('_user_id'));
        $failed = $this->auditEntries('auth.mfa_failed');
        $this->assertCount(1, $failed);
        $this->assertStringContainsString('"reason":"replayed"', (string) $failed[0]['context']);
        $this->assertStringNotContainsString($code, (string) $failed[0]['context']);

        // An older code is refused too; the next period's code is accepted.
        $this->post(AuthService::MFA_VERIFY_PATH, ['one_time_password' => MfaFactory::code($secret, -1)])
            ->assertRedirect(AuthService::MFA_VERIFY_PATH);
        $this->post(AuthService::MFA_VERIFY_PATH, ['one_time_password' => MfaFactory::code($secret, 1)])->assertRedirect('/admin');
        $this->assertSame(2, $this->auditCount('auth.login'));
    }

    public function testRecoveryCodeWorksOnceAndShowsWhatIsLeft(): void
    {
        $admin = $this->factory->user('platform_admin');
        $this->mfa->enrol($admin, ['ABCD-EFGH', 'JKLM-NPQR', 'STUV-WXYZ']);

        $this->passwordStep($admin, 'platform_admin');
        $this->post(AuthService::MFA_VERIFY_PATH, ['one_time_password' => ' abcd efgh '])->assertRedirect('/admin')
            ->follow()->assertSee('You signed in with a recovery code')->assertSee('Recovery codes left: 2.');
        $this->assertAudited('auth.mfa_recovery_used', 'success', $admin);
        $this->assertStringContainsString('"remaining":2', (string) $this->auditEntries('auth.mfa_recovery_used')[0]['context']);
        $this->assertStringContainsString('"mfa":"recovery_code"', (string) $this->auditEntries('auth.login')[0]['context']);
        $this->assertSame(1, (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM mfa_recovery_codes WHERE user_id = ? AND used_at IS NOT NULL',
            [$admin],
        ));
        $this->post('/logout');

        $this->passwordStep($admin, 'platform_admin');
        $this->post(AuthService::MFA_VERIFY_PATH, ['one_time_password' => 'ABCD-EFGH'])->assertRedirect(AuthService::MFA_VERIFY_PATH);
        $this->assertStringContainsString('invalid_recovery_code', (string) $this->auditEntries('auth.mfa_failed')[0]['context']);
        $this->assertSame(1, $this->auditCount('auth.login'));
        $this->post(AuthService::MFA_VERIFY_PATH, ['one_time_password' => 'JKLM-NPQR'])->assertRedirect('/admin');
    }

    public function testWrongCodesAreThrottledAndTheLockoutIsAudited(): void
    {
        $admin = $this->factory->user('platform_admin');
        $secret = $this->mfa->enrol($admin);
        $this->passwordStep($admin, 'platform_admin');
        $good = MfaFactory::code($secret);
        $wrong = ['000000', '111111', '222222', 'ZZZZ-ZZZZ', 'not-a-code'];
        foreach ($wrong as $attempt) {
            if ($attempt === $good) {
                $attempt = '333333';
            }
            $this->post(AuthService::MFA_VERIFY_PATH, ['one_time_password' => $attempt])->assertRedirect(AuthService::MFA_VERIFY_PATH);
        }
        $this->assertSame(5, $this->auditCount('auth.mfa_failed'));
        $this->assertSame(1, $this->auditCount('auth.lockout'));
        $this->assertStringContainsString('"bucket":"mfa"', (string) $this->auditEntries('auth.lockout')[0]['context']);

        $response = $this->post(AuthService::MFA_VERIFY_PATH, ['one_time_password' => $good])->assertStatus(429);
        $this->assertNotNull($response->response->header('Retry-After'));
        $this->assertAudited('security.throttled', 'denied');
        $this->assertNull($this->sessionValue('_user_id'));
        $this->assertSame(0, $this->auditCount('auth.login'));

        // The account bucket follows the account, not the IP.
        $this->ip = '198.51.100.23';
        $this->asGuest();
        $this->passwordStep($admin, 'platform_admin')->assertRedirect(AuthService::MFA_VERIFY_PATH);
        $this->post(AuthService::MFA_VERIFY_PATH, ['one_time_password' => $good])->assertStatus(429);
        $this->assertSame(0, $this->auditCount('auth.login'));
    }

    public function testSetupConfirmationIsThrottledToo(): void
    {
        $admin = $this->factory->user('platform_admin');
        $this->passwordStep($admin, 'platform_admin');
        $this->get(AuthService::MFA_SETUP_PATH)->assertOk();
        for ($i = 0; $i < 5; $i++) {
            $this->post(AuthService::MFA_SETUP_PATH, ['one_time_password' => 'abc'])->assertRedirect(AuthService::MFA_SETUP_PATH);
        }
        $this->post(AuthService::MFA_SETUP_PATH, ['one_time_password' => '123456'])->assertStatus(429);
        $this->assertSame(5, $this->auditCount('auth.mfa_failed'));
        $this->assertStringContainsString('"stage":"enrolment"', (string) $this->auditEntries('auth.mfa_failed')[0]['context']);
        $this->assertNull($this->db->fetchValue('SELECT mfa_secret_encrypted FROM users WHERE id = ?', [$admin]));
    }

    public function testPendingStateExpires(): void
    {
        $admin = $this->factory->user('platform_admin');
        $secret = $this->mfa->enrol($admin);
        $this->passwordStep($admin, 'platform_admin')->assertRedirect(AuthService::MFA_VERIFY_PATH);

        $marker = (array) $this->sessionValue(AuthService::PENDING_MFA_KEY);
        $marker['started_at'] = time() - 301; // mfa_pending_seconds = 300
        ArraySessionStore::write($this->sessionId, AuthService::PENDING_MFA_KEY, $marker);

        $this->get(AuthService::MFA_VERIFY_PATH)->assertRedirect('/login')->follow()->assertSee(MfaService::EXPIRED);
        $this->post(AuthService::MFA_VERIFY_PATH, ['one_time_password' => MfaFactory::code($secret)])->assertRedirect('/login');
        $this->assertNull($this->sessionValue('_user_id'));
        $this->assertNull($this->sessionValue(AuthService::PENDING_MFA_KEY));
        $this->assertSame(0, $this->auditCount('auth.login'));

        // Just inside the limit it still works.
        $this->passwordStep($admin, 'platform_admin');
        $marker = (array) $this->sessionValue(AuthService::PENDING_MFA_KEY);
        $marker['started_at'] = time() - 290;
        ArraySessionStore::write($this->sessionId, AuthService::PENDING_MFA_KEY, $marker);
        $this->post(AuthService::MFA_VERIFY_PATH, ['one_time_password' => MfaFactory::code($secret)])->assertRedirect('/admin');
    }

    public function testAccountChangesDuringThePendingStepCancelIt(): void
    {
        $admin = $this->factory->user('platform_admin');
        $secret = $this->mfa->enrol($admin);

        $this->passwordStep($admin, 'platform_admin');
        $this->db->run('UPDATE users SET session_version = session_version + 1 WHERE id = ?', [$admin]);
        $this->post(AuthService::MFA_VERIFY_PATH, ['one_time_password' => MfaFactory::code($secret)])->assertRedirect('/login');

        $this->passwordStep($admin, 'platform_admin');
        $this->db->run("UPDATE users SET status = 'suspended' WHERE id = ?", [$admin]);
        $this->post(AuthService::MFA_VERIFY_PATH, ['one_time_password' => MfaFactory::code($secret)])->assertRedirect('/login');

        $this->assertSame(0, $this->auditCount('auth.login'));
        $this->assertNull($this->sessionValue('_user_id'));
    }

    public function testSecondFactorPagesNeedAPendingSignIn(): void
    {
        foreach ([AuthService::MFA_VERIFY_PATH, AuthService::MFA_SETUP_PATH] as $path) {
            $this->get($path)->assertRedirect('/login');
            $this->post($path, ['one_time_password' => '123456'])->assertRedirect('/login');
        }
        $this->assertSame(0, $this->auditCount('auth.mfa_failed'));

        // Signed-in users are sent to their dashboard (guest pages).
        $this->actingAs($this->factory->user('platform_admin'));
        $this->get(AuthService::MFA_VERIFY_PATH)->assertRedirect('/dashboard');
        $this->get(AuthService::MFA_SETUP_PATH)->assertRedirect('/dashboard');
    }

    public function testRolesWithoutMfaAreUnaffected(): void
    {
        $cases = [
            'landlord' => '/landlord',
            'institution.verifier' => '/institution',
            'institution.officer' => '/zrp',
            'institution.auditor' => '/audit',
        ];
        foreach ($cases as $roleKey => $home) {
            $this->asGuest();
            $id = $this->factory->user($roleKey);
            $this->passwordStep($id, $roleKey)->assertRedirect($home);
            $this->assertSame($id, $this->sessionValue('_user_id'));
        }
        $tenant = $this->factory->tenant()['user_id'];
        $this->asGuest();
        $this->passwordStep($tenant, 'tenant')->assertRedirect('/tenant');

        $this->assertSame(0, $this->auditCount('auth.password_ok'));
        $this->assertSame(5, $this->auditCount('auth.login'));
    }

    public function testIntendedPageInsideTheWorkspaceSurvivesTheSecondFactor(): void
    {
        $admin = $this->factory->user('platform_admin');
        $secret = $this->mfa->enrol($admin);
        $this->get('/admin/users')->assertRedirect('/login');
        $this->passwordStep($admin, 'platform_admin')->assertRedirect(AuthService::MFA_VERIFY_PATH);
        $this->post(AuthService::MFA_VERIFY_PATH, ['one_time_password' => MfaFactory::code($secret)])->assertRedirect('/admin/users');
    }
}
