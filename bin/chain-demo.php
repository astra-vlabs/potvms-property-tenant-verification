<?php

declare(strict_types=1);

/*
 * Development chain controller (docs/CHAIN-ARCHITECTURE.md §13, §14): starts and stops a local Ganache,
 * deploys the contracts, seeds the demo register on chain, runs the indexer and reports the state.
 * Development only: refused when APP_ENV=production and on any chain id but 1337 (the public Ganache keys).
 * It is the building block of bin/demo-reset.php, so every step is its own subcommand and several run in
 * order in one call:
 *
 *   php bin/chain-demo.php up            start Ganache (-d, chain 1337, shanghai, accounts locked) behind the
 *                                        loopback JSON-RPC guard of bridge/scripts/dev-chain.js (web pages refused)
 *                                        on the CHAIN_RPC_URL port in the background; PID in
 *                                        <state>/ganache.pid, log ganache.log (<state> is storage/chain by
 *                                        default: see "Where it keeps its files"). In memory: every start is a
 *                                        new chain instance. With --persist the chain lives in
 *                                        <state>/ganache-db, and a later `up --persist` resumes the SAME
 *                                        instance (an outage, not a reset: docs/CHAIN-E2E.md, TC35)
 *   php bin/chain-demo.php chain-down    stop Ganache only: the bridge and the indexer keep running and see
 *                                        the outage (TC35); `up` (with --persist: the same chain) ends it
 *   php bin/chain-demo.php deploy        deploy the six contracts (writes CHAIN_DEPLOYMENT_PATH);
 *                                        refused when this chain instance already has them (--force redeploys)
 *   php bin/chain-demo.php env           php bin/chain-env.php: the bridge and indexer settings from config/env.php
 *   php bin/chain-demo.php seed          plan (bin/chain-seed-plan.php) -> execute (contracts/scripts/seed-demo.js)
 *                                        -> record the tx hashes (--apply); resumes an interrupted run
 *   php bin/chain-demo.php index         one indexer pass (node indexer/src/index.js --once): confirms anchors
 *   php bin/chain-demo.php status        processes, node head, deployment, indexer cursor and lag, anchors
 *   php bin/chain-demo.php down          stop what this script started (indexer, bridge, Ganache)
 *
 *   php bin/chain-demo.php bridge-up | bridge-down       the Path B signing bridge in the background
 *   php bin/chain-demo.php indexer-up | indexer-down     the indexer following the head in the background
 *   php bin/chain-demo.php bridge-check [--size=N]       bridge /health, then real Path B writes: every audit
 *                                        Merkle batch this chain has not anchored yet (after a reset), else the
 *                                        next batch of N entries (default 4), anchored through the bridge,
 *                                        confirmed by the indexer and proven with AuditAnchor.verifyEntry
 *   php bin/chain-demo.php fresh         down up deploy env seed index bridge-check status: a new chain with the
 *                                        demo register and every audit batch built so far (with --persist, the
 *                                        persisted chain is discarded first: fresh means a new instance)
 *
 *   e.g. php bin/chain-demo.php up deploy env seed index status
 *
 * Chain resets. A restarted Ganache is a new chain instance (new genesis hash). The indexer notices on its
 * next pass: it clears chain_events and marks the anchors of the old chain 'orphaned' (last_error
 * 'chain_reset'); they stay as history and are never confirmed again. The seed plan is per chain instance:
 * after `deploy` on the new chain, `seed` plans afresh (new salts, new pending anchors for the new genesis),
 * and --apply releases any transaction hash an orphaned anchor still holds (Ganache -d replays identical
 * transactions, e.g. role grants, under identical hashes). Audit batches already built keep their seq range
 * and root; `bridge-check` re-anchors them in order on the new chain before it builds a new one.
 *
 * Where it keeps its files. Everything lives in the directory of CHAIN_DEPLOYMENT_PATH (the "state
 * directory", storage/chain by default): PID files, logs, the seed plan and result, the persisted chain
 * (ganache-db). The Node settings are bridge/.env and indexer/.env for the default state directory, and
 * <state>/bridge.env and <state>/indexer.env for any other, so a second development instance (its own
 * POTVMS_ENV_FILE overlay with another DB_NAME, CHAIN_RPC_URL port, CHAIN_BRIDGE_URL port and
 * CHAIN_DEPLOYMENT_PATH, e.g. storage/chain-iso/deployment.json) never reads or writes the first one's.
 *
 * In a container (docker-compose.yml, profile "chain") Ganache, the bridge and the indexer are services of
 * their own, reached by service name (CHAIN_RPC_URL http://ganache:8545). There, only `deploy`, `seed`,
 * `index` and `status` run: the commands that start or stop local processes are refused, and `index` hands
 * the indexer its settings through the process environment.
 */

use App\Core\ArraySessionStore;
use App\Core\Bootstrap;
use App\Core\Config;
use App\Core\RequestContext;
use App\Repositories\AuditMerkleRepository;
use App\Repositories\ChainAnchorRepository;
use App\Repositories\ChainStateRepository;
use App\Services\Chain\AuditBatchService;
use App\Services\Chain\ChainBridgeClient;
use App\Services\Chain\ChainBridgeException;
use App\Services\Chain\ChainDeployment;
use App\Services\Chain\ChainDeploymentException;
use App\Services\Chain\ChainReader;
use App\Services\Chain\ChainRpcException;
use App\Services\Chain\ChainUnavailableException;

$basePath = dirname(__DIR__);
require $basePath . '/vendor/autoload.php';

const DEMO_COMMANDS = [
    'up', 'deploy', 'env', 'seed', 'index', 'status', 'down', 'chain-down',
    'bridge-up', 'bridge-down', 'indexer-up', 'indexer-down', 'bridge-check', 'fresh',
];

$usage = "Usage: php bin/chain-demo.php <command> [<command> ...] [--force] [--persist] [--size=N]\n"
    . '  commands: ' . implode(', ', DEMO_COMMANDS) . "\n"
    . "  (see the header of bin/chain-demo.php)\n";

$commands = [];
$flags = ['force' => false, 'size' => 4, 'persist' => false, 'fresh' => false];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--help' || $arg === '-h') {
        echo $usage;
        exit(0);
    }
    if ($arg === '--force') {
        $flags['force'] = true;
        continue;
    }
    if ($arg === '--persist') {
        $flags['persist'] = true;
        continue;
    }
    if (preg_match('/^--size=(\d{1,5})$/D', $arg, $m) === 1 && (int) $m[1] >= 1) {
        $flags['size'] = (int) $m[1];
        continue;
    }
    if (!in_array($arg, DEMO_COMMANDS, true)) {
        fwrite(STDERR, "Unknown argument \"{$arg}\".\n" . $usage);
        exit(2);
    }
    $flags['fresh'] = $flags['fresh'] || $arg === 'fresh';
    array_push($commands, ...($arg === 'fresh' ? ['down', 'up', 'deploy', 'env', 'seed', 'index', 'bridge-check', 'status'] : [$arg]));
}
if ($commands === []) {
    echo $usage;
    exit(2);
}

