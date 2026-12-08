<?php

declare(strict_types=1);

namespace App\Services\Chain;

use App\Core\AuthUser;
use App\Core\Database;
use App\Core\Hasher;
use App\Repositories\ChainAccountRepository;
use App\Repositories\ChainExplorerRepository;
use App\Repositories\ChainStateRepository;
use App\Repositories\IntegrityRepository;
use App\Services\Audit;
use App\Services\Guards\ChainOpsGuard;

/**
 * The embedded block explorer (/admin/chain/explorer; prompt "Embedded Block Explorer"): the development chain's
 * latest blocks inside the admin workspace, each with its transactions, their decoded POTVMS events, the gas they
 * used and who sent them, resolved from chain_accounts to the wallet's role and POTVMS account ("Tenant A (Tendai
 * Moyo) confirmed tenancy TN-DEMO-0001"), and a search by transaction hash, block number or hash, address, record
 * key, commitment or a POTVMS reference.
 *
 * Two sources, never a write:
 *  - the node (ChainReader): the blocks themselves, empty ones included, with every transaction's sender and
 *    target. Asked live; when it cannot be reached the explorer says so and falls back to
 *  - the index (chain_events, the indexer's mirror): the blocks that hold a POTVMS event, with the decoded events.
 *    It always supplies the decoding; a transaction the index does not know is shown as such, never guessed.
 *
 * The page is audited (chain.explorer.view, chain.explorer.search with a query digest, never the query). The JSON
 * the page polls every few seconds for new blocks (poll()) is the same view refreshing and is not audited: it
 * would put hundreds of rows an hour into the append-only audit trail and say nothing new.
 */
final class ChainExplorerService
{
    /** Blocks per page and per poll. */
    public const BLOCKS = 12;

    /** Transactions a search lists at most. */
    public const RESULTS = 60;

    /** How often the page asks for new blocks (ms). */
    public const POLL_MS = 4000;

    /**
     * 'events' (the default: a development chain mines many empty blocks, review P2-8): the blocks holding a POTVMS
     * event, from the index; 'all': every block from the node.
     */
    public const FILTERS = ['events', 'all'];

    public const DEFAULT_FILTER = 'events';

    /** The fewest hex digits a hash prefix search takes (review P2-9). */
    public const PREFIX_MIN = 8;

    /** @var array<string, string>|null address => demo label (§10), per request */
    private ?array $demoLabels = null;

    /** @var array<string, int>|null address => role on chain (latest RoleGranted / RoleRevoked), per request */
    private ?array $roles = null;

    public function __construct(
        private readonly Database $db,
        private readonly ChainMode $mode,
        private readonly ChainClients $clients,
        private readonly ChainExplorerRepository $repo,
        private readonly ChainStateRepository $state,
        private readonly IntegrityRepository $integrity,
        private readonly ChainAccountRepository $accounts,
        private readonly ChainOpsGuard $guard,
        private readonly Audit $audit,
        private readonly Hasher $hasher,
    ) {
    }

    /**
     * The page: the latest blocks (or those before $before), or a search's results, and the wallets on the chain.
     *
     * @return array<string, mixed>
     */
    public function page(AuthUser $admin, string $filter, string $query, ?int $before = null): array
    {
        $this->guard->authorize($admin, 'explorer.view', []);
        $filter = in_array($filter, self::FILTERS, true) ? $filter : self::DEFAULT_FILTER;
        $query = trim($query);
        $base = [
            'enabled' => $this->mode->enabled(),
            'guard_problem' => $this->mode->configured() ? $this->mode->guardProblem() : null,
            'dev_chain' => $this->mode->devChain(),
            'filter' => $filter,
            'query' => $query,
            'before' => $before,
            'poll_ms' => self::POLL_MS,
            'generated_at' => $this->db->now(),
        ];
        if (!$base['enabled']) {
            $this->db->transaction(function (): void {
                $this->audit->record('chain.explorer.view', context: ['enabled' => false]);
            });

            return $base;
        }
        if ($query !== '') {
            $search = $this->search($query);
            $this->db->transaction(function () use ($query, $search): void {
                $this->audit->record(
                    'chain.explorer.search',
                    outcome: $search['kind'] === 'none' ? Audit::OUTCOME_NO_MATCH : Audit::OUTCOME_SUCCESS,
                    queryDigest: $this->hasher->digest(['explorer' => strtolower($query)]),
                    context: ['kind' => $search['kind'], 'transactions' => count($search['txs'])],
                );
            });

            return $base + ['search' => $search, 'wallets' => $this->wallets()];
        }
        $feed = $this->feed($filter, null, $before);
        $this->db->transaction(function () use ($filter, $feed): void {
            $this->audit->record('chain.explorer.view', context: [
                'enabled' => true,
                'filter' => $filter,
                'source' => $feed['source'],
                'head' => $feed['head'],
            ]);
        });

        return $base + ['feed' => $feed, 'wallets' => $this->wallets()];
    }

