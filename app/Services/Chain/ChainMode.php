<?php

declare(strict_types=1);

namespace App\Services\Chain;

use App\Core\AuthUser;
use App\Core\Config;
use App\Repositories\ChainStateRepository;

/**
 * Whether, and how, POTVMS talks to a chain (docs/CHAIN-ARCHITECTURE.md §7, §16). Every service that could
 * write to a chain asks enabled() first: with the layer off (the default, and in every test that does not
 * opt in) nothing changes anywhere.
 *
 *   enabled()        config('chain.enabled') and the §7 guard passes (a chain id other than 1337 needs
 *                    ALLOW_PRODUCTION_CHAIN): the layer is ON
 *   configured()     config('chain.enabled') as set, before the guard
 *   devChain()       the configured chain is the Ganache development chain (1337)
 *   guardProblem()   why the guard refuses the configured chain id, or null
 *   demoMode()       demo-only controls (e.g. "Simulate tampering"): layer on, CHAIN_DEMO_MODE, APP_ENV=local
 *   walletNetwork()  what MetaMask needs to add or select the network (chain id, hex id, name, RPC URL)
 *   layoutData()     what every layout shows: the Wallet menu entry, and the dev-chain banner (bannerData)
 *
 * bannerData() never throws and reads no chain: at most one small query of the indexer's heartbeat
 * (chain_state), so a page renders the same whether the node is up or down (§7: degrade, never error).
 */
final class ChainMode
{
    public function __construct(
        private readonly Config $config,
        private readonly ChainStateRepository $state,
    ) {
    }

    public function configured(): bool
    {
        return (bool) $this->config->get('chain.enabled', false);
    }

    public function enabled(): bool
    {
        return $this->configured() && $this->guardProblem() === null;
    }

    public function chainId(): int
    {
        return (int) $this->config->get('chain.chain_id', ChainDeployment::DEV_CHAIN_ID);
    }

    public function devChain(): bool
    {
        return $this->chainId() === ChainDeployment::DEV_CHAIN_ID;
    }

    /**
     * The §7 startup guard (prompt "Security rule"): only chain 1337 unless ALLOW_PRODUCTION_CHAIN is set.
     */
    public function guardProblem(): ?string
    {
        try {
            ChainDeployment::assertChainAllowed($this->chainId(), (bool) $this->config->get('chain.allow_production_chain', false));
        } catch (ChainDeploymentException $e) {
            return $e->getMessage();
        }

        return null;
    }

    public function demoMode(): bool
    {
        return $this->enabled()
            && (bool) $this->config->get('chain.demo_mode', false)
            && $this->config->get('app.env') === 'local';
    }

    /**
     * What wallet.js passes to wallet_switchEthereumChain / wallet_addEthereumChain.
     *
     * @return array{chain_id: int, chain_hex: string, name: string, rpc_url: string, currency: string}
     */
    public function walletNetwork(): array
    {
        return [
            'chain_id' => $this->chainId(),
            'chain_hex' => '0x' . dechex($this->chainId()),
            'name' => (string) $this->config->get('chain.network_name', 'POTVMS development chain'),
            'rpc_url' => (string) $this->config->get('chain.wallet_rpc_url', $this->config->get('chain.rpc_url', 'http://127.0.0.1:8545')),
            'currency' => 'ETH',
        ];
    }

    /**
     * Layout data for every page: whether to offer the Wallet page, and the banner (or null).
     *
     * @return array{enabled: bool, banner: array<string, mixed>|null}
     */
    public function layoutData(?AuthUser $viewer): array
    {
        return ['enabled' => $this->enabled(), 'banner' => $this->bannerData($viewer)];
    }

    /**
     * The banner every page shows while the layer is on against the development chain, or while the §7 guard
     * refuses the configured chain (then the layer is off, and signed-in users are told why; the reason is
     * shown to the platform admin only). Null when the layer is off, or on against an allowed production chain.
     *
     * @return array{state: string, chain_id: int, label: string, text: string, reachable: bool|null,
     *     reachable_text: string|null, demo: bool, detail: string|null}|null
     */
    public function bannerData(?AuthUser $viewer): ?array
    {
        if (!$this->configured()) {
            return null;
        }
        $problem = $this->guardProblem();
        if ($problem !== null) {
            if ($viewer === null) {
                return null;
            }

            return [
                'state' => 'refused',
                'chain_id' => $this->chainId(),
                'label' => 'Blockchain checks off',
                'text' => 'The configured chain is not the development chain and production use has not been allowed, '
                    . 'so POTVMS is not talking to it. Records save as usual.',
                'reachable' => null,
                'reachable_text' => null,
                'demo' => false,
                'detail' => $viewer->isPlatformAdmin() ? $problem : null,
            ];
        }
        if (!$this->devChain()) {
            return null;
        }
        $reachable = $this->reachable();

        return [
            'state' => 'development',
            'chain_id' => $this->chainId(),
            'label' => 'Development chain',
            'text' => 'A local test network (chain ' . $this->chainId() . '). Its keys are public test keys with no value: '
                . 'this shows the mechanism, not a production trust model.',
            'reachable' => $reachable,
            'reachable_text' => match ($reachable) {
                true => 'Chain reachable',
                false => 'Chain unreachable: records still save and wait to be anchored',
                null => 'Chain status unknown',
            },
            // The demo controls are signed-in business: a guest on /verify sees the chain, not the rehearsal tooling.
            'demo' => $viewer !== null && $this->demoMode(),
            'detail' => null,
        ];
    }

    /**
     * The indexer's last word on the node (ChainStateRepository::current), or null when nobody has probed it
     * recently or the database cannot say.
     */
    private function reachable(): ?bool
    {
        try {
            $state = $this->state->current();
        } catch (\Throwable) {
            return null;
        }

        return $state === null ? null : $state['chain_reachable'];
    }
}
