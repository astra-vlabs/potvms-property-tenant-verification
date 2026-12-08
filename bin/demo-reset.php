<?php

declare(strict_types=1);

/*
 * Demo reset (POTVMS-blockchain-prompt.md, deliverable 9): ONE command that resets the development chain,
 * redeploys, reseeds and reindexes, so the defence demo (docs/DEMO-SCRIPT.md) is repeatable under pressure.
 * Development only: refused with APP_ENV=production, on any chain id but 1337, and when CHAIN_RPC_URL is not a
 * local http URL. Built from bin/chain-demo.php's commands (docs/CHAIN-ARCHITECTURE.md §14, §19).
 *
 *   php bin/demo-reset.php               a new chain instance with the demo register, bridge and indexer running
 *   php bin/demo-reset.php --db --yes    ALSO drop and rebuild the database (migrate --fresh --seed): every record
 *                                        made since, in the database the configuration names, is DELETED
 *   php bin/demo-reset.php --resume      continue the last reset from the step that failed (same chain instance)
 *   php bin/demo-reset.php --check       the preflight checks only; changes nothing
 *   php bin/demo-reset.php --verbose     relay every line of the tools it runs (always kept in the log)
 *
 * The chain layer must be on for the processes you demo with, so run it with the same environment as the app,
 * e.g. POTVMS_ENV_FILE pointing at your chain overlay (docs/CHAIN-E2E.md §3). Everything it keeps lives in the
 * chain state directory (the directory of CHAIN_DEPLOYMENT_PATH, storage/chain by default): its progress in
 * demo-reset.json and the full output of every tool in demo-reset.log.
 *
 * Steps (each timed; the first failure stops the run, says why, and --resume continues from there: it skips
 * the steps that finished and runs the failed or interrupted one, e.g. after Ctrl+C, again from its start):
 *   1 preflight  the refusals above, CHAIN_ENABLED, CHAIN_BRIDGE_SECRET, Node and the three node_modules, the
 *                compiled contracts, the database (reachable and migrated, unless --db rebuilds it)
 *   2 stop       chain-demo down: the indexer, the bridge and Ganache that this instance started
 *   3 database   (--db --yes only) php database/migrate.php --create-database --fresh --seed
 *   4 chain      chain-demo fresh --persist: a NEW persisted chain (the old one is discarded), the contracts, the
 *                Node settings, the demo register seeded on chain, one indexer pass, and every audit Merkle
 *                batch re-anchored through the bridge. A resume of this step starts it again from a new instance:
 *                a half-seeded one may hold a mined step its seed result never recorded
 *   5 prune      the anchors of every other (dead) chain instance, with the tenancy and ZRP step details that
 *                hang off them; audit Merkle batches and the anchors they point at are kept. It runs after the
 *                new instance exists, so an interrupted reset never leaves a live chain without its anchors.
 *                Audited as chain.demo.prune (counts only)
 *   6 services   chain-demo bridge-up indexer-up
 *   7 apply      php bin/worker.php --once until every confirmed anchor is applied (ChainSyncService)
 *   8 integrity  INTEGRITY_FORCE=1 php bin/cron.php integrity-check: today's heartbeat, on the new instance
 *   9 ready      the summary: chain, anchors, integrity, URLs, demo accounts and their wallets, MetaMask
 *
 * Idempotent: every run ends in the same state (a new instance holding the same demo register). Exit codes:
 * 0 ready, 1 a step failed, 2 usage (including --db without --yes).
 */

use App\Core\ArraySessionStore;
use App\Core\Bootstrap;
use App\Core\Config;
use App\Core\Database;
use App\Core\RequestContext;
use App\Core\Router;
use App\Repositories\IntegrityRepository;
use App\Services\Chain\ChainDeployment;
use App\Services\Chain\ChainDeploymentException;
use App\Services\Chain\ChainMode;
use App\Services\Chain\ChainReader;
use App\Services\Chain\ChainRpcException;
use App\Services\Chain\ChainUnavailableException;
use App\Services\Chain\DemoResetService;

$basePath = dirname(__DIR__);
require $basePath . '/vendor/autoload.php';

$usage = "Usage: php bin/demo-reset.php [--db --yes] [--resume] [--check] [--verbose]\n"
    . "  (see the header of bin/demo-reset.php; the defence walkthrough is docs/DEMO-SCRIPT.md)\n";
