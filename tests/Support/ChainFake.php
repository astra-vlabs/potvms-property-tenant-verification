<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Config;
use App\Core\Container;
use App\Core\Database;
use App\Core\Uuid;
use App\Repositories\ChainAccountRepository;
use App\Services\Chain\Abi;
use App\Services\Chain\ChainActions;
use App\Services\Chain\ChainBridgeClient;
use App\Services\Chain\ChainClients;
use App\Services\Chain\ChainDeployment;
use App\Services\Chain\ChainReader;
use App\Services\Chain\ChainUnavailableException;
use App\Services\Chain\WalletBindingService;

/**
 * The chain layer switched ON for one feature test, against no real chain (docs/CHAIN-ARCHITECTURE.md §16):
 *
 *   $chain = ChainFake::install($this, $this->db);   // in setUp() or at the top of a test
 *
 * Every container the test builds from then on (each simulated request, $this->container(), a job) gets:
 *  - config('chain.*') with enabled = true, chain id 1337, a dev RPC URL, a bridge URL and secret;
 *  - ChainDeployment: the real compiled ABIs at fixed addresses (ChainTestDeployment) with a fresh genesis hash;
 *  - ChainBridgeClient: a real client whose HTTP transport is answered here (every request recorded in
 *    $chain->bridgeRequests: method, path, decoded body);
 *  - ChainReader: a real reader whose JSON-RPC is answered here (views, logs, receipts you script).
 *
 * Scripting the bridge:
 *   $chain->answerNext('/anchor/certificate', 504, ['error' => 'SUBMIT_UNCERTAIN', 'txHash' => $tx, 'from' => $admin]);
 *   $chain->answerNext('/grant-role', 409, ['error' => 'CONTRACT_REVERT', 'revert' => ['name' => 'RoleAlreadyAssigned']]);
 *   $chain->bridgeDown(); … $chain->bridgeUp();          // the bridge does not answer at all (TC35)
 *   Unscripted writes answer 202 {txHash (new), from: account 0, status: submitted}; /health answers ok.
 *   /recover answers the address a signature was made for with signature():
 *     $sig = $chain->signature($address, $message);          // "the wallet signed it"
 *     $sig = $chain->forgedSignature($message, $other);      // recovers to another address
 *
 * Scripting the node (ChainReader):
 *   $chain->onView('POTVMSRegistry', 'memberOf', fn (array $args) => [[5, 0, $zero]]);   // positional outputs
 *   $chain->addLog('POTVMSRegistry', 'RoleGranted', ['account' => $a, 'role' => 5, 'institutionKey' => $z, 'accessLevel' => 0], $tx, 12);
 *   $chain->chainDown(); … $chain->chainUp();            // the node does not answer (the bridge too)
 *   $tx = $chain->sent($anchorId);                       // the actor's wallet sent this anchor's exact call: the node
 *                                                        // knows the transaction (eth_getTransactionByHash), so a
 *                                                        // post-back of $tx is accepted (§18); newTxHash() it does not
 *   $chain->transaction($tx, ['from' => …, 'to' => …, 'input' => …]);   // any other transaction the node knows
 *
 * Simulating the indexer (Path C), exactly as indexer/src/store.js would write it:
 *   $eventId = $chain->confirm($anchorId);               // (submitted with a hash first if still pending), a
 *                                                        // chain_events row decoded from the anchor's calldata, and
 *                                                        // the anchor confirmed (block, event_id, confirmed_at)
 *   $chain->confirm($anchorId, ['role' => '5']);         // override event args (decimal strings for uints)
 *   $chain->revert($anchorId, 'TenancyOverlap');         // mined but reverted
 *   $chain->head(120);                                   // the indexer's head (confirmations = head − block)
 *
 * Wallets: $chain->bindWallet($userId, $address, $chainRole) links one with a real binding message and a
 * fake signature (source 'signature'), as WalletBindingService would; ChainFactory::bind() links a demo key.
 */
final class ChainFake
{
    public const SECRET = 'fake-bridge-secret-0123456789abcdef-0123456789';
    public const SYSTEM_SIGNER = '0x90f8bf6a479f320ead074411a4b0e7944ea8c9c1';

    public readonly ChainDeployment $deployment;
    public readonly ChainBridgeClient $bridge;
    public readonly ChainReader $reader;

