<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Crypto;
use App\Core\Password;
use App\Core\Uuid;
use App\Database\MigrationRunner;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\HttpServer;
use Tests\Support\IntegrationCleanup;

/**
 * public/index.php end to end (FR1 recovery, FR2 registration, account-existence oracle),
 * under the built-in server (not PHP-FPM):
 * - POST /recover answers with the same status, headers and body for an existing and an
 *   unknown account, and every response states Content-Length;
 * - nothing runs after the response on this SAPI (a busy process would hold the connection and
 *   delay the client's next request): the deferred actions — the recoveries and the
 *   registration — stay queued, and nothing is queued for mail yet ...
 * - ... until `php bin/worker.php --once` runs them: it creates the link for the existing
 *   account and queues its email (auth.recovery_processed, {mail: queued}), queues a decoy for
 *   the unknown one, creates the registration and queues its verification email and its second
 *   message (a decoy, due 5–30 minutes later), then delivers what is due — each message in a
 *   child process of its own (`bin/worker.php --deliver`): the reset link and the verification
 *   email end 'sent', the decoy 'suppressed', the second message waits. So on XAMPP the worker
 *   must run for registration too;
 * - with fastcgi_finish_request() available (PHP-FPM, simulated by a shim) the process that
 *   answered runs the request's action itself right after the response and delivers the email
 *   it queued — a registration's verification email included — in-process.
 * The shared test database may hold other runs' rows: this test only looks at the rows its own
 * requests created (actions by their decrypted payload, mail by the audit entries that name it)
 * and deletes them all again at the end (IntegrationCleanup). APP_ENV=testing: in-memory mail
 * transport, never the network.
 */
final class DeferredMailHttpTest extends TestCase
{
    private static HttpServer $server;
    private static PDO $pdo;
    private static Crypto $crypto;
    private static string $known;
    private static string $knownId;
    private static string $since;

    /** @var list<string> addresses this test registered or asked a link for (removed again in tearDownAfterClass) */
    private static array $typed = [];

    public static function setUpBeforeClass(): void
    {
        $config = require __DIR__ . '/../../config/config.php';
        self::$pdo = MigrationRunner::connect($config['database']);
        self::$crypto = Crypto::fromConfig((string) $config['app']['key'], (array) ($config['app']['previous_keys'] ?? []));
        self::$since = (string) self::$pdo->query("SELECT DATE_FORMAT(NOW(), '%Y-%m-%d %H:%i:%s')")->fetchColumn();
        // Earlier runs committed their recovery and registration attempts from this IP; start
        // with a clean slate so the rate limits (recovery_ip, register_ip) never answer 429 here.
        self::clearRateLimits();
        self::$known = 'recover-' . bin2hex(random_bytes(4)) . '@probe.home.arpa';
        self::$knownId = Uuid::v4();
        self::$typed[] = self::$known;
        self::$pdo->prepare(
            "INSERT INTO users (id, identifier, display_name, password_hash, role, status) VALUES (?, ?, 'Recover Probe', ?, 'tenant', 'active')"
        )->execute([self::$knownId, self::$known, Password::hash('Recover-Probe-2026')]);

        self::$server = new HttpServer();
        self::$server->start();
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop();
        // Remove everything this test committed: left behind, a registration would one day be an
        // "expired unverified registration" in every other run's purge-job test, and queued
        // actions and mail would be run by every later run's worker.
        $cleanup = IntegrationCleanup::fromConfig(self::$pdo);
        $accounts = $cleanup->userIds(self::$typed);
        $digests = array_map(static fn (string $email): string => $cleanup->identifierDigest($email), self::$typed);
        $outbox = [];
        foreach (['auth.recovery_processed', 'tenant.register'] as $action) {
            array_push($outbox, ...$cleanup->outboxIdsNamedBy($action, self::$since, $accounts, $digests));
        }
        $cleanup->deleteOutbox($outbox);
        $cleanup->deleteDeferredActionsNaming(self::$typed, self::$since);
        $cleanup->deleteAccounts($accounts);
        self::clearRateLimits();
    }

    private static function clearRateLimits(): void
    {
        self::$pdo->exec(
            "DELETE FROM login_attempts WHERE bucket IN ('recovery', 'recovery_ip', 'register', 'register_ip', 'register_email', 'register_identity')
                AND ip_address = '127.0.0.1'"
        );
    }

