<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\ArraySessionStore;
use App\Core\Bootstrap;
use App\Core\Container;
use App\Core\Database;
use App\Core\Kernel;
use App\Core\Request;
use App\Core\Router;
use App\Core\Session;
use App\Services\DeferredActions;
use App\Services\Mail\DeliveryLauncher;
use App\Services\Mail\MailTransport;
use App\Services\Mail\OutboxDispatcher;
use App\Services\Mailer;
use PHPUnit\Framework\TestCase;

/**
 * Base class for feature tests: drives the real kernel in-process.
 *
 * - Every test runs inside one database transaction that is rolled back in tearDown, so
 *   tests never see each other's data. Application transactions nest as SAVEPOINTs.
 * - Each simulated HTTP request gets a fresh container (as a real PHP request would) that
 *   shares the test's Database connection and the session cookie.
 * - post()/put()/delete() send a valid CSRF token unless you pass withCsrf: false.
 * - After each request, as PHP-FPM would (public/index.php): the deferred actions it enqueued
 *   run (a registration, a recovery or resend request), then the mail the request's process
 *   queued — Mailer::queuedIds(): what the request queued itself and what its actions queued —
 *   is delivered, in the request's container. $lastRequestSends holds what was sent INSIDE the
 *   request (the kernel only), $lastQueuedMail what the request itself queued (nothing, for the
 *   public forms), $lastDeferredMail what its deferred actions queued. A message queued with a
 *   delay (a registration's second message, due 5–30 minutes later) is not due, so it is not
 *   delivered here: deliverDelayedMail() makes it due and delivers it. Decoys are delivered
 *   (suppressed) like any message but never appear in Mailer::sent(). Jobs that deliver mail
 *   "one child process per message" run each child in-process here (InProcessDeliveryLauncher):
 *   the isolation between deliveries is tested with real processes in
 *   tests/Integration/IsolatedMailDeliveryTest.
 * - Deferred actions run with a processing slot of 0 (DeferredActions::fromContainer($c, 0)),
 *   so tests stay fast; the worker, cron and PHP-FPM use config 'deferred_actions.slot_ms'.
 *
 *   $admin = $this->factory->user('platform_admin');
 *   $this->actingAs($admin)->get('/admin')->assertOk();
 */
abstract class FeatureTestCase extends TestCase
{
    protected const BASE_PATH = __DIR__ . '/../..';

    protected Database $db;
    protected Factory $factory;
    protected string $sessionId;
    protected string $ip = '203.0.113.10';
    /** The User-Agent header every request sends (raw bytes, so a test can send a hostile one). */
    protected string $userAgent = 'PHPUnit';

    /**
     * DB time when this test's transaction began. Audit helpers only count entries created
     * since then: audit_logs is append-only, so rows committed by earlier runs (integration
     * tests, other processes) can never be cleaned up.
     */
    protected string $testStartedAt;

    /** Container of the most recent request (inspect services after a call). */
    protected ?Container $lastContainer = null;

    /** Seconds the kernel took for the most recent request (the response only, never the deferred work). */
    protected float $lastRequestSeconds = 0.0;

    /** @var list<string> deferred_actions ids the most recent request enqueued (DeferredActions) */
    protected array $lastDeferredActions = [];

    /**
     * Messages Mailer::send() handled INSIDE the most recent request (the kernel only, before
     * anything ran after the response): mail sent synchronously by the request itself.
     *
     * @var list<array{to: string, subject: string, body: string, html: string|null, channel: string, status: string, sent_at: string}>
     */
    protected array $lastRequestSends = [];

    /** @var list<string> mail_outbox ids the most recent request itself queued (inside the kernel, before its actions ran) */
    protected array $lastQueuedMail = [];

    /**
     * @var list<string> mail_outbox ids the most recent request's deferred actions queued after
     *      the response, in queue order (empty when $processDeferredActions is off)
     */
    protected array $lastDeferredMail = [];

    /**
     * After each request, run the deferred actions it enqueued and then deliver the mail the
     * request's process queued (Mailer::queuedIds()), as PHP-FPM (public/index.php) would; the
     * worker does the same a moment later. Turn off to inspect the queue (as on Apache mod_php,
     * where nothing runs after the response).
     */
    protected bool $processDeferredActions = true;

    /** Mail transport for every simulated request (default: the config's ArrayTransport). */
    protected ?MailTransport $mailTransport = null;

    /** @var list<callable(Router): void> */
    private array $extraRoutes = [];

    /** @var list<callable(Container): void> */
    private array $containerHooks = [];

    /** @var array<string, string> extra request headers (withHeaders), as $_SERVER keys */
    private array $extraHeaders = [];

