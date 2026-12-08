<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Bootstrap;
use App\Core\Password;
use App\Core\Uuid;
use App\Database\MigrationRunner;
use App\Services\DeferredActions;
use App\Services\Mail\OutboxDispatcher;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\IntegrationCleanup;

/**
 * Recovery coalescing race (FR1 recovery; RecoveryService::completeRequest): two processors —
 * PHP-FPM after a response, the worker, cron — may run two recovery requests for the same
 * account at the same moment. Each would check "was a link sent in the last 5 minutes?", both
 * would find none, and the account would get two emails, the second closing the first's link.
 * The handler therefore locks the account row (SELECT ... FOR UPDATE) inside its transaction
 * BEFORE that check, as the resend handler does: the second processor waits for the first to
 * commit its link, and its check — the transaction's first consistent read, taken after the
 * lock — sees it and coalesces.
 *
 * Real concurrency needs real connections: this test holds the account's row lock from its
 * own connection, starts two processor processes (each running one of the two actions), waits
 * until both are blocked on the lock (information_schema.PROCESSLIST), releases it, and checks
 * the outcome: one link, one queued email, one coalesced request (whose one message is a
 * decoy). Only this test's own rows (its own account and action ids) are looked at; its email
 * is delivered at the end to the in-memory transport (APP_ENV=testing: never the network).
 * Everything it committed — the account, its link, the two actions and the two queued messages
 * — is deleted again in tearDown(), whatever the outcome (IntegrationCleanup); only the audit
 * entries stay (append-only).
 */
final class RecoveryCoalescingRaceTest extends TestCase
{
    private static PDO $pdo;
    private static string $root;

    private ?string $userId = null;

    /** @var list<string> deferred_actions ids this test queued */
    private array $actionIds = [];

    private string $since = '';

    public static function setUpBeforeClass(): void
    {
        self::$root = (string) realpath(__DIR__ . '/../..');
        $config = require self::$root . '/config/config.php';
        self::$pdo = MigrationRunner::connect($config['database']);
    }

    protected function tearDown(): void
    {
        if ($this->userId !== null) {
            $cleanup = IntegrationCleanup::fromConfig(self::$pdo);
            $cleanup->deleteOutbox($cleanup->outboxIdsNamedBy('auth.recovery_processed', $this->since, [$this->userId]));
            $cleanup->deleteDeferredActions($this->actionIds);
            $cleanup->deleteAccounts([$this->userId]);
        }
        parent::tearDown();
    }

    /**
     * A processor process running one action (as PHP-FPM or the worker would, with the
     * configured processing slot).
     *
     * @return array{0: resource, 1: array<int, resource>}
     */
    private function startProcessor(string $actionId): array
    {
        $code = 'require "vendor/autoload.php";'
            . '$c = App\Core\Bootstrap::createContainer(getcwd());'
            . '$c->get(App\Core\RequestContext::class)->setCli("race");'
            . 'echo json_encode($c->get(App\Services\DeferredActions::class)->process([getenv("RACE_ACTION_ID")]));';
        $process = proc_open(
            [PHP_BINARY, '-r', $code],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            self::$root,
            array_merge(getenv(), ['APP_ENV' => 'testing', 'RACE_ACTION_ID' => $actionId]),
        );
        $this->assertIsResource($process);
        fclose($pipes[0]);

        return [$process, $pipes];
    }

    /**
     * @param array{0: resource, 1: array<int, resource>} $started
     */
    private function finish(array $started): string
    {
        [$process, $pipes] = $started;
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $output);

