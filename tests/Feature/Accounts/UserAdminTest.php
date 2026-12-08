<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Core\Hasher;
use App\Core\Uuid;
use App\Services\Mailer;
use Tests\Support\AccountsFactory;
use Tests\Support\Factory;
use Tests\Support\FeatureTestCase;
use Tests\Support\MfaFactory;

/**
 * Account management — FR2 (§5.2: create accounts for institutions, reissue credentials,
 * assign institution role, deactivate with immediate effect, every change records who and
 * why), §4.2 separation of duties, TC12 (deactivation ends active sessions), TC13 (validation),
 * and the administrator's reset of another account's two-step sign-in (§5.1 MFA, phase 2).
 */
final class UserAdminTest extends FeatureTestCase
{
    private string $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->factory->user('platform_admin');
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function form(string $institutionCode, array $overrides = []): array
    {
        return $overrides + [
            'display_name' => 'Tariro Verifier',
            'identifier' => 'Tariro@Bank.test',
            'role_key' => 'institution.verifier',
            'institution_code' => $institutionCode,
            'registry_number' => '',
            'delivery' => 'password',
        ];
    }

    private function bankCode(): string
    {
        $this->factory->institution('bank', 'confirmation', ['code' => 'ACC-BANK', 'name' => 'Accounts Test Bank']);

        return 'ACC-BANK';
    }

    public function testListFiltersBySearchRoleAndStatus(): void
    {
        $this->factory->user('landlord', ['identifier' => 'findme-landlord@test.local', 'display_name' => 'Findme Landlord']);
        $this->factory->user('tenant', ['identifier' => 'findme-tenant@test.local', 'display_name' => 'Findme Tenant', 'status' => 'suspended']);
        $this->actingAs($this->admin);
        $this->get('/admin/users', ['q' => 'findme'])->assertOk()->assertSee('Findme Landlord')->assertSee('Findme Tenant');
        $this->get('/admin/users', ['q' => 'findme', 'role' => 'landlord'])->assertSee('Findme Landlord')->assertDontSee('Findme Tenant');
        $this->get('/admin/users', ['q' => 'findme', 'status' => 'suspended'])->assertSee('Findme Tenant')->assertDontSee('Findme Landlord');
        $this->assertAudited('account.list', 'success');
        foreach ($this->auditEntries('account.list') as $entry) {
            $this->assertStringNotContainsString('findme', (string) $entry['context']);
            $this->assertNotNull($entry['query_digest']);
        }
        $this->get('/admin/users/new')->assertOk()->assertSee('New account');
    }

    public function testCreateAccountWithAnInitialPasswordShownOnce(): void
    {
        $code = $this->bankCode();
        $this->actingAs($this->admin);
        $response = $this->post('/admin/users', $this->form($code))->assertOk()->assertSee('Account created')->assertSee('Shown once');
        $this->assertSame(1, preg_match('/<span class="token-box">([A-Z2-9\-]{14})<\/span>/', $response->body(), $m));
        $password = $m[1];

        $user = $this->db->fetchOne("SELECT * FROM users WHERE identifier = 'tariro@bank.test'");
        $this->assertNotNull($user);
        $this->assertSame('institution', $user['role']);
        $this->assertSame('verifier', $user['institution_role']);
        $this->assertSame(1, (int) $user['must_change_password']);
        $this->assertSame($this->admin, $user['created_by']);
        $this->assertStringNotContainsString($password, (string) $user['password_hash']);
        $this->assertAudited('account.create', 'success', (string) $user['id']);
        $this->assertStringNotContainsString($password, (string) $this->auditEntries('account.create')[0]['context']);

        $this->asGuest()->post('/login', ['identifier' => 'tariro@bank.test', 'password' => $password, 'role' => 'institution'])
            ->assertRedirect('/institution');
    }

