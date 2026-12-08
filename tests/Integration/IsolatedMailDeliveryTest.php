<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Bootstrap;
use App\Core\Password;
use App\Core\Uuid;
use App\Database\MigrationRunner;
use App\Services\Mailer;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\HttpServer;
use Tests\Support\IntegrationCleanup;

/**
 * Account-existence oracle through the ARRIVAL TIME of one's own email (FR1 recovery; see
 * DeferredActions and OutboxDispatcher::dispatchIsolated). If the worker delivered queued mail
 * one message after another, an attacker who owns an account could submit a target's identifier
 * and then their own, and time their own reset email: an existing target costs an SMTP session
 * (seconds) first. The worker delivers every message in its own child process instead
 * (`bin/worker.php --deliver=<id>`, up to 'mail.concurrency' at once), so:
 * - a fast message is delivered well before a slow one queued ahead of it, and several slow
 *   ones take about as long as one of them, not their sum;
 * - end to end over HTTP, the attacker's own reset email arrives at the same time whether the
 *   target account exists (and its email is slow) or not.
 * Slowness is simulated with the worker's APP_ENV=testing hook MAIL_TEST_SLEEP_MS
 * ("<address>=<ms>,..."), which delays the in-memory ArrayTransport: never the network. The
 * test polls mail_outbox from outside while `bin/worker.php --once` runs, and records when each
 * row becomes 'sent'. Rows are committed (integration test) with random addresses. The shared
 * test database may hold other runs' rows, which the worker handles too: the test watches and
 * asserts only the rows it created (known ids, or the ids its own requests' audit entries name),
 * and deletes them all again in tearDown() (IntegrationCleanup: accounts, links, actions, mail).
 * An unknown target's request queues a decoy in its email's place (DeferredActions: symmetric
 * outcomes), so both runs start the same number of delivery children for the two requests.
 */
final class IsolatedMailDeliveryTest extends TestCase
{
    /** Simulated SMTP time of a slow delivery. */
    private const SLOW_MS = 2500;

    private static PDO $pdo;
    private static string $root;

    /** @var list<string> mail_outbox ids this test queued directly */
    private array $queued = [];

    /** @var list<string> accounts this test created */
    private array $accounts = [];

    /** @var list<string> identifiers this test's requests typed */
    private array $typed = [];

    private string $since = '';

    public static function setUpBeforeClass(): void
    {
        self::$root = (string) realpath(__DIR__ . '/../..');
        $config = require self::$root . '/config/config.php';
        self::$pdo = MigrationRunner::connect($config['database']);
        // Earlier runs committed recovery attempts from this IP (rate limit recovery_ip: 20 per 15 minutes).
        self::$pdo->exec("DELETE FROM login_attempts WHERE bucket IN ('recovery', 'recovery_ip') AND ip_address = '127.0.0.1'");
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->since = $this->dbNow();
    }

    protected function tearDown(): void
    {
        $cleanup = IntegrationCleanup::fromConfig(self::$pdo);
        $digests = array_map(static fn (string $typed): string => $cleanup->identifierDigest($typed), $this->typed);
        $cleanup->deleteOutbox([
            ...$this->queued,
            ...$cleanup->outboxIdsNamedBy('auth.recovery_processed', $this->since, $this->accounts, $digests),
        ]);
        $cleanup->deleteDeferredActionsNaming($this->typed, $this->since);
        $cleanup->deleteAccounts($this->accounts);
        self::$pdo->exec("DELETE FROM login_attempts WHERE bucket IN ('recovery', 'recovery_ip') AND ip_address = '127.0.0.1'");
        parent::tearDown();
    }

    private static function address(string $name): string
    {
        return $name . '-' . bin2hex(random_bytes(4)) . '@probe.home.arpa';
    }

    private function dbNow(): string
    {
        return (string) self::$pdo->query("SELECT DATE_FORMAT(NOW(), '%Y-%m-%d %H:%i:%s')")->fetchColumn();
    }

