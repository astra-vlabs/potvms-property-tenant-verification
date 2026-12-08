<?php

declare(strict_types=1);

namespace App\Services\Chain;

/**
 * The chain as one integrity run sees it: read-only view calls through ChainReader that never throw. The first
 * time the node cannot be reached, every later call of the run answers null at once instead of waiting on a
 * dead node again, and the run's summary says the on-chain half is incomplete (§7: degrade honestly, never
 * claim a check that did not happen).
 */
final class ChainProbe
{
    private ?bool $reachable = null;
    private bool $complete;
    private ?int $headBlock = null;

    public function __construct(
        private readonly ?ChainDeployment $deployment,
        private readonly ?ChainReader $reader,
        private ?string $problem = null,
    ) {
        $this->complete = $deployment !== null && $reader !== null;
        if (!$this->complete) {
            $this->problem ??= 'deployment_missing';
        }
    }

    /**
     * Asks the node for its head once: whether it answers at all.
     */
    public function probe(): bool
    {
        if ($this->reader === null || $this->reachable === false) {
            return false;
        }
        try {
            $this->headBlock = $this->reader->blockNumber();
            $this->reachable = true;
        } catch (ChainUnavailableException | ChainRpcException) {
            $this->down('chain_unreachable');
        }

        return $this->reachable === true;
    }

    /**
     * A view call's outputs by name, or null when the chain cannot answer it.
     *
     * @param array<array-key, mixed> $args
     * @return array<array-key, mixed>|null
     */
    public function view(string $contract, string $function, array $args = []): ?array
    {
        if ($this->deployment === null || $this->reader === null || $this->reachable === false) {
            $this->complete = false;

            return null;
        }
        try {
            $out = $this->reader->view($this->deployment, $contract, $function, $args);
            $this->reachable = true;

            return $out;
        } catch (ChainUnavailableException) {
            $this->down('chain_unreachable');
        } catch (ChainRpcException | ChainDeploymentException | AbiException) {
            // The node answered, but not with what the deployment describes (a revert, another contract).
            $this->complete = false;
            $this->problem ??= 'chain_read_error';
        }

        return null;
    }

    public function reachable(): ?bool
    {
        return $this->reachable;
    }

    /**
     * @return array{complete: bool, reachable: bool|null, problem: string|null, chain_id: int|null, genesis: string|null,
     *     head_block: int|null}
     */
    public function summary(): array
    {
        return [
            'complete' => $this->complete,
            'reachable' => $this->reachable,
            'problem' => $this->complete ? null : $this->problem,
            'chain_id' => $this->deployment?->chainId(),
            'genesis' => $this->deployment?->genesisHash(),
            'head_block' => $this->headBlock,
        ];
    }

    private function down(string $problem): void
    {
        $this->reachable = false;
        $this->complete = false;
        $this->problem ??= $problem;
    }
}
