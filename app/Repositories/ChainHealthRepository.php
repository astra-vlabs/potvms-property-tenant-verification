<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * What the chain health dashboard and the integrity heartbeat read (/admin/chain, /admin; docs/CHAIN-ARCHITECTURE.md
 * §13, §15 F3; prompt "Chain Health Dashboard" and "Integrity Heartbeat"). Read-only, aggregate figures: anchor
 * counts, gas and error codes per action, transactions per hour from the indexed events, and the integrity runs
 * per day. No row here carries a record's content or a person: actions, statuses, fixed codes, gas and times.
 *
 * A chain instance is its genesis hash: a Ganache restart is a new instance, whose anchors are the only ones
 * that can still settle (the earlier ones are orphaned by the indexer, §14 "Chain resets").
 */
final class ChainHealthRepository
{
    /** The integrity runs that cover the whole register (a demo run checks one record: IntegrityChecker). */
    public const REGISTER_TRIGGERS = ['cron', 'manual'];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Anchors per action and status of one chain instance, plus the anchors tied to no instance yet (queued
     * before the first chain was reached): [action, contract_name, function_name, signing_path, status, n].
     *
     * @return list<array{action: string, contract_name: string, function_name: string, signing_path: string, status: string, n: int}>
     */
    public function anchorsByActionAndStatus(?string $genesisHash): array
    {
        $sql = 'SELECT action, contract_name, function_name, signing_path, status, COUNT(*) AS n FROM chain_anchors';
        $params = [];
        if ($genesisHash !== null) {
            $sql .= ' WHERE genesis_hash IS NULL OR genesis_hash = ?';
            $params[] = strtolower($genesisHash);
        }
        $rows = $this->db->fetchAll(
            $sql . ' GROUP BY action, contract_name, function_name, signing_path, status ORDER BY action, status',
            $params,
        );

        return array_map(static fn (array $r): array => [
            'action' => (string) $r['action'],
            'contract_name' => (string) $r['contract_name'],
            'function_name' => (string) $r['function_name'],
            'signing_path' => (string) $r['signing_path'],
            'status' => (string) $r['status'],
            'n' => (int) $r['n'],
        ], $rows);
    }

    /**
     * The gas the chain charged per action for the confirmed anchors of one chain instance (their receipts'
     * gasUsed, recorded by the indexer): calls, min, max, average and total.
     *
     * @return list<array{action: string, contract_name: string, function_name: string, calls: int, min: int, max: int,
     *     avg: float, total: int}>
     */
    public function gasByAction(string $genesisHash): array
    {
        $rows = $this->db->fetchAll(
            'SELECT action, contract_name, function_name, COUNT(*) AS calls, MIN(gas_used) AS min_gas, MAX(gas_used) AS max_gas,
                    AVG(gas_used) AS avg_gas, SUM(gas_used) AS total_gas
               FROM chain_anchors
              WHERE status = ? AND genesis_hash = ? AND gas_used IS NOT NULL
              GROUP BY action, contract_name, function_name
              ORDER BY contract_name, function_name, action',
            ['confirmed', strtolower($genesisHash)],
        );

        return array_map(static fn (array $r): array => [
            'action' => (string) $r['action'],
            'contract_name' => (string) $r['contract_name'],
            'function_name' => (string) $r['function_name'],
            'calls' => (int) $r['calls'],
            'min' => (int) $r['min_gas'],
            'max' => (int) $r['max_gas'],
            'avg' => (float) $r['avg_gas'],
            'total' => (int) $r['total_gas'],
        ], $rows);
    }

    /**
     * Why the failed and reverted anchors of one chain instance failed: [status, last_error, n], most first.
     * last_error holds fixed codes and decoded revert names only (never personal data).
     *
     * @return list<array{status: string, code: string, n: int}>
     */
    public function failureCodes(string $genesisHash): array
    {
        $rows = $this->db->fetchAll(
            'SELECT status, COALESCE(last_error, ?) AS code, COUNT(*) AS n
               FROM chain_anchors
              WHERE status IN (?, ?) AND (genesis_hash IS NULL OR genesis_hash = ?)
              GROUP BY status, COALESCE(last_error, ?)
              ORDER BY n DESC, code',
            ['unknown', 'failed', 'reverted', strtolower($genesisHash), 'unknown'],
        );

        return array_map(static fn (array $r): array => [
            'status' => (string) $r['status'],
            'code' => (string) $r['code'],
            'n' => (int) $r['n'],
        ], $rows);
    }