    /** @var list<array{method: string, path: string, body: array<string, mixed>|null, down: bool}> */
    public array $bridgeRequests = [];

    private bool $bridgeIsDown = false;
    private bool $chainIsDown = false;
    private int $headBlock = 100;
    private ?int $latestBlockTime = null;
    private int $sequence = 0;

    /** @var array<string, list<array{0: int, 1: array<string, mixed>}>> path => one-shot answers */
    private array $answers = [];

    /** @var array<string, string> message ‖ signature => recovered address */
    private array $signers = [];

    /** @var array<string, callable(array<array-key, mixed>, string): array<int, mixed>> "Contract.fn" => outputs */
    private array $views = [];

    /** @var list<array<string, mixed>> raw logs for eth_getLogs */
    private array $logs = [];

    /** @var array<string, array<string, mixed>> tx hash => receipt */
    private array $receipts = [];

    /** @var array<string, array<string, mixed>> tx hash => transaction (eth_getTransactionByHash) */
    private array $transactions = [];

    private function __construct(private readonly Database $db, private readonly array $config)
    {
        $this->deployment = ChainTestDeployment::make(['genesisHash' => '0x' . bin2hex(random_bytes(32))]);
        $this->bridge = new ChainBridgeClient(
            'http://127.0.0.1:3001',
            self::SECRET,
            2000,
            fn (string $method, string $url, array $headers, ?string $body, int $timeout): array => $this->bridgeAnswer($method, $url, $body),
        );
        $this->reader = new ChainReader(
            'http://127.0.0.1:8545',
            2000,
            fn (string $url, string $body, int $timeout): string => $this->rpcAnswer($body),
        );
    }

    /**
     * @param array<string, mixed> $config overrides of config('chain.*')
     */
    public static function install(FeatureTestCase $test, Database $db, array $config = []): self
    {
        $fake = new self($db, $config);
        $test->onEachContainer(static function (Container $c) use ($fake): void {
            $fake->wire($c);
        });

        return $fake;
    }

    /**
     * Puts the fake clients and the chain configuration in a container.
     */
    public function wire(Container $c): void
    {
        /** @var array<string, mixed> $items */
        $items = require dirname(__DIR__, 2) . '/config/config.php';
        $items['chain'] = array_replace($items['chain'], [
            'enabled' => true,
            'chain_id' => ChainDeployment::DEV_CHAIN_ID,
            'allow_production_chain' => false,
            'demo_mode' => false,
            'rpc_url' => 'http://127.0.0.1:8545',
            'wallet_rpc_url' => 'http://127.0.0.1:8545',
            'bridge_url' => 'http://127.0.0.1:3001',
            'bridge_secret' => self::SECRET,
            'audit_batch_seconds' => 300,
        ], $this->config);
        $c->instance(Config::class, new Config($items));
        $c->instance(ChainDeployment::class, $this->deployment);
        $c->instance(ChainBridgeClient::class, $this->bridge);
        $c->instance(ChainReader::class, $this->reader);
        $c->set(ChainClients::class, static fn (Container $inner): ChainClients => new ChainClients($inner));
    }

    // ------------------------------------------------------------------ outages

    public function bridgeDown(): void
    {
        $this->bridgeIsDown = true;
    }

    public function bridgeUp(): void
    {
        $this->bridgeIsDown = false;
    }

    /** The node stops answering, and so does the bridge (it needs the node). */
    public function chainDown(): void
    {
        $this->chainIsDown = true;
        $this->bridgeIsDown = true;
    }

    public function chainUp(): void
    {
        $this->chainIsDown = false;
        $this->bridgeIsDown = false;
    }

    // ------------------------------------------------------------------ the bridge

    /**
     * The next request to $path answers $status with $body (once).
     *
     * @param array<string, mixed> $body
     */
    public function answerNext(string $path, int $status, array $body): void
    {
        $this->answers[$path][] = [$status, $body];
    }

    /**
     * A signature /recover resolves to $address for exactly $message ("the wallet signed it").
     */
    public function signature(string $address, string $message): string
    {
        $signature = '0x' . substr(hash('sha512', $message . '|' . strtolower($address) . '|' . (++$this->sequence)), 0, 128) . '1b';
        $this->signers[$message . "\n" . strtolower($signature)] = strtolower($address);

        return $signature;
    }

