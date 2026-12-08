<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Chain\AnchorQueueService;
use App\Services\Chain\ChainClients;
use App\Services\Chain\ChainDeploymentException;
use App\Services\Chain\ChainMode;
use App\Services\Chain\WalletBindingService;

/**
 * anchor-chain (docs/CHAIN-ARCHITECTURE.md §7, §15 F2, §16): sends the queued system-signed (Path B) anchors
 * through the bridge, retrying with back-off while the chain or the bridge is down (TC35: records save in
 * MySQL first and wait here), builds the next audit Merkle batch when one is due, and queues the role grants
 * and revocations linked wallets need. bin/worker.php runs it every pass while the chain layer is on (without
 * a cron.run entry per pass); cron can run it too. With the layer off it does nothing.
 */
final class AnchorChainJob implements Job
{
    /** Anchors sent per run (the next run takes the rest). */
    private const BATCH = 50;

    public function __construct(
        private readonly ChainMode $mode,
        private readonly ChainClients $clients,
        private readonly AnchorQueueService $queue,
        private readonly WalletBindingService $wallets,
    ) {
    }

    public function name(): string
    {
        return 'anchor-chain';
    }

    public function description(): string
    {
        return 'Chain layer: send queued system anchors through the bridge (retrying with back-off), build the next audit batch, queue wallet roles';
    }

    public function run(): string
    {
        if (!$this->mode->enabled()) {
            return 'chain layer off';
        }
        try {
            $deployment = $this->clients->deployment();
        } catch (ChainDeploymentException) {
            return 'no chain deployment; nothing sent';
        }
        $roles = $this->wallets->reconcileRoles();
        $counts = $this->queue->run($deployment, self::BATCH);

        return self::summary($counts, $roles);
    }

    /**
     * @param array{batch: string, submitted: int, rescheduled: int, deferred: int, failed: int, reconciled: int} $counts
     * @param array{granted: int, revoked: int} $roles
     */
    public static function summary(array $counts, array $roles): string
    {
        return sprintf(
            'anchors: submitted %d, reconciled %d, retry later %d, waiting %d, failed %d; audit batch: %s; roles queued: grant %d, revoke %d',
            $counts['submitted'],
            $counts['reconciled'],
            $counts['rescheduled'],
            $counts['deferred'],
            $counts['failed'],
            $counts['batch'],
            $roles['granted'],
            $roles['revoked'],
        );
    }

    /**
     * Whether a run did anything worth a line in the worker's output.
     *
     * @param array{batch: string, submitted: int, rescheduled: int, deferred: int, failed: int, reconciled: int} $counts
     * @param array{granted: int, revoked: int} $roles
     */
    public static function eventful(array $counts, array $roles): bool
    {
        return $counts['submitted'] + $counts['reconciled'] + $counts['failed'] + $roles['granted'] + $roles['revoked'] > 0
            || in_array($counts['batch'], ['built', 'reanchor'], true);
    }
}