    public function testCreateAccountWithAResetLink(): void
    {
        $zrp = $this->factory->institution('zrp', 'investigative', ['code' => 'ACC-ZRP']);
        $this->actingAs($this->admin);
        $response = $this->post('/admin/users', $this->form('ACC-ZRP', [
            'role_key' => 'institution.officer',
            'identifier' => 'new.officer@zrp.test',
            'registry_number' => 'zrp-7777',
            'delivery' => 'reset_link',
        ]))->assertOk()->assertSee('/recover/');
        $this->assertSame(1, preg_match('#/recover/([A-Za-z0-9_\-]+)#', $response->body(), $m));

        $user = $this->db->fetchOne("SELECT * FROM users WHERE identifier = 'new.officer@zrp.test'");
        $this->assertSame($zrp, $user['institution_id']);
        $this->assertSame('ZRP-7777', $user['registry_number']);
        $this->assertSame(0, (int) $user['must_change_password']);
        $reset = $this->db->fetchOne('SELECT * FROM password_resets WHERE user_id = ?', [$user['id']]);
        $this->assertSame($this->admin, $reset['issued_by']);
        $this->assertSame($this->factory->hasher()->lookup($m[1], Hasher::KIND_TOKEN), $reset['token_hash']);
        $this->assertAudited('account.create', 'success', (string) $user['id']);
        $this->assertAudited('account.reset_link_issued', 'success', (string) $user['id']);

        $this->asGuest()->get('/recover/' . $m[1])->assertOk()->assertSee('Choose a new password');
    }

    public function testRoleMustFitTheInstitution(): void
    {
        $code = $this->bankCode();
        $this->actingAs($this->admin);
        foreach (['institution.officer', 'institution.auditor', 'landlord'] as $roleKey) {
            $this->post('/admin/users', $this->form($code, ['role_key' => $roleKey]))->assertRedirect('/admin/users/new')
                ->follow()->assertSee('does not fit');
        }
        $this->assertNull($this->db->fetchValue("SELECT id FROM users WHERE identifier = 'tariro@bank.test'"));
    }

    public function testTenantsCannotBeCreatedByAnAdministrator(): void
    {
        $this->actingAs($this->admin);
        $this->post('/admin/users', $this->form('', ['role_key' => 'tenant']))->assertRedirect('/admin/users/new');
        $this->assertNull($this->db->fetchValue("SELECT id FROM users WHERE identifier = 'tariro@bank.test'"));
    }

    public function testNonAdminAccountsNeedAnActiveInstitution(): void
    {
        $this->factory->institution('bank', 'confirmation', ['code' => 'SUSP-BANK', 'status' => 'suspended']);
        $this->actingAs($this->admin);
        $this->post('/admin/users', $this->form(''))->assertRedirect('/admin/users/new')->follow()->assertSee('Choose the institution');
        $this->post('/admin/users', $this->form('SUSP-BANK'))->assertRedirect('/admin/users/new')->follow()->assertSee('suspended');
    }

    public function testPlatformAdministratorsBelongToNoInstitution(): void
    {
        $code = $this->bankCode();
        $this->actingAs($this->admin);
        $this->post('/admin/users', $this->form($code, ['role_key' => 'platform_admin', 'identifier' => 'second.admin@potvms.test']))
            ->assertOk();
        $row = $this->db->fetchOne("SELECT role, institution_id FROM users WHERE identifier = 'second.admin@potvms.test'");
        $this->assertSame('platform_admin', $row['role']);
        $this->assertNull($row['institution_id']);
    }

    public function testAnIndividualLandlordInstitutionHasOneLandlordAccount(): void
    {
        $solo = $this->factory->institution('individual_landlord', 'none', ['code' => 'LL-SOLO']);
        $this->factory->user('landlord', ['institution_id' => $solo]);
        $this->actingAs($this->admin);
        $this->post('/admin/users', $this->form('LL-SOLO', ['role_key' => 'landlord']))->assertRedirect('/admin/users/new')
            ->follow()->assertSee('one landlord account');

        $this->factory->institution('managing_agency', 'none', ['code' => 'AG-MANY']);
        $this->post('/admin/users', $this->form('AG-MANY', ['role_key' => 'landlord']))->assertOk();
    }

