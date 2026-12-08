<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Database\MigrationRunner;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * bin/worker.php in loop mode must not leak database connections (§8.5 scheduled jobs; the
 * worker is required on XAMPP/mod_php, docs/operations.md). Each pass builds a fresh container;
 * the deferred-action handlers once captured that container in closures the container itself
 * held (Container → DeferredActions → handler closures → Container), a reference cycle that
 * kept every pass's container — and its open PDO connection — alive until the process ended:
 * after about 150 passes (some 12 minutes at --interval=5) MariaDB's max_connections (151)
 * was used up and every page of the site answered 500.
 *
 * This runs the real worker for PASSES back-to-back passes (--interval=0 --max-passes=N) and
 * watches information_schema.PROCESSLIST from outside while it runs: the connections that
 * appear for the test database's user and schema after the worker started (the ids present
 * before are this process's and other clients', and are ignored). With the leak their number
 * grows with every pass; fixed, the worker holds at most one at a time (a pass's own, closed at
 * the end of the pass), plus a delivery child's if mail happens to be due. The test commits
 * nothing.
 */
final class WorkerLoopConnectionsTest extends TestCase
{
    private const PASSES = 20;

    private static PDO $pdo;
    private static string $root;

    /** @var array{name: string, user: string} */
    private static array $database;

    public static function setUpBeforeClass(): void
    {
        self::$root = (string) realpath(__DIR__ . '/../..');
        $config = require self::$root . '/config/config.php';
        self::$database = ['name' => (string) $config['database']['name'], 'user' => (string) $config['database']['user']];
        self::$pdo = MigrationRunner::connect($config['database']);
    }

    /**
     * Ids of the open connections of the test database's user to the test database.
     *
     * @return list<int>
     */
    private function connectionIds(): array
    {
        $stmt = self::$pdo->prepare('SELECT ID FROM information_schema.PROCESSLIST WHERE USER = ? AND DB = ?');
        $stmt->execute([self::$database['user'], self::$database['name']]);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testTheWorkerLoopHoldsNoMoreConnectionsAfterManyPassesThanAfterOne(): void
    {
        $own = (int) self::$pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
        $before = $this->connectionIds();
        $this->assertContains($own, $before, 'PROCESSLIST lists this connection (the user can see its own connections)');

        // Output to a file: pipes cannot be read without blocking on Windows, and this loop must
        // keep looking at PROCESSLIST while the worker runs.
        $log = (string) tempnam(sys_get_temp_dir(), 'potvms-worker-');
        $process = proc_open(
            [PHP_BINARY, self::$root . '/bin/worker.php', '--interval=0', '--max-passes=' . self::PASSES],
            [0 => ['pipe', 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']],
            $pipes,
            self::$root,
            array_merge(getenv(), ['APP_ENV' => 'testing']),
        );
        $this->assertIsResource($process);
        fclose($pipes[0]);

        $mostAtOnce = 0;
        $seen = [];
        $deadline = microtime(true) + 120;
        do {
            $status = proc_get_status($process);
            $worker = array_diff($this->connectionIds(), $before);
            $mostAtOnce = max($mostAtOnce, count($worker));
            foreach ($worker as $id) {
                $seen[$id] = true;
            }
            if ($status['running']) {
                usleep(2_000);
            }
        } while ($status['running'] && microtime(true) < $deadline);
        if ($status['running']) {
            proc_terminate($process);
        }
        proc_close($process);
        $output = (string) file_get_contents($log);
        @unlink($log);

        $this->assertFalse($status['running'], 'the worker stopped by itself after --max-passes');
        $this->assertSame(0, (int) $status['exitcode'], $output);
        $this->assertStringContainsString('worker stopped after ' . self::PASSES . ' passes', $output);
        $this->assertNotSame([], $seen, 'the worker connected to the test database while it ran');
        $timing = sprintf('%d connection ids seen over %d passes, at most %d open at once', count($seen), self::PASSES, $mostAtOnce);
        // One pass's own connection, plus at most a delivery child's or two if mail was due.
        $this->assertLessThanOrEqual(3, $mostAtOnce, $timing);
        // Nothing left behind once it has exited (the server drops a closed connection promptly).
        $left = array_diff($this->connectionIds(), $before);
        for ($wait = 0; $left !== [] && $wait < 20; $wait++) {
            usleep(100_000);
            $left = array_diff($this->connectionIds(), $before);
        }
        $this->assertSame([], array_values($left), 'no connection outlives the worker');
    }
}
