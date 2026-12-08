<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Controllers\RecoveryController;
use App\Core\Hasher;
use App\Services\Mailer;
use App\Services\RecoveryService;
use Tests\Support\AccountsFactory;
use Tests\Support\FeatureTestCase;

/**
 * Account recovery — FR1 (§5.1 "account recovery through a separate recovery flow", rate
 * limiting on recovery endpoints), TC12 (a password change ends every session), TC26-style
 * throttling of the recovery endpoint.
 *
 * The request only queues a deferred action (DeferredActions); FeatureTestCase runs it right
 * after each request, as PHP-FPM or the worker would, then delivers the email the handler
 * queued (mail_outbox, purpose auth.recovery), so the mail and the outcome audit
 * (auth.recovery_processed) are visible here. An outcome without an email (unknown, refused or
 * coalesced) queues a decoy in its place. DeferredActionsTest covers the split itself; the
 * one lock order (account before reset link) is checked here and, with two connections, in
 * tests/Integration/RecoveryLockOrderTest.
 */
final class PasswordRecoveryTest extends FeatureTestCase
{
    private AccountsFactory $accounts;

    protected function setUp(): void
    {
        parent::setUp();
        $this->accounts = new AccountsFactory($this->factory);
    }

    /**
     * Messages the last request's Mailer "sent" (the prototype outbox).
     *
     * @return list<array{to: string, subject: string, body: string, channel: string, sent_at: string}>
     */
    private function sentMail(): array
    {
        $this->assertNotNull($this->lastContainer);

        return $this->lastContainer->get(Mailer::class)->sent();
    }

    private function tokenFromMail(): string
    {
        $mail = $this->sentMail();
        $this->assertCount(1, $mail);
        $this->assertSame(1, preg_match('#/recover/([A-Za-z0-9_\-]+)#', $mail[0]['body'], $m));

        return $m[1];
    }

    public function testRequestFormRenders(): void
    {
        $this->get('/recover')->assertOk()->assertSee('Reset your password')->assertSeeRaw('name="_token"');
    }

    public function testTheAnswerIsTheSameWhetherOrNotTheAccountExists(): void
    {
        $userId = $this->factory->user('tenant', ['identifier' => 'known@test.local']);

        $known = $this->post('/recover', ['identifier' => 'Known@Test.Local'])->assertRedirect('/recover');
        $this->assertCount(1, $this->sentMail());
        $this->assertSame('known@test.local', $this->sentMail()[0]['to']);
        $knownPage = $known->follow()->assertSee(RecoveryController::SAME_ANSWER)->body();

        $unknown = $this->post('/recover', ['identifier' => 'nobody-at-all@test.local'])->assertRedirect('/recover');
        $this->assertCount(0, $this->sentMail());
        // No email, but still one queued message: a decoy, delivered nowhere (symmetric outcomes).
        $this->assertCount(1, $this->lastDeferredMail);
        $this->assertSame(
            ['purpose' => Mailer::DECOY_PURPOSE, 'status' => 'suppressed'],
            $this->db->fetchOne('SELECT purpose, status FROM mail_outbox WHERE id = ?', [$this->lastDeferredMail[0]]),
        );
        $unknownPage = $unknown->follow()->assertSee(RecoveryController::SAME_ANSWER)->body();

        // Identical pages apart from the per-request CSRF token.
        $strip = static fn (string $html): string => (string) preg_replace('/name="_token" value="[^"]+"/', '', $html);
        $this->assertSame($strip($knownPage), $strip($unknownPage));

        $this->assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM password_resets WHERE user_id = ?', [$userId]));
        // The request itself is audited identically (no subject, no outcome difference)...
        $requests = $this->auditEntries('auth.recovery_request');
        $this->assertCount(2, $requests);
        foreach ($requests as $entry) {
            $this->assertSame('success', $entry['outcome']);
            $this->assertNull($entry['subject_id']);
            // The same shape in every case: a flag and the id of the action it queued.
            $context = json_decode((string) $entry['context'], true);
            $this->assertSame(['deferred', 'action_id'], array_keys($context));
            $this->assertTrue($context['deferred']);
            $this->assertNotNull($this->db->fetchValue(
                "SELECT id FROM deferred_actions WHERE id = ? AND kind = 'auth.recovery'",
                [$context['action_id']],
            ));
            $this->assertNotNull($entry['query_digest']);
        }
        // ...and the real outcome by the deferred action, off-request.
        $this->assertAudited('auth.recovery_processed', 'success', $userId);
        $this->assertAudited('auth.recovery_processed', 'no_match');
        foreach ([...$requests, ...$this->auditEntries('auth.recovery_processed')] as $entry) {
            $this->assertStringNotContainsString('known@test.local', (string) $entry['context']);
            $this->assertNotNull($entry['query_digest']);
        }
        $this->assertSame($requests[0]['query_digest'], $this->auditEntries('auth.recovery_processed')[0]['query_digest']);

        // The handler only queued the email (purpose auth.recovery); the outbox delivered it and
        // recorded the real delivery outcome — here 'suppressed', a reserved test domain.
        $processed = array_values(array_filter(
            $this->auditEntries('auth.recovery_processed'),
            static fn (array $entry): bool => $entry['outcome'] === 'success',
        ));
        $context = json_decode((string) $processed[0]['context'], true);
        $this->assertSame('queued', $context['mail']);
        $outbox = $this->db->fetchOne('SELECT purpose, status, attempts FROM mail_outbox WHERE id = ?', [$context['outbox_id']]);
        $this->assertNotNull($outbox);
        $this->assertSame(['auth.recovery', 'suppressed', 1], [$outbox['purpose'], $outbox['status'], (int) $outbox['attempts']]);
        $this->assertSame('auth.recovery', RecoveryService::MAIL_PURPOSE);
    }

