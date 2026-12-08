<?php

declare(strict_types=1);

namespace Tests\Support\ChainE2E;

use App\Database\MigrationRunner;
use PDO;
use RuntimeException;
use Tests\Support\HttpServer;

/**
 * A private, disposable copy of the whole chain stack for tests/Integration/Chain/ChainEndToEndTest.php
 * (docs/CHAIN-E2E.md), so the end-to-end run never touches the developer's database, chain or files:
 *
 *   - a scratch database <DB_TEST_NAME>_chain, created, migrated and seeded with the demo data, DROPPED at the end
 *     (integration tests delete what they commit);
 *   - the development chain (bridge/scripts/dev-chain.js: Ganache -d, chain 1337, accounts locked, behind the guard)
 *     on a random port, persisted in a scratch directory so the outage step can restart the SAME chain;
 *   - the six contracts deployed to a scratch deployment.json, and the demo register seeded on chain (the same
 *     plan, execute and apply as `php bin/chain-demo.php seed`);
 *   - the bridge and a following indexer on that chain and database, with their settings in the process
 *     environment (bridge/.env and indexer/.env are read but every chain and database value is overridden);
 *   - the app under `php -S` (HttpServer) with APP_ENV=testing, the chain layer on (CHAIN_ENABLED) and a
 *     configuration overlay (POTVMS_ENV_FILE) carrying the chain settings.
 *
 * Every child process gets the same environment (Target::$env). Nothing is put into this PHPUnit process's own
 * environment, so the other tests keep running with the chain layer off.
 */
final class Sandbox
{
    private string $dir;
    private string $database;
    private int $rpcPort;
    private int $bridgePort;
    private string $deploymentPath;
    private ?HttpServer $server = null;
    private ?PDO $pdo = null;

    /** @var array<string, string> */
    private array $env = [];

    /** @var array<string, resource> running background processes by name */
    private array $processes = [];

    /** @var list<string> */
    private array $log = [];

    private function __construct(private readonly string $basePath)
    {
        $this->dir = str_replace('\\', '/', sys_get_temp_dir()) . '/potvms-chain-e2e-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700, true);
    }

    /**
     * Why the sandbox cannot run here (a reason to skip), or null when it can.
     */
    public static function unavailable(string $basePath): ?string
    {
        if (getenv('CHAIN_E2E') === '0') {
            return 'CHAIN_E2E=0: the end-to-end chain run is switched off.';
        }
        $needed = [
            'bridge/node_modules/ganache/package.json' => 'npm ci in bridge/ (Ganache 7.9.2)',
            'bridge/node_modules/ethers/package.json' => 'npm ci in bridge/',
            'contracts/node_modules/hardhat/package.json' => 'npm ci in contracts/',
            'contracts/artifacts/contracts/POTVMSRegistry.sol/POTVMSRegistry.json' => 'npx hardhat compile in contracts/',
            'indexer/node_modules/mysql2/package.json' => 'npm ci in indexer/',
        ];
        foreach ($needed as $file => $hint) {
            if (!is_file($basePath . '/' . $file)) {
                return "No real chain available: {$file} is missing ({$hint}).";
            }
        }
        exec('node --version 2>&1', $out, $code);
        if ($code !== 0) {
            return 'No real chain available: node is not on the PATH.';
        }

        return null;
    }

    /**
     * Builds and starts everything (a couple of minutes: most of it is seeding the demo register on chain).
     */
    public static function start(string $basePath): self
    {
        $sandbox = new self($basePath);
        try {
            $sandbox->boot();
        } catch (\Throwable $e) {
            $sandbox->stop();
            throw new RuntimeException('The chain sandbox did not start: ' . $e->getMessage() . "\n" . $sandbox->tail(), 0, $e);
        }

        return $sandbox;
    }

    public function target(): Target
    {
        return new Target(
            basePath: $this->basePath,
            appUrl: 'http://127.0.0.1:' . $this->server?->port,
            rpcUrl: 'http://127.0.0.1:' . $this->rpcPort,
            deploymentPath: $this->deploymentPath,
            env: $this->env,
            pdo: $this->pdo(),
            demoMode: false, // APP_ENV=testing: no demo controls; TC30 tampers with raw SQL instead
            stopChain: fn () => $this->stopProcess('chain'),
            startChain: fn () => $this->startChain(),
            resetChain: fn () => $this->resetChain(),
        );
    }