    /**
     * The blocks after $after (newest first, at most BLOCKS), for the page's poll.
     *
     * @return array<string, mixed>
     */
    public function poll(AuthUser $admin, string $filter, ?int $after): array
    {
        $this->guard->authorize($admin, 'explorer.view', []);
        if (!$this->mode->enabled()) {
            return ['enabled' => false, 'source' => null, 'reachable' => null, 'head' => null, 'blocks' => [], 'gap' => false];
        }
        $filter = in_array($filter, self::FILTERS, true) ? $filter : self::DEFAULT_FILTER;

        return ['enabled' => true] + $this->feed($filter, $after, null);
    }

    // ------------------------------------------------------------------ blocks

    /**
     * The latest blocks from the node ('all'), or from the index ('events', or while the node is unreachable).
     *
     * @return array{source: string, reachable: bool|null, head: int|null, blocks: list<array<string, mixed>>, gap: bool,
     *     older: int|null}
     */
    private function feed(string $filter, ?int $after, ?int $before): array
    {
        $reachable = null;
        $head = null;
        if ($filter === 'all') {
            try {
                $reader = $this->clients->reader();
                $head = $reader->blockNumber();
                $reachable = true;
                $top = $before !== null ? min($head, $before - 1) : $head;
                $floor = max(0, $after !== null ? $after + 1 : 0);
                $raw = [];
                for ($n = $top; $n >= $floor && count($raw) < self::BLOCKS; $n--) {
                    $block = $reader->request('eth_getBlockByNumber', ['0x' . dechex($n), true]);
                    if (is_array($block)) {
                        $raw[] = self::nodeBlock($n, $block);
                    }
                }
                $blocks = $this->assemble($raw);
                $oldest = $blocks === [] ? null : (int) $blocks[count($blocks) - 1]['number'];

                return [
                    'source' => 'node',
                    'reachable' => true,
                    'head' => $head,
                    'blocks' => $blocks,
                    'gap' => $after !== null && $top - $after > self::BLOCKS,
                    'older' => $oldest !== null && $oldest > 0 ? $oldest : null,
                ];
            } catch (ChainUnavailableException | ChainRpcException | \InvalidArgumentException) {
                $reachable = false;
            }
        }
        $state = $this->state->current();
        $raw = array_map(static fn (array $b): array => [
            'number' => $b['number'],
            'hash' => $b['hash'],
            'timestamp' => $b['timestamp'],
            'gas_used' => $b['gas_used'],
            'txs' => null,
        ], $this->repo->indexedBlocks(self::BLOCKS, $after, $before));
        $blocks = $this->assemble($raw);
        $oldest = $blocks === [] ? null : (int) $blocks[count($blocks) - 1]['number'];

        return [
            'source' => 'index',
            'reachable' => $reachable ?? ($state['chain_reachable'] ?? null),
            'head' => $head ?? ($state['head_block'] ?? $this->repo->latestIndexedBlock()),
            'blocks' => $blocks,
            'gap' => false,
            'older' => $oldest !== null && count($blocks) === self::BLOCKS ? $oldest : null,
        ];
    }

