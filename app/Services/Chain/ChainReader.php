<?php

declare(strict_types=1);

namespace App\Services\Chain;

use App\Core\Config;

/**
 * Read-only JSON-RPC client for the chain node (CHAIN-ARCHITECTURE.md §6: eth_call, eth_blockNumber, …).
 * It never signs or sends a transaction: system writes go through the bridge (ChainBridgeClient) and user
 * attestations through the person's wallet.
 *
 * Failures are typed so callers can degrade (§7): ChainUnavailableException when the node cannot be reached
 * or answers garbage, ChainRpcException when it answers with a JSON-RPC error (a reverted eth_call carries
 * its revert data in ChainRpcException::$data). Messages never contain the RPC URL, which may embed an API
 * key on a hosted node.
 *
 * The HTTP transport is injectable for tests: fn (string $url, string $jsonBody, int $timeoutMs): string
 * returns the response body or throws ChainUnavailableException. The default cURL transport ignores proxy
 * environment variables (like ChainBridgeClient): it always talks to the configured node directly.
 */
final class ChainReader
{
    /** @var \Closure(string, string, int): string */
    private readonly \Closure $transport;
    private int $nextId = 1;

    /**
     * @param (callable(string, string, int): string)|null $transport
     */
    public function __construct(
        private readonly string $rpcUrl,
        private readonly int $timeoutMs = 5000,
        ?callable $transport = null,
    ) {
        if (preg_match('#^https?://[^\s]+$#i', $rpcUrl) !== 1) {
            throw new \InvalidArgumentException('The chain RPC URL must be an http(s) URL.');
        }
        $this->transport = $transport === null ? self::curlTransport(...) : \Closure::fromCallable($transport);
    }

    public static function fromConfig(Config $config, int $timeoutMs = 5000): self
    {
        return new self((string) $config->get('chain.rpc_url', 'http://127.0.0.1:8545'), $timeoutMs);
    }

