<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Core\Hasher;
use App\Services\Mail\OutboxDispatcher;
use App\Services\Mailer;
use App\Services\RegistrationService;
use Tests\Support\AccountsFactory;
use Tests\Support\FeatureTestCase;
use Tests\Support\RecordingTransport;

/**
 * Registration email verification — FR2 (§5.2 tenant self-registration), FR5 (§5.4 pending
 * trust tier), closing the open item "Registration duplicate check: the public registration
 * form can still reveal whether an ID number is already registered" [Blueprint decision,
 * RegistrationService]:
 * - following the emailed link activates the account and records email_verified_at (one
 *   transaction, audited tenant.email_verified), the same way whether or not the registration
 *   holds an identity-conflict claim (registration oracle); landlord invitations waiting for the
 *   national ID are linked only at the administrator's identity check (IdentityConflictReviewTest);
 * - unknown, expired and used links get one neutral page (audited);
 * - "send a new link" answers the same whatever the address, and a new link closes older ones
 *   (the request only queues a deferred action; FeatureTestCase runs it after the request, as
 *   PHP-FPM or the worker would, and delivers the email its handler queued — mail_outbox,
 *   purpose registration.resend, word for word the registration's own email — DeferredActionsTest
 *   covers the split); an address with nothing waiting gets no email, but its action queues a
 *   decoy in its place, so every resend queues exactly one message;
 * - a resend within RegistrationService::RESEND_COALESCE_MINUTES of the registration is
 *   coalesced against its link (no new link or email, a decoy instead): the registration email
 *   is queued in the outbox, which retries it, so the first link still arrives and still works.
 */
final class RegistrationVerificationTest extends FeatureTestCase
{
    private const EMAIL = 'farai.new@example.test';
    private const NATIONAL_ID = '47-123987 T 25';
    private const PASSWORD = 'Verify-Pass-2026';

    private AccountsFactory $accounts;

    protected function setUp(): void
    {
        parent::setUp();
        $this->accounts = new AccountsFactory($this->factory);
    }

    /**
     * Register through the form and return the token from the verification email (queued by
     * the registration's deferred action, delivered right after the response).
     */
    private function register(string $email = self::EMAIL, string $nationalId = self::NATIONAL_ID): string
    {
        $this->submit($email, $nationalId);

        return $this->tokenFromMail();
    }

    private function submit(string $email = self::EMAIL, string $nationalId = self::NATIONAL_ID): void
    {
        $this->post('/register', [
            'display_name' => 'Farai',
            'identifier' => $email,
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
            'full_name' => 'Farai Tinashe Gumbo',
            'id_type' => 'national_id',
            'national_id' => $nationalId,
            'passport' => '',
            'consent' => '1',
        ])->assertRedirect('/register/check-email');
    }

    /**
     * @return array<string, mixed> the context of the only tenant.verification_resend_processed entry
     */
    private function resendOutcome(): array
    {
        $entries = $this->auditEntries('tenant.verification_resend_processed');
        $this->assertCount(1, $entries);

        return json_decode((string) $entries[0]['context'], true);
    }

    private function tokenFromMail(): string
    {
        $mail = $this->sentMail();
        $this->assertCount(1, $mail);
        $this->assertSame(1, preg_match('#/register/verify/([A-Za-z0-9_\-]+)#', $mail[0]['body'], $m));

        return $m[1];
    }

    /**
     * @return list<array{to: string, subject: string, body: string, html: string|null, channel: string, status: string, sent_at: string}>
     */
    private function sentMail(): array
    {
        $this->assertNotNull($this->lastContainer);

        return $this->lastContainer->get(Mailer::class)->sent();
    }

    /**
     * @return array<string, mixed>
     */
    private function account(string $email = self::EMAIL): array
    {
        $row = $this->db->fetchOne('SELECT * FROM users WHERE identifier = ?', [$email]);
        $this->assertNotNull($row);

        return $row;
    }