    /**
     * A block as the node returned it (eth_getBlockByNumber with full transactions): number, hash, time, gas and
     * its transactions in order (hash, from, to).
     *
     * @param array<string, mixed> $block
     * @return array<string, mixed>
     */
    private static function nodeBlock(int $number, array $block): array
    {
        $quantity = static function (mixed $value): ?int {
            try {
                return $value === null ? null : ChainReader::quantity($value);
            } catch (ChainUnavailableException) {
                return null;
            }
        };
        $txs = [];
        foreach ((array) ($block['transactions'] ?? []) as $tx) {
            if (is_array($tx) && is_string($tx['hash'] ?? null)) {
                $txs[] = [
                    'hash' => strtolower($tx['hash']),
                    'from' => is_string($tx['from'] ?? null) ? strtolower($tx['from']) : null,
                    'to' => is_string($tx['to'] ?? null) ? strtolower($tx['to']) : null,
                ];
            } elseif (is_string($tx)) {
                $txs[] = ['hash' => strtolower($tx), 'from' => null, 'to' => null];
            }
        }

        return [
            'number' => $number,
            'hash' => is_string($block['hash'] ?? null) ? strtolower($block['hash']) : null,
            'timestamp' => $quantity($block['timestamp'] ?? null),
            'gas_used' => $quantity($block['gasUsed'] ?? null),
            'txs' => $txs,
        ];
    }

