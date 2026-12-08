<?php

declare(strict_types=1);

namespace App\Services\Chain\Effects;

/**
 * A confirmed anchor whose effect can never be applied: the chain says one thing and the POTVMS row has moved
 * on to another (docs/CHAIN-ARCHITECTURE.md §16). ChainSyncService records $reason (a fixed code, e.g.
 * 'state_conflict', 'record_missing') as chain_anchors.apply_error and never retries; the integrity views list
 * such anchors. The message may be read by an admin but must not hold personal data.
 */
final class ChainEffectException extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $reason);
    }
}
