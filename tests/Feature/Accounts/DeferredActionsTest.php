<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Core\Bootstrap;
use App\Core\Config;
use App\Core\Database;
use App\Core\Hasher;
use App\Core\Logger;
use App\Core\RequestContext;
use App\Core\Uuid;
use App\Jobs\JobRunner;
use App\Repositories\DeferredActionRepository;
use App\Services\DeferredActionFailed;
use App\Services\DeferredActions;
use App\Services\Mail\MailMessage;
use App\Services\Mail\OutboxDispatcher;
use App\Services\Mailer;
use Tests\Support\FeatureTestCase;
use Tests\Support\RecordingTransport;

/**
 * Account-existence oracle on the public recovery and resend forms (FR1 recovery, FR2
 * registration link resend; [Blueprint decision] RegistrationService): the request does
 * EXACTLY the same work whether or not an account exists — the same SQL statements, the same
 * rows written (its rate-limit counters, one deferred_actions row, one audit entry) and the
 * same answer — so neither the response, nor its timing, nor the timing of the next request
 * on the same connection can tell. Everything that depends on the account runs in a
 * DeferredActions handler outside the request: FeatureTestCase runs it after each request, as
 * PHP-FPM or bin/worker.php would; with that off the action stays queued until the
 * 'process-deferred-actions' job (or bin/worker.php, DeferredMailHttpTest) runs it.
 *
 * Handlers never send mail: they create the link and queue the email (mail_outbox) in the
 * transaction of their outcome audit, so running the action for an existing account costs the
 * processor no SMTP time and cannot delay the actions after it. The mail is delivered afterwards
 * (in-process here; one child process per message in the worker, IsolatedMailDeliveryTest).
 * Every outcome queues exactly one message due at once — the email, or a decoy where there is
 * none — so each request adds the same delivery work whatever it named (symmetric outcomes).
 *
 * Also: a failed delivery is retried by the outbox with the same link (the action is not run
 * again), a handler that throws is retried with back-off and given up after
 * DeferredActions::MAX_ATTEMPTS, the payload is stored encrypted and never logged, the link's
 * expiry counts from processing time, and old finished actions are pruned.
 */
final class DeferredActionsTest extends FeatureTestCase
{
    private const SMTP_SECONDS = 0.3;

    private RecordingTransport $transport;

