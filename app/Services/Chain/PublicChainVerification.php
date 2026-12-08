<?php

declare(strict_types=1);

namespace App\Services\Chain;

use App\Repositories\ChainStateRepository;
use App\Repositories\IntegrityRepository;

/**
 * The public verify page's on-chain proof (docs/CHAIN-ARCHITECTURE.md §2 C2, TC31; prompt "Public QR Verification
 * with On-Chain Proof"). Given the verify token from the QR code, it derives the certificate key the way anyone
 * can, keccak256("potvms:certificate:" ‖ token), and asks CertificateRegistry through a plain eth_call: verify(key),
 * provenanceOf(key) and recordOf(key). No session, no wallet and no transaction: only ChainReader, read-only.
 *
 * It also returns what a sceptical verifier needs to repeat the check without trusting this website: the contract
 * address and chain id, the ABI fragments, and the exact JSON-RPC eth_call bodies (with a curl line on the
 * development chain, whose RPC URL is public). The transaction and block that anchored the certificate come from
 * the indexed events (chain_events), and so does a revocation's reason code.
 *
 * Degrades honestly (§7): with the layer off it returns null (the page shows the register's answer only); with
 * no deployment, or the node unreachable (the indexer's last word, or a failed call), 'available' is false with
 * the reason, while the key, the contract and the calls to run are still given. Never personal data: keys,
 * commitments, block numbers, transaction hashes, addresses, enum codes and times.
 *
 * What the page does NOT hand a verifier (CHAIN-ARCHITECTURE.md §18, the second review's linkage finding): the
 * certified tenancy's key and the recordOf call. recordOf is still read here (the commitment, and whether the
 * tenancy was a demo re-enactment), but a verifier who only wants "is this certificate valid?" is not led from the
 * QR code to the tenancy, its dates and the parties' wallets. The chain itself stays public, so the page says
 * plainly what anyone could still derive from the code (views/verify/_chain-proof.php), and the stand hash that
 * chain leads to is blinded (StandHasher), so it gives the land parcel away to nobody.
 */
final class PublicChainVerification
{
    public const STATUS = [0 => 'unknown', 1 => 'valid', 2 => 'expired', 3 => 'revoked'];
    public const PROVENANCE = [0 => 'unknown', 1 => 'two_party', 2 => 'imported'];

    /** How strict each answer is: when the register and the chain disagree, the stricter one applies. */
    private const STRICTNESS = ['valid' => 0, 'expired' => 1, 'unknown' => 2, 'not_found' => 2, 'revoked' => 3];

    public function __construct(
        private readonly ChainMode $mode,
        private readonly ChainClients $clients,
        private readonly ChainStateRepository $state,
        private readonly IntegrityRepository $repo,
    ) {
    }

