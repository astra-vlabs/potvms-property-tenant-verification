<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Core\Password;
use App\Services\DeferredActions;
use App\Services\Mailer;
use App\Services\RegistrationService;
use Tests\Support\FeatureTestCase;
use Tests\Support\RegistrationHelpers;

/**
 * Registration oracle — FR2 (§5.2 tenant self-registration), FR5 (§5.4 identity profile),
 * §12.3 ("fishing through records"), closing the open item "Registration duplicate check: the
 * public registration form can still reveal whether an ID number is already registered"
 * [Blueprint decision, RegistrationService].
 *
 * An unauthenticated registrant must never learn whether an email address or an identity
 * number is already registered: not from the HTTP answer, not from timing, not from the email
 * they receive or when it arrives, and not from what their account shows afterwards. These
 * tests compare case (a) (the number is free), case (b) (the number is held, so the
 * registration becomes an open identity conflict) and case (c) (the address is taken) at every
 * point the registrant can observe:
 * - the request does the same work in every branch and looks nothing up (R3): the same SQL,
 *   the same rows written (rate-limit counters, one deferred action, one audit entry), no
 *   users/profiles/links/mail — the deferred action (RegistrationService::completeRegistration,
 *   run right after the response by FeatureTestCase, as PHP-FPM or the worker would) does the
 *   rest;
 * - the HTTP answer and the "check your email" page are byte-identical (the address aside);
 * - the one email each receives is identical once the token and address are normalised;
 * - every branch queues EXACTLY TWO messages (R2): the registrant's own to the typed address
 *   (purpose registration.verify, or registration.address_taken for (c)), due at once, and a
 *   second one due 5–30 minutes later — the holder alert only for an identity-checked holder,
 *   a decoy otherwise — with the same outbox INSERT, and SENDS NOTHING in the request;
 * - after verification, every tenant workspace page is identical (names, references, dates and
 *   tokens normalised), and so is the answer to a change request for "the number on my profile";
 * - the global limits ('register_email', 'register_identity') refuse with the same 429 whether
 *   the number is free or taken — only how often it was tried matters.
 */
final class RegistrationOracleTest extends FeatureTestCase
{
    use RegistrationHelpers;

    /** Tenant workspace pages (the whole tenant menu). */
    private const WORKSPACE = [
        '/tenant',
        '/tenant/profile',
        '/tenant/tenancies',
        '/tenant/certificates',
        '/tenant/ratings',
        '/tenant/documents',
        '/tenant/reports/tenancy-history',
        '/tenant/notices',
    ];

    /**
     * A tenant already holding a number, identity checked, signing in with $email.
     */
    private function holder(string $number, string $idType = 'national_id', string $email = 'holder.oracle@example.test'): string
    {
        $overrides = $idType === 'passport' ? [
            'national_id_encrypted' => null,
            'national_id_hash' => null,
            'passport_encrypted' => $this->factory->crypto()->encrypt($number),
            'passport_hash' => $this->identityHash($number, 'passport'),
        ] : [];
        $holder = $this->factory->tenant('identity_checked', $overrides, $idType === 'national_id' ? $number : null);
        $this->db->run('UPDATE users SET identifier = ? WHERE id = ?', [$email, $holder['user_id']]);

        return $holder['profile_id'];
    }

    /**
     * A message as the registrant sees it, minus what legitimately differs (their address, the
     * one-time token, the delivery time).
     *
     * @param array{to: string, subject: string, body: string, html: string|null, channel: string, status: string} $message
     * @return array<string, mixed>
     */
    private function normalisedMail(array $message, string $email): array
    {
        $scrub = static fn (?string $text): ?string => $text === null ? null : str_replace(
            $email,
            'EMAIL',
            (string) preg_replace('#/register/verify/[A-Za-z0-9_\-]+#', '/register/verify/TOKEN', $text),
        );

        return [
            'subject' => $message['subject'],
            'body' => $scrub($message['body']),
            'html' => $scrub($message['html']),
            'channel' => $message['channel'],
            'status' => $message['status'],
        ];
    }

