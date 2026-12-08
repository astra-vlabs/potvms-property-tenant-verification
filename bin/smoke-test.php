<?php

declare(strict_types=1);

/*
 * Smoke test (POTVMS.md §11.1, TC23–TC25 renumbered in Appendix B.4):
 *   1. the application responds (GET /health through the real kernel)
 *   2. the database is reachable
 *   3. every migration is applied and none has been edited
 *   4. the encryption key and hash pepper are loaded and work
 *
 *   php bin/smoke-test.php        exit 0 = pass, 1 = fail
 */

use App\Core\ArraySessionStore;
use App\Core\Bootstrap;
use App\Core\Config;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Hasher;
use App\Core\Kernel;
use App\Core\Request;
use App\Database\MigrationRunner;

$basePath = dirname(__DIR__);
require $basePath . '/vendor/autoload.php';

$checks = [];
$check = static function (string $name, callable $fn) use (&$checks): void {
    try {
        $detail = $fn();
        $checks[] = [true, $name, is_string($detail) ? $detail : ''];
    } catch (Throwable $e) {
        $checks[] = [false, $name, $e->getMessage()];
    }
};

$container = Bootstrap::createContainer($basePath, new ArraySessionStore());

$check('Application responds', static function () use ($container): string {
    $response = (new Kernel($container))->handle(new Request('GET', '/health', server: ['REMOTE_ADDR' => '127.0.0.1']));
    if ($response->status() !== 200) {
        throw new RuntimeException('GET /health returned ' . $response->status() . ': ' . $response->body());
    }

    return 'GET /health 200';
});

$check('Database reachable', static function () use ($container): string {
    $db = $container->get(Database::class);

    return 'server ' . (string) $db->fetchValue('SELECT VERSION()') . ', schema ' . (string) $db->fetchValue('SELECT DATABASE()');
});

$check('All migrations applied', static function () use ($container, $basePath): string {
    $runner = new MigrationRunner($container->get(Database::class)->pdo(), $basePath . '/database/migrations');
    $pending = $runner->pending();
    if ($pending !== []) {
        throw new RuntimeException('pending or edited: ' . implode(', ', $pending));
    }

    return count($runner->status()) . ' applied';
});

$check('Encryption key loaded', static function () use ($container): string {
    $crypto = $container->get(Crypto::class);
    $probe = bin2hex(random_bytes(8));
    if ($crypto->decrypt($crypto->encrypt($probe)) !== $probe) {
        throw new RuntimeException('round-trip mismatch');
    }
    $container->get(Hasher::class)->lookup('probe', Hasher::KIND_GENERIC);

    return 'AES-256-GCM round-trip ok, HMAC pepper ok';
});

$check('Production safety', static function () use ($container): string {
    $config = $container->get(Config::class);
    if ($config->get('app.env') === 'production') {
        if ($config->get('app.debug')) {
            throw new RuntimeException('APP_DEBUG must be false in production');
        }
        if (!$config->get('session.secure_cookie')) {
            throw new RuntimeException('SESSION_SECURE_COOKIE must be true in production');
        }
    }

    return 'env ' . (string) $config->get('app.env');
});

$failed = 0;
foreach ($checks as [$ok, $name, $detail]) {
    printf("[%s] %-26s %s\n", $ok ? 'PASS' : 'FAIL', $name, $detail);
    $failed += $ok ? 0 : 1;
}
echo $failed === 0 ? "Smoke test passed.\n" : "Smoke test FAILED ({$failed}).\n";
exit($failed === 0 ? 0 : 1);