    /**
     * A signature over $message made by another key than the one claimed: /recover gives $recoversTo.
     */
    public function forgedSignature(string $message, string $recoversTo): string
    {
        return $this->signature($recoversTo, $message);
    }

    /**
     * Requests the bridge received for one path.
     *
     * @return list<array{method: string, path: string, body: array<string, mixed>|null, down: bool}>
     */
    public function requestsTo(string $path): array
    {
        return array_values(array_filter($this->bridgeRequests, static fn (array $r): bool => $r['path'] === $path));
    }

    // ------------------------------------------------------------------ the node

    /**
     * @param callable(array<array-key, mixed>, string): array<int, mixed> $outputs decoded args by name (and the eth_call's
     *                                                                     "from", lowercase or '') → positional outputs
     */
    public function onView(string $contract, string $function, callable $outputs): void
    {
        $this->views[$contract . '.' . $function] = $outputs;
    }

    /**
     * A log the node returns from eth_getLogs (and the receipt of its transaction).
     *
     * @param array<string, mixed> $args event arguments by name (indexed ones become topics)
     */
    public function addLog(string $contract, string $event, array $args, string $txHash, int $block, ?string $from = null): void
    {
        $item = $this->deployment->event($contract, $event);
        $topics = [Abi::eventTopic(Abi::signature($item))];
        $types = [];
        $values = [];
        foreach ($item['inputs'] as $input) {
            $type = Abi::types([$input])[0];
            if ($input['indexed'] ?? false) {
                $topics[] = Abi::encode([$type], [$args[$input['name']]]);
                continue;
            }
            $types[] = $type;
            $values[] = $args[$input['name']];
        }
        $this->logs[] = [
            'address' => $this->deployment->address($contract),
            'topics' => $topics,
            'data' => Abi::encode($types, $values),
            'blockNumber' => '0x' . dechex($block),
            'transactionHash' => strtolower($txHash),
            'logIndex' => '0x0',
        ];
        $this->receipts[strtolower($txHash)] = [
            'transactionHash' => strtolower($txHash),
            'from' => strtolower($from ?? self::SYSTEM_SIGNER),
            'status' => '0x1',
            'blockNumber' => '0x' . dechex($block),
        ];
    }

    /**
     * The timestamp of the node's latest block (eth_getBlockByNumber 'latest'; default: now). An idle chain's
     * latest block can be older than a record made a moment ago (AnchorQueueService 'chain_clock_behind').
     */
    public function blockTime(int $timestamp): void
    {
        $this->latestBlockTime = $timestamp;
    }

    /**
     * The indexer's head (chain_state), so the status JSON can count confirmations.
     */
    public function head(int $block): void
    {
        $this->headBlock = $block;
        $this->db->run(
            'INSERT INTO chain_state (id, chain_id, genesis_hash, head_block, last_indexed_block, indexer_heartbeat_at, rpc_ok_at)
             VALUES (1, ?, ?, ?, ?, NOW(), NOW())
             ON DUPLICATE KEY UPDATE chain_id = VALUES(chain_id), genesis_hash = VALUES(genesis_hash), head_block = VALUES(head_block),
                 last_indexed_block = VALUES(last_indexed_block), indexer_heartbeat_at = NOW(), rpc_ok_at = NOW(), rpc_error_since = NULL',
            [1337, $this->deployment->genesisHash(), $block, $block],
        );
    }

    public function newTxHash(): string
    {
        return '0x' . bin2hex(random_bytes(32));
    }

    /**
     * "The wallet sent this anchor's transaction": the node knows a transaction (pending, not mined yet) from the
     * acting user's linked wallet (Path A; the anchor's signer or the system signer on Path B) to the anchor's
     * contract with exactly its calldata. $overrides replace from, to or input (a transaction that is NOT the
     * anchor's). Returns its hash.
     *
     * @param array<string, mixed> $overrides
     */
    public function sent(string $anchorId, array $overrides = []): string
    {
        $anchor = $this->db->fetchOne('SELECT * FROM chain_anchors WHERE id = ?', [$anchorId]) ?? throw new \LogicException('No anchor ' . $anchorId);
        $from = $anchor['signing_path'] === 'A'
            ? (string) ($this->db->fetchValue('SELECT address FROM chain_accounts WHERE user_id = ?', [(string) $anchor['actor_user_id']]) ?? '')
            : strtolower((string) ($anchor['signer_address'] ?? self::SYSTEM_SIGNER));
        $hash = $this->newTxHash();
        $this->transaction($hash, $overrides + [
            'from' => $from,
            'to' => $this->deployment->address((string) $anchor['contract_name']),
            'input' => (string) $anchor['calldata'],
        ]);

        return $hash;
    }