    /**
     * @return array{status: int, headers: array<string, list<string>>, body: string}
     */
    private function recover(string $identifier, ?HttpServer $server = null): array
    {
        $server ??= self::$server;
        self::$typed[] = $identifier;
        $page = $server->request('GET', '/recover');
        preg_match('/name="_token" value="([a-f0-9]{64})"/', $page['body'], $m);
        $cookie = $page['cookies']['POTVMSSESSID'] ?? '';

        return $server->request('POST', '/recover', ['_token' => $m[1] ?? '', 'identifier' => $identifier], ['POTVMSSESSID' => $cookie]);
    }

    /**
     * Register a tenant through the form (a random address and passport number of its own).
     *
     * @return array{status: int, email: string}
     */
    private function register(?HttpServer $server = null): array
    {
        $server ??= self::$server;
        $email = 'register-' . bin2hex(random_bytes(4)) . '@probe.home.arpa';
        self::$typed[] = $email;
        $page = $server->request('GET', '/register');
        preg_match('/name="_token" value="([a-f0-9]{64})"/', $page['body'], $m);
        $cookie = $page['cookies']['POTVMSSESSID'] ?? '';
        $response = $server->request('POST', '/register', [
            '_token' => $m[1] ?? '',
            'display_name' => 'Register Probe',
            'identifier' => $email,
            'password' => 'Register-Probe-2026',
            'password_confirmation' => 'Register-Probe-2026',
            'full_name' => 'Register Probe Moyo',
            'id_type' => 'passport',
            'national_id' => '',
            'passport' => 'IT' . random_int(1000000, 9999999),
            'consent' => '1',
        ], ['POTVMSSESSID' => $cookie]);

        return ['status' => $response['status'], 'email' => $email];
    }

    private function dbNow(): string
    {
        return (string) self::$pdo->query("SELECT DATE_FORMAT(NOW(), '%Y-%m-%d %H:%i:%s')")->fetchColumn();
    }

    /**
     * The actions of $kind queued since $since whose (decrypted) payload names one of
     * $identifiers (its 'identifier' or 'email') — this test's own requests, whatever other runs
     * queued meanwhile: identifier => status, in the order the identifiers were given (null: no
     * such action).
     *
     * @param list<string> $identifiers
     * @return array<string, string|null>
     */
    private function actions(string $kind, array $identifiers, string $since): array
    {
        // A finished action's payload is scrubbed (§9.3), so this test's actions are found through
        // their request audit entries, which name the queued action and the identifier's digest.
        $requestAction = [
            'auth.recovery' => 'auth.recovery_request',
            'registration.submit' => 'tenant.register_request',
            'registration.resend' => 'tenant.verification_resend_request',
        ][$kind];
        $cleanup = IntegrationCleanup::fromConfig(self::$pdo);
        $statuses = [];
        foreach ($identifiers as $identifier) {
            $stmt = self::$pdo->prepare(
                'SELECT context FROM audit_logs WHERE action = ? AND query_digest = ? AND created_at >= ? ORDER BY created_at, id'
            );
            $stmt->execute([$requestAction, $cleanup->identifierDigest($identifier), $since]);
            $actionIds = array_values(array_filter(array_map(
                static fn (string $context): string => (string) (((array) json_decode($context, true))['action_id'] ?? ''),
                $stmt->fetchAll(PDO::FETCH_COLUMN),
            )));
            $this->assertLessThanOrEqual(1, count($actionIds), "one action per request ({$identifier})");
            if ($actionIds === []) {
                $statuses[$identifier] = null;
                continue;
            }
            $status = self::$pdo->prepare('SELECT status FROM deferred_actions WHERE id = ? AND kind = ?');
            $status->execute([$actionIds[0], $kind]);
            $value = $status->fetchColumn();
            $statuses[$identifier] = $value === false ? null : (string) $value;
        }

        return $statuses;
    }

    /**
     * @param list<string> $identifiers
     * @return array<string, string|null>
     */
    private function recoveryActions(array $identifiers, string $since): array
    {
        return $this->actions('auth.recovery', $identifiers, $since);
    }

    private function processedSuccesses(): int
    {
        return count($this->processedOutboxIds());
    }