    public function testDuplicateIdentifierAndRegistryNumberAreRejected(): void
    {
        $code = $this->bankCode();
        $this->factory->user('tenant', ['identifier' => 'tariro@bank.test']);
        $this->factory->user('institution.officer', ['registry_number' => 'ZRP-5555']);
        $this->actingAs($this->admin);
        $this->post('/admin/users', $this->form($code))->assertRedirect('/admin/users/new')->follow()->assertSee('already uses this email');
        $this->post('/admin/users', $this->form($code, ['identifier' => 'other@bank.test', 'registry_number' => 'zrp-5555']))
            ->assertRedirect('/admin/users/new')->follow()->assertSee('already uses this registry number');
    }

    public function testMissingFieldsAreReported(): void
    {
        $this->actingAs($this->admin);
        $this->post('/admin/users', [])->assertRedirect('/admin/users/new')->follow()
            ->assertSee('Name is required.')->assertSee('Email or phone number is required.')->assertSee('Role is required.');
    }

    public function testSuspensionEndsTheAccountsSessionsImmediately(): void
    {
        $target = $this->factory->user('landlord');
        $this->actingAs($target)->get('/dashboard')->assertRedirect('/landlord');
        $targetSession = $this->sessionId;

        $this->asGuest()->actingAs($this->admin);
        $this->get('/admin/users/' . $target)->assertOk()->assertSee('Suspend');
        $this->post('/admin/users/' . $target . '/suspend', ['reason' => 'Left the agency'])->assertRedirect('/admin/users/' . $target);
        $row = $this->db->fetchOne('SELECT status, status_reason FROM users WHERE id = ?', [$target]);
        $this->assertSame('suspended', $row['status']);
        $this->assertSame('Left the agency', $row['status_reason']);
        $entry = $this->auditEntries('account.suspend')[0];
        $this->assertSame($this->admin, $entry['actor_user_id']);
        $this->assertSame($target, $entry['subject_id']);
        $this->assertStringNotContainsString('Left the agency', (string) $entry['context']);
        $this->assertStringContainsString('"reason_length":15', (string) $entry['context']);

        $this->sessionId = $targetSession;
        $this->get('/dashboard')->assertRedirect('/login');
        $this->assertAudited('auth.session_terminated', 'denied', $target);
    }

    public function testDeactivateAndReactivateNeedReasonsAndValidTransitions(): void
    {
        $target = $this->factory->user('institution.verifier');
        $this->actingAs($this->admin);
        $this->post('/admin/users/' . $target . '/deactivate', ['reason' => ''])->assertRedirect('/admin/users/' . $target);
        $this->assertSame('active', $this->db->fetchValue('SELECT status FROM users WHERE id = ?', [$target]));

        $this->post('/admin/users/' . $target . '/deactivate', ['reason' => 'Contract ended'])->assertRedirect('/admin/users/' . $target);
        $this->assertAudited('account.deactivate', 'success', $target);
        $this->post('/admin/users/' . $target . '/suspend', ['reason' => 'Cannot suspend now'])
            ->assertRedirect('/admin/users/' . $target)->follow()->assertSee('cannot be suspended');
        $this->post('/admin/users/' . $target . '/reactivate', ['reason' => 'Rehired in October'])->assertRedirect('/admin/users/' . $target);
        $this->assertSame('active', $this->db->fetchValue('SELECT status FROM users WHERE id = ?', [$target]));
        $this->assertAudited('account.reactivate', 'success', $target);
        $this->post('/admin/users/' . $target . '/reactivate', ['reason' => 'Already active'])
            ->assertRedirect('/admin/users/' . $target)->follow()->assertSee('cannot be reactivated');
    }