    public function testOnlyTheTokenHashIsStored(): void
    {
        $userId = $this->factory->user('tenant', ['identifier' => 'hashonly@test.local']);
        $this->post('/recover', ['identifier' => 'hashonly@test.local']);
        $token = $this->tokenFromMail();
        $stored = (string) $this->db->fetchValue('SELECT token_hash FROM password_resets WHERE user_id = ?', [$userId]);
        $this->assertNotSame($token, $stored);
        $this->assertSame($this->factory->hasher()->lookup($token, Hasher::KIND_TOKEN), $stored);
    }

    public function testResetLinkSetsANewPasswordAndEndsEverySession(): void
    {
        $userId = $this->factory->user('landlord', ['identifier' => 'reset-me@test.local']);
        $this->actingAs($userId);
        $this->get('/dashboard')->assertRedirect('/landlord');
        $signedInSession = $this->sessionId;

        $this->asGuest();
        $this->post('/recover', ['identifier' => 'reset-me@test.local']);
        $token = $this->tokenFromMail();
        $this->get('/recover/' . $token)->assertOk()->assertSee('Choose a new password');
        $this->assertAudited('auth.reset_link_open', 'success', $userId);

        $this->post('/recover/' . $token, ['password' => 'Brand-New-Pass-99', 'password_confirmation' => 'Brand-New-Pass-99'])
            ->assertRedirect('/login')->follow()->assertSee('Your password has been changed');
        $this->assertAudited('auth.password_reset', 'success', $userId);
        $this->assertNotNull($this->db->fetchValue('SELECT used_at FROM password_resets WHERE user_id = ?', [$userId]));

        // The old session was ended by the session_version bump.
        $this->sessionId = $signedInSession;
        $this->get('/dashboard')->assertRedirect('/login');
        $this->assertAudited('auth.session_terminated', 'denied', $userId);

        $this->asGuest();
        $this->post('/login', ['identifier' => 'reset-me@test.local', 'password' => 'Brand-New-Pass-99', 'role' => 'landlord'])
            ->assertRedirect('/landlord');
    }

    public function testALinkWorksOnlyOnce(): void
    {
        $userId = $this->factory->user('tenant');
        $token = $this->accounts->resetToken($userId);
        $form = ['password' => 'First-Choice-11', 'password_confirmation' => 'First-Choice-11'];
        $this->post('/recover/' . $token, $form)->assertRedirect('/login');
        $this->post('/recover/' . $token, ['password' => 'Second-Choice-22', 'password_confirmation' => 'Second-Choice-22'])
            ->assertRedirect('/recover')->follow()->assertSee('invalid or has expired');
        $this->get('/recover/' . $token)->assertOk()->assertSee('Link not valid');
        $this->assertAudited('auth.password_reset', 'failed');
        $this->assertAudited('auth.reset_link_open', 'no_match');
    }

    public function testExpiredAndUnknownLinksAreRejected(): void
    {
        $userId = $this->factory->user('tenant');
        $expired = $this->accounts->resetToken($userId, -5);
        $this->get('/recover/' . $expired)->assertOk()->assertSee('Link not valid');
        $this->post('/recover/' . $expired, ['password' => 'Whatever-Pass-1', 'password_confirmation' => 'Whatever-Pass-1'])
            ->assertRedirect('/recover');
        $this->get('/recover/' . Hasher::randomToken())->assertOk()->assertSee('Link not valid');
        $this->assertAudited('auth.password_reset', 'failed');
        $successes = array_filter($this->auditEntries('auth.password_reset'), static fn (array $e): bool => $e['outcome'] === 'success');
        $this->assertSame([], $successes);
    }