    /**
     * The outbox rows the known account's successful recovery actions queued (their audit
     * context names them), oldest first.
     *
     * @return list<string>
     */
    private function processedOutboxIds(): array
    {
        $stmt = self::$pdo->prepare(
            "SELECT context FROM audit_logs WHERE action = 'auth.recovery_processed' AND subject_id = ? AND outcome = 'success'
              ORDER BY created_at, id"
        );
        $stmt->execute([self::$knownId]);

        return array_map(static function (string $context): string {
            $decoded = json_decode($context, true);

            return is_array($decoded) && ($decoded['mail'] ?? null) === 'queued' ? (string) ($decoded['outbox_id'] ?? '') : '';
        }, $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * The context of the tenant.register entry of $email's registration (attributed to the new
     * account), or null while its deferred action has not run.
     *
     * @return array<string, mixed>|null
     */
    private function registrationOutcome(string $email): ?array
    {
        $stmt = self::$pdo->prepare(
            "SELECT a.context FROM audit_logs a JOIN users u ON u.id = a.actor_user_id
              WHERE a.action = 'tenant.register' AND a.outcome = 'success' AND u.identifier = ?"
        );
        $stmt->execute([$email]);
        $contexts = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $this->assertLessThanOrEqual(1, count($contexts), "one registration for {$email}");

        return $contexts === [] ? null : (array) json_decode((string) $contexts[0], true);
    }

    /**
     * @return array{purpose: string, status: string}|null
     */
    private function outboxRow(string $id): ?array
    {
        $stmt = self::$pdo->prepare('SELECT purpose, status FROM mail_outbox WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? ['purpose' => (string) $row['purpose'], 'status' => (string) $row['status']] : null;
    }

    /**
     * Wait (up to $deadline) until an outbox row has left 'queued'.
     *
     * @return array{purpose: string, status: string}|null
     */
    private function outboxRowOnceHandled(string $id, float $deadline): ?array
    {
        while (($this->outboxRow($id)['status'] ?? null) === 'queued' && microtime(true) < $deadline) {
            usleep(100_000);
        }

        return $this->outboxRow($id);
    }

    /**
     * @return array{exit: int, output: string}
     */
    private function runWorkerOnce(): array
    {
        $root = (string) realpath(__DIR__ . '/../..');
        $process = proc_open(
            [PHP_BINARY, $root . '/bin/worker.php', '--once'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
            array_merge(getenv(), ['APP_ENV' => 'testing']),
        );
        $this->assertIsResource($process);
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['exit' => proc_close($process), 'output' => $output];
    }

    public function testKnownAndUnknownGetTheSameResponseAndOnlyTheWorkerRunsTheActionAndTheMail(): void
    {
        $since = $this->dbNow();
        $unknownIdentifier = 'nobody-' . bin2hex(random_bytes(4)) . '@probe.home.arpa';

        $known = $this->recover(self::$known);
        $unknown = $this->recover($unknownIdentifier);
        $registration = $this->register();

        $this->assertSame(303, $known['status']);
        $this->assertSame($known['status'], $unknown['status']);
        $this->assertSame($known['body'], $unknown['body']);
        $headers = static function (array $response): array {
            $headers = $response['headers'];
            unset($headers['date'], $headers['set-cookie']);
            ksort($headers);

            return $headers;
        };
        $this->assertSame($headers($unknown), $headers($known));
        $this->assertArrayHasKey('content-length', $known['headers']);
        $this->assertSame(303, $registration['status']);

        // The built-in server does nothing after the response: all three actions stay queued,
        // and nothing has been created or queued for mail — not even the registration.
        usleep(500_000);
        $mine = [self::$known, $unknownIdentifier];
        $this->assertSame([self::$known => 'queued', $unknownIdentifier => 'queued'], $this->recoveryActions($mine, $since));
        $this->assertSame([$registration['email'] => 'queued'], $this->actions('registration.submit', [$registration['email']], $since));
        $processed = self::$pdo->prepare("SELECT COUNT(*) FROM audit_logs WHERE action = 'auth.recovery_processed' AND subject_id = ?");
        $processed->execute([self::$knownId]);
        $this->assertSame(0, (int) $processed->fetchColumn());
        $this->assertNull($this->registrationOutcome($registration['email']), 'the account is created by the worker, not the request');

        $worker = $this->runWorkerOnce();

        $this->assertSame(0, $worker['exit'], $worker['output']);
        // Counts cover every due row in the shared database; this test's rows are checked below.
        $this->assertMatchesRegularExpression(
            '/actions: done [3-9]\d*, retry \d+, failed \d+; outbox mail: sent [2-9]\d*, suppressed \d+, retrying \d+, failed \d+, started [3-9]\d*/',
            $worker['output'],
        );
        $this->assertStringNotContainsString(self::$known, $worker['output']);
        $this->assertStringNotContainsString($registration['email'], $worker['output']);
        $this->assertSame([self::$known => 'done', $unknownIdentifier => 'done'], $this->recoveryActions($mine, $since));
        $this->assertSame([$registration['email'] => 'done'], $this->actions('registration.submit', [$registration['email']], $since));
        $outcome = self::$pdo->prepare(
            "SELECT outcome, ip_address FROM audit_logs WHERE action = 'auth.recovery_processed' AND subject_id = ?"
        );
        $outcome->execute([self::$knownId]);
        $this->assertSame([['outcome' => 'success', 'ip_address' => '127.0.0.1']], $outcome->fetchAll(PDO::FETCH_ASSOC));
        $links = self::$pdo->prepare('SELECT COUNT(*) FROM password_resets WHERE user_id = ? AND used_at IS NULL');
        $links->execute([self::$knownId]);
        $this->assertSame(1, (int) $links->fetchColumn());
        // The action queued the email and the same pass delivered it, in a child process — and
        // the registration's verification email with it.
        $outboxIds = $this->processedOutboxIds();
        $this->assertCount(1, $outboxIds);
        $this->assertSame(['purpose' => 'auth.recovery', 'status' => 'sent'], $this->outboxRow($outboxIds[0]));
        $registered = $this->registrationOutcome($registration['email']);
        $this->assertNotNull($registered);
        $this->assertSame(['purpose' => 'registration.verify', 'status' => 'sent'], $this->outboxRow((string) $registered['outbox_id']));
        // Symmetric outcomes: the unknown identifier got a decoy, delivered (suppressed) in the
        // same pass; the registration's second message (a decoy: a new passport number has no
        // holder) waits for its 5–30 minutes.
        $cleanup = IntegrationCleanup::fromConfig(self::$pdo);
        $decoys = $cleanup->outboxIdsNamedBy('auth.recovery_processed', $since, [], [$cleanup->identifierDigest($unknownIdentifier)]);
        $this->assertCount(1, $decoys);
        $this->assertSame(['purpose' => 'decoy', 'status' => 'suppressed'], $this->outboxRow($decoys[0]));
        $this->assertSame(['purpose' => 'decoy', 'status' => 'queued'], $this->outboxRow((string) $registered['decoy_outbox_id']));
    }

    /**
     * public/index.php's PHP-FPM branch (fastcgi_finish_request() defined by a test shim): the
     * process that answered runs the request's action right after the response — no worker.
     */
    public function testOnPhpFpmTheSameProcessRunsTheActionAfterTheResponse(): void
    {
        $server = new HttpServer(fpmShim: true);
        $server->start();
        try {
            // The other test already sent this account a link: step past the one-email-per-account
            // coalescing window so this request queues an email again.
            self::$pdo->prepare('UPDATE password_resets SET created_at = NOW() - INTERVAL 6 MINUTE WHERE user_id = ?')
                ->execute([self::$knownId]);
            $since = $this->dbNow();
            $before = $this->processedSuccesses();

            $response = $this->recover(self::$known, $server);

            $this->assertSame(303, $response['status']);
            $this->assertArrayHasKey('content-length', $response['headers']);
            $deadline = microtime(true) + 5;
            while ($this->recoveryActions([self::$known], $since) !== [self::$known => 'done'] && microtime(true) < $deadline) {
                usleep(100_000);
            }
            $this->assertSame([self::$known => 'done'], $this->recoveryActions([self::$known], $since));
            $this->assertSame($before + 1, $this->processedSuccesses());
            // ...then delivers the email that action queued, in the same process.
            $outboxId = $this->processedOutboxIds()[$before];
            $this->assertSame(['purpose' => 'auth.recovery', 'status' => 'sent'], $this->outboxRowOnceHandled($outboxId, $deadline));
        } finally {
            $server->stop();
        }
    }

    /**
     * On PHP-FPM a registration — queued as a deferred action by the request — is completed by
     * the process that answered, right after the response, and its verification email delivered
     * there too (Mailer::queuedIds()): no worker needed for it to leave promptly. Its second
     * message is not due yet and is left to the worker.
     */
    public function testOnPhpFpmTheRegistrationIsCompletedAndItsEmailDeliveredAfterTheResponse(): void
    {
        $server = new HttpServer(fpmShim: true);
        $server->start();
        try {
            $registration = $this->register($server);

            $this->assertSame(303, $registration['status']);
            $deadline = microtime(true) + 5;
            while ($this->registrationOutcome($registration['email']) === null && microtime(true) < $deadline) {
                usleep(100_000);
            }
            $registered = $this->registrationOutcome($registration['email']);
            $this->assertNotNull($registered, 'the registration was completed after the response');
            $this->assertSame(
                ['purpose' => 'registration.verify', 'status' => 'sent'],
                $this->outboxRowOnceHandled((string) $registered['outbox_id'], $deadline),
            );
            $this->assertSame(['purpose' => 'decoy', 'status' => 'queued'], $this->outboxRow((string) $registered['decoy_outbox_id']));
        } finally {
            $server->stop();
        }
    }
}
