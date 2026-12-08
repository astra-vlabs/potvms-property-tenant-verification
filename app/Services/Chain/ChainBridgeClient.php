<?php

declare(strict_types=1);

namespace App\Services\Chain;

use App\Core\Config;

/**
 * HTTP client for the localhost-only Node signing bridge (Path B, CHAIN-ARCHITECTURE.md §6, bridge/README.md).
 * The bridge holds the system key, signs and submits; this client never sees a key. Every request carries
 * X-Bridge-Secret and no Origin header (the bridge refuses browsers), and the URL must be loopback.
 *
 * Write endpoints answer 202 {txHash, nonce, from, contract, fn, status: "submitted"} at once, or with
 * $wait 200 {status: "confirmed", blockNumber, gasUsed} (202 {status: "pending"} when the wait times out
 * or the receipt cannot be read). The caller stores txHash (and `from` as signer_address) on its pending
 * anchor; the indexer confirms it from the mined event, never this client. Errors raise
 * ChainBridgeException (the bridge's code, decoded revert name, and, when the transaction may already be
 * on its way, its txHash: see ChainBridgeException for the order of handling) or ChainUnavailableException
 * when the bridge does not answer at all.
 *
 * The HTTP transport is injectable for tests:
 *   fn (string $method, string $url, list<string> $headers, ?string $body, int $timeoutMs): array{0: int, 1: string}
 *
 * Docker (docs/CHAIN-ARCHITECTURE.md §19): the bridge is a container of its own, so "localhost" would be the PHP
 * container itself. With CHAIN_BRIDGE_PRIVATE_NETWORK (config chain.bridge_private_network) the URL may name a
 * compose service instead (http://bridge:3001): one DNS label, which resolves on the private container network
 * only, never a dotted name or an IP literal. The bridge refuses such callers unless it runs in its own container
 * network mode.
 */
final class ChainBridgeClient
{
    /** @var \Closure(string, string, list<string>, ?string, int): array{0: int, 1: string} */
    private readonly \Closure $transport;
    private readonly string $baseUrl;

