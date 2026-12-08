<?php

declare(strict_types=1);

namespace Tests\Support\ChainE2E;

use Closure;
use PDO;

/**
 * The running system an end-to-end chain run talks to (docs/CHAIN-E2E.md): the POTVMS app over HTTP with the
 * chain layer on, the development chain behind its guard, the bridge and a following indexer, all on one
 * database. Two kinds exist:
 *   - the developer's own environment, driven by bin/chain-e2e.php (APP_ENV=local, POTVMS_ENV_FILE overlay,
 *     `php bin/chain-demo.php` owns the processes);
 *   - a private sandbox built and torn down by the Integration test (Sandbox: a scratch database, its own chain,
 *     bridge, indexer and `php -S` on random ports).
 *
 * `env` is the environment every child process gets (PHP scripts and Node tools), so a helper script reads
 * the same database, configuration and deployment as the app under test.
 */
final class Target
{
    /**
     * @param array<string, string> $env         environment for child processes
     * @param Closure(): void $stopChain         stop the chain node (the bridge and the indexer keep running)
     * @param Closure(): void $startChain        start it again as the SAME chain instance (a persisted chain)
     * @param (Closure(): void)|null $resetChain start a NEW chain instance and recover the register on it
     *                                           (deploy, seed, index, audit batches), or null when not offered
     */
    public function __construct(
        public readonly string $basePath,
        public readonly string $appUrl,
        public readonly string $rpcUrl,
        public readonly string $deploymentPath,
        public readonly array $env,
        public readonly PDO $pdo,
        public readonly bool $demoMode,
        public readonly Closure $stopChain,
        public readonly Closure $startChain,
        public readonly ?Closure $resetChain = null,
    ) {
    }
}
