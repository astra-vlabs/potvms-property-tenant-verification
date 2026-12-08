<?php

declare(strict_types=1);

namespace App\Services\Chain;

use App\Core\Config;
use App\Core\Database;
use App\Repositories\ChainDemoResetRepository;
use App\Services\Audit;

/**
 * The database side of bin/demo-reset.php (docs/DEMO-SCRIPT.md, CHAIN-ARCHITECTURE.md §19): pruning the anchors
 * of dead development chain instances, and reading how far the running instance has settled.
 *
 * A system action from the command line (no signed-in user, so no guard): it refuses outright unless the
 * application is a development one on chain 1337, whatever the caller checked before. The prune and its audit
 * entry (chain.demo.prune: counts and the running genesis hash only) commit together.
 */
final class DemoResetService
{
    public function __construct(
        private readonly Config $config,
        private readonly Database $db,
        private readonly ChainDemoResetRepository $repo,
        private readonly Audit $audit,
    ) {
    }

    /**
     * Deletes every anchor of another chain instance that no audit batch points at, with the step details that
     * hang off it (DemoResetService is the only caller of ChainDemoResetRepository::pruneDead).
     *
     * @return array{anchors: int, tenancy_intents: int, zrp_steps: int, by_status: array<string, int>, kept_for_batches: int}
     */
    public function pruneDeadInstances(string $runningGenesis): array
    {
        $this->assertDevelopment();
        if (preg_match('/^0x[0-9a-f]{64}$/D', $runningGenesis) !== 1) {
            throw new \InvalidArgumentException('The running genesis hash must be 0x and 64 lowercase hex digits.');
        }

        return $this->db->transaction(function () use ($runningGenesis): array {
            $before = $this->repo->deadAnchorCounts($runningGenesis);
            $deleted = $this->repo->pruneDead($runningGenesis);
            $this->audit->record('chain.demo.prune', context: [
                'running_genesis' => $runningGenesis,
                'anchors_deleted' => $deleted['anchors'],
                'by_status' => $before['by_status'],
                'tenancy_intents_deleted' => $deleted['tenancy_intents'],
                'zrp_steps_deleted' => $deleted['zrp_steps'],
                'kept_for_audit_batches' => $before['kept_for_batches'],
            ]);

            return $deleted + $before;
        });
    }

    /**
     * @return array{by_status: array<string, int>, unapplied: int, apply_errors: int}
     */
    public function instanceSummary(string $runningGenesis): array
    {
        return $this->repo->instanceSummary($runningGenesis);
    }

    private function assertDevelopment(): void
    {
        if ($this->config->get('app.env') === 'production') {
            throw new \LogicException('The demo reset is a development tool: refused with APP_ENV=production.');
        }
        if ((int) $this->config->get('chain.chain_id', 1337) !== ChainDeployment::DEV_CHAIN_ID) {
            throw new \LogicException('The demo reset runs on the development chain 1337 only.');
        }
    }
}
