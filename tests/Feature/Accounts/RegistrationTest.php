<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Core\Hasher;
use App\Services\AuthService;
use App\Services\Mailer;
use App\Services\RegistrationService;
use Tests\Support\AccountsFactory;
use Tests\Support\FeatureTestCase;

/**
 * Tenant self-registration — FR2 (account onboarding), FR5 (tenant identity profile), §5.2,
 * §5.4: encrypted identity, keyed hashes, one national ID = one profile, pending trust tier.
 * TC13 (missing-field validation), TC25 (hash normalisation: a differently formatted national
 * ID is still a duplicate), TC26-style throttling.
 *
 * Closes the open item "Registration duplicate check: the public registration form can still
 * reveal whether an ID number is already registered" (the registration oracle) [Blueprint
 * decision, RegistrationService]: every valid submission gets the same redirect, the same
 * neutral "check your email" page and exactly one email to the typed address. The request only
 * queues a deferred action (RegistrationService::completeRegistration, run right after it by
 * FeatureTestCase, as PHP-FPM or the worker would). A new or taken identity number both create
 * a pending account and get the same verification email (a taken number is kept as an open
 * identity-conflict claim for the administrator); a taken email creates nothing and only tells
 * that address. Every outcome queues a second message 5–30 minutes later: the existing holder's
 * alert when an administrator has checked the holder, a decoy otherwise.
 * RegistrationOracleTest proves (a), (b) and (c) indistinguishable; verification
 * is covered by RegistrationVerificationTest, the administrator's side by
 * IdentityConflictReviewTest, the purge of unverified registrations by
 * PurgeUnverifiedRegistrationsJobTest.
 */
final class RegistrationTest extends FeatureTestCase
{
    private const NATIONAL_ID = '29-765432 K 18';

    private AccountsFactory $accounts;