    /**
     * Invitations waiting for the national ID are NOT linked here any more: only the
     * administrator's identity check links them (IdentityReviewService), so verification is the
     * same for every registration and a conflicted one never receives them.
     */
    public function testFollowingTheLinkActivatesTheAccountAndAllowsSignInButLinksNoInvitation(): void
    {
        $invite = $this->accounts->inviteByNationalId(self::NATIONAL_ID);
        $token = $this->register();
        $userId = (string) $this->account()['id'];
        $profile = $this->db->fetchOne('SELECT id, tvms_reference FROM tenant_profiles WHERE user_id = ?', [$userId]);

        $this->get('/register/verify/' . $token)->assertRedirect('/login')->follow()
            ->assertSee('Email address confirmed')->assertSee((string) $profile['tvms_reference'])
            ->assertSee('upload your identity document: an administrator will check it')
            ->assertDontSee('invited');

        $account = $this->account();
        $this->assertSame('active', $account['status']);
        $this->assertNotNull($account['email_verified_at']);
        $this->assertNotNull($this->db->fetchValue('SELECT used_at FROM email_verifications WHERE user_id = ?', [$userId]));
        $this->assertNull($this->db->fetchValue('SELECT tenant_profile_id FROM tenancies WHERE id = ?', [$invite['tenancy_id']]));
        $this->assertSame(0, $this->auditCount('tenancy.invite_linked'));
        $this->assertAudited('tenant.email_verified', 'success', $userId);
        $entry = $this->auditEntries('tenant.email_verified')[0];
        $this->assertSame($userId, $entry['actor_user_id']);
        $this->assertSame(['tenant_profile_id' => $profile['id']], json_decode((string) $entry['context'], true));

        $this->post('/login', ['identifier' => self::EMAIL, 'password' => self::PASSWORD, 'role' => 'tenant'])
            ->assertRedirect('/tenant');
    }

    public function testALinkWorksOnlyOnce(): void
    {
        $token = $this->register();
        $this->get('/register/verify/' . $token)->assertRedirect('/login');

        $this->get('/register/verify/' . $token)->assertOk()->assertSee('This link is invalid or has expired')
            ->assertSee('Register again')->assertSeeRaw('/register/resend');
        $this->assertAudited('tenant.email_verified', 'failed', (string) $this->account()['id']);
        $this->assertStringContainsString('used_link', (string) $this->auditEntries('tenant.email_verified')[1]['context']);
    }

    public function testAnExpiredLinkGetsTheSameNeutralPageAndActivatesNothing(): void
    {
        $token = $this->register();
        $userId = (string) $this->account()['id'];
        $this->db->run('UPDATE email_verifications SET expires_at = NOW() - INTERVAL 1 MINUTE WHERE user_id = ?', [$userId]);
        $expiredPage = $this->get('/register/verify/' . $token)->assertOk()->assertSee('This link is invalid or has expired')->body();

        $this->assertSame('pending', $this->account()['status']);
        $this->assertNull($this->account()['email_verified_at']);
        $this->assertAudited('tenant.email_verified', 'failed', $userId);
        $this->assertStringContainsString('expired_link', (string) $this->auditEntries('tenant.email_verified')[0]['context']);

        // An unknown link: the very same page.
        $unknownPage = $this->get('/register/verify/' . Hasher::randomToken())->assertOk()->body();
        $this->assertSame($expiredPage, $unknownPage);
        $this->assertAudited('tenant.email_verified', 'no_match');
        $this->assertSame(0, count(array_filter(
            $this->auditEntries('tenant.email_verified'),
            static fn (array $e): bool => $e['outcome'] === 'success',
        )));
    }

    public function testALinkForAnAccountSuspendedMeanwhileIsRefused(): void
    {
        $token = $this->register();
        $userId = (string) $this->account()['id'];
        $this->db->run("UPDATE users SET status = 'suspended' WHERE id = ?", [$userId]);

        $this->get('/register/verify/' . $token)->assertOk()->assertSee('This link is invalid or has expired');
        $this->assertSame('suspended', $this->account()['status']);
        $this->assertNull($this->account()['email_verified_at']);
        $this->assertStringContainsString('account_not_pending', (string) $this->auditEntries('tenant.email_verified')[0]['context']);
    }

