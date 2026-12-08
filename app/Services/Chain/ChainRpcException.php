<?php

declare(strict_types=1);

namespace App\Services\Chain;

/**
 * The node answered a JSON-RPC request with an error object, e.g. an eth_call that reverted. $data holds the
 * revert data (0x hex) when the node supplied it, for ChainDeployment::decodeRevert().
 */
final class ChainRpcException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $rpcCode = 0,
        public readonly ?string $data = null,
    ) {
        parent::__construct($message, $rpcCode);
    }
}
