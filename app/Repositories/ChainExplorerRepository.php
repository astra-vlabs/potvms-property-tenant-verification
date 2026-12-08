<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * What the embedded block explorer reads (/admin/chain/explorer; prompt "Embedded Block Explorer"): the indexed
 * contract events (chain_events, written only by the indexer) with the anchor that recorded each transaction, the
 * wallets POTVMS knows (chain_accounts with their account), and the records a search names. Read-only.
 *
 * Events carry keys, commitments, addresses and codes only (docs/CHAIN-ARCHITECTURE.md §1); the map from a wallet
 * to a person is POTVMS's own (chain_accounts), shown to the platform administrator whose register it is.
 */
final class ChainExplorerRepository
{
    /** The columns of an event row, with its transaction's anchor (if POTVMS prepared it). */
    private const EVENT_COLUMNS = 'e.id, e.contract_name, e.contract_address, e.event_name, e.tx_hash, e.log_index, e.block_number,
        e.block_hash, e.block_timestamp, e.tx_from, e.record_key, e.args_json, e.gas_used,
        a.id AS anchor_id, a.action AS anchor_action, a.record_type AS anchor_record_type, a.record_id AS anchor_record_id,
        a.signing_path AS anchor_path, a.status AS anchor_status, a.last_error AS anchor_error';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Every indexed event in the given blocks, in chain order.
     *
     * @param list<int> $blocks
     * @return list<array<string, mixed>>
     */
    public function eventsInBlocks(array $blocks): array
    {
        if ($blocks === []) {
            return [];
        }

        return $this->events('e.block_number IN (' . Database::placeholders($blocks) . ')', $blocks, 500);
    }

    /**
     * The newest blocks that hold an indexed event (newest first), after $after when given: number, hash, time,
     * transactions and the gas those transactions used (the index knows only POTVMS's transactions).
     *
     * @return list<array{number: int, hash: string, timestamp: int, transactions: int, gas_used: int|null}>
     */
    public function indexedBlocks(int $limit, ?int $after = null, ?int $before = null): array
    {
        $where = [];
        $params = [];
        if ($after !== null) {
            $where[] = 'block_number > ?';
            $params[] = $after;
        }
        if ($before !== null) {
            $where[] = 'block_number < ?';
            $params[] = $before;
        }
        // One row per transaction first (its gas is repeated on each of its events), then per block.
        $rows = $this->db->fetchAll(
            'SELECT block_number, MAX(block_hash) AS block_hash, MAX(block_timestamp) AS block_timestamp,
                    COUNT(*) AS transactions, SUM(gas_used) AS gas_used, SUM(gas_used IS NULL) AS unknown_gas
               FROM (SELECT block_number, MAX(block_hash) AS block_hash, MAX(block_timestamp) AS block_timestamp, tx_hash,
                            MAX(gas_used) AS gas_used
                       FROM chain_events' . ($where !== [] ? ' WHERE ' . implode(' AND ', $where) : '') . '
                      GROUP BY block_number, tx_hash) t
              GROUP BY block_number
              ORDER BY block_number DESC
              LIMIT ?',
            array_merge($params, [max(1, $limit)]),
        );

        return array_map(static fn (array $r): array => [
            'number' => (int) $r['block_number'],
            'hash' => strtolower((string) $r['block_hash']),
            'timestamp' => (int) $r['block_timestamp'],
            'transactions' => (int) $r['transactions'],
            'gas_used' => (int) $r['unknown_gas'] > 0 ? null : (int) $r['gas_used'],
        ], $rows);
    }

    /**
     * The newest indexed block number, or null before the first event.
     */
    public function latestIndexedBlock(): ?int
    {
        $value = $this->db->fetchValue('SELECT MAX(block_number) FROM chain_events');

        return $value === null ? null : (int) $value;
    }