    /**
     * @param string $token the verify token exactly as issued (from the link or QR code)
     * @param string|null $registerStatus the register's answer (valid, expired, revoked, not_found), to say
     *                                    whether the chain agrees
     * @return array<string, mixed>|null null while the chain layer is off, or when $token cannot be a token
     */
    public function forToken(string $token, ?string $registerStatus = null): ?array
    {
        if (!$this->mode->enabled()) {
            return null;
        }
        try {
            $key = ChainKeys::certificateKey($token);
        } catch (ChainEncodingException) {
            return null;
        }
        $proof = [
            'key' => $key,
            'key_formula' => 'keccak256("potvms:certificate:" + the code in the verification link)',
            'available' => false,
            'reason' => null,
            'contract' => null,
            'calls' => [],
            'rpc_url' => null,
            'status' => null,
            'issued_at' => null,
            'expires_at' => null,
            'block_number' => null,
            'provenance' => null,
            'reenactment' => false,
            'content_hash' => null,
            'issue' => null,
            'revocation' => null,
            'answer' => [],
            'raw_result' => null,
            'register_status' => $registerStatus,
            'agrees' => null,
            'stricter' => null,
            'checked_at' => date('Y-m-d H:i:s'),
        ];
        try {
            $deployment = $this->clients->deployment();
        } catch (ChainDeploymentException) {
            return ['reason' => 'not_deployed'] + $proof;
        }
        $proof['contract'] = [
            'name' => 'CertificateRegistry',
            'address' => $deployment->address('CertificateRegistry'),
            'chain_id' => $deployment->chainId(),
            'network' => $this->mode->walletNetwork()['name'],
        ];
        $proof['rpc_url'] = $this->mode->devChain() ? $this->mode->walletNetwork()['rpc_url'] : null;
        foreach (['verify', 'provenanceOf'] as $function) {
            $proof['calls'][$function] = $this->call($deployment, $function, $key, $proof['rpc_url']);
        }
        if ($this->indexerSaysDown()) {
            return ['reason' => 'chain_unreachable'] + $proof;
        }
        try {
            $reader = $this->clients->reader();
            $verify = $reader->view($deployment, 'CertificateRegistry', 'verify', [$key]);
            $provenance = $reader->view($deployment, 'CertificateRegistry', 'provenanceOf', [$key]);
            $record = $reader->view($deployment, 'CertificateRegistry', 'recordOf', [$key]);
        } catch (ChainUnavailableException) {
            return ['reason' => 'chain_unreachable'] + $proof;
        } catch (ChainRpcException | AbiException) {
            return ['reason' => 'chain_read_error'] + $proof;
        }

        $status = self::STATUS[(int) $verify['status']] ?? 'unknown';
        $block = (int) $verify['blockNumber'];
        $proof['available'] = true;
        $proof['status'] = $status;
        $proof['issued_at'] = self::time((int) $verify['issuedAt']);
        $proof['expires_at'] = self::time((int) $verify['expiresAt']);
        $proof['block_number'] = $block === 0 ? null : $block;
        $proof['provenance'] = self::PROVENANCE[(int) $provenance[0]] ?? 'unknown';
        // What eth_call returns for verify(key), word by word, so a verifier can compare their own answer with it.
        [$proof['answer'], $proof['raw_result']] = self::answerWords(
            (int) $verify['status'],
            (int) $verify['issuedAt'],
            (int) $verify['expiresAt'],
            $block,
        );
        $content = strtolower((string) $record['contentHash']);
        $proof['content_hash'] = $content === AnchorCalls::ZERO_BYTES32 ? null : $content;
        $tenancyKey = strtolower((string) $record['tenancyKey']);
        if ($status !== 'unknown') {
            $proof['issue'] = $this->issueEvent($key);
            $proof['revocation'] = $this->revocationEvent($key);
            $proof['reenactment'] = $tenancyKey !== AnchorCalls::ZERO_BYTES32 && $this->reenacted($tenancyKey);
        }
        if ($registerStatus !== null) {
            $chainAnswer = $status === 'unknown' ? 'not_found' : $status;
            $proof['agrees'] = $chainAnswer === $registerStatus;
            if (!$proof['agrees']) {
                $chainWeight = self::STRICTNESS[$chainAnswer] ?? 2;
                $proof['stricter'] = $chainWeight >= (self::STRICTNESS[$registerStatus] ?? 2) ? $chainAnswer : $registerStatus;
            }
        }

        return $proof;
    }