    private string $logDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->transport = new RecordingTransport();
        $this->mailTransport = $this->transport;
    }

    protected function tearDown(): void
    {
        if ($this->logDir !== '') {
            foreach (glob($this->logDir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($this->logDir);
        }
        parent::tearDown();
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
     * POST a public form with processing off and record what the request did in the database.
     *
     * @return array{status: int, location: string|null, statements: list<string>, written: array<string, int>}
     */
    private function recordRequest(string $path, string $identifier, string $ip): array
    {
        $this->processDeferredActions = false;
        $this->ip = $ip;
        $before = $this->tableCounts();
        $this->db->recordStatements();
        $response = $this->post($path, ['identifier' => $identifier]);
        $statements = $this->db->recordedStatements();
        $written = [];
        foreach ($this->tableCounts() as $table => $count) {
            if ($count !== $before[$table]) {
                $written[$table] = $count - $before[$table];
            }
        }

        return [
            'status' => $response->status(),
            'location' => $response->redirectPath(),
            'statements' => $statements,
            'written' => $written,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function action(string $id): array
    {
        $row = $this->db->fetchOne(
            'SELECT *, TIMESTAMPDIFF(SECOND, NOW(), available_at) AS due_in_seconds FROM deferred_actions WHERE id = ?',
            [$id],
        );
        $this->assertNotNull($row);

        return $row;
    }

    /**
     * Keep queued actions — and queued mail — other runs committed to the shared test database
     * out of the job's processDue() / dueIds() (inside this test's transaction only).
     *
     * @param list<string> $keep
     */
    private function onlyTheseAreDue(array $keep): void
    {
        $this->db->run(
            sprintf(
                "UPDATE deferred_actions SET available_at = NOW() + INTERVAL 1 DAY WHERE status = 'queued' AND id NOT IN (%s)",
                \App\Core\Database::placeholders($keep),
            ),
            $keep,
        );
        $this->db->run("UPDATE mail_outbox SET available_at = NOW() + INTERVAL 1 DAY WHERE status = 'queued'");
    }

    /**
     * @return array<string, mixed>
     */
    private function outboxRow(string $id): array
    {
        $row = $this->db->fetchOne(
            'SELECT *, TIMESTAMPDIFF(SECOND, NOW(), available_at) AS due_in_seconds FROM mail_outbox WHERE id = ?',
            [$id],
        );
        $this->assertNotNull($row);

        return $row;
    }

    private function pendingRegistration(string $email): string
    {
        $userId = $this->factory->user('tenant', ['identifier' => $email, 'status' => 'pending']);
        $this->db->run('UPDATE users SET email_verified_at = NULL WHERE id = ?', [$userId]);
        $this->db->insert('email_verifications', [
            'id' => Uuid::v4(),
            'user_id' => $userId,
            'token_hash' => str_repeat('a', 64),
            'expires_at' => date('Y-m-d H:i:s', strtotime('+1 day')),
            // Registered a while ago: past the resend coalescing window.
            'created_at' => date('Y-m-d H:i:s', strtotime('-10 minutes')),
        ]);

        return $userId;
    }

    public function testRecoveryRequestDoesTheSameDatabaseWorkWhetherOrNotTheAccountExists(): void
    {
        $this->factory->user('tenant', ['identifier' => 'known.person@probe.home.arpa']);

        $known = $this->recordRequest('/recover', 'known.person@probe.home.arpa', '203.0.113.21');
        $unknown = $this->recordRequest('/recover', 'nobody.here@probe.home.arpa', '203.0.113.22');

        $this->assertSame(303, $known['status']);
        $this->assertSame([$known['status'], $known['location']], [$unknown['status'], $unknown['location']]);
        $this->assertSame($known['statements'], $unknown['statements'], 'the very same SQL, in the same order');
        $inserts = array_values(array_filter($known['statements'], static fn (string $sql): bool => str_starts_with($sql, 'INSERT')));
        $this->assertCount(4, $inserts);
        $this->assertCount(1, preg_grep('/^INSERT INTO `deferred_actions`/', $inserts));
        $this->assertCount(1, preg_grep('/^INSERT INTO `audit_logs`/', $inserts));
        $this->assertSame(['audit_logs' => 1, 'deferred_actions' => 1, 'login_attempts' => 2], $known['written']);
        $this->assertSame($known['written'], $unknown['written']);
        foreach ($known['statements'] as $sql) {
            $this->assertDoesNotMatchRegularExpression('/\b(users|password_resets|mail_outbox)\b/', $sql, 'no lookup, link or mail in the request');
        }
        $this->assertSame(2, $this->auditCount('auth.recovery_request'));
        $this->assertSame(0, $this->auditCount('auth.recovery_processed'));
        $this->assertSame([], $this->transport->delivered);
    }

    public function testResendRequestDoesTheSameDatabaseWorkWhetherOrNotARegistrationIsPending(): void
    {
        $this->pendingRegistration('pending.person@probe.home.arpa');
        $this->factory->user('tenant', ['identifier' => 'finished.person@probe.home.arpa']);

        $pending = $this->recordRequest('/register/resend', 'pending.person@probe.home.arpa', '203.0.113.31');
        $finished = $this->recordRequest('/register/resend', 'finished.person@probe.home.arpa', '203.0.113.32');
        $unknown = $this->recordRequest('/register/resend', 'no.registration@probe.home.arpa', '203.0.113.33');

        $this->assertSame(303, $pending['status']);
        foreach ([$finished, $unknown] as $other) {
            $this->assertSame([$pending['status'], $pending['location']], [$other['status'], $other['location']]);
            $this->assertSame($pending['statements'], $other['statements']);
            $this->assertSame($pending['written'], $other['written']);
        }
        $this->assertSame(['audit_logs' => 1, 'deferred_actions' => 1, 'login_attempts' => 2], $pending['written']);
        foreach ($pending['statements'] as $sql) {
            $this->assertDoesNotMatchRegularExpression('/\b(users|email_verifications|mail_outbox)\b/', $sql);
        }
        $this->assertSame(3, $this->auditCount('tenant.verification_resend_request'));
        $this->assertSame([], $this->transport->delivered);
    }

    public function testRecoveryAnswersInTheSameTimeWhateverTheAccountAndHoweverSlowTheMailServer(): void
    {
        $userId = $this->factory->user('tenant', ['identifier' => 'known.person@probe.home.arpa']);
        $this->transport->delaySeconds = self::SMTP_SECONDS;

        $this->ip = '203.0.113.21';
        $this->post('/recover', ['identifier' => 'known.person@probe.home.arpa'])->assertRedirect('/recover');
        $known = $this->lastRequestSeconds;
        $this->assertCount(1, $this->lastDeferredActions);
        $actionId = $this->lastDeferredActions[0];

        $this->ip = '203.0.113.22';
        $this->post('/recover', ['identifier' => 'nobody.here@probe.home.arpa'])->assertRedirect('/recover');
        $unknown = $this->lastRequestSeconds;
        $this->assertCount(1, $this->lastDeferredActions, 'an unknown identifier queues an action too');

        $this->assertLessThan(self::SMTP_SECONDS, $known, 'SMTP time is not part of the response');
        $this->assertLessThan(self::SMTP_SECONDS, abs($known - $unknown));
        // Run after the response (by the harness, as by PHP-FPM or the worker).
        $this->assertCount(1, $this->transport->delivered);
        $this->assertSame('known.person@probe.home.arpa', $this->transport->delivered[0]->to);
        $this->assertSame('done', $this->action($actionId)['status']);
        $this->assertSame('done', $this->action($this->lastDeferredActions[0])['status']);
        $this->assertAudited('auth.recovery_processed', 'success', $userId);
        $this->assertAudited('auth.recovery_processed', 'no_match');
    }

    public function testResendAnswersInTheSameTimeWhetherOrNotARegistrationIsPending(): void
    {
        $userId = $this->pendingRegistration('pending.person@probe.home.arpa');
        $this->transport->delaySeconds = self::SMTP_SECONDS;

        $this->ip = '203.0.113.31';
        $this->post('/register/resend', ['identifier' => 'pending.person@probe.home.arpa'])->assertRedirect('/register/resend');
        $withMail = $this->lastRequestSeconds;

        $this->ip = '203.0.113.32';
        $this->post('/register/resend', ['identifier' => 'no.registration@probe.home.arpa'])->assertRedirect('/register/resend');
        $without = $this->lastRequestSeconds;

        $this->assertLessThan(self::SMTP_SECONDS, $withMail);
        $this->assertLessThan(self::SMTP_SECONDS, abs($withMail - $without));
        $this->assertCount(1, $this->transport->delivered, 'delivered after the response');
        $this->assertSame('pending.person@probe.home.arpa', $this->transport->delivered[0]->to);
        $this->assertAudited('tenant.verification_resend_processed', 'success', $userId);
        $this->assertAudited('tenant.verification_resend_processed', 'no_match');
    }

    /**
     * The side channel this closes: a processor runs actions one after another, so a handler
     * that talked to the SMTP server for an existing account would delay every later action —
     * an attacker's own request included. Handlers only queue their email, so every action takes
     * the same short time whatever it found, however slow the mail server.
     */
    public function testHandlersOnlyQueueTheirMailSoAnExistingAccountCostsTheProcessorNoSmtpTime(): void
    {
        $known = $this->factory->user('tenant', ['identifier' => 'known.person@probe.home.arpa']);
        $pending = $this->pendingRegistration('pending.person@probe.home.arpa');
        $this->transport->delaySeconds = self::SMTP_SECONDS;
        $this->processDeferredActions = false;
        $actions = [];
        foreach (
            [
                'recover known' => ['/recover', 'known.person@probe.home.arpa'],
                'recover unknown' => ['/recover', 'nobody.here@probe.home.arpa'],
                'resend pending' => ['/register/resend', 'pending.person@probe.home.arpa'],
                'resend unknown' => ['/register/resend', 'no.registration@probe.home.arpa'],
            ] as $name => [$path, $identifier]
        ) {
            $this->ip = '203.0.113.' . (50 + count($actions));
            $this->post($path, ['identifier' => $identifier])->assertRedirect($path);
            $actions[$name] = $this->lastDeferredActions[0];
        }

        // Keep the container: the processor's handlers only hold it weakly (DeferredActions::handlers).
        $app = $this->container();
        $processor = $app->get(DeferredActions::class);
        $seconds = [];
        foreach ($actions as $name => $id) {
            $started = hrtime(true);
            $this->assertSame(['done' => 1, 'retrying' => 0, 'failed' => 0], $processor->process([$id]), $name);
            $seconds[$name] = (hrtime(true) - $started) / 1e9;
        }

        foreach ($seconds as $name => $taken) {
            $this->assertLessThan(self::SMTP_SECONDS, $taken, "{$name}: no SMTP time in the action");
        }
        $this->assertSame([], $this->transport->delivered, 'handlers never send');
        $recovery = json_decode((string) $this->auditEntries('auth.recovery_processed')[0]['context'], true);
        $resend = json_decode((string) $this->auditEntries('tenant.verification_resend_processed')[0]['context'], true);
        $this->assertSame('queued', $recovery['mail']);
        $this->assertSame('queued', $resend['mail']);
        $this->assertAudited('auth.recovery_processed', 'success', $known);
        $this->assertAudited('tenant.verification_resend_processed', 'success', $pending);
        $queued = [$this->outboxRow($recovery['outbox_id']), $this->outboxRow($resend['outbox_id'])];
        $this->assertSame(
            [['auth.recovery', 'queued', 0], ['registration.resend', 'queued', 0]],
            array_map(static fn (array $row): array => [$row['purpose'], $row['status'], (int) $row['attempts']], $queued),
        );

        // Delivered afterwards, by the outbox (one child process per message in the worker).
        $this->container()->get(OutboxDispatcher::class)->dispatch([$recovery['outbox_id'], $resend['outbox_id']]);
        $this->assertSame(
            ['known.person@probe.home.arpa', 'pending.person@probe.home.arpa'],
            array_map(static fn (MailMessage $m): string => $m->to, $this->transport->delivered),
        );
        $this->assertSame('sent', $this->outboxRow($recovery['outbox_id'])['status']);
    }

    public function testWithProcessingOffTheActionStaysQueuedUntilTheJobRunsIt(): void
    {
        $userId = $this->factory->user('tenant', ['identifier' => 'later.person@probe.home.arpa']);
        $this->processDeferredActions = false; // e.g. Apache mod_php: nothing runs after the response
        $this->ip = '203.0.113.41';

        $this->post('/recover', ['identifier' => 'later.person@probe.home.arpa'])->assertRedirect('/recover');
        $this->assertCount(1, $this->lastDeferredActions);
        $id = $this->lastDeferredActions[0];
        $row = $this->action($id);
        $this->assertSame(['queued', 'auth.recovery', 0], [$row['status'], $row['kind'], (int) $row['attempts']]);
        $this->assertSame([], $this->transport->delivered);
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM password_resets WHERE user_id = ?', [$userId]));
        $this->assertSame(0, $this->auditCount('auth.recovery_processed'));

        $this->onlyTheseAreDue([$id]);
        $runner = new JobRunner($this->container(), self::BASE_PATH . '/app/Jobs');
        $jobs = $runner->discover();
        $this->assertArrayHasKey('process-deferred-actions', $jobs);
        [$ok, $summary] = $runner->run($jobs['process-deferred-actions']);

        $this->assertTrue($ok);
        // The job runs the action (which queues the email), then delivers the due mail.
        $this->assertStringStartsWith(
            'actions: done 1, retry 0, failed 0; outbox mail: sent 1, suppressed 0, retrying 0, failed 0, started 1; pruned ',
            $summary,
        );
        $row = $this->action($id);
        $this->assertSame(['done', 1], [$row['status'], (int) $row['attempts']]);
        $this->assertNotNull($row['finished_at']);
        $this->assertCount(1, $this->transport->delivered);
        $outboxId = json_decode((string) $this->auditEntries('auth.recovery_processed')[0]['context'], true)['outbox_id'];
        $this->assertSame(['auth.recovery', 'sent'], [$this->outboxRow($outboxId)['purpose'], $this->outboxRow($outboxId)['status']]);
        $this->assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM password_resets WHERE user_id = ?', [$userId]));

        // The outcome is attributed to the anonymous request that asked for it.
        $processed = $this->auditEntries('auth.recovery_processed');
        $this->assertCount(1, $processed);
        $this->assertSame(['success', $userId, 'anonymous', '203.0.113.41', 'deferred:auth.recovery'], [
            $processed[0]['outcome'],
            $processed[0]['subject_id'],
            $processed[0]['actor_role'],
            $processed[0]['ip_address'],
            $processed[0]['user_agent'],
        ]);
        // ...and the job's own entry is the system's again (the context was restored).
        $runs = array_values(array_filter(
            $this->auditEntries('cron.run'),
            static fn (array $e): bool => $e['subject_id'] === 'process-deferred-actions',
        ));
        $this->assertCount(1, $runs);
        $this->assertSame(['system', 'cli:process-deferred-actions'], [$runs[0]['actor_role'], $runs[0]['user_agent']]);
        $this->assertStringNotContainsString('later.person', (string) $runs[0]['context']);
    }

    public function testAResendQueuedWithProcessingOffIsRunByTheJob(): void
    {
        $userId = $this->pendingRegistration('pending.later@probe.home.arpa');
        $this->processDeferredActions = false;
        $this->post('/register/resend', ['identifier' => 'pending.later@probe.home.arpa'])->assertRedirect('/register/resend');
        $id = $this->lastDeferredActions[0];
        $this->assertSame('registration.resend', $this->action($id)['kind']);
        $this->assertSame(0, $this->auditCount('tenant.verification_resend_processed'));

        $this->onlyTheseAreDue([$id]);
        $runner = new JobRunner($this->container(), self::BASE_PATH . '/app/Jobs');
        [$ok] = $runner->run($runner->discover()['process-deferred-actions']);

        $this->assertTrue($ok);
        $this->assertSame('done', $this->action($id)['status']);
        $this->assertCount(1, $this->transport->delivered);
        $this->assertStringContainsString('/register/verify/', $this->transport->delivered[0]->text);
        $this->assertAudited('tenant.verification_resend_processed', 'success', $userId);
        $this->assertSame(1, (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM email_verifications WHERE user_id = ? AND used_at IS NULL',
            [$userId],
        ), 'the older link was closed');
    }

    public function testTheLinkExpiryCountsFromProcessingNotFromTheRequest(): void
    {
        $userId = $this->factory->user('tenant', ['identifier' => 'slow.worker@probe.home.arpa']);
        $this->processDeferredActions = false;
        $this->post('/recover', ['identifier' => 'slow.worker@probe.home.arpa'])->assertRedirect('/recover');
        $id = $this->lastDeferredActions[0];

        // As if the request had been made 50 minutes before the worker got to it.
        $requestedAt = date('Y-m-d H:i:s', time() - 3000);
        $payload = json_decode($this->factory->crypto()->decrypt((string) $this->action($id)['payload_encrypted']), true);
        $this->assertSame(['identifier', 'ip', 'requested_at'], array_keys($payload));
        $this->db->run('UPDATE deferred_actions SET payload_encrypted = ? WHERE id = ?', [
            $this->factory->crypto()->encrypt((string) json_encode(['requested_at' => $requestedAt] + $payload)),
            $id,
        ]);

        $this->container()->get(DeferredActions::class)->process([$id]);

        $validFor = (int) $this->db->fetchValue(
            'SELECT TIMESTAMPDIFF(SECOND, NOW(), expires_at) FROM password_resets WHERE user_id = ? AND used_at IS NULL',
            [$userId],
        );
        $this->assertGreaterThanOrEqual(59 * 60, $validFor);
        $context = json_decode((string) $this->auditEntries('auth.recovery_processed')[0]['context'], true);
        $this->assertSame($requestedAt, $context['requested_at']);
    }

    public function testAFailedDeliveryIsRetriedByTheOutboxWithTheSameLinkNotByRunningTheActionAgain(): void
    {
        $userId = $this->factory->user('tenant', ['identifier' => 'retry.person@probe.home.arpa']);
        $this->transport->fail = true;

        $this->post('/recover', ['identifier' => 'retry.person@probe.home.arpa'])->assertRedirect('/recover');
        $id = $this->lastDeferredActions[0];

        // The action did its work — link and queued email — whatever the mail server said...
        $this->assertSame(['done', 1], [$this->action($id)['status'], (int) $this->action($id)['attempts']]);
        $context = json_decode((string) $this->auditEntries('auth.recovery_processed')[0]['context'], true);
        $this->assertSame('queued', $context['mail']);
        // ...and its message waits in the outbox for the outbox's own retry.
        $mail = $this->outboxRow($context['outbox_id']);
        $this->assertSame(['queued', 1, 'delivery_failed'], [$mail['status'], (int) $mail['attempts'], $mail['last_error']]);
        $this->assertGreaterThan(0, (int) $mail['due_in_seconds']);
        $this->assertLessThanOrEqual(OutboxDispatcher::backoffMinutes(1) * 60, (int) $mail['due_in_seconds']);
        $this->assertSame([], $this->transport->delivered);

        // Running the action again does nothing; the outbox retry delivers the one link there is.
        $this->transport->fail = false;
        $this->assertSame(['done' => 0, 'retrying' => 0, 'failed' => 0], $this->container()->get(DeferredActions::class)->process([$id]));
        $this->db->run('UPDATE mail_outbox SET available_at = NOW() WHERE id = ?', [$context['outbox_id']]);
        $this->assertSame(
            ['sent' => 1, 'suppressed' => 0, 'retrying' => 0, 'failed' => 0],
            $this->container()->get(OutboxDispatcher::class)->dispatch([$context['outbox_id']]),
        );

        $this->assertCount(1, $this->transport->delivered);
        $mail = $this->outboxRow($context['outbox_id']);
        $this->assertSame(['sent', 2], [$mail['status'], (int) $mail['attempts']]);
        $this->assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM password_resets WHERE user_id = ?', [$userId]));
        $this->assertSame(1, preg_match('#/recover/([A-Za-z0-9_\-]+)#', $this->transport->delivered[0]->text, $m));
        $open = $this->db->fetchAll('SELECT token_hash FROM password_resets WHERE user_id = ? AND used_at IS NULL', [$userId]);
        $delivered = $this->factory->hasher()->lookup($m[1], Hasher::KIND_TOKEN);
        $this->assertSame([$delivered], array_column($open, 'token_hash'), 'the delivered link is the one link');
        $this->assertSame(0, $this->auditCount('mail.delivery_failed'));
    }

    public function testAHandlerThatKeepsFailingIsRetriedWithBackOffThenGivenUp(): void
    {
        $this->logDir = sys_get_temp_dir() . '/potvms-deferred-' . bin2hex(random_bytes(6));
        mkdir($this->logDir);
        $actions = new DeferredActions(
            new DeferredActionRepository($this->db),
            $this->factory->crypto(),
            $this->db,
            new Logger($this->logDir),
            new RequestContext(),
            [
                'test.down' => static function (array $payload): void {
                    throw new DeferredActionFailed('dependency_down');
                },
            ],
        );
        $id = $actions->enqueue('test.down', ['ip' => '203.0.113.7']);

        $this->assertSame(['done' => 0, 'retrying' => 1, 'failed' => 0], $actions->process([$id]));
        $row = $this->action($id);
        $this->assertSame(['queued', 1, 'dependency_down'], [$row['status'], (int) $row['attempts'], $row['last_error']]);
        $this->assertGreaterThan(0, (int) $row['due_in_seconds']);
        $this->assertLessThanOrEqual(DeferredActions::backoffMinutes(1) * 60, (int) $row['due_in_seconds']);
        $this->assertSame(['done' => 0, 'retrying' => 0, 'failed' => 0], $actions->process([$id]), 'not due yet');

        $this->db->run('UPDATE deferred_actions SET attempts = ?, available_at = NOW() WHERE id = ?', [DeferredActions::MAX_ATTEMPTS - 1, $id]);
        $this->assertSame(['done' => 0, 'retrying' => 0, 'failed' => 1], $actions->process([$id]));

        $row = $this->action($id);
        $this->assertSame(['failed', DeferredActions::MAX_ATTEMPTS, 'dependency_down'], [$row['status'], (int) $row['attempts'], $row['last_error']]);
        $this->assertNotNull($row['finished_at']);
        $log = implode('', array_map('file_get_contents', glob($this->logDir . '/*') ?: []));
        $this->assertStringContainsString('Deferred action gave up after repeated failures', $log);
        $this->assertStringContainsString($id, $log);
    }

    public function testPayloadsAreEncryptedNeverLoggedAndEachActionRunsOnce(): void
    {
        $this->logDir = sys_get_temp_dir() . '/potvms-deferred-' . bin2hex(random_bytes(6));
        mkdir($this->logDir);
        $seen = [];
        $actions = new DeferredActions(
            new DeferredActionRepository($this->db),
            $this->factory->crypto(),
            $this->db,
            new Logger($this->logDir),
            new RequestContext(),
            [
                'test.boom' => static function (array $payload): void {
                    throw new \RuntimeException('could not handle ' . $payload['identifier']);
                },
                'test.ok' => static function (array $payload) use (&$seen): void {
                    $seen[] = $payload;
                },
            ],
        );

        $boom = $actions->enqueue('test.boom', ['identifier' => 'secret.person@probe.home.arpa', 'ip' => '203.0.113.5']);
        $ok = $actions->enqueue('test.ok', ['identifier' => 'other.person@probe.home.arpa', 'ip' => '203.0.113.6']);
        $this->assertSame([$boom, $ok], $actions->enqueuedIds());
        $stored = (string) $this->action($boom)['payload_encrypted'];
        $this->assertStringNotContainsString('secret.person', $stored);
        $this->assertStringStartsWith($this->factory->crypto()->currentPrefix(), $stored);

        $counts = $actions->process([$boom, $ok, $ok]);

        $this->assertSame(['done' => 1, 'retrying' => 1, 'failed' => 0], $counts, 'the second $ok is skipped: already done');
        $this->assertSame([['identifier' => 'other.person@probe.home.arpa', 'ip' => '203.0.113.6']], $seen);
        // §9.3: a finished action keeps no personal data — its payload is scrubbed to an
        // encrypted empty object (a registration payload holds the identity number and hash).
        $this->assertSame('{}', $this->factory->crypto()->decrypt((string) $this->action($ok)['payload_encrypted']));
        $this->assertSame(['queued', 'handler_error'], [$this->action($boom)['status'], $this->action($boom)['last_error']]);
        $log = implode('', array_map('file_get_contents', glob($this->logDir . '/*') ?: []));
        $this->assertStringContainsString($boom, $log);
        $this->assertStringContainsString('RuntimeException', $log);
        $this->assertStringNotContainsString('secret.person', $log);
        $this->assertStringNotContainsString('203.0.113.5', $log);

        // A kind nobody handles any more, and a payload the keyring cannot read: failed at once.
        foreach (['test.gone' => $this->factory->crypto()->encrypt('{}'), 'test.ok' => 'not-encrypted'] as $kind => $payload) {
            $id = Uuid::v4();
            $this->db->insert('deferred_actions', ['id' => $id, 'kind' => $kind, 'payload_encrypted' => $payload]);
            $this->assertSame(['done' => 0, 'retrying' => 0, 'failed' => 1], $actions->process([$id]));
            $this->assertSame(['failed', $kind === 'test.gone' ? 'unknown_kind' : 'undecryptable'], [
                $this->action($id)['status'],
                $this->action($id)['last_error'],
            ]);
            $this->assertSame('{}', $this->factory->crypto()->decrypt((string) $this->action($id)['payload_encrypted']), 'scrubbed on failure too');
        }
        $this->assertCount(1, $seen);

        $this->expectException(\LogicException::class);
        $actions->enqueue('test.unregistered', []);
    }

    /**
     * A processor with its own handlers (and a scratch log), for the slot and order tests.
     *
     * @param array<string, callable(array<string, mixed>): void> $handlers
     */
    private function processor(array $handlers, int $slotMilliseconds): DeferredActions
    {
        $this->logDir = sys_get_temp_dir() . '/potvms-deferred-' . bin2hex(random_bytes(6));
        mkdir($this->logDir);

        return new DeferredActions(
            new DeferredActionRepository($this->db),
            $this->factory->crypto(),
            $this->db,
            new Logger($this->logDir),
            new RequestContext(),
            $handlers,
            $slotMilliseconds,
        );
    }

    /**
     * Constant-time processing slots: a handler that finds an account does more database work
     * than one that finds nothing, and in a sequential pass every later action would start that
     * much later. Each claimed action therefore takes at least the slot: the next one starts a
     * slot after the previous one whatever its handler did (a fast and a slow handler alike); a
     * skipped id costs nothing; an action that overruns its slot is logged.
     */
    public function testEveryClaimedActionTakesTheSameSlotWhateverItsHandlerDid(): void
    {
        $slot = 150;
        $starts = [];
        $record = static function (string $name, int $sleepMs) use (&$starts): callable {
            return static function (array $payload) use ($name, $sleepMs, &$starts): void {
                $starts[$name] = hrtime(true);
                usleep($sleepMs * 1000);
            };
        };
        $actions = $this->processor([
            'test.fast' => $record('fast', 0),
            'test.slow' => $record('slow', 60),
            'test.fast2' => $record('fast2', 0),
            'test.overrun' => $record('overrun', $slot + 60),
        ], $slot);
        $ids = [];
        foreach (['test.fast', 'test.slow', 'test.fast2', 'test.overrun'] as $kind) {
            $ids[$kind] = $actions->enqueue($kind, ['ip' => '203.0.113.9']);
        }

        $this->assertSame(['done' => 4, 'retrying' => 0, 'failed' => 0], $actions->process(array_values($ids)));

        $ms = static fn (int $from, int $to): float => ($to - $from) / 1e6;
        $afterFast = $ms($starts['fast'], $starts['slow']);
        $afterSlow = $ms($starts['slow'], $starts['fast2']);
        $timings = sprintf('after the fast action %.1f ms, after the slow one %.1f ms', $afterFast, $afterSlow);
        // The slot runs from before each action's claim, the handler starts after it: a claim
        // that happens to take a few ms longer than the next one, and the coarse sleep timer on
        // Windows (about 15.6 ms), shift these gaps by some ms either way. Without the slot
        // they would be about 0 and 60 ms; with the slot counted after the handler, 150 and 210.
        $this->assertGreaterThanOrEqual($slot - 15, $afterFast, $timings);
        $this->assertGreaterThanOrEqual($slot - 15, $afterSlow, $timings);
        $this->assertLessThan($slot + 50, $afterSlow, $timings);
        // The slow handler's 60 ms extra work does not show in when the next action starts.
        $this->assertLessThan(40, abs($afterSlow - $afterFast), $timings);

        // An id that is not claimed (already done) costs no slot.
        $started = hrtime(true);
        $this->assertSame(['done' => 0, 'retrying' => 0, 'failed' => 0], $actions->process([$ids['test.fast']]));
        $this->assertLessThan($slot / 2, $ms($started, hrtime(true)));

        $log = implode('', array_map('file_get_contents', glob($this->logDir . '/*') ?: []));
        $this->assertStringContainsString('Deferred action took longer than its processing slot', $log);
        $this->assertStringContainsString($ids['test.overrun'], $log);
        $this->assertStringNotContainsString($ids['test.slow'], $log);
    }

    public function testTheApplicationUsesTheConfiguredSlotAndTestsUseNone(): void
    {
        $app = Bootstrap::createContainer(self::BASE_PATH);
        $app->instance(Database::class, $this->db);
        $configured = $app->get(Config::class)->get('deferred_actions.slot_ms');

        $this->assertSame(250, DeferredActions::DEFAULT_SLOT_MS);
        $this->assertSame(max(0, (int) ($configured ?? DeferredActions::DEFAULT_SLOT_MS)), $app->get(DeferredActions::class)->slotMilliseconds());
        $this->assertSame(0, $this->container()->get(DeferredActions::class)->slotMilliseconds(), 'FeatureTestCase runs actions without a slot');
        $this->assertSame(0, $this->processor([], 0)->slotMilliseconds());
    }

    /**
     * processDue() runs the due actions in a random order, so no requester's action is
     * deterministically processed after another's (whatever the slot does not hide).
     */
    public function testProcessDueRunsTheDueActionsInARandomOrder(): void
    {
        $seen = [];
        $actions = $this->processor([
            'test.order' => static function (array $payload) use (&$seen): void {
                $seen[] = (string) $payload['n'];
            },
        ], 0);
        $repository = new DeferredActionRepository($this->db);

        $shuffled = false;
        for ($round = 0; $round < 5 && !$shuffled; $round++) {
            $batch = [];
            for ($n = 0; $n < 8; $n++) {
                $batch[$actions->enqueue('test.order', ['n' => "{$round}-{$n}", 'ip' => '203.0.113.9'])] = "{$round}-{$n}";
            }
            $this->onlyTheseAreDue(array_keys($batch));
            $dueOrder = array_map(static fn (string $id): string => $batch[$id], $repository->dueIds(100));
            $seen = [];

            $this->assertSame(['done' => 8, 'retrying' => 0, 'failed' => 0], $actions->processDue(100));

            $this->assertEqualsCanonicalizing(array_values($batch), $seen, 'every due action ran once');
            $shuffled = $seen !== $dueOrder;
        }
        $this->assertTrue($shuffled, 'five batches of eight all ran in the queue order');
    }

    /**
     * Coalescing race: two processors (PHP-FPM, the worker, cron) may run two requests for the
     * same account at once. Both handlers lock the account row (FOR UPDATE) in their
     * transaction BEFORE the coalescing check, so the second waits for the first's link and
     * sees it. (The race itself needs two connections; here the statement order is checked.)
     */
    public function testBothHandlersLockTheAccountBeforeTheirCoalescingCheck(): void
    {
        $this->factory->user('tenant', ['identifier' => 'lock.person@probe.home.arpa']);
        $this->pendingRegistration('lock.pending@probe.home.arpa');
        $this->processDeferredActions = false;
        $requests = [
            'recovery' => ['/recover', 'lock.person@probe.home.arpa', '/FROM password_resets\s+WHERE user_id = \? AND issued_by IS NULL/'],
            'resend' => [
                '/register/resend',
                'lock.pending@probe.home.arpa',
                '/FROM email_verifications\s+WHERE user_id = \? AND used_at IS NULL AND expires_at > NOW\(\)\s+AND created_at >/',
            ],
        ];
        // Keep the container: the processor's handlers only hold it weakly (DeferredActions::handlers).
        $app = $this->container();
        $processor = $app->get(DeferredActions::class);

        foreach ($requests as $name => [$path, $identifier, $coalescingCheck]) {
            $this->ip = '203.0.113.' . ($name === 'recovery' ? 61 : 62);
            $this->post($path, ['identifier' => $identifier])->assertRedirect($path);
            $this->db->recordStatements();
            $this->assertSame(['done' => 1, 'retrying' => 0, 'failed' => 0], $processor->process($this->lastDeferredActions), $name);
            $statements = $this->db->recordedStatements();

            $lock = array_key_first(preg_grep('/FROM users u .*WHERE u\.id = \? FOR UPDATE/s', $statements));
            $check = array_key_first(preg_grep($coalescingCheck, $statements));
            $this->assertNotNull($lock, "{$name}: the account row is locked");
            $this->assertNotNull($check, "{$name}: the coalescing check runs");
            $this->assertLessThan($check, $lock, "{$name}: lock first, then check");
            $between = array_slice($statements, $lock, $check - $lock);
            $this->assertNotContains('-- transaction', $between, "{$name}: in the same transaction");
            $this->assertSame('-- transaction', $statements[$lock - 1], "{$name}: the lock is the transaction's first statement");
        }
    }

    /**
     * Symmetric outcomes (R1): every recovery and resend outcome — queued, coalesced, no_match,
     * denied — queues EXACTLY ONE message, due at once, with the same outbox INSERT (recipient
     * and both bodies encrypted): the real email, or a decoy (Mailer::queueDecoy) where there is
     * none to send. So each request adds exactly one delivery child to the worker's batch
     * whatever it named, and an attacker's own email is not delayed by an extra child when an
     * earlier request named an existing account. Decoys are delivered (suppressed) and reach no
     * transport; the audit entry names the decoy (decoy_outbox_id), never as the email.
     */
    public function testEveryRecoveryAndResendOutcomeQueuesExactlyOneImmediateMessage(): void
    {
        $this->factory->user('tenant', ['identifier' => 'active.person@probe.home.arpa']);
        $this->factory->user('tenant', ['identifier' => 'suspended.person@probe.home.arpa', 'status' => 'suspended']);
        $this->pendingRegistration('pending.person@probe.home.arpa');
        $this->factory->user('tenant', ['identifier' => 'finished.person@probe.home.arpa']);
        $prefix = $this->factory->crypto()->currentPrefix();
        $decoy = Mailer::DECOY_PURPOSE;
        $cases = [
            'recovery: queued' => ['/recover', 'active.person@probe.home.arpa', 'auth.recovery_processed', 'success', 'auth.recovery'],
            'recovery: coalesced' => ['/recover', 'active.person@probe.home.arpa', 'auth.recovery_processed', 'success', $decoy],
            'recovery: no_match' => ['/recover', 'nobody.here@probe.home.arpa', 'auth.recovery_processed', 'no_match', $decoy],
            'recovery: denied' => ['/recover', 'suspended.person@probe.home.arpa', 'auth.recovery_processed', 'denied', $decoy],
            'resend: queued' => [
                '/register/resend',
                'pending.person@probe.home.arpa',
                'tenant.verification_resend_processed',
                'success',
                'registration.resend',
            ],
            'resend: coalesced' => ['/register/resend', 'pending.person@probe.home.arpa', 'tenant.verification_resend_processed', 'success', $decoy],
            'resend: no_match' => ['/register/resend', 'no.registration@probe.home.arpa', 'tenant.verification_resend_processed', 'no_match', $decoy],
            'resend: denied' => ['/register/resend', 'finished.person@probe.home.arpa', 'tenant.verification_resend_processed', 'denied', $decoy],
        ];
        $inserts = [];
        $n = 0;
        foreach ($cases as $case => [$path, $identifier, $action, $outcome, $purpose]) {
            $this->ip = '203.0.113.' . (100 + $n++);
            $this->db->recordStatements();
            $this->post($path, ['identifier' => $identifier])->assertRedirect($path);
            $inserts[$case] = array_values(preg_grep('/^INSERT INTO mail_outbox\b/', $this->db->recordedStatements()));

            $this->assertSame([], $this->lastQueuedMail, "{$case}: nothing queued in the request");
            $this->assertCount(1, $this->lastDeferredMail, "{$case}: exactly one message");
            $this->assertCount(1, $inserts[$case], "{$case}: one outbox INSERT");
            $row = $this->outboxRow($this->lastDeferredMail[0]);
            $this->assertSame($purpose, $row['purpose'], $case);
            $this->assertSame(1, (int) $row['attempts'], "{$case}: due at once, delivered right after the response");
            $this->assertSame($purpose === $decoy ? 'suppressed' : 'sent', $row['status'], $case);
            foreach (['recipient_encrypted', 'text_encrypted', 'html_encrypted'] as $column) {
                $this->assertStringStartsWith($prefix, (string) $row[$column], "{$case}: {$column}");
            }
            $recipient = $this->factory->crypto()->decrypt((string) $row['recipient_encrypted']);
            $this->assertSame($purpose === $decoy ? Mailer::DECOY_RECIPIENT : $identifier, $recipient, $case);

            $entries = $this->auditEntries($action);
            $entry = $entries[count($entries) - 1];
            $this->assertSame($outcome, $entry['outcome'], $case);
            $context = json_decode((string) $entry['context'], true);
            $key = $purpose === $decoy ? 'decoy_outbox_id' : 'outbox_id';
            $this->assertSame($this->lastDeferredMail[0], $context[$key] ?? null, "{$case}: the audit entry names its message");
            $this->assertArrayNotHasKey($purpose === $decoy ? 'outbox_id' : 'decoy_outbox_id', $context, $case);
        }

        $this->assertCount(1, array_unique(array_merge(...array_values($inserts))), 'the same INSERT for a decoy and a real email');
        // Only the two real emails reached the transport.
        $this->assertSame(
            ['active.person@probe.home.arpa', 'pending.person@probe.home.arpa'],
            array_map(static fn (MailMessage $m): string => $m->to, $this->transport->delivered),
        );
    }

    public function testTheJobPrunesFinishedActionsAfterTheRetentionPeriod(): void
    {
        $crypto = $this->factory->crypto();
        $rows = [
            'old_done' => ['done', DeferredActions::RETENTION_DAYS + 1],
            'old_failed' => ['failed', DeferredActions::RETENTION_DAYS + 1],
            'recent_done' => ['done', 1],
        ];
        $ids = [];
        foreach ($rows as $name => [$status, $daysAgo]) {
            $ids[$name] = Uuid::v4();
            $this->db->insert('deferred_actions', [
                'id' => $ids[$name],
                'kind' => DeferredActions::KIND_RECOVERY,
                'payload_encrypted' => $crypto->encrypt('{}'),
                'status' => $status,
                'attempts' => 1,
                'finished_at' => date('Y-m-d H:i:s', strtotime("-{$daysAgo} days")),
            ]);
        }
        $ids['queued_later'] = Uuid::v4();
        $this->db->insert('deferred_actions', [
            'id' => $ids['queued_later'],
            'kind' => DeferredActions::KIND_RECOVERY,
            'payload_encrypted' => $crypto->encrypt('{}'),
            'available_at' => date('Y-m-d H:i:s', strtotime('+1 hour')),
        ]);

        $runner = new JobRunner($this->container(), self::BASE_PATH . '/app/Jobs');
        [$ok, $summary] = $runner->run($runner->discover()['process-deferred-actions']);

        $this->assertTrue($ok, $summary);
        $left = $this->db->fetchAll(
            sprintf('SELECT id FROM deferred_actions WHERE id IN (%s)', \App\Core\Database::placeholders(array_values($ids))),
            array_values($ids),
        );
        $this->assertEqualsCanonicalizing([$ids['recent_done'], $ids['queued_later']], array_column($left, 'id'));
    }
}
