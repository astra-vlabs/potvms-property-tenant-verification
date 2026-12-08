<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Core\Container;
use App\Core\Database;
use App\Core\Logger;
use App\Core\RequestContext;
use App\Core\Uuid;
use App\Jobs\JobRunner;
use App\Jobs\SendQueuedMailJob;
use App\Services\Mail\ArrayTransport;
use App\Services\Mail\DeliveryLauncher;
use App\Services\Mail\MailMessage;
use App\Services\Mail\MailTransport;
use App\Services\Mail\OutboxDispatcher;
use App\Services\Mailer;
use App\Services\RegistrationService;
use Tests\Support\FeatureTestCase;
use Tests\Support\InProcessDeliveryLauncher;
use Tests\Support\RegistrationHelpers;

/**
 * Queued mail — §8.5 scheduled jobs, FR2 (§5.2), part of closing the registration oracle
 * [Blueprint decision, RegistrationService]: mail that must not be sent inside a request (the
 * alert to an identity number's existing holder) is stored by Mailer::queue() in mail_outbox,
 * recipient and bodies encrypted, and delivered by the 'send-queued-mail' job:
 * - each due row goes to its own delivery process (OutboxDispatcher::dispatchIsolated; run
 *   in-process here by InProcessDeliveryLauncher, for real in IsolatedMailDeliveryTest), is
 *   delivered through Mailer::send (reserved domains still suppressed) and its outcome
 *   recorded; rows not yet due wait;
 * - a failed delivery is retried with back-off (5, 15, 60, 240 minutes) and marked 'failed'
 *   after 5 attempts; giving up (or an undecryptable row) is audited as mail.delivery_failed
 *   with the outbox id and purpose only;
 * - decoys (Mailer::queueDecoy) go through the same delivery path, end 'suppressed' without
 *   reaching the transport and are counted in no outcome of the summary;
 * - finished messages are deleted after OutboxDispatcher::RETENTION_DAYS;
 * - nothing the job logs or returns (cron.run summary) holds a recipient or a body.
 * Mail only ever goes to ArrayTransport or an in-test failing transport.
 */
final class SendQueuedMailJobTest extends FeatureTestCase
{
    use RegistrationHelpers;

    /** Not a reserved domain, so delivery is attempted (ArrayTransport: nothing leaves the process). */
    private const DELIVERABLE = 'holder.alert@probe.home.arpa';