    public function testResendSendsAFreshLinkAndClosesOlderOnes(): void
    {
        $first = $this->register();
        $registrationMail = $this->sentMail()[0];
        $userId = (string) $this->account()['id'];

        $this->get('/register/resend')->assertOk()->assertSee('Send a new confirmation link')->assertSeeRaw('name="_token"');
        // Past the coalescing window (one resend email per registration per 5 minutes).
        $this->db->run('UPDATE email_verifications SET created_at = NOW() - INTERVAL 6 MINUTE WHERE user_id = ?', [$userId]);
        $response = $this->post('/register/resend', ['identifier' => ' Farai.New@Example.TEST '])->assertRedirect('/register/resend');
        $second = $this->tokenFromMail();
        $resendMail = $this->sentMail()[0];
        $this->assertNotSame($first, $second);
        $this->assertSame(self::EMAIL, $this->sentMail()[0]['to']);
        $response->follow()->assertSee('If a registration for ' . self::EMAIL . ' is waiting');
        $this->assertAudited('tenant.verification_resend_request', 'success');
        $this->assertAudited('tenant.verification_resend_processed', 'success', $userId);
        $context = json_decode((string) $this->auditEntries('tenant.verification_resend_processed')[0]['context'], true);
        $this->assertSame(1, $context['previous_links_closed']);
        // The handler queued the email (never sent it); the outbox recorded the delivery outcome.
        $this->assertSame('queued', $context['mail']);
        $outbox = $this->db->fetchOne('SELECT purpose, status FROM mail_outbox WHERE id = ?', [$context['outbox_id']]);
        $this->assertNotNull($outbox);
        $this->assertSame([RegistrationService::RESEND_MAIL, 'suppressed'], [$outbox['purpose'], $outbox['status']]);
        $this->assertSame('registration.resend', RegistrationService::RESEND_MAIL);
        // Word for word the registration's own verification email; only the link differs.
        $this->assertSame($registrationMail['subject'], $resendMail['subject']);
        $this->assertSame(str_replace($first, 'TOKEN', $registrationMail['body']), str_replace($second, 'TOKEN', $resendMail['body']));
        $this->assertSame(
            str_replace($first, 'TOKEN', (string) $registrationMail['html']),
            str_replace($second, 'TOKEN', (string) $resendMail['html']),
        );

        $this->get('/register/verify/' . $first)->assertOk()->assertSee('This link is invalid or has expired');
        $this->get('/register/verify/' . $second)->assertRedirect('/login');
        $this->assertSame('active', $this->account()['status']);
    }