    /**
     * A page with what legitimately differs between two tenants replaced: TVMS and other
     * references, email addresses, dates/times, CSRF tokens and record ids in form values
     * (e.g. the tenant's own profile as a document owner).
     */
    private function normalisedPage(string $html, string ...$emails): string
    {
        $html = str_replace($emails, 'EMAIL', $html);
        $html = (string) preg_replace('/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/', 'UUID', $html);
        $html = (string) preg_replace('/\b[A-Z]{2}-[A-Z2-9]{4}-[A-Z2-9]{4}\b/', 'REF', $html);
        $html = (string) preg_replace('/\b\d{1,2} [A-Z][a-z]{2} \d{4}(, \d{2}:\d{2})?/', 'DATE', $html);
        $html = (string) preg_replace('/name="_token" value="[a-f0-9]+"/', 'name="_token" value="CSRF"', $html);

        return (string) preg_replace('/<meta name="csrf-token" content="[a-f0-9]+">/', '<meta name="csrf-token" content="CSRF">', $html);
    }

    /**
     * A queued message (lastQueuedRows()) minus what legitimately differs: the address and the token.
     *
     * @param array<string, mixed> $row
     * @return array{subject: string, text: string, html: string|null}
     */
    private function normalisedQueued(array $row, string $email): array
    {
        $normalised = $this->normalisedMail(
            [
                'to' => (string) $row['to'],
                'subject' => (string) $row['subject'],
                'body' => (string) $row['text'],
                'html' => $row['html'],
                'channel' => '',
                'status' => '',
            ],
            $email,
        );

        return ['subject' => $normalised['subject'], 'text' => (string) $normalised['body'], 'html' => $normalised['html']];
    }

    /**
     * The messages the last request queued for one address.
     *
     * @return list<array<string, mixed>>
     */
    private function lastQueuedTo(string $email): array
    {
        return array_values(array_filter($this->lastQueuedRows(), static fn (array $row): bool => $row['to'] === $email));
    }

    public function testTheAnswerAndTheEmailAreIdenticalWhetherTheNumberIsFreeOrTaken(): void
    {
        $cases = [
            'national_id' => ['52-400500 M 61', '53-400500 M 61'],
            'passport' => ['FN400561', 'FP400561'],
        ];
        foreach ($cases as $idType => [$taken, $free]) {
            $this->holder($taken, $idType, "holder.{$idType}@example.test");
            $freeEmail = "free.{$idType}@example.test";
            $takenEmail = "taken.{$idType}@example.test";

            $freeResponse = $this->submitRegistration($freeEmail, $free, $idType)->assertRedirect('/register/check-email');
            $freeSends = $this->lastRequestSends;
            $freeQueued = $this->lastQueuedTo($freeEmail);
            $freeMail = $this->lastRequestMailTo($freeEmail);
            $freePage = $freeResponse->follow()->assertOk()->assertSee($freeEmail)->body();
            $takenResponse = $this->submitRegistration($takenEmail, $taken, $idType)->assertRedirect('/register/check-email');
            $takenSends = $this->lastRequestSends;
            $takenQueued = $this->lastQueuedTo($takenEmail);
            $takenMail = $this->lastRequestMailTo($takenEmail);
            $takenPage = $takenResponse->follow()->assertOk()->assertSee($takenEmail)->body();

            // The HTTP answer: status, headers and body, then the page it leads to.
            $this->assertSame($freeResponse->status(), $takenResponse->status(), $idType);
            $this->assertSame($freeResponse->response->headers(), $takenResponse->response->headers(), $idType);
            $this->assertSame($freeResponse->body(), $takenResponse->body(), $idType);
            $this->assertSame(str_replace($freeEmail, 'EMAIL', $freePage), str_replace($takenEmail, 'EMAIL', $takenPage), $idType);

            // In the request: nothing sent, one message queued for the typed address, the same.
            $this->assertSame([], $freeSends, $idType);
            $this->assertSame([], $takenSends, $idType);
            $this->assertCount(1, $freeQueued, $idType);
            $this->assertCount(1, $takenQueued, $idType);
            $this->assertSame(RegistrationService::VERIFY_MAIL, $freeQueued[0]['purpose'], $idType);
            $this->assertSame(RegistrationService::VERIFY_MAIL, $takenQueued[0]['purpose'], $idType);
            $this->assertSame($this->normalisedQueued($freeQueued[0], $freeEmail), $this->normalisedQueued($takenQueued[0], $takenEmail), $idType);

            // The email delivered after the response: one each, to the typed address, word for word the same.
            $this->assertCount(1, $freeMail, $idType);
            $this->assertCount(1, $takenMail, $idType);
            $this->assertNotNull($this->tokenIn($takenMail[0]), 'the taken number gets a working verification link too');
            $this->assertSame($this->normalisedMail($freeMail[0], $freeEmail), $this->normalisedMail($takenMail[0], $takenEmail), $idType);

            // Only the stored rows differ: the taken number is an open claim.
            $this->assertNull($this->profileRow($this->registration($freeEmail)['profile_id'])['identity_conflict_status']);
            $this->assertSame('open', $this->profileRow($this->registration($takenEmail)['profile_id'])['identity_conflict_status']);
        }
    }