        return $output;
    }

    /**
     * How many connections are currently running the handler's account lock (they wait for
     * the row this test holds). PROCESSLIST, not INNODB_TRX: MariaDB runs a primary-key
     * FOR UPDATE while optimising the query, and does not list that wait there.
     */
    private function processorsAtTheLock(): int
    {
        try {
            return (int) self::$pdo->query(
                "SELECT COUNT(*) FROM information_schema.PROCESSLIST
                  WHERE ID <> CONNECTION_ID() AND INFO LIKE '%FROM users u LEFT JOIN institutions%' AND INFO LIKE '%FOR UPDATE%'"
            )->fetchColumn();
        } catch (\PDOException) {
            return 0; // not allowed to see other connections: fall back to the deadline below
        }
    }

    public function testTwoRequestsForOneAccountProcessedAtOnceGiveOneLinkAndOneEmail(): void
    {
        $email = 'race-' . bin2hex(random_bytes(4)) . '@probe.home.arpa';
        $userId = Uuid::v4();
        $this->since = (string) self::$pdo->query("SELECT DATE_FORMAT(NOW(), '%Y-%m-%d %H:%i:%s')")->fetchColumn();
        $this->userId = $userId;
        self::$pdo->prepare(
            "INSERT INTO users (id, identifier, display_name, password_hash, role, status) VALUES (?, ?, 'Race Probe', ?, 'tenant', 'active')"
        )->execute([$userId, $email, Password::hash('Race-Probe-2026')]);
        $actions = Bootstrap::createContainer(self::$root)->get(DeferredActions::class);
        $ids = [];
        foreach ([1, 2] as $n) {
            $ids[] = $this->actionIds[] = $actions->enqueue(DeferredActions::KIND_RECOVERY, [
                'identifier' => $email,
                'ip' => '127.0.0.1',
                'requested_at' => date('Y-m-d H:i:s'),
            ]);
        }

        // Hold the account row from another connection, so both processors reach it together.
        $config = require self::$root . '/config/config.php';
        $holder = MigrationRunner::connect($config['database']);
        $holder->beginTransaction();
        $holder->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE')->execute([$userId]);
        $processors = array_map(fn (string $id): array => $this->startProcessor($id), $ids);
        $deadline = microtime(true) + 5;
        while ($this->processorsAtTheLock() < 2 && microtime(true) < $deadline) {
            usleep(50_000);
        }
        $atTheLock = $this->processorsAtTheLock();
        $holder->commit();
        $outputs = array_map(fn (array $started): string => $this->finish($started), $processors);

        // Both were waiting for the row together (this needs a database user that can see other
        // connections, e.g. root on XAMPP): without the lock they would not wait at all.
        $this->assertSame(2, $atTheLock, 'both processors wait for the account row');

        foreach ($outputs as $output) {
            $this->assertSame('{"done":1,"retrying":0,"failed":0}', trim($output));
        }
        $links = self::$pdo->prepare('SELECT COUNT(*) FROM password_resets WHERE user_id = ?');
        $links->execute([$userId]);
        $this->assertSame(1, (int) $links->fetchColumn(), 'one link, not two');
        $entries = self::$pdo->prepare(
            "SELECT outcome, context FROM audit_logs WHERE action = 'auth.recovery_processed' AND subject_id = ? ORDER BY created_at, id"
        );
        $entries->execute([$userId]);
        $mail = [];
        $outboxIds = [];
        $decoyIds = [];
        foreach ($entries->fetchAll(PDO::FETCH_ASSOC) as $entry) {
            $this->assertSame('success', $entry['outcome']);
            $context = (array) json_decode((string) $entry['context'], true);
            $mail[] = (string) ($context['mail'] ?? '');
            if (isset($context['outbox_id'])) {
                $outboxIds[] = (string) $context['outbox_id'];
            }
            if (isset($context['decoy_outbox_id'])) {
                $decoyIds[] = (string) $context['decoy_outbox_id'];
            }
        }
        $this->assertEqualsCanonicalizing(['queued', 'coalesced'], $mail, 'one email queued, the other request coalesced');
        $this->assertCount(1, $outboxIds);
        $this->assertCount(1, $decoyIds, 'the coalesced request queued a decoy in the email\'s place');
        $queued = self::$pdo->prepare('SELECT purpose FROM mail_outbox WHERE id = ?');
        $queued->execute([$outboxIds[0]]);
        $this->assertSame('auth.recovery', $queued->fetchColumn());

        // Deliver both (in-memory transport; the decoy is suppressed and counted in no outcome).
        $delivered = Bootstrap::createContainer(self::$root)->get(OutboxDispatcher::class)->dispatch([...$outboxIds, ...$decoyIds]);
        $this->assertSame(['sent' => 1, 'suppressed' => 0, 'retrying' => 0, 'failed' => 0], $delivered);
    }
}
