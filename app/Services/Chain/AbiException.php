<?php

declare(strict_types=1);

namespace App\Services\Chain;

/**
 * An ABI type, value or payload that App\Services\Chain\Abi cannot encode or decode: an unsupported or
 * malformed type string, a value of the wrong shape or out of range, or call/return/revert data that is
 * truncated or not canonically encoded. Messages name types and positions, never values.
 */
final class AbiException extends \InvalidArgumentException
{
}