    /**
     * Row count of every base table (to prove which tables a request wrote to).
     *
     * @return array<string, int>
     */
    private function tableCounts(): array
    {
        $tables = $this->db->fetchAll(
            "SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY 1",
        );
        $counts = [];
        foreach ($tables as $table) {
            $counts[(string) $table['t']] = (int) $this->db->fetchValue(sprintf('SELECT COUNT(*) FROM `%s`', $table['t']));
        }

        return $counts;
    }

    /**
     * R3 (registration oracle): the request itself does the same work in every branch and looks
     * nothing up. With processing off (as on Apache mod_php), a registration with a free number,
     * one with a number held by an identity-checked holder, and ones with an address that is
     * already registered (pending or active) run the very same SQL statements, write the same
     * rows — the four rate-limit counters, one deferred_actions row, one audit entry — and give
     * the same answer; no statement touches users, tenant_profiles, email_verifications or
     * mail_outbox. Everything that depends on what exists happens in the deferred action.
     */
    public function testTheRequestDoesTheSameWorkInEveryBranchAndLooksNothingUp(): void
    {
        $this->holder('67-100200 A 11', 'national_id', 'checked.request@example.test');
        $this->factory->user('tenant', ['identifier' => 'active.request@example.test']);
        $this->registerForToken('pending.request@example.test', '68-100200 A 11');
        $this->processDeferredActions = false;
        $branches = [
            'a: free number' => ['free.request@example.test', '69-100200 A 11'],
            'b: held by a checked holder' => ['claim.request@example.test', '67-100200 A 11'],
            'c: email of an unfinished registration' => ['pending.request@example.test', '70-100200 A 11'],
            'c: email of an active account' => ['active.request@example.test', '71-100200 A 11'],
        ];
        $recorded = [];
        foreach ($branches as $branch => [$email, $number]) {
            $before = $this->tableCounts();
            $this->db->recordStatements();
            $response = $this->submitRegistration($email, $number)->assertRedirect('/register/check-email');
            $statements = $this->db->recordedStatements();
            $written = [];
            foreach ($this->tableCounts() as $table => $count) {
                if ($count !== $before[$table]) {
                    $written[$table] = $count - $before[$table];
                }
            }
            foreach ($statements as $sql) {
                $this->assertDoesNotMatchRegularExpression(
                    '/\b(users|tenant_profiles|email_verifications|mail_outbox)\b/',
                    $sql,
                    "{$branch}: no lookup, account, link or mail in the request",
                );
            }
            $this->assertSame([], $this->lastRequestSends, $branch);
            $this->assertSame([], $this->lastQueuedMail, $branch);
            $this->assertCount(1, $this->lastDeferredActions, $branch);
            $recorded[$branch] = [$response->status(), $response->redirectPath(), $response->body(), $statements, $written];
        }

        $reference = $recorded['a: free number'];
        $this->assertSame(['audit_logs' => 1, 'deferred_actions' => 1, 'login_attempts' => 4], $reference[4]);
        foreach ($recorded as $branch => $work) {
            $this->assertSame($reference, $work, "{$branch}: the same answer, statements and rows as a new registration");
        }
        $requests = $this->auditEntries('tenant.register_request');
        $this->assertCount(5, $requests, 'the set-up registration and the four branches');
        foreach ($requests as $entry) {
            $this->assertSame(['success', null, null], [$entry['outcome'], $entry['subject_id'], $entry['actor_user_id']]);
            $this->assertNotNull($entry['query_digest']);
            $context = json_decode((string) $entry['context'], true);
            $this->assertSame(['deferred', 'action_id', 'identity_digest'], array_keys($context));
            $this->assertTrue($context['deferred']);
            $this->assertNotNull($this->db->fetchValue(
                "SELECT id FROM deferred_actions WHERE id = ? AND kind = 'registration.submit'",
                [$context['action_id']],
            ));
            $this->assertStringNotContainsString('request@example.test', (string) $entry['context']);
            $this->assertStringNotContainsString('100200', (string) $entry['context']);
        }
        $this->assertSame(1, $this->auditCount('tenant.register'), 'only the set-up registration has been processed');

        // The payload is stored encrypted and carries the password HASH, never the password.
        $row = $this->db->fetchOne('SELECT kind, payload_encrypted FROM deferred_actions WHERE id = ?', [$this->lastDeferredActions[0]]);
        $this->assertNotNull($row);
        $this->assertSame(DeferredActions::KIND_REGISTRATION_SUBMIT, $row['kind']);
        $this->assertStringNotContainsString('active.request', (string) $row['payload_encrypted']);
        $payload = json_decode($this->factory->crypto()->decrypt((string) $row['payload_encrypted']), true);
        $this->assertSame(
            ['email', 'display_name', 'full_name', 'id_type', 'id_value', 'password_hash', 'identity_attempts_high', 'requested_at', 'ip'],
            array_keys($payload),
        );
        $this->assertTrue(Password::verify($this->registrationPassword, (string) $payload['password_hash']));
        $this->assertStringNotContainsString($this->registrationPassword, (string) json_encode($payload));
    }