    /**
     * The anchors that recorded these transactions (a reverted one has no event, only its anchor).
     *
     * @param list<string> $txHashes lowercase
     * @return array<string, array<string, mixed>> tx hash => anchor (action, record, status, error, gas, path)
     */
    public function anchorsForTxs(array $txHashes): array
    {
        if ($txHashes === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk(array_values(array_unique($txHashes)), 500) as $chunk) {
            $rows = $this->db->fetchAll(
                'SELECT id, tx_hash, action, record_type, record_id, record_key, signing_path, status, last_error, gas_used, block_number
                   FROM chain_anchors WHERE tx_hash IN (' . Database::placeholders($chunk) . ')',
                $chunk,
            );
            foreach ($rows as $row) {
                $out[strtolower((string) $row['tx_hash'])] = $row;
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ search

    /**
     * Events of one transaction (by its hash), in log order.
     *
     * @return list<array<string, mixed>>
     */
    public function eventsForTx(string $txHash): array
    {
        return $this->events('e.tx_hash = ?', [strtolower($txHash)], 200);
    }

    /**
     * The block number an indexed block hash belongs to, or null.
     */
    public function blockNumberOfHash(string $blockHash): ?int
    {
        $value = $this->db->fetchValue('SELECT block_number FROM chain_events WHERE block_hash = ? LIMIT 1', [strtolower($blockHash)]);

        return $value === null ? null : (int) $value;
    }

    /**
     * Events about one record key (the event's own key), newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function eventsForKeys(array $recordKeys, int $limit): array
    {
        $keys = array_values(array_unique(array_map('strtolower', $recordKeys)));
        if ($keys === []) {
            return [];
        }

        return $this->events('e.record_key IN (' . Database::placeholders($keys) . ')', $keys, $limit, true);
    }

    /**
     * Events whose decoded arguments mention a value (a commitment, a key, an address), newest first. $needle
     * is validated hex (0x + 40 or 64 digits) by the caller, so it carries no LIKE wildcard.
     *
     * @return list<array<string, mixed>>
     */
    public function eventsMentioning(string $needle, int $limit): array
    {
        return $this->events('e.args_json LIKE ?', ['%' . strtolower($needle) . '%'], $limit, true);
    }

    /**
     * Events sent by one wallet, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function eventsFrom(string $address, int $limit): array
    {
        return $this->events('e.tx_from = ?', [strtolower($address)], $limit, true);
    }

    /**
     * Events of several transactions, newest first.
     *
     * @param list<string> $txHashes
     * @return list<array<string, mixed>>
     */
    public function eventsForTxs(array $txHashes, int $limit): array
    {
        $hashes = array_values(array_unique(array_map('strtolower', $txHashes)));
        if ($hashes === []) {
            return [];
        }

        return $this->events('e.tx_hash IN (' . Database::placeholders($hashes) . ')', $hashes, $limit, true);
    }

    /**
     * The transaction hashes and record keys that START with $prefix (a search by the first digits of a hash), from
     * the index and from POTVMS's own anchors. $prefix is validated hex (0x + 8 to 63 digits) by the caller, so it
     * carries no LIKE wildcard.
     *
     * @return array{txs: list<string>, keys: list<string>}
     */
    public function hashesByPrefix(string $prefix, int $limit): array
    {
        $like = strtolower($prefix) . '%';
        $column = static fn (array $rows): array => array_values(array_unique(array_map(
            static fn (array $r): string => strtolower((string) $r['h']),
            $rows,
        )));

        return [
            'txs' => $column($this->db->fetchAll(
                'SELECT tx_hash AS h FROM chain_events WHERE tx_hash LIKE ?
                 UNION SELECT tx_hash AS h FROM chain_anchors WHERE tx_hash LIKE ?
                 LIMIT ?',
                [$like, $like, max(1, $limit)],
            )),
            'keys' => $column($this->db->fetchAll(
                'SELECT record_key AS h FROM chain_events WHERE record_key LIKE ?
                 UNION SELECT record_key AS h FROM chain_anchors WHERE record_key LIKE ?
                 LIMIT ?',
                [$like, $like, max(1, $limit)],
            )),
        ];
    }

    /**
     * Anchors holding a hash as their transaction, record key or commitment (a search), newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function anchorsByHash(string $hash): array
    {
        $hash = strtolower($hash);

        return $this->db->fetchAll(
            'SELECT id, action, record_type, record_id, record_key, content_hash, tx_hash, status, last_error, block_number, genesis_hash
               FROM chain_anchors WHERE tx_hash = ? OR record_key = ? OR content_hash = ?
              ORDER BY created_at DESC, id DESC LIMIT 50',
            [$hash, $hash, $hash],
        );
    }

    /**
     * The record keys POTVMS anchored for one record (every chain instance), newest first.
     *
     * @return list<string>
     */
    public function recordKeysOf(string $recordType, string $recordId): array
    {
        return array_values(array_unique(array_map(
            static fn (array $r): string => strtolower((string) $r['record_key']),
            $this->db->fetchAll(
                'SELECT record_key FROM chain_anchors WHERE record_type = ? AND record_id = ? ORDER BY created_at DESC',
                [$recordType, $recordId],
            ),
        )));
    }

    /**
     * Records whose human reference is $reference (case-insensitive): tenancy, certificate and ZRP request
     * references, institution codes and property stand numbers. [type, id, label].
     *
     * @return list<array{type: string, id: string, label: string}>
     */
    public function recordsByReference(string $reference): array
    {
        $out = [];
        $sources = [
            'tenancy' => ['tenancies', 'reference'],
            'certificate' => ['certificates', 'reference'],
            'zrp_request' => ['investigative_access_requests', 'reference'],
            'institution' => ['institutions', 'code'],
            'property' => ['properties', 'stand_number'],
        ];
        foreach ($sources as $type => [$table, $column]) {
            $rows = $this->db->fetchAll(
                'SELECT id, ' . $column . ' AS label FROM ' . $table . ' WHERE UPPER(' . $column . ') = ? LIMIT 5',
                [mb_strtoupper($reference)],
            );
            foreach ($rows as $row) {
                $out[] = ['type' => $type, 'id' => (string) $row['id'], 'label' => (string) $row['label']];
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ wallets

    /**
     * The POTVMS accounts linked to these wallets: address => account (user id, name, role, institution, how
     * the wallet was linked).
     *
     * @param list<string> $addresses lowercase
     * @return array<string, array<string, mixed>>
     */
    public function accountsByAddress(array $addresses): array
    {
        $addresses = array_values(array_unique(array_map('strtolower', $addresses)));
        if ($addresses === []) {
            return [];
        }
        $rows = $this->db->fetchAll(
            'SELECT LOWER(ca.address) AS address, ca.id AS binding_id, ca.user_id, ca.source, ca.chain_role, u.display_name, u.role,
                    u.institution_role, i.name AS institution_name
               FROM chain_accounts ca
               JOIN users u ON u.id = ca.user_id
               LEFT JOIN institutions i ON i.id = u.institution_id
              WHERE ca.address IN (' . Database::placeholders($addresses) . ')',
            $addresses,
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['address']] = $row;
        }

        return $out;
    }

    /**
     * The account behind chain_accounts bindings (grant_role and revoke_role anchors name the binding): binding id
     * => [address, display name].
     *
     * @param list<string> $bindingIds
     * @return array<string, array{address: string, name: string}>
     */
    public function bindingNames(array $bindingIds): array
    {
        $ids = array_values(array_unique($bindingIds));
        if ($ids === []) {
            return [];
        }
        $out = [];
        $rows = $this->db->fetchAll(
            'SELECT ca.id, LOWER(ca.address) AS address, u.display_name
               FROM chain_accounts ca JOIN users u ON u.id = ca.user_id
              WHERE ca.id IN (' . Database::placeholders($ids) . ')',
            $ids,
        );
        foreach ($rows as $row) {
            $out[(string) $row['id']] = ['address' => (string) $row['address'], 'name' => (string) $row['display_name']];
        }

        return $out;
    }

    /**
     * How many indexed transactions each wallet sent: address => transactions.
     *
     * @return array<string, int>
     */
    public function transactionsBySender(): array
    {
        $out = [];
        $rows = $this->db->fetchAll(
            'SELECT tx_from, COUNT(DISTINCT tx_hash) AS n FROM chain_events WHERE tx_from IS NOT NULL GROUP BY tx_from',
        );
        foreach ($rows as $row) {
            $out[strtolower((string) $row['tx_from'])] = (int) $row['n'];
        }

        return $out;
    }

    /**
     * @param list<int|string> $params
     * @return list<array<string, mixed>>
     */
    private function events(string $where, array $params, int $limit, bool $newestFirst = false): array
    {
        $order = $newestFirst ? 'e.block_number DESC, e.log_index DESC' : 'e.block_number, e.log_index';
        $rows = $this->db->fetchAll(
            'SELECT ' . self::EVENT_COLUMNS . '
               FROM chain_events e
               LEFT JOIN chain_anchors a ON a.tx_hash = e.tx_hash
              WHERE ' . $where . '
              ORDER BY ' . $order . '
              LIMIT ?',
            array_merge($params, [max(1, $limit)]),
        );

        return array_map(static function (array $row): array {
            $args = json_decode((string) $row['args_json'], true);
            $row['args'] = is_array($args) ? $args : [];
            unset($row['args_json']);

            return $row;
        }, $rows);
    }
}