$container = Bootstrap::createContainer($basePath, new ArraySessionStore());
$config = $container->get(Config::class);
if ($config->get('app.env') === 'production') {
    fwrite(STDERR, "Refusing: bin/chain-demo.php is a development tool (APP_ENV=production).\n");
    exit(1);
}
if ((int) $config->get('chain.chain_id', 1337) !== ChainDeployment::DEV_CHAIN_ID) {
    fwrite(STDERR, "Refusing: bin/chain-demo.php runs the development chain 1337 only (CHAIN_ID is "
        . (int) $config->get('chain.chain_id') . ").\n");
    exit(1);
}
$container->get(RequestContext::class)->setCli('chain-demo');

$rpcUrl = (string) $config->get('chain.rpc_url', 'http://127.0.0.1:8545');
$rpcParts = parse_url($rpcUrl);
$rpcHost = strtolower((string) ($rpcParts['host'] ?? ''));
$rpcPort = (int) ($rpcParts['port'] ?? 8545);
// A local http URL, or, inside a container only, a compose service name (one DNS label, e.g. "ganache": it
// resolves on the private container network and never on the internet).
$serviceMode = !in_array($rpcHost, ['127.0.0.1', 'localhost'], true)
    && demo_in_container()
    && preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $rpcHost) === 1;
if (($rpcParts['scheme'] ?? '') !== 'http' || (!in_array($rpcHost, ['127.0.0.1', 'localhost'], true) && !$serviceMode)) {
    fwrite(STDERR, "Refusing: CHAIN_RPC_URL must be a local http URL (e.g. http://127.0.0.1:8545) for the demo chain.\n");
    exit(1);
}
if ($serviceMode) {
    $local = array_values(array_diff($commands, ['deploy', 'seed', 'index', 'status']));
    if ($local !== []) {
        fwrite(STDERR, 'Refusing `' . implode(' ', $local) . "`: in a container the chain, the bridge and the indexer are services of their own\n"
            . "(docker-compose.yml, profile \"chain\"); here only deploy, seed, index and status run.\n");
        exit(1);
    }
}

// Everything this script keeps lives next to deployment.json (see the header): storage/chain by default.
$normalise = static fn (string $path): string => rtrim(str_replace('\\', '/', $path), '/');
$stateDir = $normalise(dirname((string) $config->get('chain.deployment_path')));
$defaultState = $normalise($basePath) . '/storage/chain';
$isolated = PHP_OS_FAMILY === 'Windows' ? strcasecmp($stateDir, $defaultState) !== 0 : $stateDir !== $defaultState;
$paths = [
    'chain' => $stateDir,
    'deployment' => (string) $config->get('chain.deployment_path'),
    'plan' => $stateDir . '/seed-plan.json',
    'result' => $stateDir . '/seed-result.json',
    // --persist: Ganache keeps its chain here, so a restart resumes the same instance (dev-chain.js --db).
    'chain_db' => $stateDir . '/ganache-db',
    // The Node services' settings (bin/chain-env.php): the default instance's are what `npm start` reads too.
    'bridge_env' => $isolated ? $stateDir . '/bridge.env' : $basePath . '/bridge/.env',
    'indexer_env' => $isolated ? $stateDir . '/indexer.env' : $basePath . '/indexer/.env',
];
if (!is_dir($paths['chain'])) {
    mkdir($paths['chain'], 0775, true);
}
/** A path as the messages show it: relative to the repository when it is inside it. */
$shown = static function (string $path) use ($basePath, $normalise): string {
    $path = $normalise($path);
    $root = $normalise($basePath) . '/';

    return strncasecmp($path, $root, strlen($root)) === 0 ? substr($path, strlen($root)) : $path;
};

/** The three background processes this script can own. */
$services = [];
$markers = [
    // The guarded dev chain (bridge/scripts/dev-chain.js); ganache/dist/node/cli.js is what earlier versions of
    // this script started, so a Ganache left running by one can still be stopped.
    'ganache' => ['bridge/scripts/dev-chain.js', 'ganache/dist/node/cli.js'],
    'bridge' => ['bridge/src/index.js'],
    'indexer' => ['indexer/src/index.js'],
];
foreach ($markers as $name => $marker) {
    // markers: parts of the command line that identify the process (checked before stopping a PID).
    $services[$name] = ['pid' => $paths['chain'] . "/{$name}.pid", 'log' => $paths['chain'] . "/{$name}.log", 'markers' => $marker];
}

// ------------------------------------------------------------------ process helpers

/**
 * Starts $cmd in the background, output appended to $log, and returns the PID to stop it by. The child
 * outlives this script.
 *
 * Windows: PHP's proc_open lets the child inherit every inheritable handle of this process, including the
 * pipe our own output goes to, so `php bin/chain-demo.php up | tee x` would never see end-of-file while
 * Ganache runs. The child is therefore started through PowerShell's Start-Process (ShellExecute: nothing is
 * inherited) as `cmd /c node … >> log 2>&1`; the PID is that cmd.exe, and taskkill /T stops it with node.
 *
 * @param list<string> $cmd
 */
function demo_spawn(array $cmd, string $cwd, string $log): int
{
    if (PHP_OS_FAMILY === 'Windows') {
        foreach ([...$cmd, $log, $cwd] as $part) {
            if (preg_match('/["%!^\r\n]/', $part) === 1) {
                throw new RuntimeException('Cannot start a background process with " % ! or ^ in its arguments or paths: ' . $part);
            }
        }
        $quote = static fn (string $a): string => '"' . $a . '"';
        $inner = implode(' ', array_map($quote, $cmd)) . ' >> ' . $quote($log) . ' 2>&1';
        $script = '$ErrorActionPreference = "Stop"; $ProgressPreference = "SilentlyContinue"; '
            . '$p = Start-Process -FilePath $env:ComSpec -WorkingDirectory \'' . str_replace("'", "''", $cwd) . '\''
            . ' -ArgumentList \'/d /s /c "' . str_replace("'", "''", $inner) . '"\' -WindowStyle Hidden -PassThru; "pid=" + $p.Id';
        $encoded = base64_encode((string) mb_convert_encoding($script, 'UTF-16LE', 'UTF-8'));
        $out = [];
        exec('powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -EncodedCommand ' . $encoded . ' 2>NUL', $out, $code);
        $pid = 0;
        foreach ($out as $line) {
            if (preg_match('/^pid=(\d+)\s*$/', $line, $m) === 1) {
                $pid = (int) $m[1];
            }
        }
        if ($pid <= 0) {
            throw new RuntimeException('Could not start ' . basename($cmd[1] ?? $cmd[0]) . ' (PowerShell exit ' . $code . ').');
        }

        return $pid;
    }
    $process = proc_open(
        $cmd,
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
        $pipes,
        $cwd,
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start ' . basename($cmd[1] ?? $cmd[0]) . '.');
    }

    return (int) proc_get_status($process)['pid'];
}