    public function testNewPasswordMustMeetThePolicy(): void
    {
        $userId = $this->factory->user('tenant');
        $token = $this->accounts->resetToken($userId);
        $this->post('/recover/' . $token, ['password' => 'short', 'password_confirmation' => 'short'])
            ->assertRedirect('/recover/' . $token)->follow()->assertSee('at least 10 characters');
        $this->post('/recover/' . $token, ['password' => 'Long-Enough-123', 'password_confirmation' => 'Mismatch-123456'])
            ->assertRedirect('/recover/' . $token);
        $this->assertNull($this->db->fetchValue('SELECT used_at FROM password_resets WHERE user_id = ?', [$userId]));
    }

    public function testSuspendedAccountsGetNoLinkButTheSameAnswer(): void
    {
        $userId = $this->factory->user('tenant', ['identifier' => 'suspended-reset@test.local', 'status' => 'suspended']);
        $this->post('/recover', ['identifier' => 'suspended-reset@test.local'])->assertRedirect('/recover')
            ->follow()->assertSee(RecoveryController::SAME_ANSWER);
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM password_resets WHERE user_id = ?', [$userId]));
        $this->assertAudited('auth.recovery_processed', 'denied', $userId);
        $this->assertSame('account_suspended', json_decode((string) $this->auditEntries('auth.recovery_processed')[0]['context'], true)['reason']);

        // A link issued before the suspension cannot be used either.
        $token = $this->accounts->resetToken($userId);
        $this->get('/recover/' . $token)->assertSee('Link not valid');
        $this->post('/recover/' . $token, ['password' => 'Sneaky-Pass-123', 'password_confirmation' => 'Sneaky-Pass-123'])
            ->assertRedirect('/recover');
    }

    public function testANewerLinkClosesOlderOnes(): void
    {
        $userId = $this->factory->user('tenant', ['identifier' => 'two-links@test.local']);
        $this->post('/recover', ['identifier' => 'two-links@test.local']);
        $first = $this->tokenFromMail();
        // Past the coalescing window (one reset email per account per 5 minutes).
        $this->db->run('UPDATE password_resets SET created_at = NOW() - INTERVAL 6 MINUTE WHERE user_id = ?', [$userId]);
        $this->post('/recover', ['identifier' => 'two-links@test.local']);
        $second = $this->tokenFromMail();
        $this->get('/recover/' . $first)->assertSee('Link not valid');
        $this->get('/recover/' . $second)->assertSee('Choose a new password');
    }

    /**
     * Coalescing: a second request for the same account within RecoveryService::COALESCE_MINUTES
     * creates no new link and queues no email (no email-bombing an account, and a client cannot
     * use its own accounts to fill the isolated delivery pool). The first link stays valid.
     */
    public function testRepeatedRequestsWithinTheWindowAreCoalesced(): void
    {
        $userId = $this->factory->user('tenant', ['identifier' => 'coalesce@test.local']);
        $this->post('/recover', ['identifier' => 'coalesce@test.local']);
        $first = $this->tokenFromMail();
        $this->post('/recover', ['identifier' => 'coalesce@test.local'])->assertRedirect('/recover');

        $this->assertSame([], $this->lastContainer->get(Mailer::class)->sent(), 'no second email');
        $this->assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM password_resets WHERE user_id = ?', [$userId]));
        $contexts = array_map(
            static fn (array $e): array => (array) json_decode((string) $e['context'], true),
            $this->auditEntries('auth.recovery_processed'),
        );
        $this->assertSame(['queued', 'coalesced'], array_column($contexts, 'mail'));
        // The coalesced request still queued its one message: a decoy in the email's place.
        $this->assertSame([$this->lastDeferredMail[0] ?? null], array_column($contexts, 'decoy_outbox_id'));
        $this->assertSame(Mailer::DECOY_PURPOSE, $this->db->fetchValue('SELECT purpose FROM mail_outbox WHERE id = ?', [$this->lastDeferredMail[0]]));
        $this->get('/recover/' . $first)->assertSee('Choose a new password');
    }

    public function testRecoveryRequestsAreRateLimited(): void
    {
        $this->factory->user('tenant', ['identifier' => 'flood@test.local']);
        for ($i = 0; $i < 5; $i++) {
            $this->post('/recover', ['identifier' => 'flood@test.local'])->assertRedirect('/recover');
        }
        $this->post('/recover', ['identifier' => 'flood@test.local'])->assertStatus(429);
        $this->assertAudited('security.throttled', 'denied');
    }