    /**
     * Blocks (node or index) with their transactions and decoded events, every wallet and record resolved.
     *
     * @param list<array<string, mixed>> $raw
     * @return list<array<string, mixed>>
     */
    private function assemble(array $raw): array
    {
        if ($raw === []) {
            return [];
        }
        $events = $this->repo->eventsInBlocks(array_map(static fn (array $b): int => (int) $b['number'], $raw));
        $byBlock = [];
        foreach ($events as $event) {
            $byBlock[(int) $event['block_number']][] = $event;
        }
        $nodeTxs = [];
        foreach ($raw as $b) {
            foreach ($b['txs'] ?? [] as $tx) {
                $nodeTxs[] = $tx;
            }
        }
        $context = $this->context($events, $nodeTxs);
        $out = [];
        foreach ($raw as $b) {
            $blockEvents = $byBlock[(int) $b['number']] ?? [];
            $txs = $this->transactions($blockEvents, $b['txs'], $context);
            // On the development chain an empty block is the guard advancing the clock (§17.3): the view says so.
            $out[] = self::block($b, $txs) + ['dev_chain' => $this->mode->devChain()];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $b
     * @param list<array<string, mixed>> $txs
     * @return array<string, mixed>
     */
    private static function block(array $b, array $txs): array
    {
        $timestamp = $b['timestamp'] !== null ? (int) $b['timestamp'] : null;
        $at = $timestamp !== null
            ? (new \DateTimeImmutable('@' . $timestamp))->setTimezone(new \DateTimeZone(date_default_timezone_get()))
            : null;
        $events = array_sum(array_map(static fn (array $t): int => count($t['events']), $txs));
        $first = $txs[0] ?? null;
        $summary = match (true) {
            $txs === [] => 'Empty block',
            $first !== null && $first['events'] !== [] => $first['events'][0]['text'],
            default => 'A transaction with no POTVMS event',
        };

        return [
            'number' => (int) $b['number'],
            'hash' => $b['hash'],
            'timestamp' => $timestamp,
            'iso' => $at?->format(\DateTimeInterface::ATOM),
            'time' => $at?->format('H:i:s'),
            'day' => $at?->format('D j M Y'),
            'gas_used' => $b['gas_used'] !== null ? (int) $b['gas_used'] : null,
            'tx_count' => count($txs),
            'event_count' => $events,
            'summary' => $summary,
            // The event the summary tells (the view sets its actor in bold), or null for an empty or unknown block.
            'lead' => $first !== null && $first['events'] !== [] ? $first['events'][0] : null,
            'more' => max(0, $events - ($first !== null && $first['events'] !== [] ? 1 : 0)),
            'txs' => $txs,
        ];
    }

    /**
     * A block's transactions: the node's list in its order (or, from the index, in log order), each with its
     * described events, its anchor, its gas and whether it succeeded.
     *
     * @param list<array<string, mixed>> $events the block's indexed events
     * @param list<array<string, mixed>>|null $nodeTxs
     * @param array<string, mixed> $ctx context()
     * @return list<array<string, mixed>>
     */
    private function transactions(array $events, ?array $nodeTxs, array $ctx): array
    {
        $byTx = [];
        foreach ($events as $event) {
            $byTx[strtolower((string) $event['tx_hash'])][] = $event;
        }
        $order = $nodeTxs ?? array_map(static fn (string $hash): array => ['hash' => $hash, 'from' => null, 'to' => null], array_keys($byTx));
        // A transaction the index knows but the node's list does not (a node answering for another instance) is kept.
        $listed = array_column($order, 'hash');
        foreach (array_keys($byTx) as $hash) {
            if (!in_array($hash, $listed, true)) {
                $order[] = ['hash' => $hash, 'from' => null, 'to' => null];
            }
        }
        $out = [];
        foreach ($order as $tx) {
            $out[] = $this->transaction($tx, $byTx[$tx['hash']] ?? [], $ctx);
        }

        return $out;
    }

    /**
     * @param array{hash: string, from: string|null, to: string|null} $tx
     * @param list<array<string, mixed>> $events
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    private function transaction(array $tx, array $events, array $ctx): array
    {
        $anchor = $ctx['anchors'][$tx['hash']] ?? null;
        $from = $tx['from'] ?? ($events !== [] ? strtolower((string) ($events[0]['tx_from'] ?? '')) : null);
        $from = $from === '' ? null : $from;
        $to = $tx['to'] ?? ($events !== [] ? strtolower((string) $events[0]['contract_address']) : null);
        $described = array_map(
            static fn (array $e): array => ChainEventDescriber::describe($e, $ctx['actors'], $ctx['refs'], $ctx['bindings']),
            $events,
        );
        $gas = $events !== [] && $events[0]['gas_used'] !== null ? (int) $events[0]['gas_used'] : ($anchor['gas_used'] ?? null);
        [$status, $statusText] = match (true) {
            $events !== [] => ['success', 'Succeeded'],
            ($anchor['status'] ?? null) === 'reverted' => ['reverted', 'Reverted'],
            ($anchor['status'] ?? null) === 'failed' => ['failed', 'Not recorded'],
            default => ['unknown', 'No POTVMS event'],
        };
        $flags = ['imported' => false, 'demo' => false, 'unprepared' => false];
        foreach ($described as $d) {
            foreach ($d['flags'] as $flag => $on) {
                $flags[$flag] = $flags[$flag] || $on;
            }
        }
        $contract = $to !== null ? ($ctx['deployment']?->contractAt($to) ?? null) : null;

        return [
            'hash' => $tx['hash'],
            'from' => $from !== null ? ($ctx['actors'][$from] ?? ChainEventDescriber::actor($from, null, null, null, false)) : null,
            'to' => $to,
            'contract' => $contract ?? ($events !== [] ? (string) $events[0]['contract_name'] : null),
            'gas_used' => $gas !== null ? (int) $gas : null,
            'status' => $status,
            'status_text' => $statusText,
            'error' => $status === 'success' ? null : ($anchor['last_error'] ?? null),
            'anchor' => $anchor === null ? null : [
                'action' => ChainEventDescriber::actionLabel((string) $anchor['action']),
                'path' => (string) $anchor['signing_path'],
                'status' => (string) $anchor['status'],
            ],
            'events' => $described,
            'summary' => $described !== [] ? $described[0]['text'] : ($anchor !== null
                ? ChainEventDescriber::actionLabel((string) $anchor['action']) . ': ' . strtolower($statusText)
                : 'No POTVMS event in this transaction'),
            'flags' => $flags,
        ];
    }

    /**
     * Everything the descriptions need, resolved once: the anchors of the transactions, the wallets (senders and
     * wallets named in arguments) with their accounts, the records' references and the deployment.
     *
     * @param list<array<string, mixed>> $events
     * @param list<array<string, mixed>> $nodeTxs
     * @return array{anchors: array<string, array<string, mixed>>, actors: array<string, array<string, mixed>>,
     *     refs: array<string, string>, bindings: array<string, string>, deployment: ChainDeployment|null}
     */
    private function context(array $events, array $nodeTxs): array
    {
        $hashes = array_merge(
            array_map(static fn (array $e): string => strtolower((string) $e['tx_hash']), $events),
            array_map(static fn (array $t): string => (string) $t['hash'], $nodeTxs),
        );
        $anchors = $this->repo->anchorsForTxs(array_values(array_unique($hashes)));
        $addresses = [];
        foreach ($events as $event) {
            if (is_string($event['tx_from'] ?? null) && $event['tx_from'] !== '') {
                $addresses[] = strtolower($event['tx_from']);
            }
            foreach ((array) ($event['args'] ?? []) as $value) {
                if (is_string($value) && preg_match('/^0x[0-9a-f]{40}$/i', $value) === 1) {
                    $addresses[] = strtolower($value);
                }
            }
        }
        foreach ($nodeTxs as $tx) {
            if (($tx['from'] ?? null) !== null) {
                $addresses[] = (string) $tx['from'];
            }
        }
        try {
            $deployment = $this->clients->deployment();
        } catch (ChainDeploymentException) {
            $deployment = null;
        }

        // References: from the events' own anchors and the node transactions' anchors.
        $records = [];
        foreach ($events as $event) {
            if (($event['anchor_record_type'] ?? null) !== null) {
                $records[(string) $event['anchor_record_type']][] = (string) $event['anchor_record_id'];
            }
        }
        foreach ($anchors as $anchor) {
            $records[(string) $anchor['record_type']][] = (string) $anchor['record_id'];
        }
        $refs = [];
        foreach ($records as $type => $ids) {
            if (!in_array($type, IntegrityRepository::RECORD_TYPES, true)) {
                continue;
            }
            foreach ($this->integrity->labels($type, array_values(array_unique($ids))) as $id => $label) {
                $refs[$type . ':' . $id] = $label;
            }
        }
        $actors = $this->actors(array_values(array_unique($addresses)), $deployment);
        $bindings = [];
        foreach ($this->repo->bindingNames(array_values(array_unique($records['account'] ?? []))) as $id => $binding) {
            $bindings[$id] = $actors[$binding['address']]['text'] ?? $binding['name'];
        }

        return ['anchors' => $anchors, 'actors' => $actors, 'refs' => $refs, 'bindings' => $bindings, 'deployment' => $deployment];
    }

    /**
     * Who each wallet is, as the explorer names it (ChainEventDescriber::actor(): "Landlord A (Farai Ncube)",
     * "POTVMS system"), for another admin view that lists chain writes (the integrity record page, review P2-13). The
     * caller has authorised its own page; this reads only the wallet map and the indexed role events.
     *
     * @param list<string> $addresses
     * @return array<string, array<string, mixed>> lowercase address => actor
     */
    public function describe(array $addresses): array
    {
        $addresses = array_values(array_unique(array_map(
            'strtolower',
            array_filter($addresses, static fn (mixed $a): bool => is_string($a) && $a !== ''),
        )));
        if ($addresses === [] || !$this->mode->enabled()) {
            return [];
        }
        try {
            $deployment = $this->clients->deployment();
        } catch (ChainDeploymentException | \LogicException) {
            $deployment = null;
        }

        return $this->actors($addresses, $deployment);
    }

    /**
     * address => actor (ChainEventDescriber::actor()).
     *
     * @param list<string> $addresses
     * @return array<string, array<string, mixed>>
     */
    private function actors(array $addresses, ?ChainDeployment $deployment): array
    {
        if ($addresses === []) {
            return [];
        }
        $accounts = $this->repo->accountsByAddress($addresses);
        $demo = $this->demoLabels();
        $roles = $this->roles();
        $system = $deployment !== null ? strtolower($deployment->deployer()) : null;
        $out = [];
        foreach ($addresses as $address) {
            $out[$address] = ChainEventDescriber::actor(
                $address,
                $accounts[$address] ?? null,
                $demo[$address] ?? null,
                $roles[$address] ?? null,
                $address === $system,
            ) + [
                // One of the development chain's published keys, however the wallet was linked (a demo wallet can be
                // re-linked by signature, and its key is still public): review P3-20.
                'demo_key' => isset($demo[$address]),
            ];
        }

        return $out;
    }

    /**
     * @return array<string, string>
     */
    private function demoLabels(): array
    {
        if ($this->demoLabels === null) {
            $this->demoLabels = [];
            if ($this->mode->devChain()) {
                try {
                    foreach ($this->accounts->demoWalletMapping() as $row) {
                        $this->demoLabels[$row['address']] = $row['label'];
                    }
                } catch (\RuntimeException) {
                    // No mapping file: wallets are named by their on-chain role.
                }
            }
        }

        return $this->demoLabels;
    }

    /**
     * @return array<string, int>
     */
    private function roles(): array
    {
        if ($this->roles === null) {
            $this->roles = [];
            foreach ($this->integrity->latestRoleEvents() as $event) {
                $this->roles[$event['account']] = $event['event'] === 'RoleGranted' ? (int) $event['role'] : ReasonCodes::ROLE_NONE;
            }
        }

        return $this->roles;
    }

    /**
     * The wallets that hold a role on the indexed chain or sent a POTVMS transaction, with their accounts, most
     * active first: the explorer's "who is who".
     *
     * @return list<array<string, mixed>>
     */
    private function wallets(): array
    {
        $sent = $this->repo->transactionsBySender();
        $roles = $this->roles();
        $addresses = array_values(array_unique(array_merge(array_keys($sent), array_keys($roles))));
        try {
            $deployment = $this->clients->deployment();
        } catch (ChainDeploymentException) {
            $deployment = null;
        }
        $actors = $this->actors($addresses, $deployment);
        $out = [];
        foreach ($actors as $address => $actor) {
            $out[] = $actor + ['transactions' => $sent[$address] ?? 0, 'holds_role' => ($roles[$address] ?? 0) !== 0];
        }
        usort($out, static fn (array $a, array $b): int => [$b['system'], $b['transactions'], $a['text']]
            <=> [$a['system'], $a['transactions'], $b['text']]);

        return $out;
    }

    // ------------------------------------------------------------------ search

    /**
     * What a query names: a block (number or hash), a transaction, a wallet, a record (key, commitment or POTVMS
     * reference), or a value some event mentions.
     *
     * @return array{query: string, kind: string, title: string, lead: string, block: array<string, mixed>|null,
     *     txs: list<array<string, mixed>>, records: list<array<string, mixed>>, actor: array<string, mixed>|null}
     */
    private function search(string $query): array
    {
        $q = strtolower(trim($query));
        $result = ['query' => $query, 'kind' => 'none', 'title' => '', 'lead' => '', 'block' => null, 'txs' => [], 'records' => [], 'actor' => null];

        if (preg_match('/^#?(\d{1,12})$/', $q, $m) === 1) {
            $block = $this->findBlock((int) $m[1]);

            return $block === null ? $result : ['kind' => 'block', 'title' => 'Block ' . number_format((int) $m[1]),
                'lead' => $block['source'] === 'node' ? 'As the node holds it now.' : 'From the index: the node could not be asked.',
                'block' => $block['block']] + $result;
        }
        if (preg_match('/^0x[0-9a-f]{64}$/', $q) === 1) {
            $events = $this->repo->eventsForTx($q);
            $anchor = $this->repo->anchorsForTxs([$q])[$q] ?? null;
            if ($events !== [] || $anchor !== null || ($node = $this->nodeTransaction($q)) !== null) {
                $txs = $this->transactions($events, isset($node) ? [$node] : null, $this->context($events, isset($node) ? [$node] : []));
                if ($txs === [] && $anchor !== null) {
                    $anchorContext = $this->context([], [['hash' => $q, 'from' => null]]);
                    $txs = [$this->transaction(['hash' => $q, 'from' => null, 'to' => null], [], $anchorContext)];
                }

                return ['kind' => 'transaction', 'title' => 'Transaction ' . ChainEventDescriber::short($q, 10, 8),
                    'lead' => $events !== [] ? 'Mined in block ' . number_format((int) $events[0]['block_number']) . '.' : 'Not in the index.',
                    'txs' => $txs] + $result;
            }
            $blockNumber = $this->repo->blockNumberOfHash($q);
            if ($blockNumber !== null && ($block = $this->findBlock($blockNumber)) !== null) {
                return ['kind' => 'block', 'title' => 'Block ' . number_format($blockNumber), 'lead' => 'The block with this hash.',
                    'block' => $block['block']] + $result;
            }
            // A record key or a commitment POTVMS anchored, or a key or hash an event carries.
            $anchors = $this->repo->anchorsByHash($q);
            $keys = array_values(array_unique(array_merge(
                [$q],
                array_map(static fn (array $a): string => strtolower((string) $a['record_key']), $anchors),
            )));
            $events = $this->merge($this->repo->eventsForKeys($keys, self::RESULTS), $this->repo->eventsMentioning($q, self::RESULTS));
            if ($events === [] && $anchors === []) {
                return $result;
            }
            $records = $this->records(array_map(
                static fn (array $a): array => ['type' => (string) $a['record_type'], 'id' => (string) $a['record_id']],
                $anchors,
            ));

            return ['kind' => 'record', 'title' => $records !== [] ? $records[0]['text'] : 'Key ' . ChainEventDescriber::short($q, 10, 8),
                'lead' => $records !== []
                    ? 'Every transaction about this record, newest first.'
                    : 'Every event that carries this value, newest first.',
                'records' => $records, 'txs' => $this->txsOf($events)] + $result;
        }
        if (preg_match('/^0x[0-9a-f]{40}$/', $q) === 1) {
            $events = $this->merge($this->repo->eventsFrom($q, self::RESULTS), $this->repo->eventsMentioning($q, self::RESULTS));
            try {
                $deployment = $this->clients->deployment();
            } catch (ChainDeploymentException) {
                $deployment = null;
            }
            $actor = $this->actors([$q], $deployment)[$q];
            if ($events === [] && $actor['binding'] === null && $actor['role'] === null) {
                return $result;
            }

            return ['kind' => 'address', 'title' => $actor['text'], 'lead' => 'Transactions this wallet sent, and events that name it.',
                'actor' => $actor, 'txs' => $this->txsOf($events)] + $result;
        }
        if (preg_match('/^(?:0x)?([0-9a-f]{' . self::PREFIX_MIN . ',63})$/', $q, $m) === 1 && strlen($m[1]) !== 40) {
            $prefixed = $this->prefix('0x' . $m[1], $result);
            if ($prefixed !== null) {
                return $prefixed;
            }
        }
        $found = $this->repo->recordsByReference(trim($query));
        if ($found === []) {
            return $result;
        }
        $keys = [];
        foreach ($found as $record) {
            $keys = array_merge($keys, $this->repo->recordKeysOf($record['type'], $record['id']));
        }
        $records = $this->records($found);

        return ['kind' => 'record', 'title' => $records[0]['text'],
            'lead' => $keys === [] ? 'This record has never been anchored.' : 'Every transaction about this record, newest first.',
            'records' => $records, 'txs' => $this->txsOf($this->repo->eventsForKeys($keys, self::RESULTS))] + $result;
    }

    /**
     * A search by the first digits of a transaction hash or record key (0x + PREFIX_MIN to 63 hex digits): one match
     * is shown as if its whole hash had been typed; several are listed together; none falls through.
     *
     * @param array<string, mixed> $result the empty result
     * @return array<string, mixed>|null
     */
    private function prefix(string $prefix, array $result): ?array
    {
        $found = $this->repo->hashesByPrefix($prefix, self::RESULTS);
        $all = array_values(array_unique(array_merge($found['txs'], $found['keys'])));
        if ($all === []) {
            return null;
        }
        if (count($all) === 1) {
            return $this->search($all[0]);
        }
        $events = $this->merge(
            $this->repo->eventsForTxs($found['txs'], self::RESULTS),
            $this->repo->eventsForKeys($found['keys'], self::RESULTS),
        );
        $n = count($all);

        return ['kind' => 'prefix', 'title' => $n . ' hashes start with ' . $prefix,
            'lead' => 'Transactions whose hash, or whose record key, starts with these digits, newest first. Type more digits to narrow it down.',
            'txs' => $this->txsOf($events)] + $result;
    }

    /**
     * One block by number: from the node when it answers, else from the index.
     *
     * @return array{source: string, block: array<string, mixed>}|null
     */
    private function findBlock(int $number): ?array
    {
        try {
            $raw = $this->clients->reader()->request('eth_getBlockByNumber', ['0x' . dechex($number), true]);
            if (!is_array($raw)) {
                return null;
            }
            $blocks = $this->assemble([self::nodeBlock($number, $raw)]);

            return ['source' => 'node', 'block' => $blocks[0]];
        } catch (ChainUnavailableException | ChainRpcException | \InvalidArgumentException) {
            $indexed = array_values(array_filter(
                $this->repo->indexedBlocks(1, $number - 1, $number + 1),
                static fn (array $b): bool => $b['number'] === $number,
            ));
            if ($indexed === []) {
                return null;
            }
            $blocks = $this->assemble([$indexed[0] + ['txs' => null]]);

            return ['source' => 'index', 'block' => $blocks[0]];
        }
    }

    /**
     * A transaction the node knows but the index does not (a reverted call, or a transfer that is no POTVMS call).
     *
     * @return array{hash: string, from: string|null, to: string|null}|null
     */
    private function nodeTransaction(string $hash): ?array
    {
        try {
            $tx = $this->clients->reader()->transaction($hash);
        } catch (ChainUnavailableException | ChainRpcException | \InvalidArgumentException) {
            return null;
        }

        return $tx === null ? null : [
            'hash' => $hash,
            'from' => is_string($tx['from'] ?? null) ? strtolower($tx['from']) : null,
            'to' => is_string($tx['to'] ?? null) ? strtolower($tx['to']) : null,
        ];
    }

    /**
     * Events grouped into their transactions, newest first.
     *
     * @param list<array<string, mixed>> $events
     * @return list<array<string, mixed>>
     */
    private function txsOf(array $events): array
    {
        usort($events, static fn (array $a, array $b): int => [(int) $b['block_number'], (int) $a['log_index']]
            <=> [(int) $a['block_number'], (int) $b['log_index']]);
        $ctx = $this->context($events, []);
        $byTx = [];
        foreach ($events as $event) {
            $byTx[strtolower((string) $event['tx_hash'])][] = $event;
        }
        $out = [];
        foreach (array_slice($byTx, 0, self::RESULTS, true) as $hash => $txEvents) {
            usort($txEvents, static fn (array $a, array $b): int => (int) $a['log_index'] <=> (int) $b['log_index']);
            $tx = $this->transaction(['hash' => (string) $hash, 'from' => null, 'to' => null], $txEvents, $ctx);
            $at = (int) ($txEvents[0]['block_timestamp'] ?? 0);
            $out[] = $tx + [
                'block' => (int) $txEvents[0]['block_number'],
                'time' => $at > 0
                    ? (new \DateTimeImmutable('@' . $at))->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('j M Y, H:i:s')
                    : null,
            ];
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> ...$lists
     * @return list<array<string, mixed>>
     */
    private function merge(array ...$lists): array
    {
        $out = [];
        foreach ($lists as $list) {
            foreach ($list as $event) {
                $out[(string) $event['id']] = $event;
            }
        }

        return array_values($out);
    }

    /**
     * Records named by a search, with a link to their integrity page where there is one.
     *
     * @param list<array{type: string, id: string}> $found
     * @return list<array{type: string, id: string, label: string|null, text: string, href: string|null}>
     */
    private function records(array $found): array
    {
        $out = [];
        $seen = [];
        foreach ($found as $record) {
            $key = $record['type'] . ':' . $record['id'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $recordable = in_array($record['type'], IntegrityRepository::RECORD_TYPES, true);
            $label = $recordable ? ($this->integrity->labels($record['type'], [$record['id']])[$record['id']] ?? null) : null;
            $type = ChainEventDescriber::TYPES[$record['type']] ?? $record['type'];
            $out[] = [
                'type' => $record['type'],
                'id' => $record['id'],
                'label' => $label,
                'text' => ucfirst($type) . ($label !== null ? ' ' . $label : ''),
                'href' => $recordable ? '/admin/chain/integrity/' . $record['type'] . '/' . $record['id'] : null,
            ];
        }

        return $out;
    }
}
