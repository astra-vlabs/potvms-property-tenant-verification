<?php

declare(strict_types=1);

namespace App\Services\Chain;

/**
 * The bridge refused or failed a request (bridge/README.md error table). $errorCode is the bridge's code
 * (e.g. CONTRACT_REVERT, CHAIN_UNREACHABLE, UNAUTHORIZED), $revertName the decoded custom error of a
 * CONTRACT_REVERT (e.g. NonContiguousBatch), $txHash (and $from) set whenever the transaction may already
 * be on its way to the chain (504 SUBMIT_UNCERTAIN).
 *
 * How a caller must treat it (CHAIN-ARCHITECTURE.md §15), in this order:
 *  1. mayBeMined(): the node may have the transaction. Record the anchor as submitted with $txHash and let
 *     the indexer settle it (it requeues the anchor if the node never saw the hash). Never send it again as
 *     a new transaction: the retry would revert and could mark a mined anchor failed.
 *  2. isTransient(): nothing was sent; keep the anchor pending and retry with back-off.
 *  3. isAlreadyDone(): the contract says the write already happened (an earlier attempt landed although its
 *     answer was lost). Check the chain state and find that transaction before marking anything failed.
 *  4. Anything else is a permanent failure of that anchor.
 */
final class ChainBridgeException extends \RuntimeException
{
    /** Reverts meaning "this exact write is already on chain", not "this write is wrong". */
    public const ALREADY_DONE_REVERTS = ['RootAlreadyAnchored', 'CertificateExists', 'AlreadySealed', 'RoleAlreadyAssigned'];

    public function __construct(
        string $message,
        public readonly int $httpStatus,
        public readonly string $errorCode,
        public readonly ?string $revertName = null,
        public readonly ?string $txHash = null,
        public readonly ?string $from = null,
    ) {
        parent::__construct($message, $httpStatus);
    }

    /**
     * The transaction may have reached the node: the answer carries its hash.
     */
    public function mayBeMined(): bool
    {
        return $this->txHash !== null;
    }

    /**
     * Nothing was sent, and trying again later may work (the chain or the bridge is down, or paused).
     */
    public function isTransient(): bool
    {
        return !$this->mayBeMined()
            && ($this->httpStatus === 503 || $this->httpStatus === 504 || $this->httpStatus === 502 || $this->revertName === 'Paused');
    }

    /**
     * The contract refused because the write it asks for is already on chain.
     */
    public function isAlreadyDone(): bool
    {
        return $this->errorCode === 'CONTRACT_REVERT' && in_array($this->revertName, self::ALREADY_DONE_REVERTS, true);
    }
}
