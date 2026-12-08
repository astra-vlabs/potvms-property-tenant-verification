<?php

declare(strict_types=1);

/*
 * Plans how the demo register goes on a freshly deployed development chain (docs/CHAIN-ARCHITECTURE.md
 * §13 "Demo chain seeding"). Development chain 1337 only; refused in production.
 *
 *   php bin/chain-seed-plan.php                      build storage/chain/seed-plan.json and insert the
 *                                                    matching pending chain_anchors rows
 *   node contracts/scripts/seed-demo.js              execute the plan (writes storage/chain/seed-result.json)
 *   php bin/chain-seed-plan.php --apply=storage/chain/seed-result.json
 *                                                    record the tx hashes (anchors -> 'submitted'); the
 *                                                    indexer then confirms them from the mined events
 *
 * Options: --out=<file> writes the plan elsewhere; --quiet prints only the summary.
 * Idempotent: a chain instance (genesis hash) that already has anchors is never planned again; after a
 * Ganache restart, redeploy (contracts/scripts/deploy.js) and plan again.
 */

use App\Core\ArraySessionStore;
use App\Core\Bootstrap;
use App\Core\Config;
use App\Core\RequestContext;
use App\Services\Chain\ChainDeployment;
use App\Services\Chain\ChainDeploymentException;
use App\Services\Chain\ChainSeedPlanner;

$basePath = dirname(__DIR__);
require $basePath . '/vendor/autoload.php';

$options = getopt('', ['apply:', 'out:', 'quiet', 'help']);
if (isset($options['help'])) {
    echo "Usage: php bin/chain-seed-plan.php [--out=<plan.json>] [--quiet]\n"
        . "       php bin/chain-seed-plan.php --apply=<seed-result.json>\n";
    exit(0);
}

$container = Bootstrap::createContainer($basePath, new ArraySessionStore());
$config = $container->get(Config::class);
if ($config->get('app.env') === 'production') {
    fwrite(STDERR, "Refusing to seed demo chain data in production.\n");
    exit(1);
}
$container->get(RequestContext::class)->setCli('chain-seed-plan');

$relative = static fn (string $path): string => str_starts_with(str_replace('\\', '/', $path), str_replace('\\', '/', $basePath) . '/')
    ? substr(str_replace('\\', '/', $path), strlen(str_replace('\\', '/', $basePath)) + 1)
    : $path;
$resolve = static fn (string $path): string => preg_match('#^([A-Za-z]:)?[\\\\/]#', $path) === 1 ? $path : $basePath . '/' . $path;

try {
    $deployment = ChainDeployment::fromConfig($config);
} catch (ChainDeploymentException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
if (!$deployment->isDevelopmentChain()) {
    fwrite(STDERR, "The demo seed uses the public Ganache keys: development chain 1337 only.\n");
    exit(1);
}
echo "=== DEVELOPMENT CHAIN 1337: public Ganache test keys, no real value ===\n";
printf("Deployment: chain %d, genesis %s, deploy block %d\n", $deployment->chainId(), $deployment->genesisHash(), $deployment->deployBlock());

$planner = $container->get(ChainSeedPlanner::class);

// ------------------------------------------------------------------ --apply
if (isset($options['apply'])) {
    $file = $resolve((string) $options['apply']);
    $text = is_file($file) ? file_get_contents($file) : false;
    $result = $text === false ? null : json_decode($text, true);
    if (!is_array($result)) {
        fwrite(STDERR, 'Cannot read the seed result ' . $relative($file) . "\n");
        exit(1);
    }
    try {
        $counts = $planner->apply($deployment, $result);
    } catch (ChainDeploymentException | InvalidArgumentException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }
    printf(
        "Applied %s: %d submitted, %d resubmitted (a later attempt after a recorded failure), %d failed, %d unchanged, %d not run, %d unknown.\n",
        $relative($file),
        $counts['submitted'],
        $counts['resubmitted'],
        $counts['failed'],
        $counts['unchanged'],
        $counts['not_run'],
        $counts['unknown'],
    );
    echo "The indexer confirms submitted anchors from the mined events (node indexer).\n";
    exit($counts['failed'] > 0 ? 1 : 0);
}

// ------------------------------------------------------------------ plan
$out = $resolve((string) ($options['out'] ?? 'storage/chain/seed-plan.json'));
try {
    $outcome = $planner->plan($deployment);
} catch (ChainDeploymentException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}

if ($outcome['status'] === 'already_planned') {
    echo 'Already planned for this chain: ' . $outcome['anchors'] . ' anchors (';
    $parts = [];
    foreach ($outcome['statuses'] ?? [] as $status => $n) {
        $parts[] = $status . ' ' . $n;
    }
    echo implode(', ', $parts) . "). Nothing changed.\n";
    $existing = is_file($out) ? json_decode((string) file_get_contents($out), true) : null;
    if (!is_array($existing) || ($existing['genesisHash'] ?? null) !== $deployment->genesisHash()) {
        echo 'Note: ' . $relative($out) . " is missing or for another chain. Redeploy (new genesis) to plan again.\n";
    }
    exit(0);
}

$plan = $outcome['plan'];
if (!is_dir(dirname($out))) {
    mkdir(dirname($out), 0775, true);
}
file_put_contents($out, json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");

echo 'Planned ' . $plan['counts']['steps'] . ' steps (' . $outcome['anchors'] . " pending anchors inserted):\n";
foreach ($plan['counts']['byAction'] as $action => $n) {
    printf("  %-22s %4d\n", $action, $n);
}
echo 'Skipped ' . $plan['counts']['skipped'] . " record(s) that cannot be anchored honestly (they stay \"not anchored (pre-chain)\"):\n";
if (!isset($options['quiet'])) {
    foreach ($plan['skipped'] as $skip) {
        printf("  %-12s %-22s %s\n", $skip['recordType'], (string) ($skip['reference'] ?? ''), $skip['reason']);
    }
}
echo 'Wrote ' . $relative($out) . "\n";
echo "Next: node contracts/scripts/seed-demo.js, then php bin/chain-seed-plan.php --apply=storage/chain/seed-result.json\n";
