<?php

declare(strict_types=1);

/*
 * The end-to-end chain run against YOUR running development environment (docs/CHAIN-E2E.md): every chain flow of
 * POTVMS through the real app, bridge, indexer and worker, each attestation signed by the acting demo account's
 * own wallet with the MetaMask stand-in (contracts/scripts/wallet-sim.js). The same steps run in a private
 * sandbox as tests/Integration/Chain/ChainEndToEndTest.php.
 *
 *   php bin/chain-e2e.php [--app=http://localhost:8000] [--steps=binding,property,…] [--reset] [--report=<file>]
 *
 * Needs, all with the chain layer ON for this process and the app (CHAIN_ENABLED; e.g. POTVMS_ENV_FILE pointing at
 * an overlay of config/env.php, see docs/CHAIN-E2E.md):
 *   - the database migrated (php database/migrate.php) and seeded (php database/seed.php);
 *   - php bin/chain-demo.php fresh --persist, then bridge-up indexer-up (the outage step restarts the SAME chain,
 *     so it must be persisted);
 *   - the app served at --app (php -S localhost:8000 -t public public/index.php), with the same environment.
 * It runs the worker itself (one pass at a time: php bin/worker.php --once), so it can check what MySQL says
 * between the indexer's confirmation and chain-sync (TC29).
 *
 * Steps (default: all, in this order): binding property tenancy certificate tamper zrp audit revoked outage expired.
 * --reset: the outage step then also restarts the chain as a NEW instance (fresh --persist, bridge-up,
 * indexer-up) and checks the recovery. `expired` moves the chain's clock forward for good (evm_increaseTime),
 * so it runs last and the chain should be thrown away afterwards (chain-demo down / fresh).
 *
 * It creates demo records (a property "E2E-…", a tenancy for tendai@potvms.test, certificates, a ZRP request)
 * and re-links verifier@cbz.test's wallet by signature. They are NOT deleted afterwards: the chain holds their
 * anchors, and a register row deleted behind an anchor is exactly what the integrity check reports (record_missing).
 * They show on Tendai's dashboard and in the cost figures until `php bin/demo-reset.php --db --yes`, which every
 * demonstration starts with (docs/DEMO-SCRIPT.md). Development only: refused when APP_ENV=production, when
 * the chain layer is off, and on any chain but 1337. Writes the report to e2e-report.json in the chain state directory
 * (the directory of CHAIN_DEPLOYMENT_PATH: storage/chain by default, as bin/chain-demo.php).
 */

use App\Core\Bootstrap;
use App\Core\Config;
use App\Database\MigrationRunner;
use App\Services\Chain\ChainMode;
use Tests\Support\ChainE2E\Scenario;
use Tests\Support\ChainE2E\Target;

$basePath = dirname(__DIR__);
require $basePath . '/vendor/autoload.php';

$options = getopt('', ['app:', 'steps:', 'reset', 'report:', 'help']);
if (isset($options['help'])) {
    echo "Usage: php bin/chain-e2e.php [--app=<url>] [--steps=" . implode(',', Scenario::STEPS) . "] [--reset] [--report=<file>]\n";
    exit(0);
}
if (!class_exists(Scenario::class)) {
    fwrite(STDERR, "The end-to-end run needs the development autoloader (composer install without --no-dev).\n");
    exit(1);
}

$container = Bootstrap::createContainer($basePath);
$config = $container->get(Config::class);
$mode = $container->get(ChainMode::class);
if ($config->get('app.env') === 'production') {
    fwrite(STDERR, "Refusing: bin/chain-e2e.php is a development tool (APP_ENV=production).\n");
    exit(1);
}
if (!$mode->enabled() || !$mode->devChain()) {
    fwrite(STDERR, "Refusing: the chain layer must be on (CHAIN_ENABLED) against the development chain 1337 for this process "
        . "and for the app. See docs/CHAIN-E2E.md.\n");
    exit(1);
}

$steps = isset($options['steps']) ? array_values(array_filter(explode(',', (string) $options['steps']))) : Scenario::STEPS;
// bin/chain-demo.php keeps its files next to deployment.json (storage/chain by default; a second instance's elsewhere).
$stateDir = dirname((string) $config->get('chain.deployment_path'));
$pidFile = $stateDir . '/ganache.pid';
$persisted = is_file($pidFile) && str_contains((string) file_get_contents($pidFile), 'persisted');
if (in_array('outage', $steps, true) && !$persisted) {
    fwrite(STDERR, "The outage step restarts the SAME chain: start it persisted first (php bin/chain-demo.php fresh --persist, "
        . "then bridge-up indexer-up), or leave out --steps=outage.\n");
    exit(1);
}

$demo = static function (string ...$commands) use ($basePath): void {
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($basePath . '/bin/chain-demo.php') . ' '
        . implode(' ', array_map('escapeshellarg', $commands)), $code);
    if ($code !== 0) {
        throw new RuntimeException('php bin/chain-demo.php ' . implode(' ', $commands) . " failed (exit {$code}).");
    }
};

$env = [];
foreach (getenv() as $name => $value) {
    $env[(string) $name] = (string) $value;
}
$target = new Target(
    basePath: $basePath,
    appUrl: rtrim((string) ($options['app'] ?? $config->get('app.url', 'http://localhost:8000')), '/'),
    rpcUrl: (string) $config->get('chain.rpc_url'),
    deploymentPath: (string) $config->get('chain.deployment_path'),
    env: $env,
    pdo: MigrationRunner::connect((array) $config->get('database')),
    demoMode: $mode->demoMode(),
    stopChain: static fn () => $demo('chain-down'),
    startChain: static fn () => $demo('up', '--persist'),
    // A NEW chain instance: fresh --persist (down, discard, up, deploy, env, seed, index, bridge-check, status),
    // then the bridge and the following indexer again.
    resetChain: static function () use ($demo): void {
        $demo('fresh', '--persist');
        $demo('bridge-up', 'indexer-up');
    },
);

$failures = 0;
$scenario = new Scenario(
    $target,
    static function (bool $ok, string $what) use (&$failures): void {
        $failures += $ok ? 0 : 1;
        if (!$ok) {
            fwrite(STDERR, $what . "
");
            throw new RuntimeException('check failed');
        }
    },
    static function (string $line): void {
        echo $line . "\n";
    },
);
echo "=== DEVELOPMENT CHAIN 1337: public Ganache test keys, no real value ===\n";
echo 'POTVMS end-to-end chain run against ' . $target->appUrl . ', chain ' . $target->rpcUrl . ($target->demoMode ? ' (demo mode)' : '') . "\n";
$report = null;
$error = null;
try {
    $report = $scenario->run($steps, ['reset' => isset($options['reset'])]);
} catch (Throwable $e) {
    $error = $e;
}

$file = (string) ($options['report'] ?? $stateDir . '/e2e-report.json');
$written = $report ?? ['error' => $error?->getMessage()];
file_put_contents($file, json_encode($written, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
if ($error !== null) {
    fwrite(STDERR, "\nSTOPPED: " . $error->getMessage() . "\n");
    if ($error->getMessage() !== 'check failed') {
        fwrite(STDERR, $error->getTraceAsString() . "\n");
    }
    exit(1);
}
$count = count($report['checks']);
echo "\nAll {$count} checks passed. Report: {$file}\n";
echo "The run's records (an E2E property, a tenancy and certificates for tendai@potvms.test, a ZRP request) stay in the\n"
    . "register, because the chain holds their anchors. Before a demonstration: php bin/demo-reset.php --db --yes\n";
exit(0);
