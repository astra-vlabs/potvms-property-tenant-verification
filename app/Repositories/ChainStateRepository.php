<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * chain_state and chain_events, read-only (CHAIN-ARCHITECTURE.md §13: the Node indexer is their only
 * writer). chain_state is one row (id 1): the chain identity the indexer follows (chain id, genesis hash,
 * deploy block), its cursor, the head it last saw, its heartbeat and how often it detected a reset.
 */
final class ChainStateRepository
{
    /**
     * How old the indexer's last successful probe of the node may be for head_block (and so the lag) to be
     * trusted. The indexer probes every poll (seconds apart) while it follows the head.
     */
    public const PROBE_FRESH_SECONDS = 60;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * The indexer's state, or null before its first run:
     *  - chain_reachable: false while the indexer cannot reach the node (rpc_error_since set, with
     *    rpc_down_seconds); true when its last successful probe is at most PROBE_FRESH_SECONDS old; null
     *    when nobody has probed recently (no indexer running): unknown, not "fine";
     *  - lag (head_block - last_indexed_block) only while chain_reachable is true. head_block is only as
     *    fresh as the last successful probe, so while the chain is down the stored head would read as
     *    "caught up" (lag 0): the lag is null (unknown) instead (review F3, §7, TC35);
     *  - heartbeat_age_seconds: the indexer process itself is alive (it keeps beating while the node is down).
     *
     * @return array<string, mixed>|null
     */
    public function current(): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT chain_id, genesis_hash, deploy_block, last_indexed_block, head_block, indexer_heartbeat_at, reset_count,
                    rpc_ok_at, rpc_error_since,
                    TIMESTAMPDIFF(SECOND, indexer_heartbeat_at, NOW()) AS heartbeat_age_seconds,
                    TIMESTAMPDIFF(SECOND, rpc_ok_at, NOW()) AS rpc_ok_age_seconds,
                    TIMESTAMPDIFF(SECOND, rpc_error_since, NOW()) AS rpc_down_seconds
               FROM chain_state WHERE id = ?',
            [1],
        );
        if ($row === null) {
            return null;
        }
        $int = static fn (mixed $v): ?int => $v === null ? null : (int) $v;
        $state = [
            'chain_id' => $int($row['chain_id']),
            'genesis_hash' => $row['genesis_hash'] === null ? null : strtolower((string) $row['genesis_hash']),
            'deploy_block' => $int($row['deploy_block']),
            'last_indexed_block' => $int($row['last_indexed_block']),
            'head_block' => $int($row['head_block']),
            'indexer_heartbeat_at' => $row['indexer_heartbeat_at'],
            'heartbeat_age_seconds' => $int($row['heartbeat_age_seconds']),
            'reset_count' => (int) $row['reset_count'],
            'rpc_ok_at' => $row['rpc_ok_at'],
            'rpc_ok_age_seconds' => $int($row['rpc_ok_age_seconds']),
            'rpc_error_since' => $row['rpc_error_since'],
            'rpc_down_seconds' => $int($row['rpc_down_seconds']),
        ];
        $state['chain_reachable'] = match (true) {
            $state['rpc_error_since'] !== null => false,
            $state['rpc_ok_age_seconds'] !== null && $state['rpc_ok_age_seconds'] <= self::PROBE_FRESH_SECONDS => true,
            default => null,
        };
        $state['lag'] = $state['chain_reachable'] === true && $state['head_block'] !== null && $state['last_indexed_block'] !== null
            ? max(0, $state['head_block'] - $state['last_indexed_block'])
            : null;

        return $state;
    }

    /**
     * Who the indexed chain gave a role to (its RoleGranted events; a reset clears them), the latest grant
     * per account, with how POTVMS knows that wallet (review F1, CHAIN-ARCHITECTURE.md §15):
     *  - 'signature': its holder proved the key with a personal_sign binding;
     *  - 'demo_seed': a published Ganache key bound by the demo seed. What it attests is a demo re-enactment
     *    by whoever runs the demo, not a person's own act;
     *  - null: no binding at all. POTVMS cannot attribute that wallet to anyone: an integrity alert.
     * Enrolment is the platform admin's act, so a TWO_PARTY attestation is only as independent as the
     * enrolment of both of its wallets. This list is what an auditor (and the IntegrityChecker) reads to
     * judge that.
     *
     * @return list<array{account: string, role: int, institution_key: string|null, access_level: int, block_number: int,
     *     tx_hash: string, binding: string|null, user_id: string|null}>
     */
    public function roleGrants(): array
    {
        $grants = [];
        $events = $this->db->fetchAll(
            'SELECT tx_hash, block_number, log_index, args_json FROM chain_events
              WHERE contract_name = ? AND event_name = ? ORDER BY block_number, log_index',
            ['POTVMSRegistry', 'RoleGranted'],
        );
        foreach ($events as $event) {
            $args = json_decode((string) $event['args_json'], true);
            $account = is_array($args) && is_string($args['account'] ?? null) ? strtolower($args['account']) : '';
            if (preg_match('/^0x[0-9a-f]{40}$/D', $account) !== 1) {
                continue;
            }
            $grants[$account] = [
                'account' => $account,
                'role' => (int) ($args['role'] ?? 0),
                'institution_key' => is_string($args['institutionKey'] ?? null) ? strtolower($args['institutionKey']) : null,
                'access_level' => (int) ($args['accessLevel'] ?? 0),
                'block_number' => (int) $event['block_number'],
                'tx_hash' => strtolower((string) $event['tx_hash']),
                'binding' => null,
                'user_id' => null,
            ];
        }
        if ($grants === []) {
            return [];
        }
        $addresses = array_keys($grants);
        $bindings = $this->db->fetchAll(
            'SELECT address, source, user_id FROM chain_accounts WHERE address IN (' . Database::placeholders($addresses) . ')',
            $addresses,
        );
        foreach ($bindings as $binding) {
            $address = strtolower((string) $binding['address']);
            if (isset($grants[$address])) {
                $grants[$address]['binding'] = (string) $binding['source'];
                $grants[$address]['user_id'] = (string) $binding['user_id'];
            }
        }

        return array_values($grants);
    }

    /**
     * event name => count over the indexed events (the current chain only: a reset clears them).
     *
     * @return array<string, int>
     */
    public function eventCounts(): array
    {
        $out = [];
        foreach ($this->db->fetchAll('SELECT event_name, COUNT(*) AS n FROM chain_events GROUP BY event_name ORDER BY event_name') as $row) {
            $out[(string) $row['event_name']] = (int) $row['n'];
        }

        return $out;
    }
}
