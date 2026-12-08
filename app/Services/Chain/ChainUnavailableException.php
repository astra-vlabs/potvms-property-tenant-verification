<?php

declare(strict_types=1);

namespace App\Services\Chain;

/**
 * The chain node or the bridge could not be reached, timed out, or answered with something that is not a
 * JSON-RPC / JSON response (CHAIN-ARCHITECTURE.md §7: callers degrade, they never error out). Messages
 * name the host only, never a URL with credentials, a secret or a payload.
 */
final class ChainUnavailableException extends \RuntimeException
{
}