$opts = ['db' => false, 'yes' => false, 'resume' => false, 'check' => false, 'verbose' => false];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--help' || $arg === '-h') {
        echo $usage;
        exit(0);
    }
    $name = str_starts_with($arg, '--') ? substr($arg, 2) : '';
    if (!array_key_exists($name, $opts)) {
        fwrite(STDERR, "Unknown argument \"{$arg}\".\n" . $usage);
        exit(2);
    }
    $opts[$name] = true;
}
if ($opts['yes'] && !$opts['db']) {
    fwrite(STDERR, "--yes only confirms --db.\n" . $usage);
    exit(2);
}

$container = Bootstrap::createContainer($basePath, new ArraySessionStore());
$config = $container->get(Config::class);
$container->get(RequestContext::class)->setCli('demo-reset');

// ------------------------------------------------------------------ paths and output

$normalise = static fn (string $path): string => rtrim(str_replace('\\', '/', $path), '/');
$stateDir = $normalise(dirname((string) $config->get('chain.deployment_path')));
$stateFile = $stateDir . '/demo-reset.json';
$logFile = $stateDir . '/demo-reset.log';
$shown = static function (string $path) use ($basePath, $normalise): string {
    $path = $normalise($path);
    $root = $normalise($basePath) . '/';

    return strncasecmp($path, $root, strlen($root)) === 0 ? substr($path, strlen($root)) : $path;
};
$rpcUrl = (string) $config->get('chain.rpc_url', 'http://127.0.0.1:8545');
$dbName = (string) $config->get('database.name', '');

/** Lines of the tools' output worth showing on the console (everything goes to the log). */
const DEMO_RESET_HIGHLIGHTS = '/^(=== chain-demo|Ganache is up|Deployer|Planned|Applied|Indexer confirmed|verifyEntry|'
    . 'The bridge is listening|The indexer is following|Dropped all tables|Applied \d+ migration|Nothing to migrate|'
    . 'Demo password|\[[0-9: -]+\] chain:|\[ ok \]|\[FAIL\]|Anchors on this chain|  total|Role grants|Refus|'
    . '.*failed(?! \d)|.*Error|.*error:|NOTE:)/';

/**
 * Runs a PHP or Node tool in the foreground with this process's environment (plus $extraEnv), appending every
 * line to the log and relaying the notable ones (all of them with --verbose). Returns [exit code, last lines].
 *
 * @param list<string> $cmd
 * @param array<string, string> $extraEnv
 * @return array{0: int, 1: list<string>}
 */