    /**
     * Symmetric outcomes (RegistrationService; R2): no branch talks to the mail server inside
     * the request, and every branch's deferred action queues EXACTLY TWO messages, with the same
     * outbox INSERT each (recipient and both bodies encrypted): the registrant's own message to
     * the typed address, due at once and delivered after the response, then a second message due
     * 5–30 minutes later — the holder alert when (and only when) the number's holder is
     * identity-checked, otherwise a decoy. So the registrant's own email never shares its batch
     * with a holder alert, and no registration puts more than one message into the immediate
     * pool. Once due, the alert reaches the holder and the decoys go nowhere.
     */
    public function testEveryBranchQueuesExactlyTwoMessagesAndSendsNothingInTheRequest(): void
    {
        $this->holder('60-100200 A 11', 'national_id', 'checked.holder@example.test');
        $this->registerForToken('unconfirmed.holder@example.test', '61-100200 A 11');
        $vanishing = $this->factory->tenant('pending', [], '62-100200 A 11');
        $this->registerForToken('open.claimant@example.test', '62-100200 A 11');
        $this->db->run('DELETE FROM tenant_profiles WHERE id = ?', [$vanishing['profile_id']]);
        $this->db->run('DELETE FROM users WHERE id = ?', [$vanishing['user_id']]);
        $this->registerForToken('pending.email@example.test', '63-100200 A 11');
        $this->factory->user('tenant', ['identifier' => 'active.email@example.test']);
        $prefix = $this->factory->crypto()->currentPrefix();

        $verify = RegistrationService::VERIFY_MAIL;
        $taken = RegistrationService::ADDRESS_TAKEN_MAIL;
        $alert = RegistrationService::HOLDER_ALERT;
        $decoy = Mailer::DECOY_PURPOSE;
        $branches = [
            'a: free number' => ['new.free@example.test', '64-100200 A 11', $verify, $decoy],
            'b: held by a checked holder' => ['new.claim1@example.test', '60-100200 A 11', $verify, $alert],
            'b: held by an unconfirmed registration' => ['new.claim2@example.test', '61-100200 A 11', $verify, $decoy],
            'b: only claimed by an open conflict' => ['new.claim3@example.test', '62-100200 A 11', $verify, $decoy],
            'c: email of an unfinished registration' => ['pending.email@example.test', '65-100200 A 11', $taken, $decoy],
            'c: email of an active account' => ['active.email@example.test', '66-100200 A 11', $taken, $decoy],
        ];
        $verificationMessages = [];
        $insertStatements = [];
        foreach ($branches as $branch => [$email, $number, $purpose, $secondPurpose]) {
            $this->db->recordStatements();
            $this->submitRegistration($email, $number)->assertRedirect('/register/check-email');
            $inserts = array_values(preg_grep('/^INSERT INTO mail_outbox\b/', $this->db->recordedStatements()));

            // Nothing sent in the request; the action queued two messages, the registrant's first.
            $this->assertSame([], $this->lastRequestSends, "{$branch}: nothing is sent inside the request");
            [$own, $second] = $this->assertTwoRegistrationMessages($email, $purpose, $secondPurpose, $branch);
            $this->assertCount(2, $inserts, "{$branch}: two outbox INSERTs");
            $insertStatements[] = $inserts;
            foreach ([$own, $second] as $row) {
                foreach (['recipient_encrypted', 'text_encrypted', 'html_encrypted'] as $column) {
                    $this->assertStringStartsWith($prefix, (string) $row[$column], "{$branch}: {$column}");
                }
            }

            // After the response the outbox delivered the registrant's message, and nothing else yet.
            $delivered = $this->lastRequestMailTo($email);
            $this->assertCount(1, $delivered, "{$branch}: one email, delivered after the response");
            $this->assertCount(1, $this->lastRequestMail(), "{$branch}: nothing else delivered yet");
            $this->assertSame(
                [$own['subject'], $own['text'], $own['html']],
                [$delivered[0]['subject'], $delivered[0]['body'], $delivered[0]['html']],
                $branch,
            );
            $this->assertSame('suppressed', $own['status'], "{$branch}: delivered after the response (.test is suppressed)");
            if ($purpose === $verify) {
                $verificationMessages[$branch] = $this->normalisedQueued($own, $email);
            }
        }

        // The same INSERT statement for every message of every branch.
        $this->assertCount(1, array_unique(array_merge(...$insertStatements)));
        // (a) and every (b): word for word the same verification email (token and address aside).
        $this->assertCount(4, $verificationMessages);
        foreach ($verificationMessages as $branch => $message) {
            $this->assertSame($verificationMessages['a: free number'], $message, $branch);
        }

        // Only the checked holder is alerted, 5–30 minutes later. Once due, the alert goes out
        // and the decoys (every other second message, the set-up registrations' too) go nowhere.
        $alerts = $this->queuedMail($alert);
        $this->assertSame([['checked.holder@example.test', 'queued']], array_map(static fn (array $r): array => [$r['to'], $r['status']], $alerts));
        $this->assertCount(8, $this->queuedMail($decoy), 'five branches and three set-up registrations without an alert');
        $this->assertSame(['sent' => 0, 'suppressed' => 1, 'retrying' => 0, 'failed' => 0], $this->deliverDelayedMail());
        $this->assertNotNull($this->lastContainer);
        $this->assertSame(['checked.holder@example.test'], array_column($this->lastContainer->get(Mailer::class)->sent(), 'to'));
        $this->assertSame(['suppressed'], array_values(array_unique(array_column($this->queuedMail($decoy), 'status'))));
        $this->assertSame('suppressed', $this->queuedMail($alert)[0]['status']);
    }

