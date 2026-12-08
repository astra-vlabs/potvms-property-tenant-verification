<?php

declare(strict_types=1);

namespace App\Services\Chain;

/**
 * The chain deployment cannot be used: storage/chain/deployment.json is missing or malformed, it
 * describes another chain than the configuration, or the chain id is refused by the development-chain
 * guard (CHAIN-ARCHITECTURE.md §7: any id other than 1337 needs ALLOW_PRODUCTION_CHAIN).
 */
final class ChainDeploymentException extends \RuntimeException
{
}