    protected function setUp(): void
    {
        parent::setUp();
        $this->accounts = new AccountsFactory($this->factory);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function form(array $overrides = []): array
    {
        return $overrides + [
            'display_name' => 'Chipo',
            'identifier' => ' Chipo.New@Example.TEST ',
            'password' => 'Secure-Pass-2026',
            'password_confirmation' => 'Secure-Pass-2026',
            'full_name' => 'Chipo Ruvimbo Ndlovu',
            'id_type' => 'national_id',
            'national_id' => self::NATIONAL_ID,
            'passport' => '',
            'consent' => '1',
        ];
    }

    /**
     * Messages the last request's Mailer handled (ArrayTransport in tests; .test is suppressed):
     * registration mail is only queued in the request, so these are what the outbox delivered
     * right after the response (FeatureTestCase, as PHP-FPM would).
     *
     * @return list<array{to: string, subject: string, body: string, html: string|null, channel: string, status: string, sent_at: string}>
     */
    private function sentMail(): array
    {
        $this->assertNotNull($this->lastContainer);

        return $this->lastContainer->get(Mailer::class)->sent();
    }

    /**
     * The one message the last registration queued for the registrant: nothing was sent or
     * queued inside the request; the deferred action queued exactly two messages, this one
     * first — delivered after the response — and a second one ($second: a decoy, or the holder
     * alert) still waiting, due 5–30 minutes later.
     *
     * @return array<string, mixed> the registrant's mail_outbox row
     */
    private function queuedForRegistrant(string $purpose, string $second = Mailer::DECOY_PURPOSE): array
    {
        $this->assertSame([], $this->lastRequestSends, 'nothing is sent inside the registration request');
        $this->assertSame([], $this->lastQueuedMail, 'nothing is queued inside the registration request');
        $this->assertCount(2, $this->lastDeferredMail, 'the registration queued exactly two messages');
        $row = $this->db->fetchOne('SELECT * FROM mail_outbox WHERE id = ?', [$this->lastDeferredMail[0]]);
        $this->assertNotNull($row);
        $this->assertSame($purpose, $row['purpose']);
        $this->assertSame('chipo.new@example.test', $this->factory->crypto()->decrypt((string) $row['recipient_encrypted']));
        $this->assertSame('suppressed', $row['status'], 'delivered after the response (.test is suppressed)');
        $later = $this->db->fetchOne(
            'SELECT purpose, status, TIMESTAMPDIFF(SECOND, NOW(), available_at) AS due_in FROM mail_outbox WHERE id = ?',
            [$this->lastDeferredMail[1]],
        );
        $this->assertNotNull($later);
        $this->assertSame([$second, 'queued'], [$later['purpose'], $later['status']]);
        $this->assertGreaterThanOrEqual(RegistrationService::SECOND_MESSAGE_MIN_SECONDS - 60, (int) $later['due_in']);
        $this->assertLessThanOrEqual(RegistrationService::SECOND_MESSAGE_MAX_SECONDS, (int) $later['due_in']);

        return $row;
    }

    private function nationalIdHash(string $nationalId = self::NATIONAL_ID): string
    {
        return $this->factory->hasher()->lookup($nationalId, Hasher::KIND_NATIONAL_ID);
    }

    /**
     * Id of the profile holding a national ID, or null when none does.
     */
    private function profileIdFor(string $nationalId = self::NATIONAL_ID): mixed
    {
        return $this->db->fetchValue('SELECT id FROM tenant_profiles WHERE national_id_hash = ?', [$this->nationalIdHash($nationalId)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function lastRegisterAudit(): array
    {
        $entries = $this->auditEntries('tenant.register');
        $this->assertNotEmpty($entries);

        return $entries[count($entries) - 1];
    }

    public function testRegistrationFormRendersForGuests(): void
    {
        $this->get('/register')->assertOk()->assertSee('Register as a tenant')->assertSeeRaw('name="_token"')
            ->assertSeeRaw('name="consent"')->assertSeeRaw('type="email"')->assertSee('We email you a link to finish registering');
    }

    public function testSignedInUsersAreSentToTheirDashboard(): void
    {
        $this->actingAs($this->factory->user('landlord'))->get('/register')->assertRedirect('/dashboard');
        $this->get('/register/check-email')->assertRedirect('/dashboard');
    }

    public function testNewRegistrationCreatesAPendingAccountAndEmailsOnlyAVerificationLink(): void
    {
        $response = $this->post('/register', $this->form())->assertRedirect('/register/check-email');

        $user = $this->db->fetchOne("SELECT * FROM users WHERE identifier = 'chipo.new@example.test'");
        $this->assertNotNull($user);
        $this->assertSame('tenant', $user['role']);
        $this->assertSame('pending', $user['status'], 'the account waits for its email confirmation');
        $this->assertNull($user['email_verified_at']);
        $this->assertNull($user['institution_id']);
        $profile = $this->db->fetchOne('SELECT * FROM tenant_profiles WHERE user_id = ?', [$user['id']]);
        $this->assertNotNull($profile);
        $this->assertSame('pending', $profile['trust_tier']);
        $this->assertMatchesRegularExpression('/^TV-[A-Z2-9]{4}-[A-Z2-9]{4}$/', (string) $profile['tvms_reference']);
        // PII is encrypted at rest and looked up by keyed hash only.
        $this->assertStringNotContainsString('Chipo', (string) $profile['full_name_encrypted']);
        $this->assertStringNotContainsString('765432', (string) $profile['national_id_encrypted']);
        $this->assertSame('Chipo Ruvimbo Ndlovu', $this->factory->crypto()->decrypt((string) $profile['full_name_encrypted']));
        $this->assertSame($this->nationalIdHash('29765432K18'), $profile['national_id_hash']);
        $this->assertNull($profile['passport_hash']);

        // One verification link: only its keyed hash is stored, and it expires after the setting.
        // The deferred action queued its email (nothing is sent in the request), delivered after
        // the response, and a decoy for later (a free number has no holder to alert).
        $outbox = $this->queuedForRegistrant(RegistrationService::VERIFY_MAIL);
        $mail = $this->sentMail();
        $this->assertCount(1, $mail);
        $this->assertSame('chipo.new@example.test', $mail[0]['to']);
        $this->assertSame('Confirm your email to finish registering with POTVMS', $mail[0]['subject']);
        $this->assertNotNull($mail[0]['html']);
        $this->assertSame(1, preg_match('#/register/verify/([A-Za-z0-9_\-]+)#', $mail[0]['body'], $m));
        $this->assertStringContainsString('48 hours', $mail[0]['body']);
        $link = $this->db->fetchOne('SELECT * FROM email_verifications WHERE user_id = ?', [$user['id']]);
        $this->assertNotNull($link);
        $this->assertSame($this->factory->hasher()->lookup($m[1], Hasher::KIND_TOKEN), $link['token_hash']);
        $this->assertNull($link['used_at']);
        $hours = (strtotime((string) $link['expires_at']) - strtotime((string) $link['created_at'])) / 3600;
        $this->assertEqualsWithDelta(48, $hours, 0.01);
        // The email carries nothing the registrant typed but the address (no name, no identity number).
        foreach (['Chipo', 'Ndlovu', '765432', (string) $profile['tvms_reference']] as $typed) {
            $this->assertStringNotContainsString($typed, $mail[0]['body']);
            $this->assertStringNotContainsString($typed, (string) $mail[0]['html']);
        }

        // The request is audited as tenant.register_request (digests only), the outcome by the
        // deferred action as tenant.register, attributed to the new account.
        $this->assertCount(1, $this->auditEntries('tenant.register_request'));
        $this->assertAudited('tenant.register', 'success', (string) $profile['id']);
        $entry = $this->lastRegisterAudit();
        $this->assertSame($user['id'], $entry['actor_user_id']);
        $this->assertSame('deferred:registration.submit', $entry['user_agent']);
        $this->assertStringNotContainsString('765432', (string) $entry['context']);
        $this->assertStringNotContainsString('chipo', strtolower((string) $entry['context']));
        $context = json_decode((string) $entry['context'], true);
        $this->assertSame(['queued', $outbox['id']], [$context['mail'], $context['outbox_id']]);
        $this->assertSame($this->lastDeferredMail[1], $context['decoy_outbox_id']);

        $response->follow()->assertOk()->assertSee('Check your email')->assertSee('chipo.new@example.test')
            ->assertSee('expires in 48 hours')->assertDontSee((string) $profile['tvms_reference']);
    }

    public function testTenantCanRegisterWithAPassportInstead(): void
    {
        $this->post('/register', $this->form(['id_type' => 'passport', 'national_id' => '', 'passport' => 'fn 123456']))
            ->assertRedirect('/register/check-email');
        $profile = $this->db->fetchOne(
            'SELECT p.* FROM tenant_profiles p JOIN users u ON u.id = p.user_id WHERE u.identifier = ?',
            ['chipo.new@example.test'],
        );
        $this->assertNotNull($profile);
        $this->assertNull($profile['national_id_hash']);
        $this->assertSame($this->factory->hasher()->lookup('FN123456', Hasher::KIND_PASSPORT), $profile['passport_hash']);
    }

    /**
     * The core of the open item: the registrant sees exactly the same bytes whether the details
     * were new, the identity number was taken, or the email was taken (pending or active).
     */
    public function testTheAnswerIsByteIdenticalForNewDuplicateIdentityAndDuplicateEmail(): void
    {
        $this->factory->tenant('identity_checked', [], self::NATIONAL_ID);
        $email = 'same.person@example.test';

        // Each registrant follows the redirect straight away, as a browser does.
        $submit = function (string $nationalId) use ($email): array {
            $response = $this->post('/register', $this->form(['identifier' => $email, 'national_id' => $nationalId]));

            return [$response, $response->follow()->assertOk()->assertSee($email)->body()];
        };
        $results = [
            'duplicate_identity' => $submit(self::NATIONAL_ID),
            'new' => $submit('30-111222 B 33'),
            'duplicate_email_pending' => $submit('31-333444 C 55'),
        ];
        $this->db->run("UPDATE users SET status = 'active', email_verified_at = NOW() WHERE identifier = ?", [$email]);
        $results['duplicate_email_active'] = $submit('32-555666 D 77');

        $this->assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM users WHERE identifier = ?', [$email]));
        [$reference, $referencePage] = $results['new'];
        foreach ($results as $case => [$response, $page]) {
            $response->assertRedirect('/register/check-email');
            $this->assertSame($reference->status(), $response->status(), $case);
            $this->assertSame($reference->response->headers(), $response->response->headers(), $case);
            $this->assertSame($reference->body(), $response->body(), $case);
            $this->assertSame($referencePage, $page, "the {$case} page differs from the new-registration page");
        }
        $this->assertStringContainsString('If the details can be registered', $referencePage);
    }

    public function testDuplicateEmailCreatesNothingAndOnlyTellsThatAddress(): void
    {
        $existing = $this->factory->user('landlord', ['identifier' => 'chipo.new@example.test']);

        $this->post('/register', $this->form())->assertRedirect('/register/check-email');

        $this->assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM users WHERE identifier = 'chipo.new@example.test'"));
        $this->assertNull($this->profileIdFor());
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM email_verifications WHERE user_id = ?', [$existing]));

        $outbox = $this->queuedForRegistrant(RegistrationService::ADDRESS_TAKEN_MAIL);
        $mail = $this->sentMail();
        $this->assertCount(1, $mail);
        $this->assertSame('chipo.new@example.test', $mail[0]['to']);
        $this->assertSame('Someone tried to register with your email address', $mail[0]['subject']);
        $this->assertStringContainsString('no new account was created', $mail[0]['body']);
        $this->assertStringContainsString('/recover', $mail[0]['body']);
        foreach (['Chipo', '765432', 'Ndlovu'] as $typed) {
            $this->assertStringNotContainsString($typed, $mail[0]['body']);
        }

        $entry = $this->lastRegisterAudit();
        $this->assertSame('denied', $entry['outcome']);
        $this->assertNull($entry['subject_id']);
        $this->assertNotNull($entry['query_digest']);
        $context = json_decode((string) $entry['context'], true);
        $this->assertSame('duplicate_identifier', $context['reason']);
        $this->assertSame(['queued', $outbox['id']], [$context['address_notice'], $context['outbox_id']]);
        $this->assertSame($this->lastDeferredMail[1], $context['decoy_outbox_id'], 'the second message is a decoy');
        $this->assertStringNotContainsString('chipo', strtolower((string) $entry['context']));
    }

    public function testDuplicateEmailOfAnUnfinishedRegistrationPointsToANewLink(): void
    {
        $this->post('/register', $this->form());
        $this->post('/register', $this->form(['national_id' => '30-111222 B 33']))->assertRedirect('/register/check-email');

        $this->queuedForRegistrant(RegistrationService::ADDRESS_TAKEN_MAIL);
        $mail = $this->sentMail();
        $this->assertCount(1, $mail);
        $this->assertSame('Your POTVMS registration is not finished yet', $mail[0]['subject']);
        $this->assertStringContainsString('/register/resend', $mail[0]['body']);
        $this->assertSame(0, preg_match('#/register/verify/#', $mail[0]['body']), 'no link to someone who only typed the address');
        $this->assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM users WHERE identifier = 'chipo.new@example.test'"));
        $this->assertNull($this->profileIdFor('30-111222 B 33'));
    }

    /**
     * Holder alerts queued (mail_outbox, decrypted) for one recipient.
     *
     * @return list<array{purpose: string, subject: string, status: string, text: string, html: string}>
     */
    private function queuedAlertsTo(string $recipient): array
    {
        $alerts = [];
        $rows = $this->db->fetchAll('SELECT * FROM mail_outbox WHERE purpose = ? ORDER BY created_at, id', [RegistrationService::HOLDER_ALERT]);
        foreach ($rows as $row) {
            if ($this->factory->crypto()->decrypt((string) $row['recipient_encrypted']) !== $recipient) {
                continue;
            }
            $alerts[] = [
                'purpose' => (string) $row['purpose'],
                'subject' => (string) $row['subject'],
                'status' => (string) $row['status'],
                'text' => $this->factory->crypto()->decrypt((string) $row['text_encrypted']),
                'html' => $this->factory->crypto()->decrypt((string) $row['html_encrypted']),
            ];
        }

        return $alerts;
    }

    /**
     * Registration oracle: a taken identity number is ACCEPTED like a new one — a pending
     * account and profile, the same single verification email — with the number kept as an
     * open identity-conflict claim for the administrator, and the holder's alert queued in
     * mail_outbox after the registrant's own email; nothing is sent during the request.
     */
    public function testATakenIdentityNumberBecomesAnOpenClaimAndOnlyTheHolderAlertIsQueued(): void
    {
        $holder = $this->factory->tenant('identity_checked', [], self::NATIONAL_ID);
        $holderEmail = 'holder.tenant@example.test';
        $this->db->run('UPDATE users SET identifier = ? WHERE id = ?', [$holderEmail, $holder['user_id']]);
        $holderBefore = $this->db->fetchOne('SELECT * FROM tenant_profiles WHERE id = ?', [$holder['profile_id']]);

        // Same number, different spacing and case (TC25): still the same hash.
        $this->post('/register', $this->form(['national_id' => '29765432k18']))->assertRedirect('/register/check-email');

        $user = $this->db->fetchOne("SELECT * FROM users WHERE identifier = 'chipo.new@example.test'");
        $this->assertNotNull($user, 'the registration is accepted');
        $this->assertSame('pending', $user['status']);
        $profile = $this->db->fetchOne('SELECT * FROM tenant_profiles WHERE user_id = ?', [$user['id']]);
        $this->assertNotNull($profile);
        $this->assertSame('pending', $profile['trust_tier']);
        $this->assertNull($profile['national_id_hash'], 'the number is not held by the new profile');
        $this->assertSame($this->nationalIdHash(), $profile['claimed_identity_hash']);
        $this->assertSame('national_id', $profile['claimed_identity_kind']);
        $this->assertSame($holder['profile_id'], $profile['identity_conflict_profile_id']);
        $this->assertSame('open', $profile['identity_conflict_status']);
        $this->assertSame('29765432k18', $this->factory->crypto()->decrypt((string) $profile['national_id_encrypted']));
        $this->assertSame($holderBefore, $this->db->fetchOne('SELECT * FROM tenant_profiles WHERE id = ?', [$holder['profile_id']]));

        // Nothing sent in the request. Queued by the deferred action: first the ordinary
        // verification link to the registrant, due at once, then the holder's alert in the place
        // every other registration has a decoy, due 5–30 minutes later.
        $this->queuedForRegistrant(RegistrationService::VERIFY_MAIL, RegistrationService::HOLDER_ALERT);
        // Delivered after the response: one email, to the registrant — the verification link.
        $mail = $this->sentMail();
        $this->assertSame(['chipo.new@example.test'], array_column($mail, 'to'), 'the alert is not due yet');
        $this->assertSame('Confirm your email to finish registering with POTVMS', $mail[0]['subject']);
        $this->assertSame(1, preg_match('#/register/verify/[A-Za-z0-9_\-]+#', $mail[0]['body']));
        $alerts = $this->queuedAlertsTo($holderEmail);
        $this->assertCount(1, $alerts);
        $this->assertSame('queued', $alerts[0]['status']);

        // Once due, the worker delivers the alert (here: in-process); it names nothing of the registrant.
        $this->assertSame(['sent' => 0, 'suppressed' => 1, 'retrying' => 0, 'failed' => 0], $this->deliverDelayedMail([$this->lastDeferredMail[1]]));
        $alerts = $this->queuedAlertsTo($holderEmail);
        $this->assertSame('suppressed', $alerts[0]['status'], 'delivered once due (.test is suppressed)');
        $this->assertSame('Someone registered with your identity number', $alerts[0]['subject']);
        $this->assertStringContainsString('gave your national ID number', $alerts[0]['text']);
        $this->assertStringContainsString('tell the platform administrator', $alerts[0]['text']);
        foreach (['chipo.new@example.test', 'Chipo', 'Ndlovu', '765432', (string) $profile['tvms_reference']] as $registrantData) {
            $this->assertStringNotContainsString($registrantData, $alerts[0]['text'] . $alerts[0]['html']);
        }

        // Audited as a successful registration; only the audit log records the conflict.
        $this->assertAudited('tenant.register', 'success', (string) $profile['id']);
        $entry = $this->lastRegisterAudit();
        $this->assertSame($this->factory->hasher()->digest(['identity_hash' => $this->nationalIdHash()]), $entry['query_digest']);
        $context = json_decode((string) $entry['context'], true);
        $this->assertTrue($context['identity_conflict']);
        $this->assertSame('queued', $context['holder_alert']);
        $this->assertSame($this->lastDeferredMail[1] ?? null, $context['holder_alert_outbox_id']);
        $this->assertArrayNotHasKey('decoy_outbox_id', $context);
        foreach (['765432', 'chipo', 'holder.tenant', $holder['user_id'], $holder['profile_id']] as $pii) {
            $this->assertStringNotContainsString($pii, strtolower((string) $entry['context']));
        }
    }

    public function testAFreeNumberRecordsNoConflictAndQueuesADecoyInsteadOfAnAlert(): void
    {
        $this->post('/register', $this->form())->assertRedirect('/register/check-email');

        $context = json_decode((string) $this->lastRegisterAudit()['context'], true);
        $this->assertFalse($context['identity_conflict']);
        $this->assertSame('none', $context['holder_alert']);
        $this->queuedForRegistrant(RegistrationService::VERIFY_MAIL, Mailer::DECOY_PURPOSE);
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM mail_outbox WHERE purpose = ?', [RegistrationService::HOLDER_ALERT]));
        $profile = $this->db->fetchOne('SELECT * FROM tenant_profiles WHERE national_id_hash = ?', [$this->nationalIdHash()]);
        $this->assertNotNull($profile);
        $this->assertNull($profile['claimed_identity_hash']);
        $this->assertNull($profile['identity_conflict_status']);
    }

    /**
     * Registration oracle: whoever registered a number first is alerted only once an
     * administrator has checked their identity — otherwise the alert would tell a prober, at
     * their first address, that the number was tried again.
     */
    public function testAnIdentityNumberHeldByAnUnfinishedRegistrationIsClaimedButThatRegistrantIsNotAlerted(): void
    {
        $this->post('/register', $this->form(['identifier' => 'first.registrant@example.test']));
        $first = $this->db->fetchValue(
            "SELECT p.id FROM tenant_profiles p JOIN users u ON u.id = p.user_id WHERE u.identifier = 'first.registrant@example.test'",
        );
        $this->asGuest()->post('/register', $this->form())->assertRedirect('/register/check-email');

        $this->assertSame(['chipo.new@example.test'], array_column($this->sentMail(), 'to'));
        $claim = $this->db->fetchOne(
            "SELECT p.* FROM tenant_profiles p JOIN users u ON u.id = p.user_id WHERE u.identifier = 'chipo.new@example.test'",
        );
        $this->assertNotNull($claim);
        $this->assertSame($first, $claim['identity_conflict_profile_id']);
        $this->assertSame('open', $claim['identity_conflict_status']);
        $this->assertSame([], $this->queuedAlertsTo('first.registrant@example.test'));
        $this->assertSame('holder_unchecked', json_decode((string) $this->lastRegisterAudit()['context'], true)['holder_alert']);
        // The alert's place goes to a decoy: the same two messages as any registration.
        $this->queuedForRegistrant(RegistrationService::VERIFY_MAIL, Mailer::DECOY_PURPOSE);
    }

    public function testANumberOnlyClaimedByAnOpenConflictIsNotFreeEither(): void
    {
        $holder = $this->factory->tenant('pending', [], self::NATIONAL_ID);
        $this->post('/register', $this->form(['identifier' => 'first.claim@example.test']));
        $firstClaim = $this->db->fetchValue(
            "SELECT p.id FROM tenant_profiles p JOIN users u ON u.id = p.user_id WHERE u.identifier = 'first.claim@example.test'",
        );
        // The holder disappears (as a purged unverified registration would).
        $this->db->run('DELETE FROM tenant_profiles WHERE id = ?', [$holder['profile_id']]);
        $this->db->run('DELETE FROM users WHERE id = ?', [$holder['user_id']]);

        $this->asGuest()->post('/register', $this->form())->assertRedirect('/register/check-email');

        $claim = $this->db->fetchOne(
            "SELECT p.* FROM tenant_profiles p JOIN users u ON u.id = p.user_id WHERE u.identifier = 'chipo.new@example.test'",
        );
        $this->assertNotNull($claim);
        $this->assertNull($claim['national_id_hash']);
        $this->assertSame($firstClaim, $claim['identity_conflict_profile_id']);
        $this->assertSame('open', $claim['identity_conflict_status']);
    }

    public function testAHolderWhoSignsInWithAPhoneNumberIsNotAlerted(): void
    {
        $holder = $this->factory->tenant('identity_checked', [], self::NATIONAL_ID);
        $this->db->run('UPDATE users SET identifier = ? WHERE id = ?', ['+263771234567', $holder['user_id']]);

        $this->post('/register', $this->form())->assertRedirect('/register/check-email');

        $this->assertSame(['chipo.new@example.test'], array_column($this->sentMail(), 'to'));
        $this->assertSame([], $this->queuedAlertsTo('+263771234567'));
        $this->assertSame('no_email', json_decode((string) $this->lastRegisterAudit()['context'], true)['holder_alert']);
        $this->queuedForRegistrant(RegistrationService::VERIFY_MAIL, Mailer::DECOY_PURPOSE);
    }

    public function testMissingFieldsAreReportedAndNothingIsCreated(): void
    {
        $before = (int) $this->db->fetchValue('SELECT COUNT(*) FROM users');
        $this->post('/register', ['id_type' => 'national_id'])->assertRedirect('/register')->follow()
            ->assertSee('Display name is required.')
            ->assertSee('Email address is required.')
            ->assertSee('Password is required.')
            ->assertSee('Full name is required.')
            ->assertSee('Consent to identity processing must be accepted.');
        $this->assertSame($before, (int) $this->db->fetchValue('SELECT COUNT(*) FROM users'));
    }

    public function testPasswordPolicyAndConfirmationAreEnforced(): void
    {
        $this->post('/register', $this->form(['password' => 'short1', 'password_confirmation' => 'short1']))
            ->assertRedirect('/register')->follow()->assertSee('Password must be at least 10 characters.');
        $this->post('/register', $this->form(['password_confirmation' => 'Different-Pass-1']))
            ->assertRedirect('/register')->follow()->assertSee('Password confirmation does not match.');
        $this->post('/register', $this->form(['password' => 'onlyletterspassword', 'password_confirmation' => 'onlyletterspassword']))
            ->assertRedirect('/register')->follow()->assertSee('at least one letter and one number');
        $this->assertNull($this->db->fetchValue("SELECT id FROM users WHERE identifier = 'chipo.new@example.test'"));
    }

    public function testMalformedIdentityAndIdentifierAreRejected(): void
    {
        $this->post('/register', $this->form(['national_id' => '12345']))->assertRedirect('/register')->follow()
            ->assertSee('format 63-123456 A 42');
        $this->post('/register', $this->form(['id_type' => 'passport', 'national_id' => '', 'passport' => '']))
            ->assertRedirect('/register')->follow()->assertSee('passport number of 6 to 12');
        $this->post('/register', $this->form(['identifier' => 'not an email']))->assertRedirect('/register')->follow()
            ->assertSee('Enter a valid email address');
    }

    public function testSelfRegistrationNeedsAnEmailAddressNotAPhoneNumber(): void
    {
        $this->post('/register', $this->form(['identifier' => '+263 77 123 4567']))->assertRedirect('/register')->follow()
            ->assertSee('Enter a valid email address');
        $this->assertNull($this->db->fetchValue("SELECT id FROM users WHERE identifier = '+263771234567'"));
        $this->assertSame([], $this->sentMail());
    }

    public function testConsentIsRequired(): void
    {
        $this->post('/register', $this->form(['consent' => '']))->assertRedirect('/register')->follow()
            ->assertSee('must be accepted');
    }

    public function testInvitationsAreNotLinkedAtRegistration(): void
    {
        $invite = $this->accounts->inviteByNationalId(self::NATIONAL_ID);

        $this->post('/register', $this->form())->assertRedirect('/register/check-email');

        $this->assertNull($this->db->fetchValue('SELECT tenant_profile_id FROM tenancies WHERE id = ?', [$invite['tenancy_id']]));
        $this->assertSame(0, $this->auditCount('tenancy.invite_linked'));
    }

    public function testEverySubmissionCountsAndTheSixthWithinAnHourIsThrottled(): void
    {
        // Whatever the outcome (taken identity, new, taken email), each valid submission counts.
        $this->factory->tenant('pending', [], '30-111222 B 33');
        $this->post('/register', $this->form(['national_id' => '30-111222 B 33']))->assertRedirect('/register/check-email');
        $this->post('/register', $this->form())->assertRedirect('/register/check-email');
        for ($i = 0; $i < 3; $i++) {
            $this->post('/register', $this->form(['national_id' => '3' . $i . '-222333 E 44']))->assertRedirect('/register/check-email');
        }

        $this->post('/register', $this->form(['national_id' => '39-222333 E 44']))->assertStatus(429);
        $this->assertAudited('security.throttled', 'denied');
        $this->assertStringContainsString('"bucket":"register"', (string) $this->auditEntries('security.throttled')[0]['context']);
        $this->assertNull($this->profileIdFor('39-222333 E 44'));
    }

    public function testTheIpBucketStopsOneAddressFromTryingManyEmails(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->post('/register', $this->form(['identifier' => "spray{$i}@example.test", 'national_id' => '4' . $i . '-765432 K 18']))
                ->assertRedirect('/register/check-email');
        }
        $this->post('/register', $this->form(['identifier' => 'spray-last@example.test']))->assertStatus(429);
        $this->assertStringContainsString('"bucket":"register_ip"', (string) $this->auditEntries('security.throttled')[0]['context']);
    }

    public function testAnUnverifiedAccountCannotSignInAndGetsTheGenericFailure(): void
    {
        $this->post('/register', $this->form())->assertRedirect('/register/check-email');

        $this->post('/login', ['identifier' => 'chipo.new@example.test', 'password' => 'Secure-Pass-2026', 'role' => 'tenant'])
            ->assertRedirect('/login')->follow()->assertSee(AuthService::GENERIC_FAILURE);
        $this->assertAudited('auth.login_failed', 'failed');
        $this->assertStringContainsString('account_pending', (string) $this->auditEntries('auth.login_failed')[0]['context']);
        $this->assertSame(0, $this->auditCount('auth.login'));
    }
}
