<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Chain\ChainMode;
use App\Services\Chain\ChainSyncService;

/**
 * chain-sync (docs/CHAIN-ARCHITECTURE.md §13, §16): applies every anchor the indexer has CONFIRMED to POTVMS
 * through its registered effect (App\Services\Chain\Effects\ChainEffects), once (applied_at). This is where a
 * tenant's on-chain confirmation makes the tenancy active in MySQL (TC29), never earlier. bin/worker.php runs
 * it every pass while the chain layer is on; cron can run it too. With the layer off it does nothing.
 */
final class ChainSyncJob implements Job
{
    private const BATCH = 100;

    public function __construct(private readonly ChainMode $mode, private readonly ChainSyncService $sync)
    {
    }

    public function name(): string
    {
        return 'chain-sync';
    }

    public function description(): string
    {
        return 'Chain layer: apply confirmed anchors to POTVMS records through their registered effects (once each)';
    }

    public function run(): string
    {
        if (!$this->mode->enabled()) {
            return 'chain layer off';
        }

        return self::summary($this->sync->run(self::BATCH));
    }

    /**
     * @param array{applied: int, unchanged: int, retrying: int, failed: int} $counts
     */
    public static function summary(array $counts): string
    {
        return sprintf(
            'confirmed anchors: applied %d, already applied %d, retry later %d, failed %d',
            $counts['applied'],
            $counts['unchanged'],
            $counts['retrying'],
            $counts['failed'],
        );
    }
}
