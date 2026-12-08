<?php

declare(strict_types=1);

namespace App\Services\Chain\Effects;

use App\Core\Container;

/**
 * Resolves the effects listed in ChainEffects from the container (constructor autowiring), lazily, and finds
 * the one that supports an action. Holds the container weakly (like ChainClients), so a worker pass's
 * container is freed when the pass ends.
 */
final class ChainEffectRegistry
{
    /** @var \WeakReference<Container> */
    private readonly \WeakReference $container;

    /** @var list<ChainEffect>|null */
    private ?array $effects = null;

    /**
     * @param list<class-string> $classes default ChainEffects::handlers()
     */
    public function __construct(Container $container, private readonly array $classes)
    {
        $this->container = \WeakReference::create($container);
    }

    /**
     * The effect that applies $action, or null when none does (the anchor is then just marked applied).
     *
     * @throws \LogicException when two registered effects claim the same action
     */
    public function for(string $action): ?ChainEffect
    {
        $found = null;
        foreach ($this->effects() as $effect) {
            if ($effect->supports($action)) {
                if ($found !== null) {
                    throw new \LogicException('Two chain effects apply "' . $action . '": ' . $found::class . ' and ' . $effect::class . '.');
                }
                $found = $effect;
            }
        }

        return $found;
    }

    /**
     * @return list<ChainEffect>
     */
    public function effects(): array
    {
        if ($this->effects !== null) {
            return $this->effects;
        }
        $container = $this->container->get() ?? throw new \LogicException('The container that built the chain effects is gone.');
        $effects = [];
        foreach ($this->classes as $class) {
            $effect = $container->get($class);
            if (!$effect instanceof ChainEffect) {
                throw new \LogicException($class . ' is registered in ChainEffects but does not implement ChainEffect.');
            }
            $effects[] = $effect;
        }

        return $this->effects = $effects;
    }
}