    /**
     * Resend coalescing against the registration's own link: within
     * RegistrationService::RESEND_COALESCE_MINUTES of registering, a resend creates no link and
     * no email (audited success, mail: coalesced). Safe, because the registration email is
     * queued in the outbox — never sent (or lost) inside the request — and the outbox retries
     * it, so the first link is still on its way and still works.
     */
    public function testAResendWithinTheWindowIsCoalescedAndTheFirstLinkStillWorks(): void
    {
        $first = $this->register();
        $userId = (string) $this->account()['id'];
        $outboxRows = (int) $this->db->fetchValue('SELECT COUNT(*) FROM mail_outbox');

        $this->post('/register/resend', ['identifier' => self::EMAIL])->assertRedirect('/register/resend');

        $this->assertCount(1, $this->lastDeferredActions, 'the request only queued its action (run after the response)');
        $this->assertSame('done', $this->db->fetchValue('SELECT status FROM deferred_actions WHERE id = ?', [$this->lastDeferredActions[0]]));
        $this->assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM email_verifications WHERE user_id = ?', [$userId]), 'no new link');
        // No new email: the one message every resend queues is a decoy here, delivered nowhere.
        $this->assertSame($outboxRows + 1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM mail_outbox'), 'one message queued');
        $this->assertCount(1, $this->lastDeferredMail);
        $decoy = $this->db->fetchOne('SELECT purpose, status FROM mail_outbox WHERE id = ?', [$this->lastDeferredMail[0]]);
        $this->assertSame([Mailer::DECOY_PURPOSE, 'suppressed'], [$decoy['purpose'] ?? null, $decoy['status'] ?? null]);
        $this->assertSame([], $this->sentMail(), 'no new email delivered');
        $this->assertAudited('tenant.verification_resend_processed', 'success', $userId);
        $context = $this->resendOutcome();
        $this->assertSame('coalesced', $context['mail']);
        $this->assertArrayNotHasKey('outbox_id', $context);
        $this->assertSame($this->lastDeferredMail[0], $context['decoy_outbox_id']);

        $this->get('/register/verify/' . $first)->assertRedirect('/login')->follow()->assertSee('Email address confirmed');
        $this->assertSame('active', $this->account()['status']);
    }

    /**
     * Why coalescing against the registration link is correct: when the registration email's
     * delivery fails, the outbox keeps that message and retries it — the same message, so the
     * same link — and a resend meanwhile adds nothing. Nothing is lost: the retry delivers the
     * first link, and it verifies. (A deliverable, non-reserved address, so the transport is
     * reached; it is an in-memory test transport, never the network.)
     */
    public function testWhenTheRegistrationEmailFailsTheOutboxRetriesItAndACoalescedResendLosesNothing(): void
    {
        $email = 'farai.retry@probe.home.arpa';
        $transport = new RecordingTransport(fail: true);
        $this->mailTransport = $transport;

        $this->submit($email);
        $this->assertSame([], $this->lastRequestSends, 'nothing is sent inside the request');
        $this->assertSame([], $this->lastQueuedMail, 'nothing is queued inside the request');
        $this->assertCount(2, $this->lastDeferredMail, 'the registration queued its email and a decoy for later');
        $outboxId = $this->lastDeferredMail[0];
        $row = $this->db->fetchOne('SELECT purpose, status, attempts, last_error FROM mail_outbox WHERE id = ?', [$outboxId]);
        $this->assertSame([RegistrationService::VERIFY_MAIL, 'queued', 1, 'delivery_failed'], [
            $row['purpose'],
            $row['status'],
            (int) $row['attempts'],
            $row['last_error'],
        ], 'the failed delivery waits in the outbox for its retry');
        $this->assertSame([], $transport->delivered);
        $userId = (string) $this->account($email)['id'];

        // A resend within the window: coalesced against the queued registration link.
        $transport->fail = false;
        $this->post('/register/resend', ['identifier' => $email])->assertRedirect('/register/resend');
        $this->assertSame('coalesced', $this->resendOutcome()['mail']);
        $this->assertSame([], $transport->delivered);
        $this->assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM email_verifications WHERE user_id = ?', [$userId]));

        // The outbox's retry delivers the registration's own message, and its link works.
        $this->db->run('UPDATE mail_outbox SET available_at = NOW() WHERE id = ?', [$outboxId]);
        $this->assertSame(
            ['sent' => 1, 'suppressed' => 0, 'retrying' => 0, 'failed' => 0],
            $this->container()->get(OutboxDispatcher::class)->dispatch([$outboxId]),
        );
        $this->assertCount(1, $transport->delivered);
        $this->assertSame($email, $transport->delivered[0]->to);
        $this->assertSame(1, preg_match('#/register/verify/([A-Za-z0-9_\-]+)#', $transport->delivered[0]->text, $m));
        $this->asGuest()->get('/register/verify/' . $m[1])->assertRedirect('/login');
        $this->assertSame('active', $this->account($email)['status']);
    }

    public function testResendAnswersTheSameForUnknownAndFinishedAccountsAndSendsNothing(): void
    {
        $active = $this->factory->user('tenant', ['identifier' => 'already.active@example.test']);

        $pages = [];
        foreach (['nobody.here@example.test', 'already.active@example.test'] as $email) {
            $this->post('/register/resend', ['identifier' => $email])->assertRedirect('/register/resend');
            $this->assertSame([], $this->sentMail(), $email);
            // Still exactly one message, as for a waiting registration: a decoy, delivered nowhere.
            $this->assertCount(1, $this->lastDeferredMail, $email);
            $this->assertSame(
                [Mailer::DECOY_PURPOSE, 'suppressed'],
                array_values((array) $this->db->fetchOne('SELECT purpose, status FROM mail_outbox WHERE id = ?', [$this->lastDeferredMail[0]])),
                $email,
            );
            $pages[] = str_replace($email, 'EMAIL', $this->get('/register/resend')->assertOk()->body());
        }
        $this->assertSame($pages[0], $pages[1]);
        $this->assertSame(2, $this->auditCount('tenant.verification_resend_request'));
        foreach ($this->auditEntries('tenant.verification_resend_request') as $entry) {
            $this->assertSame('success', $entry['outcome']);
            $this->assertNull($entry['subject_id']);
            $context = json_decode((string) $entry['context'], true);
            $this->assertSame(['deferred', 'action_id'], array_keys($context));
            $this->assertTrue($context['deferred']);
            $this->assertNotNull($this->db->fetchValue(
                "SELECT id FROM deferred_actions WHERE id = ? AND kind = 'registration.resend'",
                [$context['action_id']],
            ));
        }
        $this->assertAudited('tenant.verification_resend_processed', 'no_match');
        $this->assertAudited('tenant.verification_resend_processed', 'denied', $active);
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM email_verifications WHERE user_id = ?', [$active]));
    }

    public function testResendNeedsAnEmailAddressAndIsThrottled(): void
    {
        $this->post('/register/resend', ['identifier' => 'not-an-email'])->assertRedirect('/register/resend')->follow()
            ->assertSee('must be a valid email address');
        for ($i = 0; $i < 5; $i++) {
            $this->post('/register/resend', ['identifier' => 'flood@example.test'])->assertRedirect('/register/resend');
        }
        $this->post('/register/resend', ['identifier' => 'flood@example.test'])->assertStatus(429);
        $this->assertAudited('security.throttled', 'denied');
    }

    public function testSignedInUsersAreSentAwayFromVerificationPages(): void
    {
        $this->actingAs($this->factory->user('tenant'));
        $this->get('/register/resend')->assertRedirect('/dashboard');
        $this->get('/register/verify/' . Hasher::randomToken())->assertRedirect('/dashboard');
    }
}
