<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\HttpServer;

/**
 * TC27 — Direct access to a file under app/ or config/ (or any path outside public/)
 * returns 404/403, never source code or content.
 */
final class DeploymentBoundaryTest extends TestCase
{
    private static HttpServer $server;

    public static function setUpBeforeClass(): void
    {
        self::$server = new HttpServer();
        self::$server->start();
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function protectedPaths(): array
    {
        return [
            'app source' => ['/app/Core/Router.php'],
            'config secrets' => ['/config/env.php'],
            'config file' => ['/config/config.php'],
            'migration' => ['/database/migrations/001_create_institutions_and_users.sql'],
            'vendor' => ['/vendor/autoload.php'],
            'composer manifest' => ['/composer.json'],
            'storage log' => ['/storage/logs/test-server.log'],
            'traversal' => ['/../config/env.php'],
            'encoded traversal' => ['/%2e%2e/config/env.php'],
            'front controller by name' => ['/index.php/../config/env.php'],
        ];
    }

    #[DataProvider('protectedPaths')]
    public function testFilesOutsidePublicAreNeverServed(string $path): void
    {
        $response = self::$server->request('GET', $path);
        $this->assertContains($response['status'], [400, 403, 404], "{$path} returned {$response['status']}");
        $this->assertStringNotContainsString('<?php', $response['body']);
        $this->assertStringNotContainsString('APP_KEY', $response['body']);
        $this->assertStringNotContainsString('HASH_PEPPER', $response['body']);
        $this->assertStringNotContainsString('CREATE TABLE', $response['body']);
    }

    public function testPublicAssetsAreServed(): void
    {
        $response = self::$server->request('GET', '/assets/css/app.css');
        $this->assertSame(200, $response['status']);
    }

    public function testApplicationRespondsThroughFrontController(): void
    {
        $response = self::$server->request('GET', '/health');
        $this->assertSame(200, $response['status'], $response['body']);
    }
}