    /**
     * Mail is real now (Mailer + SMTP): the reset message is the branded template with a plain
     * text and an HTML part, and the request page tells people to check their email instead of
     * pointing at a prototype outbox file.
     */
    public function testTheResetEmailIsBrandedAndThePageSaysCheckYourEmail(): void
    {
        $this->get('/recover')->assertOk()->assertSee('Check your email')
            ->assertDontSee('Prototype note')->assertDontSee('outbox');

        $this->factory->user('tenant', ['identifier' => 'branded@test.local', 'display_name' => 'Nyasha']);
        $response = $this->post('/recover', ['identifier' => 'branded@test.local'])->assertRedirect('/recover');
        $token = $this->tokenFromMail();
        $mail = $this->sentMail()[0];
        $response->follow()->assertSee('we have emailed a reset link')->assertSee('Check your email');
        $this->assertSame('Reset your POTVMS password', $mail['subject']);
        $this->assertStringContainsString('Hello Nyasha,', $mail['body']);
        $this->assertStringContainsString('within 60 minutes', $mail['body']);
        $this->assertStringContainsString('Choose a new password: ', $mail['body']);
        $this->assertNotNull($mail['html']);
        $this->assertStringContainsString('/recover/' . $token, (string) $mail['html']);
        $this->assertStringContainsString('POTVMS', (string) $mail['html']);
        $this->assertSame(Mailer::STATUS_SUPPRESSED, $mail['status'], 'reserved test domains are never delivered');
    }

    /**
     * An unverified self-registration (status pending) gets no reset link, only the same answer:
     * it must follow its registration link first (RegistrationVerificationTest).
     */
    public function testAnUnverifiedRegistrationGetsNoLinkButTheSameAnswer(): void
    {
        $userId = $this->factory->user('tenant', ['identifier' => 'not-yet@test.local', 'status' => 'pending']);
        $this->post('/recover', ['identifier' => 'not-yet@test.local'])->assertRedirect('/recover')
            ->follow()->assertSee(RecoveryController::SAME_ANSWER);
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM password_resets WHERE user_id = ?', [$userId]));
        $this->assertAudited('auth.recovery_processed', 'denied', $userId);
    }

    /**
     * One lock order for every recovery path (deadlock fix): the account row (users) is locked
     * before any password_resets row. The recovery handler and an administrator's link lock the
     * account and then close and insert links; setting a new password used to lock the link
     * first (FOR UPDATE on the link joined with its account) and then write the account — the
     * opposite order, so the two could deadlock. It now finds the link without a lock, locks the
     * account, then reads the link again FOR UPDATE and checks it again, all before any write.
     * (The deadlock itself, with two connections: tests/Integration/RecoveryLockOrderTest.)
     */
    public function testSettingANewPasswordLocksTheAccountBeforeTheResetLink(): void
    {
        $userId = $this->factory->user('tenant', ['identifier' => 'lock-order@test.local']);
        $token = $this->accounts->resetToken($userId);

        $this->db->recordStatements();
        $this->post('/recover/' . $token, ['password' => 'Lock-Order-Pass-26', 'password_confirmation' => 'Lock-Order-Pass-26'])
            ->assertRedirect('/login');
        $statements = $this->db->recordedStatements();

        $index = static function (string $pattern) use ($statements): ?int {
            return array_key_first(preg_grep($pattern, $statements));
        };
        $find = $index('/FROM password_resets r.*WHERE r\.token_hash = \?.*NOW\(\)$/s');
        $lockAccount = $index('/FROM users u LEFT JOIN institutions i ON i\.id = u\.institution_id WHERE u\.id = \? FOR UPDATE/');
        $lockLink = $index('/FROM password_resets r.*FOR UPDATE$/s');
        $firstWrite = $index('/^UPDATE (users|password_resets)\b/');
        $found = ['unlocked lookup' => $find, 'account lock' => $lockAccount, 'link lock' => $lockLink, 'first write' => $firstWrite];
        foreach ($found as $name => $at) {
            $this->assertNotNull($at, $name);
        }
        $this->assertLessThan($lockAccount, $find, 'the link is first found without a lock');
        $this->assertSame('-- transaction', $statements[$lockAccount - 1], 'the account lock opens the transaction');
        $this->assertLessThan($lockLink, $lockAccount, 'the account row is locked before the link');
        $this->assertLessThan($firstWrite, $lockLink, 'both locks are taken before any write');
        foreach (array_slice($statements, 0, $lockAccount) as $sql) {
            $this->assertDoesNotMatchRegularExpression('/FOR UPDATE|^UPDATE password_resets/', $sql, 'nothing locks a link before the account');
        }
        $this->assertAudited('auth.password_reset', 'success', $userId);
        $this->assertNotNull($this->db->fetchValue('SELECT used_at FROM password_resets WHERE user_id = ?', [$userId]));
    }

    public function testSignedInUsersCannotUseRecovery(): void
    {
        $this->actingAs($this->factory->user('tenant'))->get('/recover')->assertRedirect('/dashboard');
    }
}
