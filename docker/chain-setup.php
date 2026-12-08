<?php

declare(strict_types=1);

/*
 * Docker, profile "chain": the one-shot chain-setup service (docs/setup-docker.md). It runs after the app has
 * migrated and loaded the demo data, against the ganache service:
 *   1. waits until the chain answers as the development chain 1337;
 *   2. php bin/chain-demo.php deploy seed index status (chain-demo's container service mode): the contracts,
 *      the demo register on chain, one indexer pass. Each is idempotent, so a later `up` with the same volumes
 *      finds everything in place and only checks it; a new chain volume gets a new deployment and seed;
 *   3. switches the blockchain layer on for the app, the worker and the scheduler (docker/make-env.php --chain=on).
 * The bridge and the indexer services start once this has succeeded; the worker then applies the confirmed
 * anchors and sends the audit batches.
 */

use App\Core\Config;
use App\Services\Chain\ChainDeployment;
use App\Services\Chain\ChainReader;
use App\Services\Chain\ChainRpcException;
use App\Services\Chain\ChainUnavailableException;

$basePath = dirname(__DIR__);
require $basePath . '/vendor/autoload.php';

$config = Config::load($basePath . '/config');
$rpcUrl = (string) $config->get('chain.rpc_url');
echo "=== chain-setup: DEVELOPMENT CHAIN 1337 (public Ganache test keys, no real value) at {$rpcUrl}\n";

$deadline = time() + 180;
$chainId = null;
while (time() < $deadline) {
    try {
        $chainId = (new ChainReader($rpcUrl, 3000))->chainId();
        break;
    } catch (ChainUnavailableException | ChainRpcException) {
        sleep(2);
    }
}
if ($chainId !== ChainDeployment::DEV_CHAIN_ID) {
    fwrite(STDERR, $chainId === null
        ? "The chain did not answer within 3 minutes (docker compose logs ganache).\n"
        : "The chain answers as chain {$chainId}, not the development chain 1337: refusing to seed it.\n");
    exit(1);
}

passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($basePath . '/bin/chain-demo.php') . ' deploy seed index status', $code);
if ($code !== 0) {
    fwrite(STDERR, "chain-setup: chain-demo failed (exit {$code}); the blockchain layer stays off.\n");
    exit(1);
}
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($basePath . '/docker/make-env.php') . ' --chain=on', $code);
if ($code !== 0) {
    exit(1);
}
echo "=== chain-setup: done. The blockchain layer is ON for the app, the worker and the scheduler.\n"
    . '    Sign in as admin@potvms.test (Demo-Pass-2026) and open /admin/chain; MetaMask: RPC '
    . (string) $config->get('chain.wallet_rpc_url') . ", chain id 1337 (docs/METAMASK-SETUP.md).\n";
