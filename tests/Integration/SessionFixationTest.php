<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Password;
use App\Core\Uuid;
use App\Database\MigrationRunner;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\HttpServer;
use Tests\Support\IntegrationCleanup;

/**
 * TC28 — Session fixation: the session ID changes on login and the old ID is invalid.
 * Also checks the session cookie flags over real HTTP. The account it commits is deleted again
 * afterwards (its audit entries stay: append-only).
 */
final class SessionFixationTest extends TestCase
{
    private static HttpServer $server;
    private static string $identifier;
    private static PDO $pdo;
    private static string $userId;
    private const PASSWORD = 'Fixation-Test-2026';

    public static function setUpBeforeClass(): void
    {
        // Committed data: the server process has its own DB connection.
        $config = require __DIR__ . '/../../config/config.php';
        $pdo = self::$pdo = MigrationRunner::connect($config['database']);
        self::$identifier = 'fixation-' . bin2hex(random_bytes(4)) . '@test.local';
        self::$userId = Uuid::v4();
        $stmt = $pdo->prepare(
            "INSERT INTO users (id, identifier, display_name, password_hash, role, status)
             VALUES (?, ?, 'Fixation Test', ?, 'tenant', 'active')"
        );
        $stmt->execute([self::$userId, self::$identifier, Password::hash(self::PASSWORD)]);

        self::$server = new HttpServer();
        self::$server->start();
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop();
        IntegrationCleanup::fromConfig(self::$pdo)->deleteAccounts([self::$userId]);
    }

    public function testSessionIdChangesOnLoginAndOldIdIsDead(): void
    {
        $login = self::$server->request('GET', '/login');
        $this->assertSame(200, $login['status']);
        $anonymousId = $login['cookies']['POTVMSSESSID'] ?? null;
        $this->assertNotNull($anonymousId, 'Login page should start a session.');
        $this->assertMatchesRegularExpression('/name="_token" value="([a-f0-9]{64})"/', $login['body']);
        preg_match('/name="_token" value="([a-f0-9]{64})"/', $login['body'], $m);

        $post = self::$server->request('POST', '/login', [
            '_token' => $m[1],
            'identifier' => self::$identifier,
            'password' => self::PASSWORD,
            'role' => 'tenant',
        ], ['POTVMSSESSID' => $anonymousId]);
        $this->assertSame(303, $post['status'], $post['body']);
        $authenticatedId = $post['cookies']['POTVMSSESSID'] ?? null;
        $this->assertNotNull($authenticatedId, 'Login must issue a new session cookie.');
        $this->assertNotSame($anonymousId, $authenticatedId);

        // The pre-login ID is not authenticated.
        $old = self::$server->request('GET', '/dashboard', [], ['POTVMSSESSID' => $anonymousId]);
        $this->assertSame(303, $old['status']);
        $this->assertStringEndsWith('/login', $old['headers']['location'][0] ?? '');

        // The new ID is.
        $new = self::$server->request('GET', '/dashboard', [], ['POTVMSSESSID' => $authenticatedId]);
        $this->assertSame(303, $new['status']);
        $this->assertStringEndsWith('/tenant', $new['headers']['location'][0] ?? '');
    }

    public function testAttackerChosenSessionIdIsNotAdopted(): void
    {
        $chosen = str_repeat('a', 48);
        $response = self::$server->request('GET', '/login', [], ['POTVMSSESSID' => $chosen]);
        $issued = $response['cookies']['POTVMSSESSID'] ?? null;
        $this->assertNotNull($issued);
        $this->assertNotSame($chosen, $issued, 'Strict mode must refuse uninitialised session IDs.');
    }

    public function testSessionCookieIsHttpOnlyAndSameSite(): void
    {
        $response = self::$server->request('GET', '/login');
        $cookie = implode("\n", $response['headers']['set-cookie'] ?? []);
        $this->assertStringContainsStringIgnoringCase('HttpOnly', $cookie);
        $this->assertStringContainsStringIgnoringCase('SameSite=Lax', $cookie);
    }
}