    /**
     * One view call as a verifier runs it: the signature, the ABI fragment and the exact eth_call body.
     *
     * @return array{signature: string, selector: string, data: string, abi: string, request: string, curl: string|null}
     */
    private function call(ChainDeployment $deployment, string $function, string $key, ?string $rpcUrl): array
    {
        $item = $deployment->function('CertificateRegistry', $function);
        $data = $deployment->encodeCall('CertificateRegistry', $function, [$key]);
        $request = json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'eth_call',
            'params' => [['to' => $deployment->address('CertificateRegistry'), 'data' => $data], 'latest'],
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return [
            'signature' => Abi::signature($item),
            'selector' => Abi::selector(Abi::signature($item)),
            'data' => $data,
            'abi' => json_encode(self::fragment($item), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'request' => $request,
            'curl' => $rpcUrl === null ? null
                : "curl -s -X POST -H 'Content-Type: application/json' --data '" . $request . "' " . $rpcUrl,
        ];
    }

    /**
     * The ABI item without internal compiler detail (internalType), as a verifier would paste it.
     *
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private static function fragment(array $item): array
    {
        $params = static fn (array $list): array => array_map(
            static fn (array $p): array => ['name' => (string) ($p['name'] ?? ''), 'type' => (string) ($p['type'] ?? '')],
            array_values(array_filter($list, 'is_array')),
        );

        return [
            'type' => 'function',
            'name' => (string) $item['name'],
            'stateMutability' => (string) ($item['stateMutability'] ?? 'view'),
            'inputs' => $params((array) ($item['inputs'] ?? [])),
            'outputs' => $params((array) ($item['outputs'] ?? [])),
        ];
    }

    /**
     * The four 32-byte words verify(bytes32) returns (ABI encoding of (uint8, uint64, uint64, uint256)), each with what
     * it means, and the whole 0x result as a node returns it.
     *
     * @return array{0: list<array{name: string, word: string, value: string, means: string}>, 1: string}
     */
    private static function answerWords(int $status, int $issuedAt, int $expiresAt, int $block): array
    {
        $word = static fn (int $n): string => str_pad(dechex(max(0, $n)), 64, '0', STR_PAD_LEFT);
        $time = static fn (int $t): string => $t > 0 ? (string) (self::time($t) ?? '') . ' (Africa/Harare)' : 'none';
        $words = [
            ['name' => 'status', 'word' => $word($status), 'value' => (string) $status,
                'means' => ucfirst(self::STATUS[$status] ?? 'unknown') . ' (0 unknown, 1 valid, 2 expired, 3 revoked)'],
            ['name' => 'issuedAt', 'word' => $word($issuedAt), 'value' => (string) $issuedAt, 'means' => $time($issuedAt)],
            ['name' => 'expiresAt', 'word' => $word($expiresAt), 'value' => (string) $expiresAt, 'means' => $time($expiresAt)],
            ['name' => 'blockNumber', 'word' => $word($block), 'value' => (string) $block,
                'means' => $block > 0 ? 'The block that anchored it' : 'Not anchored'],
        ];

        return [$words, '0x' . implode('', array_column($words, 'word'))];
    }

    private function indexerSaysDown(): bool
    {
        try {
            return ($this->state->current()['chain_reachable'] ?? null) === false;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @return array{event: string, tx_hash: string, block_number: int, anchored_at: string|null}|null
     */
    private function issueEvent(string $key): ?array
    {
        $events = $this->repo->eventsForKey('CertificateRegistry', $key, ['CertificateIssued', 'CertificateImported']);
        $event = $events[0] ?? null;

        return $event === null ? null : [
            'event' => (string) $event['event_name'],
            'tx_hash' => strtolower((string) $event['tx_hash']),
            'block_number' => (int) $event['block_number'],
            'anchored_at' => self::time((int) $event['block_timestamp']),
        ];
    }

    /**
     * @return array{tx_hash: string, block_number: int, reason: string, revoked_at: string|null}|null
     */
    private function revocationEvent(string $key): ?array
    {
        $events = $this->repo->eventsForKey('CertificateRegistry', $key, ['CertificateRevoked']);
        $event = $events[0] ?? null;
        if ($event === null) {
            return null;
        }
        $code = (int) ($event['args']['reasonCode'] ?? 0);

        return [
            'tx_hash' => strtolower((string) $event['tx_hash']),
            'block_number' => (int) $event['block_number'],
            'reason' => ReasonCodes::CERTIFICATE_REVOKE[$code] ?? 'OTHER',
            'revoked_at' => self::time((int) $event['block_timestamp']),
        ];
    }

    /**
     * Whether a party to the certified tenancy attested with a published demo key (a "demo re-enactment", §15 F1).
     */
    private function reenacted(string $tenancyKey): bool
    {
        foreach ($this->repo->eventsForKey('TenancyAttestation', $tenancyKey, ['TenancyProposed', 'TenancyConfirmed']) as $event) {
            $sender = is_string($event['tx_from'] ?? null) ? $event['tx_from'] : null;
            if ($sender !== null && $this->repo->bindingSourceOf($sender) === 'demo_seed') {
                return true;
            }
        }

        return false;
    }

    private static function time(int $timestamp): ?string
    {
        if ($timestamp <= 0) {
            return null;
        }
        try {
            return ChainKeys::chainToDatetime($timestamp);
        } catch (ChainEncodingException) {
            return null;
        }
    }
}
