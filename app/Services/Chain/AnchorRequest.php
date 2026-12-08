<?php

declare(strict_types=1);

namespace App\Services\Chain;

/**
 * One prepared chain write, as a page or a job needs it (docs/CHAIN-ARCHITECTURE.md §16): the chain_anchors
 * row's id and the exact transaction it means ({to, data, chainId}), who must send it, and where the
 * browser posts the hash and polls the status. Built by AnchorService (prepare(), request(), latestFor()).
 *
 * For a Path A (user-signed) request, partials/chain-action.php renders it for wallet.js; $from is the wallet
 * the acting user linked, the only sender the indexer will accept. A Path B request is sent by the
 * anchor-chain job through the bridge; $from is null until the bridge reports its signer.
 */
final class AnchorRequest
{
    public function __construct(
        public readonly string $id,
        public readonly string $action,
        public readonly string $path,
        public readonly string $contract,
        public readonly string $function,
        public readonly string $to,
        public readonly string $data,
        public readonly int $chainId,
        public readonly ?string $from,
        public readonly string $recordType,
        public readonly string $recordId,
        public readonly string $recordKey,
        public readonly string $status,
        public readonly ?string $txHash = null,
        public readonly ?string $lastError = null,
        public readonly bool $applied = false,
        public readonly ?string $actorUserId = null,
    ) {
    }

    /**
     * @param array<string, mixed> $anchor chain_anchors row
     */
    public static function fromRow(array $anchor, ChainDeployment $deployment): self
    {
        return new self(
            (string) $anchor['id'],
            (string) $anchor['action'],
            (string) $anchor['signing_path'],
            (string) $anchor['contract_name'],
            (string) $anchor['function_name'],
            $deployment->address((string) $anchor['contract_name']),
            strtolower((string) $anchor['calldata']),
            (int) ($anchor['chain_id'] ?? $deployment->chainId()),
            $anchor['signer_address'] === null ? null : strtolower((string) $anchor['signer_address']),
            (string) $anchor['record_type'],
            (string) $anchor['record_id'],
            strtolower((string) $anchor['record_key']),
            (string) $anchor['status'],
            $anchor['tx_hash'] === null ? null : strtolower((string) $anchor['tx_hash']),
            $anchor['last_error'] === null ? null : (string) $anchor['last_error'],
            ($anchor['applied_at'] ?? null) !== null,
            $anchor['actor_user_id'] === null ? null : (string) $anchor['actor_user_id'],
        );
    }

    /** Signed in the person's own wallet (Path A). */
    public function isUserSigned(): bool
    {
        return $this->path === 'A';
    }

    /** GET: the JSON status the lifecycle indicator polls. */
    public function statusPath(): string
    {
        return '/chain/anchors/' . $this->id;
    }

    /** POST {tx_hash}: the browser reports the transaction it sent (Path A only). */
    public function postPath(): string
    {
        return '/chain/anchors/' . $this->id . '/tx';
    }

    /** The chain id as wallet_switchEthereumChain takes it. */
    public function chainHex(): string
    {
        return '0x' . dechex($this->chainId);
    }
}