    /**
     * Stops every process, drops the scratch database and removes the scratch directory.
     */
    public function stop(): void
    {
        $this->server?->stop();
        foreach (array_keys($this->processes) as $name) {
            $this->stopProcess($name);
        }
        $this->pdo = null;
        if (isset($this->database) && preg_match('/^potvms_test\w*_chain$/D', $this->database) === 1) {
            try {
                $config = $this->config();
                $server = new PDO(
                    sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $config['host'], $config['port']),
                    $config['user'],
                    $config['password'],
                    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
                );
                $server->exec('DROP DATABASE IF EXISTS `' . $this->database . '`');
            } catch (\PDOException) {
                // Nothing to drop.
            }
        }
        $this->removeTree($this->dir);
    }

    /**
     * The last lines of the sandbox's own log and of each process's log (for a failure message).
     */
    public function tail(int $lines = 12): string
    {
        $out = implode("\n", array_slice($this->log, -$lines));
        foreach (glob($this->dir . '/*.log') ?: [] as $file) {
            $all = preg_split('/\r?\n/', trim((string) @file_get_contents($file))) ?: [];
            $out .= "\n--- " . basename($file) . "\n" . implode("\n", array_slice($all, -$lines));
        }

        return $out;
    }

    // ------------------------------------------------------------------ booting

    private function boot(): void
    {
        $config = $this->config();
        $this->database = preg_replace('/\W/', '', (string) $config['name']) . '_chain';
        $this->rpcPort = $this->freePort();
        $this->bridgePort = $this->freePort();
        $this->deploymentPath = $this->dir . '/deployment.json';

        // The app server first: its port goes into APP_URL.
        $overlay = $this->dir . '/env.php';
        $this->env = $this->environment($overlay);
        $this->server = new HttpServer(false, $this->env);
        $this->writeOverlay($overlay, $this->server->port);

        $this->note('database ' . $this->database);
        $this->freshDatabase($config);
        $this->mustRun([PHP_BINARY, $this->basePath . '/database/seed.php'], 'seeding the demo data');

        $this->startChain();
        $this->deploy();
        $this->startProcess('bridge', ['node', $this->basePath . '/bridge/src/index.js'], $this->basePath . '/bridge');
        $this->waitForPort($this->bridgePort, 'bridge');
        $this->startProcess('indexer', ['node', $this->basePath . '/indexer/src/index.js'], $this->basePath . '/indexer');
        $this->seedChain();
        $this->server->start();
        $this->note('app on port ' . $this->server->port);
    }

    /**
     * @return array<string, string>
     */
    private function environment(string $overlay): array
    {
        $env = [];
        foreach (getenv() as $name => $value) {
            $env[(string) $name] = (string) $value;
        }
        $secret = bin2hex(random_bytes(32));
        $signer = trim((string) shell_exec('node ' . escapeshellarg($this->basePath . '/contracts/scripts/dev-accounts.js') . ' --private-key=0'));
        if (preg_match('/^0x[0-9a-f]{64}$/D', $signer) !== 1) {
            throw new RuntimeException('Could not derive the development signer key (contracts/scripts/dev-accounts.js).');
        }

        return array_merge($env, [
            // PHP: the test database of this sandbox, the chain layer on, the chain settings in the overlay.
            'APP_ENV' => 'testing',
            'DB_TEST_NAME' => $this->database,
            'CHAIN_ENABLED' => '1',
            'POTVMS_ENV_FILE' => $overlay,
            // Node (bridge, indexer, seed): the same chain, deployment and database.
            'CHAIN_RPC_URL' => 'http://127.0.0.1:' . $this->rpcPort,
            'CHAIN_ID' => '1337',
            'DEPLOYMENT_PATH' => $this->deploymentPath,
            'ALLOW_PRODUCTION_CHAIN' => '0',
            'BRIDGE_PORT' => (string) $this->bridgePort,
            'BRIDGE_SECRET' => $secret,
            // Ganache's PUBLISHED account 0 key (chain 1337 only), derived from the public mnemonic, never stored.
            'BRIDGE_SIGNER_KEY' => $signer,
            'BRIDGE_LOG_LEVEL' => 'warn',
            'DB_NAME' => $this->database,
            'INDEXER_POLL_MS' => '400',
            'INDEXER_CONFIRMATIONS' => '0',
            'INDEXER_LOG_LEVEL' => 'warn',
        ]);
    }

    private function writeOverlay(string $file, int $appPort): void
    {
        $settings = [
            'APP_URL' => 'http://127.0.0.1:' . $appPort,
            'CHAIN_RPC_URL' => $this->env['CHAIN_RPC_URL'],
            'CHAIN_WALLET_RPC_URL' => $this->env['CHAIN_RPC_URL'],
            'CHAIN_ID' => 1337,
            'CHAIN_BRIDGE_URL' => 'http://127.0.0.1:' . $this->bridgePort,
            'CHAIN_BRIDGE_SECRET' => $this->env['BRIDGE_SECRET'],
            'CHAIN_DEPLOYMENT_PATH' => $this->deploymentPath,
            'CHAIN_DEMO_MODE' => false,
            'ALLOW_PRODUCTION_CHAIN' => false,
        ];
        $base = var_export(str_replace('\\', '/', $this->basePath . '/config/env.php'), true);
        file_put_contents($file, "<?php\n\n// The chain sandbox's overlay of config/env.php (tests/Support/ChainE2E/Sandbox.php).\n"
            . "return array_merge(is_file({$base}) ? require {$base} : [], " . var_export($settings, true) . ");\n");
    }

    /**
     * @param array{host: string, port: int, name: string, user: string, password: string} $config
     */
    private function freshDatabase(array $config): void
    {
        $server = new PDO(
            sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $config['host'], $config['port']),
            $config['user'],
            $config['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $server->exec('DROP DATABASE IF EXISTS `' . $this->database . '`');
        $server->exec('CREATE DATABASE `' . $this->database . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        (new MigrationRunner(MigrationRunner::connect(['name' => $this->database] + $config), $this->basePath . '/database/migrations'))->migrate();
    }

    private function deploy(): void
    {
        $this->mustRun(
            [
                'node', $this->basePath . '/contracts/node_modules/hardhat/internal/cli/bootstrap.js',
                'run', 'scripts/deploy.js', '--network', 'ganache',
            ],
            'deploying the contracts',
            $this->basePath . '/contracts',
            ['GANACHE_URL' => $this->env['CHAIN_RPC_URL'], 'DEPLOYMENT_OUT' => $this->deploymentPath],
        );
        if (!is_file($this->deploymentPath)) {
            throw new RuntimeException('deploy.js wrote no deployment file.');
        }
    }

    /**
     * The demo register on chain (as `php bin/chain-demo.php seed`), confirmed by the indexer and applied.
     */
    private function seedChain(): void
    {
        $plan = $this->dir . '/seed-plan.json';
        $result = $this->dir . '/seed-result.json';
        $this->mustRun([PHP_BINARY, $this->basePath . '/bin/chain-seed-plan.php', '--out=' . $plan, '--quiet'], 'planning the chain seed');
        $this->mustRun([
            'node', $this->basePath . '/contracts/scripts/seed-demo.js',
            '--rpc=' . $this->env['CHAIN_RPC_URL'], '--plan=' . $plan, '--result=' . $result, '--deployment=' . $this->deploymentPath,
        ], 'seeding the chain', $this->basePath . '/contracts');
        $this->mustRun([PHP_BINARY, $this->basePath . '/bin/chain-seed-plan.php', '--apply=' . $result], 'recording the seed');
        $this->settleAll();
    }

    /**
     * Waits until the indexer has confirmed every submitted anchor of the running chain, then runs worker passes
     * until chain-sync has applied them all.
     */
    private function settleAll(): void
    {
        $genesis = strtolower((string) (json_decode((string) file_get_contents($this->deploymentPath), true)['genesisHash'] ?? ''));
        $deadline = microtime(true) + 180;
        while ($this->count("SELECT COUNT(*) FROM chain_anchors WHERE genesis_hash = ? AND status = 'submitted'", [$genesis]) > 0) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('The indexer did not confirm the seeded anchors in time.');
            }
            usleep(500_000);
        }
        for ($pass = 0; $pass < 10; $pass++) {
            $this->mustRun([PHP_BINARY, $this->basePath . '/bin/worker.php', '--once'], 'a worker pass');
            $unapplied = $this->count(
                "SELECT COUNT(*) FROM chain_anchors WHERE genesis_hash = ? AND status = 'confirmed' AND applied_at IS NULL",
                [$genesis],
            );
            if ($unapplied === 0) {
                return;
            }
        }
        throw new RuntimeException('chain-sync did not apply the seeded anchors.');
    }

    // ------------------------------------------------------------------ the chain's lifecycle (TC35)

    /**
     * Starts the development chain persisted in the scratch directory: the same chain instance each time.
     */
    private function startChain(): void
    {
        $this->startProcess('chain', [
            'node', $this->basePath . '/bridge/scripts/dev-chain.js', '--port=' . $this->rpcPort, '--db=' . $this->dir . '/ganache-db',
        ], $this->basePath);
        $this->waitForPort($this->rpcPort, 'dev chain');
    }

    /**
     * A NEW chain instance, and the recovery path: redeploy, plan and seed the register again (records made
     * while the chain was gone included), let the indexer settle it and the worker apply it.
     */
    private function resetChain(): void
    {
        $this->stopProcess('chain');
        $this->removeTree($this->dir . '/ganache-db');
        $this->startChain();
        $this->deploy();
        $this->seedChain();
    }

    // ------------------------------------------------------------------ processes

    /**
     * @param list<string> $command
     */
    private function startProcess(string $name, array $command, string $cwd): void
    {
        $this->stopProcess($name);
        $log = $this->dir . '/' . $name . '.log';
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $process = proc_open($command, [0 => ['file', $null, 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, $cwd, $this->env);
        if (!is_resource($process)) {
            throw new RuntimeException("Could not start {$name}.");
        }
        $this->processes[$name] = $process;
        $this->note("started {$name} (pid " . proc_get_status($process)['pid'] . ')');
    }

    private function stopProcess(string $name): void
    {
        $process = $this->processes[$name] ?? null;
        if (!is_resource($process)) {
            unset($this->processes[$name]);

            return;
        }
        $status = proc_get_status($process);
        if ($status['running']) {
            PHP_OS_FAMILY === 'Windows' ? exec('taskkill /F /T /PID ' . (int) $status['pid'] . ' 2>NUL') : proc_terminate($process);
        }
        proc_close($process);
        unset($this->processes[$name]);
        if ($name === 'chain') {
            // The port must be free before the chain can come back on it.
            for ($i = 0; $i < 50 && $this->portOpen($this->rpcPort); $i++) {
                usleep(100_000);
            }
        }
        $this->note("stopped {$name}");
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $extraEnv
     */
    private function mustRun(array $command, string $what, ?string $cwd = null, array $extraEnv = []): string
    {
        $out = $this->dir . '/run-' . bin2hex(random_bytes(3)) . '.out';
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $process = proc_open(
            $command,
            [0 => ['file', $null, 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $out, 'a']],
            $pipes,
            $cwd ?? $this->basePath,
            array_merge($this->env, $extraEnv),
        );
        if (!is_resource($process)) {
            throw new RuntimeException("Could not start {$what}.");
        }
        $code = proc_close($process);
        $output = (string) @file_get_contents($out);
        @unlink($out);
        $this->note($what . ': exit ' . $code);
        if ($code !== 0) {
            throw new RuntimeException("{$what} failed (exit {$code}):\n" . implode("\n", array_slice(explode("\n", trim($output)), -15)));
        }

        return $output;
    }

    private function waitForPort(int $port, string $what): void
    {
        for ($i = 0; $i < 300; $i++) {
            if ($this->portOpen($port)) {
                return;
            }
            usleep(100_000);
        }
        throw new RuntimeException("The {$what} did not listen on port {$port}.");
    }

    private function portOpen(int $port): bool
    {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $error, 0.2);
        if (is_resource($socket)) {
            fclose($socket);

            return true;
        }

        return false;
    }

    private function freePort(): int
    {
        for ($i = 0; $i < 50; $i++) {
            $port = random_int(19000, 19899);
            if (!$this->portOpen($port)) {
                return $port;
            }
        }
        throw new RuntimeException('No free port.');
    }

    // ------------------------------------------------------------------ small things

    /**
     * The test database settings (config/config.php under APP_ENV=testing).
     *
     * @return array{host: string, port: int, name: string, user: string, password: string}
     */
    private function config(): array
    {
        $config = require $this->basePath . '/config/config.php';

        return $config['database'];
    }

    private function pdo(): PDO
    {
        return $this->pdo ??= MigrationRunner::connect(['name' => $this->database] + $this->config());
    }

    /**
     * @param list<mixed> $params
     */
    private function count(string $sql, array $params): int
    {
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    private function note(string $line): void
    {
        $this->log[] = date('H:i:s') . ' ' . $line;
    }

    private function removeTree(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        for ($attempt = 0; $attempt < 10; $attempt++) {
            try {
                $items = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
                    \RecursiveIteratorIterator::CHILD_FIRST,
                );
                foreach ($items as $item) {
                    $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
                }
            } catch (\UnexpectedValueException) {
                // A file is still held open for a moment after its process exited: try again.
            }
            @rmdir($directory);
            if (!is_dir($directory)) {
                return;
            }
            usleep(300_000);
        }
    }
}
