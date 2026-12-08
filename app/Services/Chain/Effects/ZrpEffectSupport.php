<?php

declare(strict_types=1);

namespace App\Services\Chain\Effects;

use App\Services\Chain\ChainEncodingException;
use App\Services\Chain\ChainKeys;

/**
 * Shared reading of InvestigativeAccess events for the ZRP chain effects (docs/CHAIN-ZRP.md): strict, because an
 * effect changes a request only from what the chain did. A missing or malformed argument is a permanent
 * failure (ChainEffectException), never a guess.
 */
trait ZrpEffectSupport
{
    /**
     * An unsigned integer argument (decimal string, as the indexer stores uints).
     *
     * @param array<string, mixed> $event
     */
    private static function uintArg(array $event, string $name): int
    {
        $value = $event['args'][$name] ?? null;
        if (is_int($value) && $value >= 0) {
            return $value;
        }
        if (!is_string($value) || preg_match('/^[0-9]{1,18}$/D', $value) !== 1) {
            throw new ChainEffectException('event_missing', 'The confirming event has no valid "' . $name . '".');
        }

        return (int) $value;
    }

    /**
     * An on-chain time as the Africa/Harare DATETIME POTVMS stores (0 is refused).
     */
    private static function chainTime(int $timestamp): string
    {
        try {
            $datetime = ChainKeys::chainToDatetime($timestamp);
        } catch (ChainEncodingException) {
            $datetime = null;
        }
        if ($datetime === null) {
            throw new ChainEffectException('event_invalid', 'The confirming event carries no usable time.');
        }

        return $datetime;
    }

    /**
     * What the audit entries of the change record about the transaction.
     *
     * @param array<string, mixed> $anchor
     * @return array{anchor_id: string, tx_hash: string|null, block_number: int|null}
     */
    private static function chainMeta(array $anchor): array
    {
        return [
            'anchor_id' => (string) $anchor['id'],
            'tx_hash' => $anchor['tx_hash'] === null ? null : strtolower((string) $anchor['tx_hash']),
            'block_number' => $anchor['block_number'] === null ? null : (int) $anchor['block_number'],
        ];
    }

    /**
     * 'conflict' from the service becomes the permanent failure ChainSyncService records (apply_error), so the
     * integrity views list the anchor as "confirmed on chain, not applied in POTVMS".
     */
    private static function settle(string $result): void
    {
        if ($result === 'conflict') {
            throw new ChainEffectException('state_conflict', 'The chain and the investigative request disagree.');
        }
    }
}