    public function testTheTenantWorkspaceIsIdenticalForAFreeAndATakenNumberUntilAnAdministratorDecides(): void
    {
        $number = '70-555444 R 22';
        $firstToken = $this->registerForToken('first.owner@example.test', $number);   // (a): the number was free
        $secondToken = $this->registerForToken('second.claim@example.test', $number); // (b): now it is taken
        $first = $this->registration('first.owner@example.test');
        $second = $this->registration('second.claim@example.test');
        $this->assertNull($this->profileRow($first['profile_id'])['identity_conflict_status']);
        $this->assertSame('open', $this->profileRow($second['profile_id'])['identity_conflict_status']);
        $emails = ['first.owner@example.test', 'second.claim@example.test'];

        // Verification: the same confirmation page.
        $firstLogin = $this->asGuest()->get('/register/verify/' . $firstToken)->assertRedirect('/login')->follow()->body();
        $secondLogin = $this->asGuest()->get('/register/verify/' . $secondToken)->assertRedirect('/login')->follow()->body();
        $this->assertStringContainsString('Email address confirmed', $secondLogin);
        $this->assertSame($this->normalisedPage($firstLogin, ...$emails), $this->normalisedPage($secondLogin, ...$emails));

        // Every workspace page.
        foreach (self::WORKSPACE as $path) {
            $firstPage = $this->asGuest()->actingAs($first['user_id'])->get($path)->assertOk()->body();
            $secondPage = $this->asGuest()->actingAs($second['user_id'])->get($path)->assertOk()->body();
            $this->assertSame($this->normalisedPage($firstPage, ...$emails), $this->normalisedPage($secondPage, ...$emails), $path);
            foreach (['conflict', 'already registered', 'another account', 'another profile'] as $tell) {
                $this->assertStringNotContainsStringIgnoringCase($tell, $secondPage, "{$path} reveals the conflict");
            }
        }

        // Asking to "change" the national ID to the number on the profile: the same refusal.
        $answers = [];
        foreach ([$first, $second] as $tenant) {
            $answers[] = $this->normalisedPage(
                $this->asGuest()->actingAs($tenant['user_id'])->post('/tenant/profile/change-requests', [
                    'field' => 'national_id',
                    'new_value' => '70555444r22',
                    'reason' => 'My ID card was reissued last month.',
                ])->assertRedirect('/tenant/profile')->follow()->assertSee('The new value is the same as the one on your profile.')->body(),
                ...$emails,
            );
        }
        $this->assertSame($answers[0], $answers[1]);
        $this->assertSame(0, (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM identity_change_requests WHERE tenant_profile_id IN (?, ?)',
            [$first['profile_id'], $second['profile_id']],
        ));
    }