    /**
     * One JSON-RPC call; returns its "result".
     *
     * @param list<mixed> $params
     */
    public function request(string $method, array $params = []): mixed
    {
        $id = $this->nextId++;
        $body = json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params], JSON_THROW_ON_ERROR);
        $text = ($this->transport)($this->rpcUrl, $body, $this->timeoutMs);
        try {
            $response = json_decode($text, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ChainUnavailableException('The chain node at ' . $this->host() . ' did not answer with JSON (' . $method . ').');
        }
        if (!is_array($response)) {
            throw new ChainUnavailableException('The chain node at ' . $this->host() . ' sent an unexpected answer (' . $method . ').');
        }
        if (isset($response['error'])) {
            $error = is_array($response['error']) ? $response['error'] : [];
            $message = is_string($error['message'] ?? null) ? $error['message'] : 'JSON-RPC error';
            throw new ChainRpcException(
                $method . ': ' . mb_substr($message, 0, 300),
                (int) ($error['code'] ?? 0),
                self::revertData($error['data'] ?? null),
            );
        }
        if (!array_key_exists('result', $response)) {
            throw new ChainUnavailableException('The chain node at ' . $this->host() . ' sent no result (' . $method . ').');
        }

        return $response['result'];
    }

    public function chainId(): int
    {
        return self::quantity($this->request('eth_chainId'), 'eth_chainId');
    }

    public function blockNumber(): int
    {
        return self::quantity($this->request('eth_blockNumber'), 'eth_blockNumber');
    }

    /**
     * A block header (transaction hashes only), or null when the node has no such block.
     *
     * @return array<string, mixed>|null
     */
    public function block(int|string $number): ?array
    {
        $tag = is_int($number) ? '0x' . dechex($number) : $number;
        $block = $this->request('eth_getBlockByNumber', [$tag, false]);

        return is_array($block) ? $block : null;
    }

    /**
     * The hash of block 0: it identifies a chain instance (a restarted Ganache has a new one).
     */
    public function genesisHash(): string
    {
        $hash = $this->block(0)['hash'] ?? null;
        if (!is_string($hash) || !Abi::isBytes32($hash)) {
            throw new ChainUnavailableException('The chain node at ' . $this->host() . ' returned no genesis block.');
        }

        return strtolower($hash);
    }

    /**
     * eth_call: the raw return data (0x hex). A revert throws ChainRpcException with the revert data.
     */
    public function call(string $to, string $data, int|string $block = 'latest'): string
    {
        $tag = is_int($block) ? '0x' . dechex($block) : $block;
        $result = $this->request('eth_call', [['to' => Abi::normaliseAddress($to), 'data' => $data], $tag]);
        if (!is_string($result) || preg_match('/^0x([0-9a-fA-F]{2})*$/D', $result) !== 1) {
            throw new ChainUnavailableException('eth_call returned malformed data.');
        }

        return strtolower($result);
    }

    /**
     * eth_call of a deployed contract's view function, decoded by output name.
     *
     * @param array<array-key, mixed> $args
     * @return array<array-key, mixed>
     */
    public function view(ChainDeployment $deployment, string $contract, string $function, array $args = []): array
    {
        $data = $this->call($deployment->address($contract), $deployment->encodeCall($contract, $function, $args));

        return $deployment->decodeResult($contract, $function, $data);
    }

    /**
     * The deployed bytecode at an address ('0x' when there is none, e.g. after a Ganache restart).
     */
    public function code(string $address): string
    {
        $code = $this->request('eth_getCode', [Abi::normaliseAddress($address), 'latest']);

        return is_string($code) ? strtolower($code) : '0x';
    }

    /**
     * @return array<string, mixed>|null the receipt, or null while the transaction is not mined (or unknown)
     */
    public function receipt(string $txHash): ?array
    {
        $receipt = $this->request('eth_getTransactionReceipt', [strtolower($txHash)]);

        return is_array($receipt) ? $receipt : null;
    }

    /**
     * eth_getTransactionByHash: the transaction (from, to, input, blockNumber, …), pending or mined, or null when
     * the node does not know it.
     *
     * @return array<string, mixed>|null
     */
    public function transaction(string $txHash): ?array
    {
        $tx = $this->request('eth_getTransactionByHash', [strtolower($txHash)]);

        return is_array($tx) ? $tx : null;
    }

    /**
     * eth_getLogs for one contract: the raw logs (address, topics, data, blockNumber, transactionHash, …).
     *
     * @param list<string|null> $topics topic0 (the event), then indexed arguments; null matches anything
     * @return list<array<string, mixed>>
     */
    public function logs(string $address, array $topics, int $fromBlock, int|string $toBlock = 'latest'): array
    {
        $logs = $this->request('eth_getLogs', [[
            'address' => Abi::normaliseAddress($address),
            'topics' => $topics,
            'fromBlock' => '0x' . dechex($fromBlock),
            'toBlock' => is_int($toBlock) ? '0x' . dechex($toBlock) : $toBlock,
        ]]);
        if (!is_array($logs) || !array_is_list($logs)) {
            throw new ChainUnavailableException('eth_getLogs returned malformed data.');
        }

        return array_values(array_filter($logs, 'is_array'));
    }

    /**
     * The host (and port) of the RPC URL, for messages: never the path or credentials.
     */
    public function host(): string
    {
        $parts = parse_url($this->rpcUrl);
        $host = is_array($parts) ? (string) ($parts['host'] ?? '?') : '?';

        return is_array($parts) && isset($parts['port']) ? $host . ':' . $parts['port'] : $host;
    }

    /**
     * A JSON-RPC quantity (0x hex) as an int.
     */
    public static function quantity(mixed $value, string $what = 'quantity'): int
    {
        if (!is_string($value) || preg_match('/^0x[0-9a-fA-F]{1,15}$/D', $value) !== 1) {
            throw new ChainUnavailableException($what . ' returned a malformed quantity.');
        }

        return (int) hexdec(substr($value, 2));
    }

    private static function revertData(mixed $data): ?string
    {
        if (is_array($data)) {
            $data = $data['data'] ?? ($data['result'] ?? null);
        }

        return is_string($data) && preg_match('/^0x([0-9a-fA-F]{2})*$/D', $data) === 1 ? strtolower($data) : null;
    }

    private static function curlTransport(string $url, string $body, int $timeoutMs): string
    {
        $host = (string) (parse_url($url, PHP_URL_HOST) ?? '?');
        $curl = curl_init($url);
        if ($curl === false) {
            throw new ChainUnavailableException('Cannot open a connection to the chain node at ' . $host . '.');
        }
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT_MS => min($timeoutMs, 3000),
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            // Never through a proxy named in the environment (http_proxy, HTTPS_PROXY, ALL_PROXY): cron and
            // CLI runs of the integrity checks would otherwise trust whatever that proxy answers. A hosted
            // node that needs a proxy would get an explicit setting, never an inherited one.
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
        ]);
        $response = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($curl);
        curl_close($curl);
        if ($errno !== 0 || !is_string($response)) {
            throw new ChainUnavailableException('The chain node at ' . $host . ' is unreachable (curl error ' . $errno . ').');
        }
        if ($status !== 200) {
            throw new ChainUnavailableException('The chain node at ' . $host . ' answered HTTP ' . $status . '.');
        }

        return $response;
    }
}