    /**
     * @param (callable(string, string, list<string>, ?string, int): array{0: int, 1: string})|null $transport
     */
    public function __construct(
        string $baseUrl,
        #[\SensitiveParameter] private readonly string $secret,
        private readonly int $timeoutMs = 15000,
        ?callable $transport = null,
        bool $privateNetwork = false,
    ) {
        $parts = parse_url($baseUrl);
        $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
        $local = in_array($host, ['127.0.0.1', 'localhost', '[::1]'], true)
            || ($privateNetwork && preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $host) === 1 && preg_match('/^\d+$/D', $host) !== 1);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'http' || !$local) {
            throw new \InvalidArgumentException('The chain bridge URL must be http on localhost (the bridge is never exposed).');
        }
        if (strlen($secret) < 32) {
            throw new \InvalidArgumentException('CHAIN_BRIDGE_SECRET must be at least 32 characters.');
        }
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->transport = $transport === null ? self::curlTransport(...) : \Closure::fromCallable($transport);
    }

    public static function fromConfig(Config $config, int $timeoutMs = 15000): self
    {
        return new self(
            (string) $config->get('chain.bridge_url', 'http://127.0.0.1:3001'),
            (string) $config->get('chain.bridge_secret', ''),
            $timeoutMs,
            null,
            (bool) $config->get('chain.bridge_private_network', false),
        );
    }

    /**
     * GET /health: {ok, chainId, blockNumber, signer, deploymentMatches, problems[], …}. A 503 (not ok) is
     * returned, not thrown: it describes why the bridge cannot sign right now.
     *
     * @return array<string, mixed>
     */
    public function health(): array
    {
        [$status, $body] = $this->send('GET', '/health');
        if ($status !== 200 && $status !== 503) {
            throw $this->failure($status, $body);
        }

        return $body;
    }

    /**
     * POST /anchor/batch: AuditAnchor.anchorBatch(root, fromSeq, toSeq, count).
     *
     * @return array<string, mixed>
     */
    public function anchorBatch(string $root, int $fromSeq, int $toSeq, int $count, bool $wait = false): array
    {
        return $this->write('/anchor/batch', ['root' => $root, 'fromSeq' => $fromSeq, 'toSeq' => $toSeq, 'count' => $count], $wait);
    }

    /**
     * POST /anchor/certificate: CertificateRegistry.issueCertificate.
     *
     * @return array<string, mixed>
     */
    public function issueCertificate(string $key, string $tenancyKey, string $contentHash, int $issuedAt, int $expiresAt, bool $wait = false): array
    {
        return $this->write('/anchor/certificate', [
            'key' => $key, 'tenancyKey' => $tenancyKey, 'contentHash' => $contentHash, 'issuedAt' => $issuedAt, 'expiresAt' => $expiresAt,
        ], $wait);
    }

    /**
     * POST /revoke/certificate: CertificateRegistry.revokeCertificate (reason codes in ReasonCodes).
     *
     * @return array<string, mixed>
     */
    public function revokeCertificate(string $key, int $reasonCode, bool $wait = false): array
    {
        return $this->write('/revoke/certificate', ['key' => $key, 'reasonCode' => $reasonCode], $wait);
    }

    /**
     * POST /grant-role: POTVMSRegistry.grantRole after a wallet binding. The binding is the enrolled
     * address's own personal_sign proof as stored in chain_accounts (binding_message, signature_proof), in
     * the format of CHAIN-ARCHITECTURE.md §15; the bridge refuses the grant unless it recovers to $address.
     * The answer adds bindingDigest (keccak256 of the message).
     *
     * @return array<string, mixed>
     */
    public function grantRole(
        string $address,
        int $role,
        string $institutionKey,
        int $accessLevel,
        string $bindingMessage,
        string $bindingSignature,
        bool $wait = false,
    ): array {
        return $this->write('/grant-role', [
            'address' => $address,
            'role' => $role,
            'institutionKey' => $institutionKey,
            'accessLevel' => $accessLevel,
            'binding' => ['message' => $bindingMessage, 'signature' => $bindingSignature],
        ], $wait);
    }

    /**
     * POST /revoke-role: POTVMSRegistry.revokeRole(address) when a wallet is unlinked or replaced, or its
     * account no longer fits the role it holds (CHAIN-ARCHITECTURE.md §16). A revocation removes a capability
     * and can never create an attestation; the registry refuses to revoke the admin (CannotRevokeAdmin).
     *
     * @return array<string, mixed>
     */
    public function revokeRole(string $address, bool $wait = false): array
    {
        return $this->write('/revoke-role', ['address' => $address], $wait);
    }

    /**
     * POST /call/{contract}/{function} for the bridge's allow-list (positional args).
     *
     * @param list<mixed> $args
     * @return array<string, mixed>
     */
    public function call(string $contract, string $function, array $args = [], bool $wait = false): array
    {
        if (preg_match('/^[A-Za-z][A-Za-z0-9]{0,63}$/D', $contract) !== 1 || preg_match('/^[A-Za-z][A-Za-z0-9]{0,63}$/D', $function) !== 1) {
            throw new \InvalidArgumentException('Contract and function names are identifiers.');
        }

        return $this->write('/call/' . $contract . '/' . $function, ['args' => $args], $wait);
    }

    /**
     * POST /recover: the address that personal_sign-ed $message (wallet binding, §2 C8).
     */
    public function recover(string $message, string $signature): string
    {
        [$status, $body] = $this->send('POST', '/recover', ['message' => $message, 'signature' => $signature]);
        if ($status !== 200 || !is_string($body['address'] ?? null) || !Abi::isAddress($body['address'])) {
            throw $this->failure($status, $body);
        }

        return strtolower($body['address']);
    }

    /**
     * GET /status/{txHash}: pending | confirmed | reverted | unknown, with the decoded revert reason.
     *
     * @return array<string, mixed>
     */
    public function status(string $txHash): array
    {
        if (!Abi::isBytes32($txHash)) {
            throw new \InvalidArgumentException('A transaction hash is 32 bytes of hex.');
        }
        [$status, $body] = $this->send('GET', '/status/' . strtolower($txHash));
        if ($status !== 200) {
            throw $this->failure($status, $body);
        }

        return $body;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function write(string $path, array $payload, bool $wait): array
    {
        [$status, $body] = $this->send('POST', $path . ($wait ? '?wait=1' : ''), $payload);
        if (($status !== 200 && $status !== 202) || !is_string($body['txHash'] ?? null) || !Abi::isBytes32($body['txHash'])) {
            throw $this->failure($status, $body);
        }

        return $body;
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function send(string $method, string $path, ?array $payload = null): array
    {
        $headers = ['X-Bridge-Secret: ' . $this->secret, 'Accept: application/json'];
        $body = null;
        if ($payload !== null) {
            $headers[] = 'Content-Type: application/json';
            $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }
        [$status, $text] = ($this->transport)($method, $this->baseUrl . $path, $headers, $body, $this->timeoutMs);
        $decoded = json_decode($text, true);
        if (!is_array($decoded)) {
            throw new ChainUnavailableException(
                'The chain bridge answered HTTP ' . $status . ' without JSON (' . $method . ' ' . strtok($path, '?') . ').',
            );
        }

        return [$status, $decoded];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function failure(int $status, array $body): ChainBridgeException
    {
        $code = is_string($body['error'] ?? null) ? $body['error'] : 'UNEXPECTED_RESPONSE';
        $revert = is_array($body['revert'] ?? null) && is_string($body['revert']['name'] ?? null) ? $body['revert']['name'] : null;
        $message = is_string($body['message'] ?? null) ? mb_substr($body['message'], 0, 300) : 'Unexpected bridge response';
        $txHash = is_string($body['txHash'] ?? null) && Abi::isBytes32($body['txHash']) ? strtolower($body['txHash']) : null;
        $from = $txHash !== null && is_string($body['from'] ?? null) && Abi::isAddress($body['from']) ? strtolower($body['from']) : null;

        return new ChainBridgeException(
            'Bridge HTTP ' . $status . ' ' . $code . ($revert !== null ? ' (' . $revert . ')' : '') . ': ' . $message,
            $status,
            $code,
            $revert,
            $txHash,
            $from,
        );
    }

    /**
     * @param list<string> $headers
     * @return array{0: int, 1: string}
     */
    private static function curlTransport(string $method, string $url, array $headers, ?string $body, int $timeoutMs): array
    {
        $curl = curl_init($url);
        if ($curl === false) {
            throw new ChainUnavailableException('Cannot open a connection to the chain bridge.');
        }
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT_MS => min($timeoutMs, 3000),
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($curl, $options);
        $response = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($curl);
        curl_close($curl);
        if ($errno !== 0 || !is_string($response)) {
            throw new ChainUnavailableException('The chain bridge is unreachable (curl error ' . $errno . ').');
        }

        return [$status, $response];
    }
}