    protected function setUp(): void
    {
        parent::setUp();
        $container = Bootstrap::createContainer(self::BASE_PATH, new ArraySessionStore());
        $this->db = $container->get(Database::class);
        // REPEATABLE READ: rows other connections commit during the test stay invisible.
        $this->db->pdo()->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->db->pdo()->beginTransaction();
        $this->testStartedAt = (string) $this->db->fetchValue('SELECT NOW(6)');
        $this->factory = new Factory($container, $this->db);
        $this->sessionId = bin2hex(random_bytes(16));
        ArraySessionStore::seed($this->sessionId);
    }

    protected function tearDown(): void
    {
        if ($this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
        parent::tearDown();
    }

    /**
     * A container wired like a real request: fresh singletons, shared DB and session cookie.
     */
    protected function container(): Container
    {
        $container = Bootstrap::createContainer(self::BASE_PATH, new ArraySessionStore($this->sessionId));
        $container->instance(Database::class, $this->db);
        // Jobs deliver queued mail one child process per message; a child could not see this
        // test's uncommitted rows, so here each "child" runs in-process (InProcessDeliveryLauncher).
        $container->set(DeliveryLauncher::class, static fn (Container $c): DeliveryLauncher => new InProcessDeliveryLauncher($c));
        // No minimum processing slot per deferred action in tests (DeferredActions docblock).
        $container->set(DeferredActions::class, static fn (Container $c): DeferredActions => DeferredActions::fromContainer($c, 0));
        if ($this->mailTransport !== null) {
            $container->instance(MailTransport::class, $this->mailTransport);
        }
        if ($this->extraRoutes !== []) {
            $router = $container->get(Router::class);
            foreach ($this->extraRoutes as $register) {
                $register($router);
            }
        }
        foreach ($this->containerHooks as $hook) {
            $hook($container);
        }

        return $container;
    }

    /**
     * Send these headers with every following request (e.g. ['Accept' => 'application/json'] for the JSON
     * endpoints); an empty array stops sending them.
     *
     * @param array<string, string> $headers
     */
    public function withHeaders(array $headers): static
    {
        $this->extraHeaders = [];
        foreach ($headers as $name => $value) {
            $this->extraHeaders['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this;
    }

    /**
     * Customise every container this test builds from now on (each simulated request's, and container()'s),
     * e.g. tests/Support/ChainFake.php installs its chain clients and the chain configuration here.
     *
     * @param callable(Container): void $hook
     */
    public function onEachContainer(callable $hook): void
    {
        $this->containerHooks[] = $hook;
    }

    /**
     * Register extra routes for this test only (e.g. to exercise middleware in isolation).
     *
     * @param callable(Router): void $register
     */
    protected function withRoutes(callable $register): void
    {
        $this->extraRoutes[] = $register;
    }

    /**
     * Log a user in by id (as the login flow would: new session ID, current session_version).
     */
    public function actingAs(string $userId): static
    {
        $container = $this->container();
        $session = $container->get(Session::class);
        $session->start();
        $version = (int) $this->db->fetchValue('SELECT session_version FROM users WHERE id = ?', [$userId]);
        $session->login($userId, $version);
        $this->sessionId = $session->id();

        return $this;
    }

    /**
     * Drop the session cookie (become a guest).
     */
    public function asGuest(): static
    {
        $this->sessionId = bin2hex(random_bytes(16));
        ArraySessionStore::seed($this->sessionId);

        return $this;
    }

    /**
     * The session's CSRF token, created if missing (read directly so flash data is not aged).
     */
    public function csrfToken(): string
    {
        ArraySessionStore::seed($this->sessionId);
        $token = ArraySessionStore::read($this->sessionId, '_csrf_token');
        if (!is_string($token)) {
            $token = bin2hex(random_bytes(32));
            ArraySessionStore::write($this->sessionId, '_csrf_token', $token);
        }

        return $token;
    }

    /**
     * @param array<string, mixed> $query
     */
    public function get(string $path, array $query = []): TestResponse
    {
        return $this->send('GET', $path, $query, []);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function post(string $path, array $data = [], bool $withCsrf = true): TestResponse
    {
        return $this->send('POST', $path, [], $data, $withCsrf);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function put(string $path, array $data = [], bool $withCsrf = true): TestResponse
    {
        return $this->send('POST', $path, [], $data + ['_method' => 'PUT'], $withCsrf);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function delete(string $path, array $data = [], bool $withCsrf = true): TestResponse
    {
        return $this->send('POST', $path, [], $data + ['_method' => 'DELETE'], $withCsrf);
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     * @param array<string, mixed> $files
     */
    public function send(string $method, string $path, array $query = [], array $body = [], bool $withCsrf = true, array $files = []): TestResponse
    {
        if ($withCsrf && $method !== 'GET' && !array_key_exists('_token', $body)) {
            $body['_token'] = $this->csrfToken();
        }
        $container = $this->container();
        $request = new Request(
            $method,
            $path,
            $query,
            $body,
            ['REMOTE_ADDR' => $this->ip, 'HTTP_USER_AGENT' => $this->userAgent] + $this->extraHeaders,
            [],
            $files,
        );
        $started = hrtime(true);
        $response = (new Kernel($container))->handle($request);
        $this->lastRequestSeconds = (hrtime(true) - $started) / 1e9;
        $this->sessionId = $container->get(Session::class)->id();
        $this->lastContainer = $container;

        // What the request did by itself, before anything runs after the response. Mailer is
        // autowired, so has() is true only when the request used it.
        $mailer = $container->has(Mailer::class) ? $container->get(Mailer::class) : null;
        $this->lastRequestSends = $mailer?->sent() ?? [];
        $this->lastQueuedMail = $mailer?->queuedIds() ?? [];

        // Like PHP-FPM after fastcgi_finish_request() (or the worker a moment later): the actions
        // the request deferred run after the response — their time is NOT part of
        // lastRequestSeconds — in the request's container. Then the mail this request's process
        // queued (its own, then its actions') is delivered there, in queue order, exactly as
        // public/index.php does, so it appears in Mailer::sent().
        $this->lastDeferredActions = $container->has(DeferredActions::class) ? $container->get(DeferredActions::class)->enqueuedIds() : [];
        $this->lastDeferredMail = [];
        if ($this->processDeferredActions) {
            if ($this->lastDeferredActions !== []) {
                $container->get(DeferredActions::class)->process($this->lastDeferredActions);
            }
            $queued = $container->has(Mailer::class) ? $container->get(Mailer::class)->queuedIds() : [];
            $this->lastDeferredMail = array_values(array_diff($queued, $this->lastQueuedMail));
            if ($queued !== []) {
                $container->get(OutboxDispatcher::class)->dispatch($queued);
            }
        }

        return new TestResponse($response, $this);
    }

    /**
     * Deliver queued mail that is not due yet — a registration's second message (holder alert
     * or decoy, due 5–30 minutes later) — as the worker would once its time has come: make the
     * given rows (default: every queued row this test created) due now and deliver them
     * in-process. Returns the delivery counts (decoys are in none).
     *
     * @param list<string>|null $ids mail_outbox ids
     * @return array{sent: int, suppressed: int, retrying: int, failed: int}
     */
    protected function deliverDelayedMail(?array $ids = null): array
    {
        $ids ??= array_map('strval', array_column($this->db->fetchAll(
            "SELECT id FROM mail_outbox WHERE status = 'queued' AND created_at >= ? ORDER BY created_at, id",
            [substr($this->testStartedAt, 0, 19)],
        ), 'id'));
        if ($ids === []) {
            return ['sent' => 0, 'suppressed' => 0, 'retrying' => 0, 'failed' => 0];
        }
        $this->db->run(
            sprintf("UPDATE mail_outbox SET available_at = NOW() WHERE status = 'queued' AND id IN (%s)", Database::placeholders($ids)),
            $ids,
        );
        $container = $this->container();
        $this->lastContainer = $container;

        return $container->get(OutboxDispatcher::class)->dispatch($ids);
    }

    /**
     * Assert an audit entry was written by this test for an action (optionally with outcome/subject).
     */
    protected function assertAudited(string $action, ?string $outcome = null, ?string $subjectId = null): void
    {
        $sql = 'SELECT COUNT(*) FROM audit_logs WHERE action = ? AND created_at >= ?';
        $params = [$action, $this->testStartedAt];
        if ($outcome !== null) {
            $sql .= ' AND outcome = ?';
            $params[] = $outcome;
        }
        if ($subjectId !== null) {
            $sql .= ' AND subject_id = ?';
            $params[] = $subjectId;
        }
        $this->assertGreaterThan(0, (int) $this->db->fetchValue($sql, $params), "Expected an audit entry for {$action}");
    }

    /**
     * Number of audit entries for an action written by this test.
     */
    protected function auditCount(string $action): int
    {
        return (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM audit_logs WHERE action = ? AND created_at >= ?',
            [$action, $this->testStartedAt],
        );
    }

    /**
     * Audit entries for an action written by this test, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    protected function auditEntries(string $action): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM audit_logs WHERE action = ? AND created_at >= ? ORDER BY created_at, id',
            [$action, $this->testStartedAt],
        );
    }
}
