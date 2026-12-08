<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Hasher;
use App\Core\Password;
use App\Core\Uuid;
use App\Database\MigrationRunner;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * One lock order for password recovery (FR1; RecoveryService): the account row first, then its
 * password_resets rows. A recovery request being processed (RecoveryService::completeRequest)
 * locks the account and then closes the account's open links; setting a new password
 * (resetPassword) used to lock the link first — FOR UPDATE on the link joined with its account
 * — and then wait for the account: each held what the other needed, and InnoDB killed one of
 * them with a deadlock error.
 *
 * Real locks need real connections. This test plays the recovery handler on its own
 * connection: it locks the account row, starts a process that sets a new password with the
 * link (the application's own RecoveryService), waits until that process is blocked on a lock
 * (information_schema.PROCESSLIST), then closes the account's links — the handler's next step —
 * and commits. With one lock order the process has taken no link lock while it waits for the
 * account, so the close goes through at once, and the process then finds the link closed and
 * answers "invalid link": no deadlock on either side. The rows it commits (an account, a link,
 * its rate-limit counter) are deleted at the end; its audit entries stay (append-only).
 */
final class RecoveryLockOrderTest extends TestCase
{
    /** Client IP of the password reset (its failure counter is removed again afterwards). */
    private const IP = '192.0.2.77';

    private static PDO $pdo;
    private static string $root;

    /** @var array<string, mixed> */
    private static array $config;

    private ?string $userId = null;

    public static function setUpBeforeClass(): void
    {
        self::$root = (string) realpath(__DIR__ . '/../..');
        self::$config = require self::$root . '/config/config.php';
        self::$pdo = MigrationRunner::connect(self::$config['database']);
    }

    protected function tearDown(): void
    {
        if ($this->userId !== null) {
            self::$pdo->prepare('DELETE FROM password_resets WHERE user_id = ?')->execute([$this->userId]);
            self::$pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$this->userId]);
        }
        self::$pdo->prepare('DELETE FROM login_attempts WHERE ip_address = ?')->execute([self::IP]);
        parent::tearDown();
    }

    /**
     * Connections other than this test's that are waiting in a locking read.
     */
    private function blockedInALockingRead(PDO $holder): int
    {
        $stmt = self::$pdo->prepare(
            "SELECT COUNT(*) FROM information_schema.PROCESSLIST
              WHERE ID NOT IN (CONNECTION_ID(), ?) AND DB = DATABASE() AND INFO LIKE '%FOR UPDATE%'"
        );
        $stmt->execute([(int) $holder->query('SELECT CONNECTION_ID()')->fetchColumn()]);

        return (int) $stmt->fetchColumn();
    }

    public function testSettingANewPasswordWhileTheHandlerHoldsTheAccountDoesNotDeadlock(): void
    {
        $hasher = new Hasher((string) self::$config['app']['hash_pepper']);
        $this->userId = Uuid::v4();
        $token = Hasher::randomToken();
        self::$pdo->prepare(
            "INSERT INTO users (id, identifier, display_name, password_hash, role, status) VALUES (?, ?, 'Lock Order', ?, 'tenant', 'active')"
        )->execute([$this->userId, 'lock-order-' . bin2hex(random_bytes(4)) . '@probe.home.arpa', Password::hash('Lock-Order-2026')]);
        self::$pdo->prepare(
            'INSERT INTO password_resets (id, user_id, token_hash, expires_at) VALUES (?, ?, ?, NOW() + INTERVAL 1 HOUR)'
        )->execute([Uuid::v4(), $this->userId, $hasher->lookup($token, Hasher::KIND_TOKEN)]);

        // The handler's first step: the account row, locked.
        $handler = MigrationRunner::connect(self::$config['database']);
        $handler->beginTransaction();
        $handler->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE')->execute([$this->userId]);

        $code = 'require "vendor/autoload.php";'
            . '$c = App\Core\Bootstrap::createContainer(getcwd());'
            . '$c->get(App\Core\RequestContext::class)->setCli("lock-order");'
            . '$recovery = $c->get(App\Services\RecoveryService::class);'
            . 'try { $recovery->resetPassword(getenv("LOCK_TOKEN"), "Lock-Order-New-2026", getenv("LOCK_IP")); echo "reset"; }'
            . ' catch (App\Core\ValidationException $e) { echo "invalid"; }'
            . ' catch (PDOException $e) { echo "pdo:" . $e->getCode(); }';
        $process = proc_open(
            [PHP_BINARY, '-r', $code],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            self::$root,
            array_merge(getenv(), ['APP_ENV' => 'testing', 'LOCK_TOKEN' => $token, 'LOCK_IP' => self::IP]),
        );
        $this->assertIsResource($process);
        fclose($pipes[0]);

        $deadline = microtime(true) + 10;
        while ($this->blockedInALockingRead($handler) < 1 && microtime(true) < $deadline) {
            usleep(20_000);
        }
        $blocked = $this->blockedInALockingRead($handler);

        // The handler's next step: close the account's open links (createLink/closeOutstanding).
        $handlerError = null;
        try {
            $handler->prepare('UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL')->execute([$this->userId]);
            $handler->commit();
        } catch (\PDOException $e) {
            $handlerError = (string) $e->getCode() . ' ' . $e->getMessage();
            if ($handler->inTransaction()) {
                $handler->rollBack();
            }
        }
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $this->assertSame(1, $blocked, 'the password reset waited for the account row (a user that can see other connections is needed)');
        $this->assertNull($handlerError, 'the handler closed the links without a deadlock');
        $this->assertSame('invalid', trim($output), 'the reset then found its link closed (and no deadlock on its side either)');
        $stmt = self::$pdo->prepare('SELECT password_hash FROM users WHERE id = ?');
        $stmt->execute([$this->userId]);
        $this->assertTrue(Password::verify('Lock-Order-2026', (string) $stmt->fetchColumn()), 'the password did not change');
    }
}