    /**
     * A self-registration becomes active only through its own emailed link (FR2, §5.2; the
     * registration oracle [Blueprint decision, RegistrationService]): reactivate refuses it,
     * whether it is still pending or was suspended meanwhile. Tenants that registered before
     * email verification existed (no link ever issued) can still be reactivated.
     */
    public function testReactivateRefusesASelfRegistrationThatNeverConfirmedItsEmail(): void
    {
        $pending = $this->factory->user('tenant', ['identifier' => 'unconfirmed.one@example.test', 'status' => 'pending']);
        $suspended = $this->factory->user('tenant', ['identifier' => 'unconfirmed.two@example.test', 'status' => 'suspended']);
        $this->db->insert('email_verifications', [
            'id' => Uuid::v4(),
            'user_id' => $suspended,
            'token_hash' => $this->factory->hasher()->lookup(Hasher::randomToken(), Hasher::KIND_TOKEN),
            'expires_at' => date('Y-m-d H:i:s', strtotime('+1 day')),
        ]);
        $legacy = $this->factory->user('tenant', ['status' => 'suspended']);
        $adminCreated = $this->factory->user('landlord', ['status' => 'pending', 'created_by' => $this->admin]);
        $this->actingAs($this->admin);

        foreach ([$pending => 'pending', $suspended => 'suspended'] as $id => $status) {
            $this->post('/admin/users/' . $id . '/reactivate', ['reason' => 'Asked by phone to be let in'])
                ->assertRedirect('/admin/users/' . $id)->follow()->assertSee('has not confirmed its email address');
            $this->assertSame($status, $this->db->fetchValue('SELECT status FROM users WHERE id = ?', [$id]));
        }
        $this->assertSame(0, $this->auditCount('account.reactivate'));

        foreach ([$legacy, $adminCreated] as $id) {
            $this->post('/admin/users/' . $id . '/reactivate', ['reason' => 'Confirmed with the account holder'])
                ->assertRedirect('/admin/users/' . $id);
            $this->assertSame('active', $this->db->fetchValue('SELECT status FROM users WHERE id = ?', [$id]));
        }
        $this->assertSame(2, $this->auditCount('account.reactivate'));
    }

    public function testAnAdministratorCannotSuspendOrDeactivateThemselves(): void
    {
        $this->actingAs($this->admin);
        $this->get('/admin/users/' . $this->admin)->assertOk()->assertSee('You cannot suspend or deactivate your own account');
        $this->post('/admin/users/' . $this->admin . '/deactivate', ['reason' => 'Trying my luck'])->assertForbidden();
        $this->post('/admin/users/' . $this->admin . '/suspend', ['reason' => 'Trying my luck'])->assertForbidden();
        $this->assertSame('active', $this->db->fetchValue('SELECT status FROM users WHERE id = ?', [$this->admin]));
        $this->assertSame(2, $this->auditCount('security.access_denied'));
    }

    public function testInstitutionRoleChangeMustFitAndEndsSessions(): void
    {
        $zrp = $this->factory->institution('zrp', 'investigative');
        $officer = $this->factory->user('institution.officer', ['institution_id' => $zrp]);
        $version = (int) $this->db->fetchValue('SELECT session_version FROM users WHERE id = ?', [$officer]);
        $this->actingAs($this->admin);

        $this->post('/admin/users/' . $officer . '/institution-role', ['institution_role' => 'verifier', 'reason' => 'Transfer'])
            ->assertRedirect('/admin/users/' . $officer)->follow()->assertSee('does not fit');
        $this->post('/admin/users/' . $officer . '/institution-role', ['institution_role' => 'supervisor', 'reason' => 'Promoted to inspector'])
            ->assertRedirect('/admin/users/' . $officer);
        $row = $this->db->fetchOne('SELECT institution_role, session_version FROM users WHERE id = ?', [$officer]);
        $this->assertSame('supervisor', $row['institution_role']);
        $this->assertSame($version + 1, (int) $row['session_version']);
        $this->assertAudited('account.role_change', 'success', $officer);
        $this->assertStringContainsString('"from":"officer","to":"supervisor"', (string) $this->auditEntries('account.role_change')[0]['context']);
        $this->assertStringNotContainsString('inspector', (string) $this->auditEntries('account.role_change')[0]['context']);
    }