    private string $logDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logDir = sys_get_temp_dir() . '/potvms-queue-' . bin2hex(random_bytes(6));
        mkdir($this->logDir);
        // Other runs may have committed queued mail to the shared test database (an integration
        // test that stopped half-way): keep it out of the job's dueIds() here, so the summaries
        // count this test's rows only. Inside the test's transaction, rolled back in tearDown.
        $this->db->run("UPDATE mail_outbox SET available_at = NOW() + INTERVAL 1 DAY WHERE status = 'queued'");
    }

    protected function tearDown(): void
    {
        foreach (glob($this->logDir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->logDir);
        parent::tearDown();
    }

    /**
     * A CLI container for the job, with its application log in a scratch directory and,
     * optionally, another transport.
     */
    private function cli(?MailTransport $transport = null): Container
    {
        $container = $this->container();
        $container->get(RequestContext::class)->setCli('send-queued-mail');
        $container->instance(Logger::class, new Logger($this->logDir));
        if ($transport !== null) {
            $container->instance(MailTransport::class, $transport);
        }

        return $container;
    }

    private function queue(string $to, string $purpose = 'test.notice'): string
    {
        return $this->container()->get(Mailer::class)->queue(
            $purpose,
            $to,
            'A queued notice',
            'Queued heading',
            ['The first paragraph of the queued notice.'],
            'https://potvms.test/login',
            'Sign in',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $id): array
    {
        $row = $this->db->fetchOne(
            'SELECT *, TIMESTAMPDIFF(MINUTE, NOW(), available_at) AS due_in_minutes FROM mail_outbox WHERE id = ?',
            [$id],
        );
        $this->assertNotNull($row);

        return $row;
    }

    private function failingTransport(): MailTransport
    {
        return new class () implements MailTransport {
            public function name(): string
            {
                return 'failing';
            }

            public function deliver(MailMessage $message): void
            {
                throw new \RuntimeException('SMTP Error: could not deliver to ' . $message->to);
            }
        };
    }

    /**
     * A job summary: the delivery counts, then how many finished messages past the retention
     * period were deleted (other runs' committed rows may be among them, so any number).
     */
    private function assertSummary(string $delivery, string $summary, string $message = ''): void
    {
        $this->assertMatchesRegularExpression('/^' . preg_quote($delivery, '/') . '; pruned \d+$/', $summary, $message);
    }

    private function logs(): string
    {
        return implode("\n", array_map(static fn (string $f): string => (string) file_get_contents($f), glob($this->logDir . '/*') ?: []));
    }

    public function testQueuingStoresTheMessageEncryptedAndSendsNothing(): void
    {
        $container = $this->container();
        $mailer = $container->get(Mailer::class);
        $id = $mailer->queue(
            'test.notice',
            ' ' . self::DELIVERABLE . ' ',
            'A queued notice',
            'Queued heading',
            ['Body text here.'],
            'https://potvms.test/x',
            'Open',
        );

        $this->assertSame([], $mailer->sent(), 'queue() sends nothing');
        $this->assertSame([], $container->get(MailTransport::class)->delivered);
        $row = $this->row($id);
        $this->assertSame('queued', $row['status']);
        $this->assertSame(0, (int) $row['attempts']);
        $this->assertSame('test.notice', $row['purpose']);
        $this->assertLessThanOrEqual(0, (int) $row['due_in_minutes'], 'due at once');
        foreach (['recipient_encrypted', 'text_encrypted', 'html_encrypted'] as $column) {
            $this->assertStringNotContainsString('probe.home.arpa', (string) $row[$column]);
            $this->assertStringNotContainsString('Body text', (string) $row[$column]);
        }
        $queued = $this->queuedMailTo(self::DELIVERABLE);
        $this->assertCount(1, $queued);
        [$text, $html] = Mailer::render('Queued heading', ['Body text here.'], 'https://potvms.test/x', 'Open');
        $this->assertSame($text, $queued[0]['text']);
        $this->assertSame($html, $queued[0]['html']);
    }

    public function testTheJobDeliversDueMessagesRecordsTheOutcomeAndLeavesLaterOnesWaiting(): void
    {
        $deliverable = $this->queue(self::DELIVERABLE);
        $suppressed = $this->queue('someone@example.test');
        $later = $this->queue('later@probe.home.arpa');
        $this->db->run('UPDATE mail_outbox SET available_at = NOW() + INTERVAL 1 HOUR WHERE id = ?', [$later]);
        $container = $this->cli();

        $summary = $container->get(SendQueuedMailJob::class)->run();

        $this->assertSummary('outbox mail: sent 1, suppressed 1, retrying 0, failed 0, started 2', $summary);
        // One delivery "process" per due row (in-process stand-ins here; IsolatedMailDeliveryTest runs real ones).
        $launcher = $container->get(DeliveryLauncher::class);
        $this->assertInstanceOf(InProcessDeliveryLauncher::class, $launcher);
        $this->assertEqualsCanonicalizing([$deliverable, $suppressed], $launcher->launched);
        $transport = $container->get(MailTransport::class);
        $this->assertInstanceOf(ArrayTransport::class, $transport);
        $this->assertCount(1, $transport->delivered);
        $this->assertSame(self::DELIVERABLE, $transport->delivered[0]->to);
        $this->assertSame('A queued notice', $transport->delivered[0]->subject);
        $this->assertStringContainsString('The first paragraph of the queued notice.', $transport->delivered[0]->text);
        $this->assertStringContainsString('Sign in: https://potvms.test/login', $transport->delivered[0]->text);

        $sent = $this->row($deliverable);
        $this->assertSame('sent', $sent['status']);
        $this->assertNotNull($sent['sent_at']);
        $this->assertSame(1, (int) $sent['attempts']);
        $this->assertSame('suppressed', $this->row($suppressed)['status']);
        $this->assertSame('queued', $this->row($later)['status']);
        $this->assertSame(0, (int) $this->row($later)['attempts']);

        // Nothing is sent twice.
        $this->assertSummary(
            'outbox mail: sent 0, suppressed 0, retrying 0, failed 0, started 0',
            $this->cli()->get(SendQueuedMailJob::class)->run(),
        );
    }

    public function testFailedDeliveriesAreRetriedWithBackOffThenMarkedFailed(): void
    {
        $id = $this->queue(self::DELIVERABLE);

        foreach (SendQueuedMailJob::BACKOFF_MINUTES as $attempt => $minutes) {
            $summary = $this->cli($this->failingTransport())->get(SendQueuedMailJob::class)->run();
            $this->assertSummary('outbox mail: sent 0, suppressed 0, retrying 1, failed 0, started 1', $summary, "attempt {$attempt}");
            $row = $this->row($id);
            $this->assertSame('queued', $row['status']);
            $this->assertSame($attempt, (int) $row['attempts']);
            $this->assertSame('delivery_failed', $row['last_error']);
            $this->assertEqualsWithDelta($minutes, (int) $row['due_in_minutes'], 1, "back-off after attempt {$attempt}");

            // Not due yet: a run now leaves it alone.
            $this->assertStringContainsString('started 0', $this->cli($this->failingTransport())->get(SendQueuedMailJob::class)->run());
            $this->db->run('UPDATE mail_outbox SET available_at = NOW() - INTERVAL 1 SECOND WHERE id = ?', [$id]);
        }

        $summary = $this->cli($this->failingTransport())->get(SendQueuedMailJob::class)->run();
        $this->assertSummary('outbox mail: sent 0, suppressed 0, retrying 0, failed 1, started 1', $summary);
        $row = $this->row($id);
        $this->assertSame('failed', $row['status']);
        $this->assertSame(SendQueuedMailJob::MAX_ATTEMPTS, (int) $row['attempts']);
        $this->assertNull($row['sent_at']);

        // Giving up is audited once, with the outbox id and purpose — never the recipient.
        $this->assertSame(1, $this->auditCount('mail.delivery_failed'));
        $entry = $this->auditEntries('mail.delivery_failed')[0];
        $this->assertSame(
            ['failed', 'mail_outbox', $id, 'system'],
            [$entry['outcome'], $entry['subject_type'], $entry['subject_id'], $entry['actor_role']],
        );
        $this->assertSame(
            ['outbox_id' => $id, 'purpose' => 'test.notice', 'reason' => 'delivery_failed', 'attempts' => SendQueuedMailJob::MAX_ATTEMPTS],
            json_decode((string) $entry['context'], true),
        );

        // Never a recipient in clear: not in the log, not on the row, not in the summary.
        $logs = $this->logs();
        $this->assertStringContainsString('Queued mail gave up after repeated delivery failures', $logs);
        $this->assertStringContainsString($id, $logs);
        $this->assertStringNotContainsString(self::DELIVERABLE, $logs);
        $this->assertStringNotContainsString('probe.home.arpa', (string) $row['last_error']);
    }

    public function testAnUndecryptableMessageIsMarkedFailedWithoutAnAttemptAtDelivery(): void
    {
        $id = Uuid::v4();
        $this->db->insert('mail_outbox', [
            'id' => $id,
            'purpose' => 'test.notice',
            'recipient_encrypted' => 'v2:deadbeef:not-a-real-ciphertext',
            'subject' => 'Broken',
            'text_encrypted' => 'v2:deadbeef:not-a-real-ciphertext',
        ]);
        $container = $this->cli();

        $this->assertSummary('outbox mail: sent 0, suppressed 0, retrying 0, failed 1, started 1', $container->get(SendQueuedMailJob::class)->run());
        $this->assertSame([], $container->get(MailTransport::class)->delivered);
        $this->assertSame('failed', $this->row($id)['status']);
        $this->assertSame('undecryptable', $this->row($id)['last_error']);
        $this->assertAudited('mail.delivery_failed', 'failed', $id);
        $this->assertSame(
            ['outbox_id' => $id, 'purpose' => 'test.notice', 'reason' => 'undecryptable', 'attempts' => 1],
            json_decode((string) $this->auditEntries('mail.delivery_failed')[0]['context'], true),
        );
    }

    /**
     * Registration oracle: neither the registrant's email nor the holder alert a taken identity
     * number produces is sent in the registration request — nothing is even queued there. On a
     * SAPI where nothing runs after the response (Apache mod_php, php -S) the registration waits
     * as a deferred action until the process-deferred-actions job (or the worker) runs it; that
     * queues the registrant's email, due at once and delivered by the same run, and the holder
     * alert, due 5–30 minutes later: this job delivers it once its time has come.
     */
    public function testTheQueuedHolderAlertReachesTheHolderWhenTheJobRuns(): void
    {
        $holder = $this->factory->tenant('identity_checked', [], '38-272727 W 90');
        $this->db->run('UPDATE users SET identifier = ? WHERE id = ?', [self::DELIVERABLE, $holder['user_id']]);
        $this->processDeferredActions = false; // e.g. Apache mod_php: nothing runs after the response
        $this->submitRegistration('prober@example.test', '38-272727 W 90')->assertRedirect('/register/check-email');
        $this->assertSame([], $this->lastRequestSends);
        $this->assertSame([], $this->lastRequestMail());
        $this->assertSame([], $this->lastQueuedMail, 'nothing is queued in the request');
        $this->assertCount(1, $this->lastDeferredActions);
        // Other runs may have committed queued actions: only this one is due here.
        $this->db->run(
            "UPDATE deferred_actions SET available_at = NOW() + INTERVAL 1 DAY WHERE status = 'queued' AND id <> ?",
            [$this->lastDeferredActions[0]],
        );

        $runner = new JobRunner($this->cli(), self::BASE_PATH . '/app/Jobs');
        [$ok, $summary] = $runner->run($runner->discover()['process-deferred-actions']);
        $this->assertTrue($ok, $summary);
        // The registrant's verification email (reserved .test domain: suppressed) went out; the alert waits.
        $this->assertStringStartsWith(
            'actions: done 1, retry 0, failed 0; outbox mail: sent 0, suppressed 1, retrying 0, failed 0, started 1',
            $summary,
        );
        $alerts = $this->queuedMail(RegistrationService::HOLDER_ALERT);
        $this->assertCount(1, $alerts);
        $this->assertSame('queued', $alerts[0]['status']);
        $this->assertSummary(
            'outbox mail: sent 0, suppressed 0, retrying 0, failed 0, started 0',
            $this->cli()->get(SendQueuedMailJob::class)->run(),
        );

        // Its time comes (5–30 minutes later): the job delivers it to the holder.
        $this->db->run('UPDATE mail_outbox SET available_at = NOW() WHERE id = ?', [$alerts[0]['id']]);
        $container = $this->cli();
        $this->assertSummary('outbox mail: sent 1, suppressed 0, retrying 0, failed 0, started 1', $container->get(SendQueuedMailJob::class)->run());

        $delivered = $container->get(MailTransport::class)->delivered;
        $this->assertCount(1, $delivered);
        $this->assertSame(self::DELIVERABLE, $delivered[0]->to);
        $this->assertSame('Someone registered with your identity number', $delivered[0]->subject);
        $this->assertStringNotContainsString('prober', $delivered[0]->text . $delivered[0]->html);
        $this->assertSame('sent', $this->queuedMail(RegistrationService::HOLDER_ALERT)[0]['status']);
    }

    /**
     * Decoys (Mailer::queueDecoy) take the whole delivery path — claimed, decrypted, handed to
     * Mailer::send() in a delivery process of their own — and end 'suppressed' without reaching
     * any transport; they are counted in no outcome of the summary (a delivery process, so in
     * 'started' only) and never listed as sent mail.
     */
    public function testADecoyIsDeliveredSuppressedAndCountedInNoOutcome(): void
    {
        $real = $this->queue(self::DELIVERABLE);
        $decoy = $this->container()->get(Mailer::class)->queueDecoy();
        $container = $this->cli();

        $this->assertSummary('outbox mail: sent 1, suppressed 0, retrying 0, failed 0, started 2', $container->get(SendQueuedMailJob::class)->run());

        $this->assertEqualsCanonicalizing([$real, $decoy], $container->get(DeliveryLauncher::class)->launched, 'a delivery process each');
        $delivered = array_map(static fn (MailMessage $m): string => $m->to, $container->get(MailTransport::class)->delivered);
        $this->assertSame([self::DELIVERABLE], $delivered);
        $this->assertSame([self::DELIVERABLE], array_column($container->get(Mailer::class)->sent(), 'to'));
        $row = $this->row($decoy);
        $this->assertSame(
            [Mailer::DECOY_PURPOSE, 'suppressed', 1, null],
            [$row['purpose'], $row['status'], (int) $row['attempts'], $row['last_error']],
        );
        // A delivery child reports a decoy with an exit code of its own.
        $another = $this->container()->get(Mailer::class)->queueDecoy();
        $this->assertSame(OutboxDispatcher::CHILD_EXIT['decoy'], $container->get(OutboxDispatcher::class)->deliverOne($another));
    }

    /**
     * Retention: the job deletes finished messages (sent, suppressed — decoys too — or failed)
     * once their outcome is older than OutboxDispatcher::RETENTION_DAYS, and keeps recent and
     * queued ones.
     */
    public function testTheJobPrunesFinishedMessagesAfterTheRetentionPeriod(): void
    {
        $old = OutboxDispatcher::RETENTION_DAYS + 1;
        $ids = [
            'old_sent' => [$this->queue(self::DELIVERABLE), 'sent', $old],
            'old_suppressed' => [$this->queue('someone@example.test'), 'suppressed', $old],
            'old_failed' => [$this->queue('failed@probe.home.arpa'), 'failed', $old],
            'old_decoy' => [$this->container()->get(Mailer::class)->queueDecoy(), 'suppressed', $old],
            'recent_sent' => [$this->queue('recent@probe.home.arpa'), 'sent', 1],
            'old_but_queued' => [$this->queue('waiting@probe.home.arpa'), 'queued', $old],
        ];
        foreach ($ids as [$id, $status, $daysAgo]) {
            $this->db->run(
                'UPDATE mail_outbox SET status = ?, available_at = NOW() + INTERVAL 1 DAY, updated_at = NOW() - INTERVAL ? DAY WHERE id = ?',
                [$status, $daysAgo, $id],
            );
        }

        $summary = $this->cli()->get(SendQueuedMailJob::class)->run();

        $this->assertSame(1, preg_match('/; pruned (\d+)$/', $summary, $m), $summary);
        $this->assertGreaterThanOrEqual(4, (int) $m[1], 'at least these four (other runs may have left old rows too)');
        $left = array_column($this->db->fetchAll(
            sprintf('SELECT id FROM mail_outbox WHERE id IN (%s)', Database::placeholders(array_column($ids, 0))),
            array_column($ids, 0),
        ), 'id');
        $this->assertEqualsCanonicalizing([$ids['recent_sent'][0], $ids['old_but_queued'][0]], $left);
    }

    public function testTheSchedulerDiscoversTheJobAndAuditsCountsOnly(): void
    {
        $this->queue(self::DELIVERABLE);
        $container = $this->cli();
        $runner = new JobRunner($container, self::BASE_PATH . '/app/Jobs');
        $jobs = $runner->discover();
        $this->assertInstanceOf(SendQueuedMailJob::class, $jobs['send-queued-mail'] ?? null);

        [$ok, $summary] = $runner->run($jobs['send-queued-mail']);

        $this->assertTrue($ok);
        $this->assertStringContainsString('sent 1', $summary);
        $this->assertAudited('cron.run', 'success', 'send-queued-mail');
        $entries = $this->auditEntries('cron.run');
        $context = (string) $entries[count($entries) - 1]['context'];
        $this->assertStringContainsString('outbox mail: sent 1', $context);
        $this->assertStringNotContainsString('probe.home.arpa', $context);
    }
}