/**
 * Runs $cmd in the foreground and relays its output (stderr merged into stdout) line by line through this
 * script, so the whole run reads in order even when redirected to a file; returns its exit code.
 *
 * @param list<string> $cmd
 * @param array<string, string> $extraEnv
 */
function demo_run(array $cmd, string $cwd, array $extraEnv = []): int
{
    $env = $extraEnv === [] ? null : array_merge(getenv(), $extraEnv);
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $process = proc_open($cmd, [0 => ['file', $null, 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $cwd, $env);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not run ' . basename($cmd[1] ?? $cmd[0]));
    }
    while (($line = fgets($pipes[1])) !== false) {
        echo $line;
    }
    fclose($pipes[1]);

    return proc_close($process);
}

/**
 * Whether $pid is alive and of the kind this script starts (node, or on Windows the cmd.exe wrapping it).
 */
function demo_alive(int $pid): bool
{
    if ($pid <= 0) {
        return false;
    }
    if (PHP_OS_FAMILY === 'Windows') {
        $out = [];
        exec('tasklist /FI "PID eq ' . $pid . '" /FO CSV /NH 2>NUL', $out);
        foreach ($out as $line) {
            $cols = str_getcsv($line);
            if (isset($cols[1]) && (int) $cols[1] === $pid) {
                return in_array(strtolower((string) $cols[0]), ['node.exe', 'cmd.exe'], true);
            }
        }

        return false;
    }
    $out = [];
    exec('ps -p ' . $pid . ' -o comm= 2>/dev/null', $out, $code);

    return $code === 0 && stripos(implode('', $out), 'node') !== false;
}

/**
 * The command line of $pid ('' when it cannot be read), to make sure a PID from a PID file still is the
 * process this script started before stopping it.
 */
function demo_command_line(int $pid): string
{
    $out = [];
    if (PHP_OS_FAMILY === 'Windows') {
        $script = '$ProgressPreference = "SilentlyContinue"; (Get-CimInstance Win32_Process -Filter "ProcessId=' . $pid . '").CommandLine';
        $encoded = base64_encode((string) mb_convert_encoding($script, 'UTF-16LE', 'UTF-8'));
        exec('powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -EncodedCommand ' . $encoded . ' 2>NUL', $out);
    } else {
        exec('ps -p ' . $pid . ' -o args= 2>/dev/null', $out);
    }

    return str_replace('\\', '/', trim(implode(' ', $out)));
}

/**
 * Stops $pid and its children (Windows: taskkill /T /F; elsewhere SIGTERM, then SIGKILL).
 */
function demo_kill(int $pid): void
{
    if (PHP_OS_FAMILY === 'Windows') {
        exec('taskkill /PID ' . $pid . ' /T /F 2>NUL', $out);

        return;
    }
    exec('kill -TERM ' . $pid . ' 2>/dev/null');
    for ($i = 0; $i < 50 && demo_alive($pid); $i++) {
        usleep(100_000);
    }
    if (demo_alive($pid)) {
        exec('kill -KILL ' . $pid . ' 2>/dev/null');
    }
}

function demo_port_open(string $host, int $port): bool
{
    $socket = @fsockopen($host, $port, $errno, $errstr, 0.5);
    if (is_resource($socket)) {
        fclose($socket);

        return true;
    }

    return false;
}

/**
 * The PID listening on a local TCP port (Windows netstat), or null when unknown.
 */
function demo_port_owner(int $port): ?int
{
    if (PHP_OS_FAMILY !== 'Windows') {
        return null;
    }
    $out = [];
    exec('netstat -ano -p TCP 2>NUL', $out);
    foreach ($out as $line) {
        $cols = preg_split('/\s+/', trim($line)) ?: [];
        if (count($cols) >= 5 && strtoupper($cols[3]) === 'LISTENING' && str_ends_with($cols[1], ':' . $port)) {
            return (int) $cols[4];
        }
    }

    return null;
}

/**
 * @return array{pid: int, started_at: string, detail: string}|null
 */
function demo_pid_read(string $file): ?array
{
    if (!is_file($file)) {
        return null;
    }
    $data = json_decode((string) file_get_contents($file), true);

    return is_array($data) && is_int($data['pid'] ?? null) ? $data + ['started_at' => '', 'detail' => ''] : null;
}

function demo_pid_write(string $file, int $pid, string $detail): void
{
    file_put_contents($file, json_encode(['pid' => $pid, 'started_at' => date('c'), 'detail' => $detail], JSON_UNESCAPED_SLASHES) . "\n");
}

/**
 * The PID of a service this script started and that is still running, or null (a stale PID file is removed).
 *
 * @param array{pid: string, log: string, markers: list<string>} $service
 */
function demo_running(array $service): ?int
{
    $info = demo_pid_read($service['pid']);
    if ($info === null) {
        return null;
    }
    if (demo_alive($info['pid'])) {
        return $info['pid'];
    }
    @unlink($service['pid']);

    return null;
}

/**
 * The last lines of a log file (for a process that refused to start).
 */
function demo_tail(string $file, int $lines = 8): string
{
    if (!is_file($file)) {
        return '';
    }
    $all = preg_split('/\r?\n/', rtrim((string) file_get_contents($file))) ?: [];

    return implode("\n", array_slice($all, -$lines));
}

function demo_node_script(string $basePath, string $relative, string $hint): string
{
    $path = $basePath . '/' . $relative;
    if (!is_file($path)) {
        throw new RuntimeException("Missing {$relative}: {$hint}");
    }

    return $path;
}

/**
 * Deletes a directory tree (the persisted chain of `up --persist`, before `fresh --persist`).
 */
function demo_remove_tree(string $directory): void
{
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($items as $item) {
        $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($directory);
}

/**
 * Whether this script runs inside a container (Docker creates /.dockerenv, Podman /run/.containerenv).
 */
function demo_in_container(): bool
{
    return is_file('/.dockerenv') || is_file('/run/.containerenv');
}

function demo_short(?string $hash): string
{
    return $hash === null || $hash === '' ? '-' : substr($hash, 0, 10) . '…' . substr($hash, -4);
}

// ------------------------------------------------------------------ chain helpers

$reader = static fn (int $timeoutMs = 3000): ChainReader => new ChainReader($rpcUrl, $timeoutMs);

/**
 * [chain id, head block, genesis hash] of the node, or null when it does not answer.
 *
 * @return array{0: int, 1: int, 2: string}|null
 */
$probe = static function () use ($reader): ?array {
    try {
        $rpc = $reader(2000);

        return [$rpc->chainId(), $rpc->blockNumber(), $rpc->genesisHash()];
    } catch (ChainUnavailableException | ChainRpcException) {
        return null;
    }
};

$deploymentOrNull = static function () use ($config): ?ChainDeployment {
    try {
        return ChainDeployment::fromConfig($config);
    } catch (ChainDeploymentException) {
        return null;
    }
};

/** Throws unless the node answers as chain 1337. */
$requireNode = static function () use ($probe, $rpcUrl): array {
    $node = $probe();
    if ($node === null) {
        throw new RuntimeException("No chain node answers at {$rpcUrl}: run `php bin/chain-demo.php up` first.");
    }
    if ($node[0] !== ChainDeployment::DEV_CHAIN_ID) {
        throw new RuntimeException('The node at ' . $rpcUrl . ' is chain ' . $node[0] . ', not the development chain 1337.');
    }

    return $node;
};

/** Throws unless deployment.json describes the running node (same genesis, contract code present). */
$requireDeployment = static function () use ($requireNode, $deploymentOrNull, $reader, $paths, $shown): ChainDeployment {
    $node = $requireNode();
    $deployment = $deploymentOrNull();
    if ($deployment === null || $deployment->genesisHash() !== $node[2]) {
        throw new RuntimeException($shown($paths['deployment']) . ' does not describe the running chain: run `php bin/chain-demo.php deploy`.');
    }
    if ($reader()->code($deployment->address('POTVMSRegistry')) === '0x') {
        throw new RuntimeException('The registry in deployment.json has no code on the running chain: run `php bin/chain-demo.php deploy --force`.');
    }

    return $deployment;
};

/** php bin/chain-env.php, writing this instance's two Node settings files. */
$writeEnvFiles = static function () use ($basePath, $paths): int {
    return demo_run([
        PHP_BINARY,
        $basePath . '/bin/chain-env.php',
        '--bridge=' . $paths['bridge_env'],
        '--indexer=' . $paths['indexer_env'],
    ], $basePath);
};

$ensureEnvFiles = static function () use ($paths, $writeEnvFiles, $shown): void {
    if (!is_file($paths['indexer_env']) || !is_file($paths['bridge_env'])) {
        echo $shown($paths['bridge_env']) . ' or ' . $shown($paths['indexer_env']) . " is missing: running php bin/chain-env.php first.\n";
        $writeEnvFiles();
    }
};

/**
 * The indexer's settings as process environment (service mode: no .env file in a container; the same values
 * bin/chain-env.php would write, from the PHP configuration).
 *
 * @return array<string, string>
 */
$indexerEnvironment = static function () use ($config, $rpcUrl, $paths): array {
    $database = (array) $config->get('database', []);

    return [
        'CHAIN_RPC_URL' => $rpcUrl,
        'CHAIN_ID' => (string) (int) $config->get('chain.chain_id', 1337),
        'DEPLOYMENT_PATH' => $paths['deployment'],
        'ALLOW_PRODUCTION_CHAIN' => '0',
        'DB_HOST' => (string) ($database['host'] ?? '127.0.0.1'),
        'DB_PORT' => (string) ($database['port'] ?? 3306),
        'DB_NAME' => (string) ($database['name'] ?? 'potvms'),
        'DB_USER' => (string) ($database['user'] ?? 'root'),
        'DB_PASSWORD' => (string) ($database['password'] ?? ''),
    ];
};

// ------------------------------------------------------------------ commands

$handlers = [];

$handlers['up'] = static function () use ($basePath, $services, $rpcHost, $rpcPort, $rpcUrl, $probe, $flags, $paths, $shown): int {
    $service = $services['ganache'];
    $running = demo_running($service);
    if ($running !== null) {
        $node = $probe();
        echo "Ganache is already running (pid {$running})" . ($node === null ? ', not answering yet' : ', head block ' . $node[1]) . ".\n";

        return 0;
    }
    if (demo_port_open($rpcHost, $rpcPort)) {
        $owner = demo_port_owner($rpcPort);
        fwrite(STDERR, "Port {$rpcPort} is already in use" . ($owner !== null ? " by pid {$owner}" : '')
            . ", by a process this script did not start (a Ganache started by hand?). Stop it, then run `up` again.\n");

        return 1;
    }
    // Ganache 7.9.2 (-d, chain 1337, shanghai) with locked accounts, behind the loopback JSON-RPC guard of
    // bridge/scripts/dev-chain.js: web pages are refused, a wallet extension cannot call evm_* / miner_* /
    // personal_* / node-side signing, local programs work unchanged (CHAIN-ARCHITECTURE.md §15, review F8).
    $script = $basePath . '/bridge/scripts/dev-chain.js';
    if (!is_file($script) || !is_file($basePath . '/bridge/node_modules/ganache/dist/node/cli.js')) {
        fwrite(STDERR, "Ganache 7.9.2 is not installed: run `npm ci` in bridge/ (it is its pinned devDependency).\n");

        return 1;
    }
    $args = ['node', $script, '--port=' . $rpcPort];
    $kept = '';
    if ($flags['persist']) {
        if ($flags['fresh'] && is_dir($paths['chain_db'])) {
            demo_remove_tree($paths['chain_db']);
            echo 'fresh --persist: discarded the persisted chain (' . $shown($paths['chain_db']) . ").\n";
        }
        $kept = is_dir($paths['chain_db']) ? 'resuming the persisted chain' : 'a new chain, persisted';
        $args[] = '--db=' . $paths['chain_db'];
    }
    file_put_contents(
        $service['log'],
        '[' . date('c') . "] dev chain: ganache -d, chain 1337, accounts locked, guarded, on port {$rpcPort}"
            . ($kept === '' ? ', in memory' : ", {$kept} in " . $shown($paths['chain_db'])) . "\n",
        FILE_APPEND,
    );
    $pid = demo_spawn($args, $basePath, $service['log']);
    demo_pid_write($service['pid'], $pid, 'guarded ganache -d chain 1337 on ' . $rpcUrl . ($kept === '' ? '' : ' (persisted)'));
    $deadline = microtime(true) + 60;
    while (microtime(true) < $deadline) {
        $node = $probe();
        if ($node !== null) {
            echo "=== DEVELOPMENT CHAIN 1337: public Ganache test keys, no real value ===\n";
            echo "Ganache is up (pid {$pid}) at {$rpcUrl}: chain {$node[0]}, block {$node[1]}, genesis {$node[2]}\n";
            echo "  accounts locked; web pages refused; wallet extensions cannot call evm_*, miner_*, personal_* or node-side signing.\n";
            if ($kept !== '') {
                echo "  {$kept} in " . $shown($paths['chain_db']) . ": stopping and `up --persist` again resumes this instance.\n";
            }

            return 0;
        }
        if (!demo_alive($pid)) {
            @unlink($service['pid']);
            fwrite(STDERR, "Ganache exited during startup:\n" . demo_tail($service['log']) . "\n");

            return 1;
        }
        usleep(250_000);
    }
    demo_kill($pid);
    @unlink($service['pid']);
    fwrite(STDERR, "Ganache did not answer within 60 s; stopped it.\n");

    return 1;
};

$handlers['deploy'] = static function () use ($basePath, $flags, $requireNode, $deploymentOrNull, $reader, $rpcUrl, $paths): int {
    $node = $requireNode();
    $current = $deploymentOrNull();
    if ($current !== null && $current->genesisHash() === $node[2] && $reader()->code($current->address('POTVMSRegistry')) !== '0x') {
        if (!$flags['force']) {
            echo "This chain instance (genesis " . demo_short($node[2]) . ") already has the contracts (registry "
                . $current->address('POTVMSRegistry') . "). Nothing deployed.\n"
                . "  For a clean chain: php bin/chain-demo.php down up deploy.  (--force redeploys on this chain, but the seed\n"
                . "  plan is per chain instance, so a chain that was already seeded is not seeded again.)\n";

            return 0;
        }
        echo "--force: redeploying on a chain that already has the contracts.\n";
    }
    $hardhat = demo_node_script($basePath, 'contracts/node_modules/hardhat/internal/cli/bootstrap.js', 'run `npm ci` in contracts/.');
    $code = demo_run(
        ['node', $hardhat, 'run', 'scripts/deploy.js', '--network', 'ganache'],
        $basePath . '/contracts',
        ['GANACHE_URL' => $rpcUrl, 'DEPLOYMENT_OUT' => $paths['deployment'], 'HARDHAT_DISABLE_TELEMETRY_PROMPT' => 'true'],
    );
    if ($code !== 0) {
        fwrite(STDERR, "Deployment failed (exit {$code}).\n");

        return 1;
    }
    $deployment = $deploymentOrNull();
    if ($deployment === null || $deployment->genesisHash() !== $node[2]) {
        fwrite(STDERR, "deploy.js finished but deployment.json does not describe the running chain.\n");

        return 1;
    }

    return 0;
};

$handlers['env'] = static function () use ($writeEnvFiles): int {
    return $writeEnvFiles() === 0 ? 0 : 1;
};

$handlers['seed'] = static function () use ($basePath, $paths, $requireDeployment, $rpcUrl, $shown): int {
    $deployment = $requireDeployment();
    echo "--- plan (php bin/chain-seed-plan.php)\n";
    if (demo_run([PHP_BINARY, $basePath . '/bin/chain-seed-plan.php', '--quiet', '--out=' . $paths['plan']], $basePath) !== 0) {
        fwrite(STDERR, "Planning failed.\n");

        return 1;
    }
    $plan = is_file($paths['plan']) ? json_decode((string) file_get_contents($paths['plan']), true) : null;
    if (!is_array($plan) || strtolower((string) ($plan['genesisHash'] ?? '')) !== $deployment->genesisHash()) {
        fwrite(STDERR, $shown($paths['plan']) . ' is missing or belongs to another chain instance, but this chain already has'
            . " planned anchors. Start a clean chain: php bin/chain-demo.php down up deploy seed.\n");

        return 1;
    }
    echo "--- execute (node contracts/scripts/seed-demo.js)\n";
    $script = demo_node_script($basePath, 'contracts/scripts/seed-demo.js', 'the contracts package is incomplete.');
    $seeded = demo_run([
        'node',
        $script,
        '--rpc=' . $rpcUrl,
        '--plan=' . $paths['plan'],
        '--result=' . $paths['result'],
        '--deployment=' . $paths['deployment'],
    ], $basePath . '/contracts');
    echo "--- record (php bin/chain-seed-plan.php --apply)\n";
    if (!is_file($paths['result'])) {
        fwrite(STDERR, 'No ' . $shown($paths['result']) . " was written.\n");

        return 1;
    }
    $applied = demo_run([PHP_BINARY, $basePath . '/bin/chain-seed-plan.php', '--apply=' . $paths['result']], $basePath);

    return $seeded === 0 && $applied === 0 ? 0 : 1;
};

$handlers['index'] = static function () use ($basePath, $ensureEnvFiles, $serviceMode, $paths, $indexerEnvironment): int {
    $script = demo_node_script($basePath, 'indexer/src/index.js', 'the indexer package is missing.');
    if ($serviceMode) {
        // A container has no indexer .env: the settings travel in the process environment.
        $code = demo_run(['node', $script, '--once'], $basePath . '/indexer', $indexerEnvironment());
    } else {
        $ensureEnvFiles();
        $code = demo_run(['node', $script, '--once', '--env=' . $paths['indexer_env']], $basePath . '/indexer');
    }
    if ($code === 3) {
        echo "The indexer found no deployment.json for the running chain (a reset it has recorded): deploy, then index again.\n";

        return 0;
    }

    return $code === 0 ? 0 : 1;
};

$handlers['status'] = static function () use (
    $container,
    $services,
    $rpcUrl,
    $probe,
    $deploymentOrNull,
    $paths,
    $config,
    $reader,
    $shown,
    $serviceMode,
): int {
    if ($serviceMode) {
        // In a container the processes are compose services this script neither starts nor sees: listing them as
        // "stopped" would be wrong (review P2-17). Their state is `docker compose --profile chain ps` on the host.
        echo "Processes    Ganache, the bridge and the indexer run as their own container services:\n"
            . "             see `docker compose --profile chain ps` on the host. The node and indexer below are live.\n";
    } else {
        echo "Processes (started by this script)\n";
        foreach ($services as $name => $service) {
            $pid = demo_running($service);
            $detail = $pid === null ? '' : (string) (demo_pid_read($service['pid'])['detail'] ?? '');
            $persisted = str_contains($detail, 'persisted') ? ' (chain persisted in ' . $shown($paths['chain_db']) . ')' : '';
            printf("  %-8s %s\n", $name, $pid === null ? 'stopped' : "running, pid {$pid}{$persisted}");
        }
    }
    $node = $probe();
    echo 'Chain node   ' . ($node === null
        ? "not answering at {$rpcUrl}"
        : "chain {$node[0]}, head block {$node[1]}, genesis {$node[2]}") . "\n";
    $deployment = $deploymentOrNull();
    if ($deployment === null) {
        echo 'Deployment   none (' . $shown($paths['deployment']) . " missing or unusable)\n";
    } else {
        $match = $node === null ? 'node down' : ($deployment->genesisHash() === $node[2] ? 'matches the node' : 'STALE: another chain instance');
        printf(
            "Deployment   genesis %s (%s), deploy block %d, registry %s\n",
            demo_short($deployment->genesisHash()),
            $match,
            $deployment->deployBlock(),
            $deployment->address('POTVMSRegistry'),
        );
    }

    $state = $container->get(ChainStateRepository::class)->current();
    if ($state === null) {
        echo "Indexer      has not run yet (no chain_state)\n";
    } else {
        $match = $node === null ? '' : ($state['genesis_hash'] === $node[2] ? ' (matches the node)' : ' (the node has reset since: index again)');
        // The stored head is only as fresh as the indexer's last successful probe (review F3).
        $reach = match ($state['chain_reachable']) {
            true => 'node reachable (probed ' . $state['rpc_ok_age_seconds'] . ' s ago)',
            false => 'node UNREACHABLE for ' . $state['rpc_down_seconds'] . ' s (head stale)',
            default => $state['rpc_ok_age_seconds'] === null
                ? 'node never probed'
                : 'no recent probe (last ' . $state['rpc_ok_age_seconds'] . ' s ago: is the indexer running?)',
        };
        printf(
            "Indexer      genesis %s%s, deploy block %s, last indexed %s, head %s, lag %s, %s, heartbeat %s, resets %d\n",
            demo_short($state['genesis_hash']),
            $match,
            $state['deploy_block'] ?? '-',
            $state['last_indexed_block'] ?? '-',
            $state['head_block'] ?? '-',
            $state['lag'] ?? 'unknown',
            $reach,
            $state['heartbeat_age_seconds'] === null ? 'never' : $state['heartbeat_age_seconds'] . ' s ago',
            $state['reset_count'],
        );
        $events = $container->get(ChainStateRepository::class)->eventCounts();
        echo '             ' . array_sum($events) . ' events indexed' . ($events === [] ? '' : ': ' . implode(', ', array_map(
            static fn (string $name, int $n): string => "{$name} {$n}",
            array_keys($events),
            array_values($events),
        ))) . "\n";

        // Who holds a role on chain, and how POTVMS knows each wallet (review F1, CHAIN-ARCHITECTURE.md §15).
        $grants = $container->get(ChainStateRepository::class)->roleGrants();
        if ($grants !== []) {
            $bySource = ['signature' => 0, 'demo_seed' => 0];
            $unbound = [];
            foreach ($grants as $grant) {
                if ($grant['binding'] === null) {
                    $unbound[] = $grant['account'];
                } else {
                    $bySource[$grant['binding']] = ($bySource[$grant['binding']] ?? 0) + 1;
                }
            }
            printf(
                "Role grants  %d wallet(s) hold a role: %d bound by the holder's own signature, %d demo re-enactment (demo_seed binding)%s\n",
                count($grants),
                $bySource['signature'],
                $bySource['demo_seed'],
                $unbound === [] ? ', none unbound' : ', ' . count($unbound) . ' with NO POTVMS binding (alert): ' . implode(', ', $unbound),
            );
        }
    }

    $anchors = $container->get(ChainAnchorRepository::class);
    // "This chain instance" is the running node's; with the node down, the one deployment.json describes.
    $current = $node[2] ?? $deployment?->genesisHash();
    $rows = $current === null ? [] : $anchors->actionStatusCounts($current);
    if ($current !== null) {
        $statuses = array_values(array_intersect(ChainAnchorRepository::STATUSES, array_unique(array_column($rows, 'status'))));
        $total = array_sum(array_column($rows, 'n'));
        echo "Anchors on this chain instance (genesis " . demo_short($current) . "): {$total}\n";
        if ($rows !== []) {
            $table = [];
            foreach ($rows as $row) {
                $table[$row['action']][$row['status']] = $row['n'];
            }
            printf("  %-22s%s\n", 'action', implode('', array_map(static fn (string $s): string => sprintf('%11s', $s), $statuses)));
            foreach ($table as $action => $counts) {
                printf("  %-22s%s\n", $action, implode('', array_map(
                    static fn (string $s): string => sprintf('%11s', (string) ($counts[$s] ?? '')),
                    $statuses,
                )));
            }
            $sum = [];
            foreach ($statuses as $s) {
                $sum[] = sprintf('%11d', array_sum(array_map(static fn (array $c): int => $c[$s] ?? 0, $table)));
            }
            printf("  %-22s%s\n", 'total', implode('', $sum));
        }
    }
    $others = array_diff_key($anchors->statusCountsByGenesis(), $current === null ? [] : [$current => true]);
    foreach ($others as $genesis => $counts) {
        $label = $genesis === '' ? 'Anchors not tied to a chain yet' : 'Anchors of an earlier chain instance (genesis ' . demo_short($genesis) . ')';
        $parts = array_map(static fn (string $s, int $n): string => "{$s} {$n}", array_keys($counts), array_values($counts));
        echo $label . ': ' . implode(', ', $parts) . "\n";
    }

    if ($current !== null) {
        $audit = $container->get(AuditMerkleRepository::class)->summary($current);
        $expected = null;
        if ($node !== null && $deployment !== null && $deployment->genesisHash() === $node[2]) {
            try {
                $expected = (int) $reader()->view($deployment, 'AuditAnchor', 'nextSeq')[0];
            } catch (ChainUnavailableException | ChainRpcException) {
                $expected = null;
            }
        }
        printf(
            "Audit batches %d built (seq 1-%d), %d anchored on this chain instance%s\n",
            $audit['batches'],
            $audit['last_seq'],
            $audit['anchored_here'],
            $expected === null ? '' : ", the chain expects seq {$expected} next"
                . ($expected <= $audit['last_seq'] ? ' (run bridge-check to re-anchor the rest)' : ''),
        );
    }

    $plan = is_file($paths['plan']) ? json_decode((string) file_get_contents($paths['plan']), true) : null;
    if (is_array($plan)) {
        $forThis = $current !== null && strtolower((string) ($plan['genesisHash'] ?? '')) === $current;
        printf(
            "Seed plan    %d steps, %d skipped (planned %s)%s\n",
            count($plan['steps'] ?? []),
            count($plan['skipped'] ?? []),
            (string) ($plan['generatedAt'] ?? '?'),
            $forThis ? '' : ' - for another chain instance',
        );
    }
    if ((bool) $config->get('chain.enabled', false) === false) {
        echo "Note         CHAIN_ENABLED is false: the PHP application itself does not use the chain.\n";
    }

    return 0;
};

$stop = static function (string $name) use ($services, $rpcHost, $rpcPort): void {
    $service = $services[$name];
    $pid = demo_running($service);
    if ($pid === null) {
        echo "{$name}: not running (not started by this script).\n";

        return;
    }
    $commandLine = demo_command_line($pid);
    $ours = array_filter($service['markers'], static fn (string $marker): bool => str_contains($commandLine, $marker)) !== [];
    if ($commandLine !== '' && !$ours) {
        @unlink($service['pid']);
        echo "{$name}: pid {$pid} is no longer the process this script started; removed the stale PID file.\n";

        return;
    }
    demo_kill($pid);
    for ($i = 0; $i < 50 && demo_alive($pid); $i++) {
        usleep(100_000);
    }
    if ($name === 'ganache') {
        for ($i = 0; $i < 50 && demo_port_open($rpcHost, $rpcPort); $i++) {
            usleep(100_000);
        }
    }
    @unlink($service['pid']);
    echo "{$name}: stopped (pid {$pid}).\n";
};

$handlers['down'] = static function () use ($stop): int {
    foreach (['indexer', 'bridge', 'ganache'] as $name) {
        $stop($name);
    }

    return 0;
};

$handlers['chain-down'] = static function () use ($stop): int {
    $stop('ganache');

    return 0;
};

$handlers['indexer-down'] = static function () use ($stop): int {
    $stop('indexer');

    return 0;
};

$handlers['bridge-down'] = static function () use ($stop): int {
    $stop('bridge');

    return 0;
};

$handlers['indexer-up'] = static function () use ($basePath, $services, $ensureEnvFiles, $paths, $shown): int {
    $service = $services['indexer'];
    $running = demo_running($service);
    if ($running !== null) {
        echo "The indexer is already running (pid {$running}).\n";

        return 0;
    }
    $ensureEnvFiles();
    $script = demo_node_script($basePath, 'indexer/src/index.js', 'the indexer package is missing.');
    $pid = demo_spawn(['node', $script, '--env=' . $paths['indexer_env']], $basePath . '/indexer', $service['log']);
    demo_pid_write($service['pid'], $pid, 'indexer following the head');
    usleep(1_500_000);
    if (!demo_alive($pid)) {
        @unlink($service['pid']);
        fwrite(STDERR, "The indexer exited during startup:\n" . demo_tail($service['log']) . "\n");

        return 1;
    }
    echo "The indexer is following the head (pid {$pid}); log " . $shown($service['log']) . ".\n";

    return 0;
};

$handlers['bridge-up'] = static function () use ($basePath, $services, $ensureEnvFiles, $config, $paths, $shown): int {
    $service = $services['bridge'];
    $running = demo_running($service);
    if ($running !== null) {
        echo "The bridge is already running (pid {$running}).\n";

        return 0;
    }
    $ensureEnvFiles();
    if (!is_file($paths['bridge_env'])) {
        fwrite(STDERR, $shown($paths['bridge_env']) . " could not be written (is CHAIN_BRIDGE_SECRET set in config/env.php?).\n");

        return 1;
    }
    $bridgeUrl = parse_url((string) $config->get('chain.bridge_url', 'http://127.0.0.1:3001'));
    $port = (int) ($bridgeUrl['port'] ?? 3001);
    if (demo_port_open('127.0.0.1', $port)) {
        fwrite(STDERR, "Port {$port} is already in use by a process this script did not start.\n");

        return 1;
    }
    $script = demo_node_script($basePath, 'bridge/src/index.js', 'the bridge package is missing.');
    $pid = demo_spawn(['node', $script, '--env=' . $paths['bridge_env']], $basePath . '/bridge', $service['log']);
    demo_pid_write($service['pid'], $pid, 'bridge on 127.0.0.1:' . $port);
    $deadline = microtime(true) + 20;
    while (microtime(true) < $deadline) {
        if (demo_port_open('127.0.0.1', $port)) {
            echo "The bridge is listening on 127.0.0.1:{$port} (pid {$pid}); log " . $shown($service['log']) . ".\n";

            return 0;
        }
        if (!demo_alive($pid)) {
            @unlink($service['pid']);
            fwrite(STDERR, "The bridge refused to start:\n" . demo_tail($service['log']) . "\n");

            return 1;
        }
        usleep(200_000);
    }
    demo_kill($pid);
    @unlink($service['pid']);
    fwrite(STDERR, "The bridge did not listen within 20 s; stopped it.\n");

    return 1;
};

/*
 * bridge-check: proves Path B end to end with real, properly recorded writes.
 *   1. GET /health must say the bridge can sign for this deployment.
 *   2. Audit batches built earlier that this chain has not anchored yet (after a chain reset the new
 *      AuditAnchor expects seq 1 again) are re-anchored in seq order under their stored roots; when there
 *      are none, the next batch of --size audit entries is built.
 *   3. Each batch gets a pending anchor, the bridge signs AuditAnchor.anchorBatch (waiting for the receipt,
 *      so the next batch's contiguity check sees it), and the tx hash is recorded ('submitted').
 *   4. One indexer pass must confirm every one of them from the mined BatchAnchored events; the batches are
 *      then marked anchored.
 *   5. AuditAnchor.verifyEntry must accept a stored proof of the last batch and reject a tampered leaf, and
 *      the batch must still recompute from the audit rows.
 */
$handlers['bridge-check'] = static function () use (&$handlers, $container, $config, $services, $flags, $requireDeployment, $reader, $stop): int {
    $deployment = $requireDeployment();
    $startedHere = false;
    if (demo_running($services['bridge']) === null) {
        if ($handlers['bridge-up']() !== 0) {
            return 1;
        }
        $startedHere = true;
    }
    try {
        $client = ChainBridgeClient::fromConfig($config);
        $health = $client->health();
        printf(
            "Bridge /health: ok=%s chainId=%s block=%s signer=%s deploymentMatches=%s signerIsIssuer=%s problems=[%s]\n",
            var_export($health['ok'] ?? null, true),
            (string) ($health['chainId'] ?? '?'),
            (string) ($health['blockNumber'] ?? '?'),
            (string) ($health['signer'] ?? '?'),
            var_export($health['deploymentMatches'] ?? null, true),
            var_export($health['signerIsIssuer'] ?? null, true),
            implode(', ', array_map('strval', (array) ($health['problems'] ?? []))),
        );
        if (($health['ok'] ?? false) !== true) {
            fwrite(STDERR, "The bridge is not ready to sign.\n");

            return 1;
        }

        $merkle = $container->get(AuditMerkleRepository::class);
        $batches = $container->get(AuditBatchService::class);
        $anchors = $container->get(ChainAnchorRepository::class);

        /**
         * Sends one batch through the bridge; returns its anchor row (submitted), or null (reported) on failure.
         * A failed call is recorded by what it means (review F2): a transaction that may be mined is recorded
         * as submitted, never resent; a root the chain already holds leads to the transaction that anchored it.
         */
        $send = static function (array $batch, array $anchor) use ($client, $batches, $deployment, $reader): ?array {
            try {
                $sent = $client->anchorBatch(
                    (string) $batch['merkle_root'],
                    (int) $batch['from_seq'],
                    (int) $batch['to_seq'],
                    (int) $batch['leaf_count'],
                    true,
                );
            } catch (ChainBridgeException $e) {
                $outcome = $batches->recordBridgeFailure($anchor['id'], $batch, $e, $deployment, $reader());
                fwrite(STDERR, $e->getMessage() . ' => anchor ' . $outcome . "\n");
                if ($outcome === AuditBatchService::OUTCOME_SUBMITTED || $outcome === AuditBatchService::OUTCOME_ALREADY_ANCHORED) {
                    return $anchor;
                }

                return null;
            }
            $batches->recordSubmitted($anchor['id'], (string) $sent['txHash'], is_string($sent['from'] ?? null) ? $sent['from'] : null, $deployment);
            printf(
                "  seq %d-%d: tx %s from %s, %s in block %s (gas %s); anchor %s submitted\n",
                (int) $batch['from_seq'],
                (int) $batch['to_seq'],
                $sent['txHash'],
                (string) ($sent['from'] ?? '?'),
                (string) ($sent['status'] ?? '?'),
                (string) ($sent['blockNumber'] ?? '?'),
                (string) ($sent['gasUsed'] ?? '?'),
                $anchor['id'],
            );

            return $anchor;
        };

        $sent = [];
        $next = (int) $reader()->view($deployment, 'AuditAnchor', 'nextSeq')[0];
        while (($batch = $merkle->batchStartingAt($next)) !== null) {
            if ($batch['status'] === 'voided') {
                fwrite(STDERR, "Batch {$batch['from_seq']}-{$batch['to_seq']} is voided and cannot be re-anchored; "
                    . "the chain cannot continue at seq {$next}.\n");

                return 1;
            }
            $current = $batch['anchor_id'] === null ? null : $anchors->find((string) $batch['anchor_id']);
            $reuse = $current !== null && $current['status'] === 'pending' && $current['genesis_hash'] === $deployment->genesisHash();
            echo "Re-anchoring batch {$batch['from_seq']}-{$batch['to_seq']} (built earlier; this chain expects seq {$next}):\n";
            $anchor = $send($batch, $reuse ? $current : $batches->anchorExisting($deployment, $batch));
            if ($anchor === null) {
                return 1;
            }
            $sent[] = [$batch, $anchor];
            $next = (int) $batch['to_seq'] + 1;
        }
        if ($sent === []) {
            if ($merkle->lastSeq() + 1 !== $next) {
                fwrite(STDERR, "The chain expects audit seq {$next}, but the database has collected up to seq " . $merkle->lastSeq()
                    . " with no batch starting at {$next}: the database and this chain disagree.\n");

                return 1;
            }
            $built = $batches->buildNext($deployment, $flags['size']);
            if ($built === null) {
                echo "Every audit entry is already in a batch; nothing to anchor.\n";

                return 0;
            }
            ['batch' => $batch, 'anchor' => $anchor] = $built;
            echo "Built audit batch seq {$batch['from_seq']}-{$batch['to_seq']} ({$batch['leaf_count']} entries), root {$batch['merkle_root']}:\n";
            if ($send($batch, $anchor) === null) {
                return 1;
            }
            $sent[] = [$batch, $anchor];
        }

        echo "--- index\n";
        if ($handlers['index']() !== 0) {
            return 1;
        }
        foreach ($sent as [$batch, $anchor]) {
            $settled = $anchors->find($anchor['id']);
            if ($settled === null || $settled['status'] !== 'confirmed') {
                fwrite(STDERR, "The indexer did not confirm the anchor of batch {$batch['from_seq']}-{$batch['to_seq']} (status "
                    . ($settled['status'] ?? 'missing') . ', last_error ' . ($settled['last_error'] ?? '-') . ").\n");

                return 1;
            }
            $batches->markAnchored((string) $batch['id'], $anchor['id']);
            echo "Indexer confirmed batch {$batch['from_seq']}-{$batch['to_seq']}: "
                . "block {$settled['block_number']}, event #{$settled['event_id']}.\n";
        }

        [$batch] = $sent[count($sent) - 1];
        $rows = $merkle->auditLogsOfBatch((string) $batch['id']);
        $leaf = (string) $rows[0]['leaf_hash'];
        $proof = json_decode((string) $rows[0]['proof_json'], true);
        $tampered = substr($leaf, 0, -1) . (substr($leaf, -1) === '0' ? '1' : '0');
        $valid = $reader()->view($deployment, 'AuditAnchor', 'verifyEntry', [$leaf, $proof, $batch['merkle_root']])[0];
        $forged = $reader()->view($deployment, 'AuditAnchor', 'verifyEntry', [$tampered, $proof, $batch['merkle_root']])[0];
        $problems = $batches->recheck($merkle->batch((string) $batch['id']) ?? $batch);
        printf(
            "verifyEntry(seq %d leaf, stored proof) = %s; with a tampered leaf = %s; recomputed from the audit rows: %s\n",
            (int) $rows[0]['seq'],
            var_export($valid, true),
            var_export($forged, true),
            $problems === [] ? 'root, leaves and proofs match' : implode(', ', $problems),
        );

        return $valid === true && $forged === false && $problems === [] ? 0 : 1;
    } finally {
        if ($startedHere) {
            $stop('bridge');
        }
    }
};

// ------------------------------------------------------------------ run

foreach ($commands as $command) {
    echo "\n=== chain-demo {$command}\n";
    try {
        $code = $handlers[$command]();
    } catch (RuntimeException | LogicException $e) {
        fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
        $code = 1;
    }
    if ($code !== 0) {
        fwrite(STDERR, "chain-demo: `{$command}` failed; stopping here.\n");
        exit($code);
    }
}
exit(0);