    /**
     * Anchors left on earlier chain instances (orphaned by a reset, or still tied to one): how many, and on how
     * many instances.
     *
     * @return array{anchors: int, instances: int}
     */
    public function earlierInstances(?string $genesisHash): array
    {
        $row = $this->db->fetchOne(
            'SELECT COUNT(*) AS anchors, COUNT(DISTINCT genesis_hash) AS instances
               FROM chain_anchors WHERE genesis_hash IS NOT NULL AND genesis_hash <> ?',
            [strtolower((string) $genesisHash)],
        );

        return ['anchors' => (int) ($row['anchors'] ?? 0), 'instances' => (int) ($row['instances'] ?? 0)];
    }

    /**
     * Distinct transactions per hour, by their block's timestamp, in [$from, $to) (unix seconds): hour start
     * (unix) => transactions. The indexed chain only (a reset clears chain_events).
     *
     * @return array<int, int>
     */
    public function transactionsPerHour(int $from, int $to): array
    {
        $rows = $this->db->fetchAll(
            'SELECT FLOOR(block_timestamp / 3600) AS hour_index, COUNT(DISTINCT tx_hash) AS n
               FROM chain_events
              WHERE block_timestamp >= ? AND block_timestamp < ?
              GROUP BY FLOOR(block_timestamp / 3600)',
            [$from, $to],
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['hour_index'] * 3600] = (int) $row['n'];
        }

        return $out;
    }

    /**
     * Indexed transactions stamped at or after $at (unix): a development chain whose clock was moved ahead with
     * evm_increaseTime stamps its blocks in the future, and a chart of the past cannot show them.
     */
    public function transactionsStampedAfter(int $at): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(DISTINCT tx_hash) FROM chain_events WHERE block_timestamp >= ?', [$at]);
    }

    /**
     * Indexed transactions and events of the current chain, and the newest block with a POTVMS event.
     *
     * @return array{transactions: int, events: int, latest_block: int|null, latest_at: int|null}
     */
    public function indexedTotals(): array
    {
        $row = $this->db->fetchOne(
            'SELECT COUNT(DISTINCT tx_hash) AS txs, COUNT(*) AS events, MAX(block_number) AS latest_block, MAX(block_timestamp) AS latest_at
               FROM chain_events',
        );

        return [
            'transactions' => (int) ($row['txs'] ?? 0),
            'events' => (int) ($row['events'] ?? 0),
            'latest_block' => isset($row['latest_block']) ? (int) $row['latest_block'] : null,
            'latest_at' => isset($row['latest_at']) ? (int) $row['latest_at'] : null,
        ];
    }

    /**
     * The finished integrity runs since $from, oldest first: the runs over the whole register (nightly and manual)
     * and the demo's one-record runs (IntegrityHeartbeat needs them to recognise a tamper rehearsal), each with its
     * report (record types, keys, field names and the chain instance; never a value).
     *
     * @return list<array{run_at: string, trigger_source: string, status: string, records_checked: int, mismatches_found: int,
     *     pending_anchors: int, report_json: string}>
     */
    public function runsSince(string $from): array
    {
        $triggers = array_merge(self::REGISTER_TRIGGERS, ['demo']);
        $rows = $this->db->fetchAll(
            'SELECT run_at, trigger_source, status, records_checked, mismatches_found, pending_anchors, report_json
               FROM integrity_checks
              WHERE run_at >= ? AND status <> ? AND trigger_source IN (' . Database::placeholders($triggers) . ')
              ORDER BY run_at, id',
            array_merge([$from, 'running'], $triggers),
        );

        return array_map(static fn (array $r): array => [
            'run_at' => (string) $r['run_at'],
            'trigger_source' => (string) $r['trigger_source'],
            'status' => (string) $r['status'],
            'records_checked' => (int) $r['records_checked'],
            'mismatches_found' => (int) $r['mismatches_found'],
            'pending_anchors' => (int) $r['pending_anchors'],
            'report_json' => (string) ($r['report_json'] ?? ''),
        ], $rows);
    }

    /**
     * The newest integrity run over the whole register, finished or not, or null when none has run.
     *
     * @return array<string, mixed>|null
     */
    public function latestRegisterRun(): ?array
    {
        return $this->db->fetchOne(
            'SELECT run_at, finished_at, trigger_source, status, records_checked, mismatches_found, pending_anchors
               FROM integrity_checks
              WHERE trigger_source IN (' . Database::placeholders(self::REGISTER_TRIGGERS) . ')
              ORDER BY run_at DESC, id DESC LIMIT 1',
            self::REGISTER_TRIGGERS,
        );
    }
}