$run = static function (array $cmd, array $extraEnv = []) use ($basePath, $logFile, $opts): array {
    $env = $extraEnv === [] ? null : array_merge(getenv(), $extraEnv);
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $log = fopen($logFile, 'ab');
    if ($log === false) {
        throw new RuntimeException('Cannot write the log ' . $logFile);
    }
    fwrite($log, "\n[" . date('c') . '] $ ' . implode(' ', array_map(
        static fn (string $part): string => str_replace(str_replace('\\', '/', $basePath) . '/', '', str_replace('\\', '/', $part)),
        $cmd,
    )) . "\n");
    $process = proc_open($cmd, [0 => ['file', $null, 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $basePath, $env);
    if (!is_resource($process)) {
        fclose($log);
        throw new RuntimeException('Could not run ' . basename($cmd[1] ?? $cmd[0]));
    }
    $tail = [];
    while (($line = fgets($pipes[1])) !== false) {
        fwrite($log, $line);
        $line = rtrim($line, "\r\n");
        $tail[] = $line;
        if (count($tail) > 30) {
            array_shift($tail);
        }
        if ($opts['verbose'] || preg_match(DEMO_RESET_HIGHLIGHTS, $line) === 1) {
            echo '    ' . $line . "\n";
        }
    }
    fclose($pipes[1]);
    $code = proc_close($process);
    fwrite($log, '[exit ' . $code . "]\n");
    fclose($log);

    return [$code, $tail];
};

$chainDemo = static fn (string ...$args): array => $run([PHP_BINARY, $basePath . '/bin/chain-demo.php', ...$args]);

/**
 * [chain id, head, genesis] of the node, or null when it does not answer.
 *
 * @return array{0: int, 1: int, 2: string}|null
 */
$probe = static function () use ($rpcUrl): ?array {
    try {
        $reader = new ChainReader($rpcUrl, 2000);

        return [$reader->chainId(), $reader->blockNumber(), $reader->genesisHash()];
    } catch (ChainUnavailableException | ChainRpcException) {
        return null;
    }
};

// ------------------------------------------------------------------ progress (demo-reset.json)

/** @return array<string, mixed>|null */
$readState = static function () use ($stateFile): ?array {
    $data = is_file($stateFile) ? json_decode((string) file_get_contents($stateFile), true) : null;

    return is_array($data) ? $data : null;
};
$writeState = static function (array $state) use ($stateFile): void {
    file_put_contents($stateFile, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
};

// ------------------------------------------------------------------ 1 preflight

/**
 * Every refusal and missing piece, in plain words (an empty list: ready to run).
 *
 * @return list<string>
 */
$preflight = static function () use ($config, $container, $basePath, $rpcUrl, $opts, $dbName): array {
    $problems = [];
    if ($config->get('app.env') === 'production') {
        return ['APP_ENV is production: the demo reset is a development tool and never runs there.'];
    }
    $chainId = (int) $config->get('chain.chain_id', 1337);
    if ($chainId !== ChainDeployment::DEV_CHAIN_ID) {
        return ["CHAIN_ID is {$chainId}: the demo reset runs the development chain 1337 only (its keys are public)."];
    }
    $rpc = parse_url($rpcUrl);
    if (($rpc['scheme'] ?? '') !== 'http' || !in_array(strtolower((string) ($rpc['host'] ?? '')), ['127.0.0.1', 'localhost'], true)) {
        return ['CHAIN_RPC_URL must be a local http URL (e.g. http://127.0.0.1:8545): the reset starts Ganache on this machine.'];
    }
    $mode = $container->get(ChainMode::class);
    if (!$mode->configured()) {
        $problems[] = 'CHAIN_ENABLED is false for this configuration, so the app, the worker and the integrity check would ignore the chain. '
            . 'Run with POTVMS_ENV_FILE pointing at your chain overlay (docs/CHAIN-E2E.md §3).';
    } elseif (($why = $mode->guardProblem()) !== null) {
        $problems[] = 'The chain guard refuses this configuration: ' . $why;
    }
    if (strlen((string) $config->get('chain.bridge_secret', '')) < 32) {
        $problems[] = 'CHAIN_BRIDGE_SECRET is missing or shorter than 32 characters (config/env.php; docs/CHAIN-E2E.md §3).';
    }
    exec('node --version 2>&1', $nodeOut, $nodeCode);
    if ($nodeCode !== 0) {
        $problems[] = 'Node is not on the PATH (Node 22 or later: the chain, the bridge and the indexer run on it).';
    }
    // Check a file each tool actually runs, not just its folder: an interrupted `npm ci` (network drop,
    // antivirus quarantine) leaves the package folder behind without its entry points.
    $required = [
        'bridge/node_modules/ganache/package.json',
        'bridge/node_modules/ethers/package.json',
        'indexer/node_modules/mysql2/package.json',
        'contracts/node_modules/hardhat/internal/cli/bootstrap.js',
        'contracts/node_modules/@nomicfoundation/hardhat-toolbox/package.json',
    ];
    foreach ($required as $file) {
        if (!is_file($basePath . '/' . $file)) {
            $package = strtok($file, '/');
            $problems[] = "{$file} is missing (an incomplete npm install): in {$package}/ delete node_modules and run `npm ci`.";
        }
    }
    if (!is_file($basePath . '/contracts/artifacts/contracts/POTVMSRegistry.sol/POTVMSRegistry.json')) {
        $problems[] = 'The contracts are not compiled: run `npx hardhat compile` in contracts/.';
    }
    try {
        $db = $container->get(Database::class);
        $migrated = (int) $db->fetchValue(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
            ['chain_anchors'],
        ) === 1;
        if (!$migrated && !$opts['db']) {
            $problems[] = "The database {$dbName} has no chain tables: run php database/migrate.php, or rebuild it with --db --yes.";
        }
    } catch (Throwable) {
        if (!$opts['db']) {
            $problems[] = "The database {$dbName} cannot be reached (is MariaDB running?), or does not exist yet (--db --yes creates it).";
        }
    }

    return $problems;
};

// ------------------------------------------------------------------ the steps

$state = [];
$steps = [];

$steps['stop'] = static function () use ($chainDemo): ?string {
    [$code] = $chainDemo('down');

    return $code === 0 ? null : 'chain-demo down failed: see the log.';
};

$steps['database'] = static function () use ($run, $basePath, $opts): ?string {
    if (!$opts['db']) {
        echo "    (skipped: the database is kept; --db --yes rebuilds it)\n";

        return null;
    }
    [$code] = $run([PHP_BINARY, $basePath . '/database/migrate.php', '--create-database', '--fresh', '--seed']);

    return $code === 0 ? null : 'migrate --fresh --seed failed: see the log.';
};

$steps['chain'] = static function () use ($chainDemo, &$state, $probe): ?string {
    // Always a NEW instance, on a resume too: an instance whose seeding was interrupted may hold a transaction
    // that was mined but never recorded in the seed result, and seed-demo.js would send that step again
    // (PropertyExists). Discarding it costs half a minute; its anchors are orphaned and pruned next.
    [$code] = $chainDemo('fresh', '--persist');
    $node = $probe();
    if ($node !== null) {
        $state['genesis'] = $node[2];
    }

    return $code === 0 ? null : 'chain-demo fresh --persist failed: see the log.';
};

$steps['prune'] = static function () use ($container, &$state, $probe): ?string {
    $node = $probe();
    if ($node === null) {
        return 'The chain does not answer, so it is unclear which instance is running: nothing pruned.';
    }
    $result = $container->get(DemoResetService::class)->pruneDeadInstances($node[2]);
    $parts = [];
    foreach ($result['by_status'] as $status => $n) {
        $parts[] = "{$status} {$n}";
    }
    printf(
        "    pruned %d anchor(s) of dead chain instances%s; %d tenancy and %d ZRP step detail(s); kept %d for audit batches\n",
        $result['anchors'],
        $parts === [] ? '' : ' (' . implode(', ', $parts) . ')',
        $result['tenancy_intents'],
        $result['zrp_steps'],
        $result['kept_for_batches'],
    );
    $state['genesis'] = $node[2];

    return null;
};

$steps['services'] = static function () use ($chainDemo): ?string {
    [$code] = $chainDemo('bridge-up', 'indexer-up');

    return $code === 0 ? null : 'chain-demo bridge-up indexer-up failed: see the log.';
};

$steps['apply'] = static function () use ($run, $basePath, $container, $probe): ?string {
    $node = $probe();
    if ($node === null) {
        return 'The chain does not answer.';
    }
    $service = $container->get(DemoResetService::class);
    $left = $service->instanceSummary($node[2])['unapplied'];
    $stalled = 0;
    for ($pass = 1; $pass <= 15 && $left > 0; $pass++) {
        [$code] = $run([PHP_BINARY, $basePath . '/bin/worker.php', '--once']);
        if ($code !== 0) {
            return "worker pass {$pass} failed: see the log (and storage/logs).";
        }
        $now = $service->instanceSummary($node[2])['unapplied'];
        $stalled = $now < $left ? 0 : $stalled + 1;
        $left = $now;
        echo "    worker pass {$pass}: {$left} confirmed anchor(s) left to apply\n";
        if ($stalled >= 3) {
            break;
        }
    }

    return $left === 0 ? null : "{$left} confirmed anchor(s) are still not applied after the worker passes: see /admin/chain/integrity.";
};

$steps['integrity'] = static function () use ($run, $basePath): ?string {
    [$code] = $run([PHP_BINARY, $basePath . '/bin/cron.php', 'integrity-check'], ['INTEGRITY_FORCE' => '1']);

    return $code === 0 ? null : 'The integrity check did not run: see the log.';
};

// ------------------------------------------------------------------ 9 ready

$ready = static function (float $total) use ($container, $config, $probe, $shown, $logFile, $dbName, $rpcUrl): void {
    $node = $probe();
    $summary = $node === null ? null : $container->get(DemoResetService::class)->instanceSummary($node[2]);
    $check = $container->get(IntegrityRepository::class)->latestFinished();
    $appUrl = rtrim((string) $config->get('app.url', 'http://localhost:8000'), '/');
    $answering = false;
    $context = stream_context_create(['http' => ['timeout' => 3, 'ignore_errors' => true, 'method' => 'GET']]);
    $probeApp = @file_get_contents($appUrl . '/login', false, $context);
    if ($probeApp !== false && isset($http_response_header[0]) && preg_match('#\s200\s#', (string) $http_response_header[0]) === 1) {
        $answering = true;
    }
    $router = $container->get(Router::class);
    $pages = [];
    $demoPages = [
        '/admin/chain' => 'chain health dashboard (admin)',
        '/admin/chain/explorer' => 'block explorer (admin)',
        '/admin/chain/integrity' => 'integrity panel, Simulate tampering, heartbeat (admin)',
        '/admin/chain/network' => 'attestation network graph (admin)',
        '/council' => 'council endorsements (council@hararecity.test)',
        '/account/wallet' => 'link a wallet (every role)',
        '/tenant/certificates' => 'provenance timeline and the public verify link (tenant)',
    ];
    foreach ($demoPages as $path => $what) {
        try {
            $router->match('GET', $path);
            $pages[] = sprintf('    %-24s %s', $path, $what);
        } catch (Throwable) {
            // not built in this checkout: not listed
        }
    }

    echo "\n=== POTVMS demo is READY (" . sprintf('%.0f s', $total) . ")\n";
    echo '  Chain       development chain 1337 at ' . $rpcUrl
        . ($node === null ? ' (NOT answering)' : ", block {$node[1]}, genesis " . substr($node[2], 0, 10) . '…' . substr($node[2], -4)) . "\n";
    if ($summary !== null) {
        $parts = [];
        foreach ($summary['by_status'] as $status => $n) {
            $parts[] = "{$status} {$n}";
        }
        echo '  Anchors     ' . implode(', ', $parts) . ($summary['unapplied'] > 0 ? "; {$summary['unapplied']} not applied yet" : '; all applied')
            . ($summary['apply_errors'] > 0 ? "; {$summary['apply_errors']} with an apply error" : '') . "\n";
    }
    if ($check !== null) {
        printf(
            "  Integrity   %s: %d records checked, %d mismatches, %d pending anchors (%s)\n",
            strtoupper((string) $check['status']),
            (int) $check['records_checked'],
            (int) $check['mismatches_found'],
            (int) $check['pending_anchors'],
            (string) $check['run_at'],
        );
    }
    echo "  Database    {$dbName}\n";
    echo '  App         ' . $appUrl . ($answering ? ' (answering)' : '  NOT answering: start it with  php -S '
        . (string) parse_url($appUrl, PHP_URL_HOST) . ':' . (int) (parse_url($appUrl, PHP_URL_PORT) ?? 80) . ' -t public public/index.php') . "\n";
    echo "  Worker      keep  php bin/worker.php  running (same environment): it applies chain events and sends anchors\n";
    if ($pages !== []) {
        echo "  Pages\n" . implode("\n", $pages) . "\n";
    }
    echo "  Accounts    password Demo-Pass-2026; MetaMask account = the Ganache -d index (docs/METAMASK-SETUP.md)\n";
    $demoAccounts = [
        ['admin@potvms.test', 'platform admin, deployer', 0],
        ['council@hararecity.test', 'council endorser', 1],
        ['landlord@kopje.test', 'Landlord A (Kopje)', 2],
        ['chipo.landlord@potvms.test', 'Landlord B', 3],
        ['tendai@potvms.test', 'Tenant A', 4],
        ['farai.mazarura@inbox.test', 'Tenant B', 5],
        ['verifier@cbz.test', 'bank verifier, level 2', 6],
        ['officer@zrp.test', 'ZRP officer', 7],
        ['supervisor@zrp.test', 'ZRP supervisor', 8],
        ['auditor@oversight.test', 'oversight auditor', 9],
    ];
    foreach ($demoAccounts as [$email, $role, $index]) {
        printf("    %-28s %-26s wallet %d\n", $email, $role, $index);
    }
    echo "  MetaMask    this is a NEW chain: for every demo account, Settings > Advanced > Clear activity tab data\n"
        . "              (otherwise its transactions fail on a stale nonce). Time travel (evm_*) is command-line only.\n";
    echo "  Stop        php bin/chain-demo.php down        Log  " . $shown($logFile) . "\n";
};

// ------------------------------------------------------------------ run

echo "=== POTVMS demo reset: DEVELOPMENT CHAIN 1337 (public Ganache test keys, no real value)\n";
echo "    database {$dbName}, chain {$rpcUrl}, bridge " . (string) $config->get('chain.bridge_url') . ', state ' . $shown($stateDir) . "\n";

$problems = $preflight();
if ($problems !== []) {
    fwrite(STDERR, "Refusing to reset:\n  - " . implode("\n  - ", $problems) . "\n");
    exit(1);
}
if ($opts['db'] && !$opts['yes']) {
    fwrite(STDERR, "\n  !!! --db DROPS EVERY TABLE of the database \"{$dbName}\" and loads the demo data again. !!!\n"
        . "  Every record made since the last seed (registrations, tenancies, certificates, audit entries) is lost.\n"
        . "  If that is what you want:  php bin/demo-reset.php --db --yes\n");
    exit(2);
}
if ($opts['check']) {
    echo "Preflight: ready. (--check changes nothing)\n";
    exit(0);
}
if (!is_dir($stateDir)) {
    mkdir($stateDir, 0775, true);
}

$order = ['stop', 'database', 'chain', 'prune', 'services', 'apply', 'integrity'];
$previous = $readState();
$done = [];
if ($opts['resume']) {
    // The step that failed, or the one that was running when the reset was interrupted (Ctrl+C, a closed window).
    $interrupted = $previous === null || ($previous['finished'] ?? false) === true
        ? null : ($previous['failed'] ?? $previous['running'] ?? null);
    if (!is_string($interrupted) || !in_array($interrupted, $order, true)) {
        fwrite(STDERR, "Nothing to resume: the last reset finished (or none ran). Run php bin/demo-reset.php.\n");
        exit(1);
    }
    if ((bool) ($previous['db'] ?? false) !== $opts['db']) {
        fwrite(STDERR, 'The last reset ran ' . (($previous['db'] ?? false) ? 'with' : 'without') . " --db: resume it with the same options.\n");
        exit(2);
    }
    // Past the chain step, the steps must run against the instance that step made: the persisted chain comes
    // back with `up --persist` (after a reboot, say), and anything else is refused rather than mixed.
    if (array_search($interrupted, $order, true) > array_search('chain', $order, true)) {
        $node = $probe();
        if ($node === null) {
            echo "    the chain is not running: bringing the persisted instance back (chain-demo up --persist)\n";
            $chainDemo('up', '--persist');
            $node = $probe();
        }
        if ($node === null || ($previous['genesis'] ?? null) !== $node[2]) {
            fwrite(STDERR, "The chain the last reset made is gone or was replaced: resuming would mix two instances.\n"
                . "Run a full reset instead: php bin/demo-reset.php" . ($opts['db'] ? ' --db --yes' : '') . "\n");
            exit(1);
        }
    }
    $state = $previous;
    $state['resume_at'] = $interrupted;
    unset($state['failed'], $state['error'], $state['running']);
    // `services` always runs again: it is idempotent, and after a reboot the bridge and indexer are gone.
    $done = array_values(array_diff(array_intersect($order, (array) ($previous['completed'] ?? [])), ['services']));
    echo '    resuming: ' . ($done === [] ? 'no step had finished' : implode(', ', $done) . ' already done')
        . "; continuing at {$interrupted}\n";
} else {
    $state = ['started_at' => date('c'), 'db' => $opts['db'], 'completed' => ['preflight'], 'finished' => false];
    @file_put_contents($logFile, '[' . date('c') . "] demo reset started\n");
}
$writeState($state);

$started = microtime(true);
$timings = [];
foreach ($order as $i => $name) {
    if (in_array($name, $done, true)) {
        continue;
    }
    printf("\n[%d/%d] %s\n", $i + 2, count($order) + 2, $name);
    $state['running'] = $name;
    $writeState($state);
    $t0 = microtime(true);
    try {
        $error = $steps[$name]();
    } catch (Throwable $e) {
        $error = get_class($e) . ': ' . $e->getMessage();
    }
    $timings[$name] = microtime(true) - $t0;
    unset($state['running']);
    if ($error !== null) {
        $state['failed'] = $name;
        $state['error'] = $error;
        unset($state['resume_at']);
        $writeState($state);
        fwrite(STDERR, sprintf("\nStep \"%s\" failed after %.1f s: %s\n", $name, $timings[$name], $error));
        fwrite(STDERR, 'Full output: ' . $shown($logFile) . "\nFix the cause, then continue with:  php bin/demo-reset.php --resume"
            . ($opts['db'] ? ' --db --yes' : '') . "\n");
        exit(1);
    }
    printf("    done in %.1f s\n", $timings[$name]);
    $state['completed'][] = $name;
    unset($state['failed'], $state['error']);
    $writeState($state);
}
$state['finished'] = true;
$state['finished_at'] = date('c');
$state['seconds'] = array_map(static fn (float $s): float => round($s, 1), $timings);
unset($state['resume_at']);
$writeState($state);

$total = microtime(true) - $started;
echo "\nTimings: " . implode(', ', array_map(
    static fn (string $name, float $s): string => sprintf('%s %.1f s', $name, $s),
    array_keys($timings),
    array_values($timings),
)) . "\n";
$ready($total);
exit(0);