    /**
     * Run `bin/worker.php --once` and watch this test's own mail_outbox rows — the ids $ours()
     * returns, asked again at every look since a request's row only exists once the worker has
     * run its action: the seconds (from the worker's start) at which each became 'sent' or
     * 'suppressed'. Other rows the worker handles are ignored.
     *
     * @param array<string, string> $env extra environment (MAIL_TEST_SLEEP_MS)
     * @param callable(): list<string> $ours
     * @return array{exit: int, output: string, seconds: float, doneAt: array<string, float>}
     */
    private function runWorkerOnce(array $env, callable $ours): array
    {
        $started = microtime(true);
        $process = proc_open(
            [PHP_BINARY, self::$root . '/bin/worker.php', '--once'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            self::$root,
            array_merge(getenv(), ['APP_ENV' => 'testing'], $env),
        );
        $this->assertIsResource($process);
        fclose($pipes[0]);

        $doneAt = [];
        do {
            $status = proc_get_status($process);
            $ids = $ours();
            if ($ids !== []) {
                $done = self::$pdo->prepare(sprintf(
                    "SELECT id FROM mail_outbox WHERE id IN (%s) AND status IN ('sent', 'suppressed')",
                    implode(', ', array_fill(0, count($ids), '?')),
                ));
                $done->execute($ids);
                foreach ($done->fetchAll(PDO::FETCH_COLUMN) as $id) {
                    $doneAt[(string) $id] ??= microtime(true) - $started;
                }
            }
            if ($status['running']) {
                usleep(20_000);
            }
        } while ($status['running']);
        $seconds = microtime(true) - $started;
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        return ['exit' => (int) $status['exitcode'], 'output' => $output, 'seconds' => $seconds, 'doneAt' => $doneAt];
    }

    /**
     * The outbox ids named by the successful auth.recovery_processed entries of these accounts
     * since $since (this test's own requests), oldest first, per account.
     *
     * @param array<string, string> $userIds name => user id
     * @return array<string, list<string>> name => outbox ids
     */
    private function recoveryMail(array $userIds, string $since): array
    {
        $queued = self::$pdo->prepare(sprintf(
            "SELECT subject_id, context FROM audit_logs WHERE action = 'auth.recovery_processed' AND outcome = 'success'
                AND subject_id IN (%s) AND created_at >= ? ORDER BY created_at, id",
            implode(', ', array_fill(0, count($userIds), '?')),
        ));
        $queued->execute([...array_values($userIds), $since]);
        $names = array_flip($userIds);
        $outbox = array_fill_keys(array_keys($userIds), []);
        foreach ($queued->fetchAll(PDO::FETCH_ASSOC) as $entry) {
            $context = (array) json_decode((string) $entry['context'], true);
            if (($context['mail'] ?? null) === 'queued') {
                $outbox[$names[(string) $entry['subject_id']]][] = (string) $context['outbox_id'];
            }
        }

        return $outbox;
    }

    private function outboxStatus(string $outboxId): string
    {
        $stmt = self::$pdo->prepare('SELECT status FROM mail_outbox WHERE id = ?');
        $stmt->execute([$outboxId]);

        return (string) $stmt->fetchColumn();
    }

    public function testASlowDeliveryNeverDelaysAnotherAndSlowOnesRunSideBySide(): void
    {
        $container = Bootstrap::createContainer(self::$root);
        $mailer = $container->get(Mailer::class);
        $to = ['target' => self::address('slow-target'), 'second' => self::address('slow-second'), 'attacker' => self::address('attacker')];
        $ids = [];
        foreach ($to as $name => $address) {
            $ids[$name] = $this->queued[] = $mailer->queue('test.isolation', $address, 'Isolation probe', 'Isolation probe', ["{$name} message"]);
        }
        // The slow messages are first in line (a sequential sender would deliver them first).
        self::$pdo->prepare('UPDATE mail_outbox SET available_at = NOW() - INTERVAL 1 MINUTE WHERE id IN (?, ?)')
            ->execute([$ids['target'], $ids['second']]);

        $run = $this->runWorkerOnce(
            ['MAIL_TEST_SLEEP_MS' => $to['target'] . '=' . self::SLOW_MS . ',' . $to['second'] . '=' . self::SLOW_MS],
            static fn (): array => array_values($ids),
        );

        $this->assertSame(0, $run['exit'], $run['output']);
        // Counts cover every due row in the shared database; this test's rows are checked below.
        $this->assertMatchesRegularExpression(
            '/outbox mail: sent [3-9]\d*, suppressed \d+, retrying \d+, failed \d+, started [3-9]\d*/',
            $run['output'],
        );
        foreach ($ids as $name => $id) {
            $this->assertSame('sent', $this->outboxStatus($id), $name);
            $this->assertArrayHasKey($id, $run['doneAt'], "{$name} was seen delivered while the worker ran");
        }
        $slow = self::SLOW_MS / 1000;
        $target = $run['doneAt'][$ids['target']];
        $second = $run['doneAt'][$ids['second']];
        $attacker = $run['doneAt'][$ids['attacker']];
        $this->assertGreaterThanOrEqual($slow, $target, 'the target delivery really was slow');
        $this->assertGreaterThanOrEqual($slow, $second);
        // The fast message did not wait for the slow ones queued ahead of it...
        $this->assertLessThan(min($target, $second) - 1.0, $attacker, sprintf('attacker %.2f s, target %.2f s', $attacker, $target));
        $this->assertLessThan($slow, $attacker);
        // ...and the two slow ones ran side by side: about one slow delivery in all, not the sum.
        $this->assertLessThan(1.0, abs($target - $second));
        $this->assertLessThan(2 * $slow - 0.5, $run['seconds'], sprintf('worker took %.2f s', $run['seconds']));
    }

    public function testTheAttackersOwnResetEmailArrivesAtTheSameTimeWhetherOrNotTheTargetExists(): void
    {
        $target = self::address('target');
        $attacker = self::address('attacker');
        $userIds = [];
        foreach (['target' => $target, 'attacker' => $attacker] as $name => $address) {
            $userIds[$name] = $this->accounts[] = Uuid::v4();
            $this->typed[] = $address;
            self::$pdo->prepare(
                "INSERT INTO users (id, identifier, display_name, password_hash, role, status)
                 VALUES (?, ?, 'Isolation Probe', ?, 'tenant', 'active')"
            )->execute([$userIds[$name], $address, Password::hash('Isolation-Probe-2026')]);
        }
        $server = new HttpServer();
        $server->start();
        try {
            $recover = static function (string $identifier) use ($server): int {
                $page = $server->request('GET', '/recover');
                preg_match('/name="_token" value="([a-f0-9]{64})"/', $page['body'], $m);
                $cookie = $page['cookies']['POTVMSSESSID'] ?? '';

                $form = ['_token' => $m[1] ?? '', 'identifier' => $identifier];

                return $server->request('POST', '/recover', $form, ['POTVMSSESSID' => $cookie])['status'];
            };
            $slowTarget = ['MAIL_TEST_SLEEP_MS' => $target . '=' . self::SLOW_MS];

            // Run 1: the target exists (and its email takes an SMTP session); then the attacker's own request.
            $since = $this->dbNow();
            $ours = fn (): array => array_merge(...array_values($this->recoveryMail($userIds, $since)));
            $this->assertSame(303, $recover($target));
            $this->assertSame(303, $recover($attacker));
            $known = $this->runWorkerOnce($slowTarget, $ours);

            // Run 2: the target does not exist; then the attacker's own request again (past the
            // one-email-per-account coalescing window, so the attacker gets a second email).
            self::$pdo->prepare('UPDATE password_resets SET created_at = NOW() - INTERVAL 6 MINUTE WHERE user_id = ?')
                ->execute([$userIds['attacker']]);
            $nobody = $this->typed[] = self::address('nobody');
            $this->assertSame(303, $recover($nobody));
            $this->assertSame(303, $recover($attacker));
            $unknown = $this->runWorkerOnce($slowTarget, $ours);
        } finally {
            $server->stop();
        }

        $this->assertSame(0, $known['exit'], $known['output']);
        $this->assertSame(0, $unknown['exit'], $unknown['output']);
        // Each successful action names the email it queued (audit context outbox_id).
        $outbox = $this->recoveryMail($userIds, $since);
        $this->assertCount(1, $outbox['target']);
        $this->assertCount(2, $outbox['attacker']);

        $targetDone = $known['doneAt'][$outbox['target'][0]] ?? null;
        $attackerWithTarget = $known['doneAt'][$outbox['attacker'][0]] ?? null;
        $attackerWithout = $unknown['doneAt'][$outbox['attacker'][1]] ?? null;
        $this->assertNotNull($targetDone);
        $this->assertNotNull($attackerWithTarget);
        $this->assertNotNull($attackerWithout);
        $this->assertGreaterThanOrEqual(self::SLOW_MS / 1000, $targetDone, 'the target email really was slow');
        $timings = sprintf('attacker %.2f s with the target, %.2f s without; target %.2f s', $attackerWithTarget, $attackerWithout, $targetDone);
        $this->assertLessThan($targetDone - 1.0, $attackerWithTarget, $timings);
        // Sequential delivery would shift it by the target's SMTP time (2.5 s).
        $this->assertLessThan(1.0, abs($attackerWithTarget - $attackerWithout), $timings);
        foreach ([...$outbox['target'], ...$outbox['attacker']] as $id) {
            $this->assertSame('sent', $this->outboxStatus($id));
        }
        // Symmetric outcomes: the unknown target's request queued one message too — a decoy,
        // delivered by run 2 in a child process of its own and suppressed there.
        $cleanup = IntegrationCleanup::fromConfig(self::$pdo);
        $decoys = $cleanup->outboxIdsNamedBy('auth.recovery_processed', $since, [], [$cleanup->identifierDigest($nobody)]);
        $this->assertCount(1, $decoys);
        $this->assertSame('suppressed', $this->outboxStatus($decoys[0]));
    }
}