    public function testOnlyInstitutionAccountsHaveAnInstitutionRole(): void
    {
        $landlord = $this->factory->user('landlord');
        $this->actingAs($this->admin);
        $this->post('/admin/users/' . $landlord . '/institution-role', ['institution_role' => 'verifier', 'reason' => 'Mistake'])
            ->assertRedirect('/admin/users/' . $landlord)->follow()->assertSee('Only institution accounts');
    }

    public function testAdministratorIssuesAResetLinkShownOnce(): void
    {
        $target = $this->factory->user('landlord', ['identifier' => 'forgetful@test.local']);
        $older = (new AccountsFactory($this->factory))->resetToken($target);
        $this->actingAs($this->admin);
        $response = $this->post('/admin/users/' . $target . '/reset-link', ['reason' => 'Forgot password at branch'])
            ->assertOk()->assertSee('Reset link issued')->assertSee('forgetful@test.local');
        $this->assertSame(1, preg_match('#/recover/([A-Za-z0-9_\-]+)#', $response->body(), $m));
        $this->assertAudited('account.reset_link_issued', 'success', $target);
        $this->assertStringNotContainsString('branch', (string) $this->auditEntries('account.reset_link_issued')[0]['context']);

        $this->asGuest();
        $this->get('/recover/' . $older)->assertSee('Link not valid');
        $this->post('/recover/' . $m[1], ['password' => 'Remembered-Now-7', 'password_confirmation' => 'Remembered-Now-7'])
            ->assertRedirect('/login');
        $this->post('/login', ['identifier' => 'forgetful@test.local', 'password' => 'Remembered-Now-7', 'role' => 'landlord'])
            ->assertRedirect('/landlord');
    }

    public function testResetLinksAreOnlyIssuedForActiveAccounts(): void
    {
        $target = $this->factory->user('landlord', ['status' => 'suspended']);
        $this->actingAs($this->admin);
        $this->post('/admin/users/' . $target . '/reset-link', ['reason' => 'Needs access'])
            ->assertRedirect('/admin/users/' . $target)->follow()->assertSee('Reactivate the account first');
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM password_resets WHERE user_id = ?', [$target]));
    }

    public function testUnknownAccountIs404(): void
    {
        $this->actingAs($this->admin)->get('/admin/users/00000000-0000-4000-8000-000000000000')->assertNotFound();
    }

    public function testAdministratorResetsAnotherAccountsTwoStepSignIn(): void
    {
        $supervisor = $this->factory->user('institution.supervisor', ['identifier' => 'lost-phone@zrp.test']);
        (new MfaFactory($this->factory))->enrol($supervisor, ['ABCD-EFGH', 'JKLM-NPQR']);
        $this->actingAs($supervisor);
        $supervisorSession = $this->sessionId;

        $this->actingAs($this->admin);
        $this->get('/admin/users/' . $supervisor)->assertOk()
            ->assertSee('Two-step sign-in')->assertSee('Recovery codes left')->assertSee('Reset two-step sign-in');
        $this->post('/admin/users/' . $supervisor . '/reset-mfa', ['reason' => 'Phone stolen, confirmed by call-back'])
            ->assertRedirect('/admin/users/' . $supervisor);

        // A security notice goes to the account (suppressed here: reserved .test domain).
        $sent = $this->lastContainer?->get(Mailer::class)->sent() ?? [];
        $this->assertCount(1, $sent);
        $this->assertSame('lost-phone@zrp.test', $sent[0]['to']);
        $this->assertSame(Mailer::STATUS_SUPPRESSED, $sent[0]['status']);
        $this->assertStringContainsString('reset the two-step sign-in', $sent[0]['body']);
        $this->assertStringNotContainsString('stolen', $sent[0]['body']);

        $row = $this->db->fetchOne(
            'SELECT mfa_secret_encrypted, mfa_enabled_at, mfa_last_step, session_version FROM users WHERE id = ?',
            [$supervisor],
        );
        $this->assertNull($row['mfa_secret_encrypted']);
        $this->assertNull($row['mfa_enabled_at']);
        $this->assertNull($row['mfa_last_step']);
        $this->assertSame(2, (int) $row['session_version'], 'sessions ended (default version 1, bumped once)');
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM mfa_recovery_codes WHERE user_id = ?', [$supervisor]));

        $this->assertAudited('account.mfa_reset', 'success', $supervisor);
        $entry = $this->auditEntries('account.mfa_reset')[0];
        $this->assertSame($this->admin, $entry['actor_user_id']);
        $context = (string) $entry['context'];
        $this->assertStringContainsString('"reason_length":36', $context);
        $this->assertStringContainsString('reason_digest', $context);
        $this->assertStringContainsString('"recovery_codes_removed":2', $context);
        $this->assertStringNotContainsString('stolen', $context);
        $this->get('/admin/users/' . $supervisor)->assertSee('Not set up')->assertDontSee('Reset two-step sign-in');

        // The account's sessions ended, and its next sign-in sets up a new authenticator.
        $this->sessionId = $supervisorSession;
        $this->get('/zrp')->assertRedirect('/login');
        $this->asGuest()->post('/login', ['identifier' => 'lost-phone@zrp.test', 'password' => Factory::PASSWORD, 'role' => 'institution'])
            ->assertRedirect('/login/mfa/setup');
        $this->get('/login/mfa')->assertRedirect('/login/mfa/setup');
    }