    /**
     * Registration oracle: an identity number's own volume is never refused. A refusal (or a
     * Retry-After) would expose the number's attempt history, including its holder's own
     * registration, so a free and a taken number heavily probed from many addresses keep
     * getting the same answer. Beyond the 'register_identity' threshold the attempts are only
     * flagged for the administrator and repeat holder alerts stop.
     */
    public function testAHeavilyTriedIdentityNumberIsNeverRefusedAndAnswersTheSame(): void
    {
        $this->holder('80-121212 T 34');
        $pages = [];
        foreach (['taken' => '80-121212 T 34', 'free' => '81-121212 T 34'] as $case => $number) {
            for ($i = 1; $i <= 6; $i++) {
                $response = $this->submitRegistration("{$case}{$i}.limit@example.test", $number)
                    ->assertRedirect('/register/check-email');
                $this->assertSame([], $this->lastRequestSends, "{$case} attempt {$i}: nothing sent in the request");
                $this->assertCount(1, $this->lastRequestMailTo("{$case}{$i}.limit@example.test"), "{$case} attempt {$i}: exactly one email");
                // Two messages every time: past the threshold the alert's place goes to a decoy.
                $this->assertTwoRegistrationMessages(
                    "{$case}{$i}.limit@example.test",
                    RegistrationService::VERIFY_MAIL,
                    $case === 'taken' && $i <= 3 ? RegistrationService::HOLDER_ALERT : Mailer::DECOY_PURPOSE,
                    "{$case} attempt {$i}",
                );
                $this->assertNull($response->response->header('Retry-After'));
                $this->assertNotNull($this->db->fetchValue('SELECT id FROM users WHERE identifier = ?', ["{$case}{$i}.limit@example.test"]));
            }
            $pages[$case] = str_replace("{$case}6.limit@example.test", 'EMAIL', $response->follow()->body());
        }

        $this->assertSame($pages['free'], $pages['taken']);
        $this->assertSame(0, $this->auditCount('security.throttled'));

        // Only the first attempts over the threshold-free window alert the (checked) holder.
        $this->assertCount(3, $this->queuedMail(RegistrationService::HOLDER_ALERT));
        $flags = array_map(
            static fn (array $e): bool => str_contains((string) $e['context'], '"identity_attempts_high":true'),
            $this->auditEntries('tenant.register'),
        );
        $this->assertSame(6, count(array_filter($flags)), 'attempts 4–6 of each number are flagged for the administrator');
    }

    public function testOneEmailAddressIsLimitedWhateverIpItComesFrom(): void
    {
        $email = 'one.address@example.test';
        for ($i = 0; $i < 5; $i++) {
            // A fresh IP each time: the per-IP buckets never fill up.
            $this->submitRegistration($email, sprintf('9%d-343434 H 56', $i))->assertRedirect('/register/check-email');
        }

        $this->submitRegistration($email, '96-343434 H 56')->assertStatus(429);
        $this->assertStringContainsString('"bucket":"register_email"', (string) $this->auditEntries('security.throttled')[0]['context']);
        $this->submitRegistration('another.address@example.test', '97-343434 H 56')->assertRedirect('/register/check-email');
    }
}
