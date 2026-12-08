<?php

declare(strict_types=1);

namespace App\Services\Chain;

use App\Core\Container;

/**
 * Lazy access to the three chain clients (docs/CHAIN-ARCHITECTURE.md §13 "PHP clients", §16): the deployment
 * (storage/chain/deployment.json), the read-only JSON-RPC reader and the Path B bridge client.
 *
 * Services that may touch the chain take this class instead of the clients themselves, so that building them
 * never reads a file or needs a bridge secret while the chain layer is off or not deployed: nothing is resolved
 * until a method is called. Each client comes from the container (Bootstrap registers the real ones; tests put
 * fakes there, tests/Support/ChainFake.php), which this class reaches through a WeakReference, like
 * DeferredActions, so a worker pass's container is freed when the pass ends.
 */
final class ChainClients
{
    /** @var \WeakReference<Container> */
    private readonly \WeakReference $container;

    public function __construct(Container $container)
    {
        $this->container = \WeakReference::create($container);
    }

    /**
     * @throws ChainDeploymentException no deployment file, another chain, or a chain id the §7 guard refuses
     */
    public function deployment(): ChainDeployment
    {
        return $this->container()->get(ChainDeployment::class);
    }

    public function reader(): ChainReader
    {
        return $this->container()->get(ChainReader::class);
    }

    /**
     * @throws ChainUnavailableException when the bridge is not configured (URL not loopback, secret too short)
     */
    public function bridge(): ChainBridgeClient
    {
        try {
            return $this->container()->get(ChainBridgeClient::class);
        } catch (\InvalidArgumentException $e) {
            throw new ChainUnavailableException('The chain bridge is not configured: ' . $e->getMessage(), 0, $e);
        }
    }

    private function container(): Container
    {
        $container = $this->container->get();
        if ($container === null) {
            throw new \LogicException('The container that built ChainClients is gone.');
        }

        return $container;
    }
}