    public function testAnAdministratorCannotResetTheirOwnTwoStepSignIn(): void
    {
        (new MfaFactory($this->factory))->enrol($this->admin);
        $this->actingAs($this->admin);
        $this->get('/admin/users/' . $this->admin)->assertOk()->assertSee('You cannot reset your own two-step sign-in');
        $this->post('/admin/users/' . $this->admin . '/reset-mfa', ['reason' => 'Lost my own phone'])->assertForbidden();
        $this->assertAudited('security.access_denied', 'denied');
        $this->assertSame(0, $this->auditCount('account.mfa_reset'));
        $this->assertNotNull($this->db->fetchValue('SELECT mfa_secret_encrypted FROM users WHERE id = ?', [$this->admin]));
    }

    public function testMfaResetNeedsAReasonAndAnAccountThatUsesMfa(): void
    {
        $enrolled = $this->factory->user('platform_admin');
        (new MfaFactory($this->factory))->enrol($enrolled);
        $plain = $this->factory->user('landlord');
        $this->actingAs($this->admin);

        $this->post('/admin/users/' . $enrolled . '/reset-mfa', ['reason' => ''])->assertRedirect('/admin/users/' . $enrolled);
        $this->post('/admin/users/' . $enrolled . '/reset-mfa', ['reason' => 'abc'])->assertRedirect('/admin/users/' . $enrolled);
        $this->assertNotNull($this->db->fetchValue('SELECT mfa_secret_encrypted FROM users WHERE id = ?', [$enrolled]));

        $this->post('/admin/users/' . $plain . '/reset-mfa', ['reason' => 'Asked by phone'])
            ->assertRedirect('/admin/users/' . $plain)->follow()->assertSee('nothing to reset');
        $this->assertSame(1, (int) $this->db->fetchValue('SELECT session_version FROM users WHERE id = ?', [$plain]), 'sessions untouched');
        $this->assertSame(0, $this->auditCount('account.mfa_reset'));

        $this->post('/admin/users/00000000-0000-4000-8000-000000000000/reset-mfa', ['reason' => 'Unknown account'])->assertNotFound();
    }

    public function testOnlyPlatformAdministratorsResetTwoStepSignIn(): void
    {
        $target = $this->factory->user('institution.supervisor');
        (new MfaFactory($this->factory))->enrol($target);
        foreach (['institution.supervisor', 'institution.auditor', 'landlord'] as $roleKey) {
            $this->actingAs($this->factory->user($roleKey));
            $this->post('/admin/users/' . $target . '/reset-mfa', ['reason' => 'Not my job'])->assertForbidden();
        }
        $this->assertSame(3, $this->auditCount('security.access_denied'));
        $this->assertNotNull($this->db->fetchValue('SELECT mfa_secret_encrypted FROM users WHERE id = ?', [$target]));
    }
}