    /**
     * A transaction the node knows (eth_getTransactionByHash answers it).
     *
     * @param array<string, mixed> $tx from, to, input (and anything else a node returns)
     */
    public function transaction(string $txHash, array $tx): void
    {
        $this->transactions[strtolower($txHash)] = [
            'hash' => strtolower($txHash),
            'from' => strtolower((string) ($tx['from'] ?? '')),
            'to' => strtolower((string) ($tx['to'] ?? '')),
            'input' => strtolower((string) ($tx['input'] ?? '0x')),
            'value' => '0x0',
            'blockNumber' => $tx['blockNumber'] ?? null,
        ];
    }

    // ------------------------------------------------------------------ the indexer

    /**
     * "The indexer confirmed anchor X with event Y": the anchor becomes submitted (with a hash) if it was
     * pending, its event is indexed into chain_events (arguments decoded from the anchor's own calldata,
     * $args overriding), and the anchor is confirmed exactly as indexer/src/store.js settleAnchor() does it.
     *
     * @param array<string, mixed> $args event argument overrides (bytes32/address lowercase hex, uints as
     *                                   decimal strings, as the indexer stores them)
     * @return int the chain_events id
     */
    public function confirm(string $anchorId, array $args = [], ?int $block = null): int
    {
        $anchor = $this->submitted($anchorId);
        $spec = ChainActions::describe((string) $anchor['action']);
        $call = Abi::decodeFunctionCall($this->deployment->function($spec['contract'], $spec['function']), (string) $anchor['calldata']);
        $event = $this->deployment->event($spec['contract'], $spec['event']);
        $eventArgs = [];
        foreach ($event['inputs'] as $input) {
            $name = (string) $input['name'];
            $value = $args[$name] ?? $call[$name] ?? ($call['r'][$name] ?? null);
            $eventArgs[$name] = self::format($value, (string) $input['type']);
        }
        $keyless = in_array($spec['function'], ['grantRole', 'revokeRole', 'sealImports'], true) && $spec['contract'] === 'POTVMSRegistry';
        $block ??= ++$this->headBlock;
        $from = $anchor['signing_path'] === 'A'
            ? (string) ($this->db->fetchValue('SELECT address FROM chain_accounts WHERE user_id = ?', [(string) $anchor['actor_user_id']]) ?? '')
            : strtolower((string) ($anchor['signer_address'] ?? self::SYSTEM_SIGNER));
        $this->db->insert('chain_events', [
            'chain_id' => 1337,
            'contract_name' => $spec['contract'],
            'contract_address' => $this->deployment->address($spec['contract']),
            'event_name' => $spec['event'],
            'tx_hash' => (string) $anchor['tx_hash'],
            'log_index' => 0,
            'block_number' => $block,
            'block_hash' => '0x' . bin2hex(random_bytes(32)),
            'block_timestamp' => time(),
            'tx_from' => $from === '' ? null : $from,
            'record_key' => $keyless ? null : strtolower((string) $anchor['record_key']),
            'args_json' => json_encode($eventArgs, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'gas_used' => 51234,
        ]);
        $eventId = (int) $this->db->pdo()->lastInsertId();
        $this->settle($anchorId, 'confirmed', null, $block, $eventId);

        return $eventId;
    }

    /**
     * The transaction was mined but reverted: the anchor is settled 'reverted' with the decoded name.
     */
    public function revert(string $anchorId, string $revertName): void
    {
        $this->submitted($anchorId);
        $this->settle($anchorId, 'reverted', $revertName, ++$this->headBlock, null);
    }

    /**
     * The indexer failed the anchor with a fixed code (e.g. sender_mismatch).
     */
    public function settleFailed(string $anchorId, string $code): void
    {
        $this->submitted($anchorId);
        $this->settle($anchorId, 'failed', $code, ++$this->headBlock, null);
    }

    // ------------------------------------------------------------------ wallets

    /**
     * Links a wallet as a verified signature binding would (source 'signature', the §15 message, a fake
     * signature this fake's /recover resolves), with $chainRole already on chain (null: none yet).
     */
    public function bindWallet(string $userId, string $address, ?int $chainRole = null): string
    {
        $nonce = bin2hex(random_bytes(32));
        $now = date('Y-m-d H:i:s');
        $message = WalletBindingService::message(
            $address,
            1337,
            $nonce,
            $now,
            date('Y-m-d H:i:s', time() + 600),
            WalletBindingService::DEFAULT_URI,
            WalletBindingService::accountCode($userId),
        );
        $id = Uuid::v4();
        $this->db->insert('chain_accounts', [
            'id' => $id,
            'user_id' => $userId,
            'address' => strtolower($address),
            'chain_role' => $chainRole,
            'binding_message' => $message,
            'signature_proof' => $this->signature($address, $message),
            'source' => ChainAccountRepository::SOURCE_SIGNATURE,
            'verified_at' => $now,
        ]);

        return $id;
    }

    // ------------------------------------------------------------------ internals

    /**
     * @return array<string, mixed> the anchor, submitted with a hash
     */
    private function submitted(string $anchorId): array
    {
        $anchor = $this->db->fetchOne('SELECT * FROM chain_anchors WHERE id = ?', [$anchorId]) ?? throw new \LogicException('No anchor ' . $anchorId);
        if ($anchor['status'] === 'pending') {
            $this->db->run(
                'UPDATE chain_anchors SET status = ?, tx_hash = ?, submitted_at = NOW(), attempts = attempts + 1, next_attempt_at = NULL
                  WHERE id = ?',
                ['submitted', $this->newTxHash(), $anchorId],
            );
            $anchor = $this->db->fetchOne('SELECT * FROM chain_anchors WHERE id = ?', [$anchorId]) ?? $anchor;
        }
        if ($anchor['status'] !== 'submitted') {
            throw new \LogicException('Anchor ' . $anchorId . ' is ' . $anchor['status'] . ', not submitted.');
        }

        return $anchor;
    }

    private function settle(string $anchorId, string $status, ?string $error, int $block, ?int $eventId): void
    {
        $this->db->run(
            'UPDATE chain_anchors SET status = ?, last_error = ?, block_number = ?, block_timestamp = ?, gas_used = ?, event_id = ?,
                    chain_id = ?, genesis_hash = ?, confirmed_at = CASE WHEN ? = ? THEN NOW() ELSE confirmed_at END, next_attempt_at = NULL
              WHERE id = ? AND status = ?',
            [$status, $error, $block, time(), 51234, $eventId, 1337, $this->deployment->genesisHash(), $status, 'confirmed', $anchorId, 'submitted'],
        );
    }

    /**
     * A decoded value as the indexer stores it in args_json.
     */
    private static function format(mixed $value, string $type): mixed
    {
        if ($value === null) {
            return null;
        }
        if ($type === 'bool') {
            return (bool) $value;
        }
        if (str_starts_with($type, 'uint') || str_starts_with($type, 'int')) {
            return (string) $value;
        }

        return is_string($value) ? strtolower($value) : $value;
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function bridgeAnswer(string $method, string $url, ?string $body): array
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $payload = $body === null ? null : json_decode($body, true);
        $this->bridgeRequests[] = [
            'method' => $method,
            'path' => $path,
            'body' => is_array($payload) ? $payload : null,
            'down' => $this->bridgeIsDown,
        ];
        if ($this->bridgeIsDown) {
            throw new ChainUnavailableException('The chain bridge is unreachable (curl error 7).');
        }
        if (($this->answers[$path] ?? []) !== []) {
            [$status, $answer] = array_shift($this->answers[$path]);

            return [$status, (string) json_encode($answer)];
        }
        if ($path === '/recover') {
            $key = (string) ($payload['message'] ?? '') . "\n" . strtolower((string) ($payload['signature'] ?? ''));
            if (!isset($this->signers[$key])) {
                return [400, (string) json_encode(['error' => 'INVALID_SIGNATURE', 'message' => 'The signature is malformed or not recoverable.'])];
            }

            return [200, (string) json_encode(['address' => $this->signers[$key]])];
        }
        if ($path === '/health') {
            return [200, (string) json_encode(['ok' => true, 'chainId' => 1337, 'blockNumber' => $this->headBlock, 'problems' => []])];
        }

        return [202, (string) json_encode([
            'txHash' => $this->newTxHash(),
            'nonce' => ++$this->sequence,
            'from' => self::SYSTEM_SIGNER,
            'status' => 'submitted',
        ])];
    }

    private function rpcAnswer(string $body): string
    {
        if ($this->chainIsDown) {
            throw new ChainUnavailableException('The chain node at 127.0.0.1:8545 is unreachable (curl error 7).');
        }
        $request = json_decode($body, true);
        $params = (array) ($request['params'] ?? []);
        $reply = static fn (mixed $result): string => (string) json_encode(['jsonrpc' => '2.0', 'id' => $request['id'] ?? 1, 'result' => $result]);
        switch ($request['method'] ?? '') {
            case 'eth_chainId':
                return $reply('0x539');
            case 'eth_blockNumber':
                return $reply('0x' . dechex($this->headBlock));
            case 'eth_getBlockByNumber':
                $genesis = ($params[0] ?? null) === '0x0';

                return $reply([
                    'number' => $params[0] ?? '0x0',
                    'hash' => $genesis ? $this->deployment->genesisHash() : '0x' . str_repeat('ab', 32),
                    'timestamp' => '0x' . dechex($genesis ? 0 : ($this->latestBlockTime ?? time())),
                ]);
            case 'eth_getCode':
                return $reply('0x6080');
            case 'eth_getTransactionReceipt':
                return $reply($this->receipts[strtolower((string) ($params[0] ?? ''))] ?? null);
            case 'eth_getTransactionByHash':
                return $reply($this->transactions[strtolower((string) ($params[0] ?? ''))] ?? null);
            case 'eth_getLogs':
                return $reply($this->filterLogs((array) ($params[0] ?? [])));
            case 'eth_call':
                return $this->view((array) ($params[0] ?? []), $reply, (int) ($request['id'] ?? 1));
        }

        return (string) json_encode(['jsonrpc' => '2.0', 'id' => $request['id'] ?? 1, 'error' => ['code' => -32601, 'message' => 'not faked']]);
    }

    /**
     * @param array<string, mixed> $call {to, data}
     * @param callable(mixed): string $reply
     */
    private function view(array $call, callable $reply, int $id): string
    {
        $contract = $this->deployment->contractAt((string) ($call['to'] ?? ''));
        $data = strtolower((string) ($call['data'] ?? ''));
        foreach ($contract === null ? [] : $this->deployment->abi($contract) as $item) {
            if ($item['type'] !== 'function' || Abi::selector(Abi::signature($item)) !== substr($data, 0, 10)) {
                continue;
            }
            $handler = $this->views[$contract . '.' . $item['name']] ?? null;
            if ($handler === null) {
                break;
            }
            // The call's sender (eth_call "from", lowercase; '' when none) comes second, so a handler can emulate a
            // rule on msg.sender (e.g. InvestigativeAccess's SelfDecision); handlers that take only the args ignore it.
            $outputs = $handler(Abi::decodeFunctionCall($item, $data), strtolower((string) ($call['from'] ?? '')));

            return $reply(Abi::encode(Abi::types((array) $item['outputs']), $outputs));
        }

        $error = ['code' => -32000, 'message' => 'execution reverted (no fake view)'];

        return (string) json_encode(['jsonrpc' => '2.0', 'id' => $id, 'error' => $error]);
    }

    /**
     * @param array<string, mixed> $filter
     * @return list<array<string, mixed>>
     */
    private function filterLogs(array $filter): array
    {
        $address = strtolower((string) ($filter['address'] ?? ''));
        $topics = (array) ($filter['topics'] ?? []);

        return array_values(array_filter($this->logs, static function (array $log) use ($address, $topics): bool {
            if ($address !== '' && strtolower((string) $log['address']) !== $address) {
                return false;
            }
            foreach ($topics as $i => $topic) {
                if ($topic !== null && strtolower((string) ($log['topics'][$i] ?? '')) !== strtolower((string) $topic)) {
                    return false;
                }
            }

            return true;
        }));
    }
}
