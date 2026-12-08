<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * What the integrity layer reads (docs/CHAIN-ARCHITECTURE.md §9, §12, §15 F1) and the integrity_checks table it
 * writes. Reads only, except integrity_checks: the anchors, events and bindings it compares are written by their
 * own owners (AnchorService, the indexer, WalletBindingService), and domain rows are read through
 * ChainRecordRepository.
 *
 * integrity_checks.report_json never holds a value of a record: types, ids, keys, fixed codes and field NAMES.
 */
final class IntegrityRepository
{
    /** The record types whose content is committed on chain (chain_anchors.record_type). */
    public const RECORD_TYPES = ['property', 'tenancy', 'certificate', 'zrp_request', 'institution'];

    /** The contracts whose events are claims about POTVMS records (the registry's roles are checked apart). */
    public const RECORD_CONTRACTS = ['PropertyAnchor', 'TenancyAttestation', 'CertificateRegistry', 'AuditAnchor', 'InvestigativeAccess'];

    /** Events anyone may cause without making a claim: the permissionless ZRP expiry housekeeping (§2 C13). */
    public const HOUSEKEEPING_EVENTS = ['AccessExpired'];

    public function __construct(private readonly Database $db)
    {
    }

    // ------------------------------------------------------------------ anchors

    /**
     * Every confirmed anchor that committed content (it carries the salt the commitment is recomputed with), in
     * chain order: block, then the event's position. The last one per record is what the chain holds now.
     *
     * @param list<string> $actions the committing actions (AnchorCalls::COMMITTING, flattened)
     * @return list<array<string, mixed>>
     */
    public function confirmedCommitments(array $actions, ?string $genesisHash): array
    {
        $sql = 'SELECT * FROM chain_anchors
                 WHERE status = ? AND content_hash IS NOT NULL AND salt IS NOT NULL
                   AND action IN (' . Database::placeholders($actions) . ')
                   AND record_type IN (' . Database::placeholders(self::RECORD_TYPES) . ')';
        $params = array_merge(['confirmed'], $actions, self::RECORD_TYPES);
        if ($genesisHash !== null) {
            $sql .= ' AND genesis_hash = ?';
            $params[] = strtolower($genesisHash);
        }

        return $this->db->fetchAll($sql . ' ORDER BY block_number, event_id, confirmed_at, created_at, id', $params);
    }

    /**
     * The confirmed committing anchors of one record, in chain order (the last is the current commitment).
     *
     * @param list<string> $actions
     * @return list<array<string, mixed>>
     */
    public function confirmedCommitmentsOf(string $recordType, string $recordId, array $actions): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM chain_anchors
              WHERE record_type = ? AND record_id = ? AND status = ? AND content_hash IS NOT NULL AND salt IS NOT NULL
                AND action IN (' . Database::placeholders($actions) . ')
              ORDER BY block_number, event_id, confirmed_at, created_at, id',
            array_merge([$recordType, $recordId, 'confirmed'], $actions),
        );
    }

    /**
     * Anchors not settled yet (pending or submitted) of the given chain instance (or tied to none yet), oldest
     * first: a record's newer commitment on its way, a revocation or an end waiting to be sent or signed.
     *
     * @return list<array<string, mixed>>
     */
    public function unsettled(?string $genesisHash): array
    {
        $sql = 'SELECT id, record_type, record_id, action, record_key, content_hash, salt, canonical_encrypted, signing_path,
                       status, tx_hash, created_at
                  FROM chain_anchors WHERE status IN (?, ?)';
        $params = ['pending', 'submitted'];
        if ($genesisHash !== null) {
            $sql .= ' AND (genesis_hash IS NULL OR genesis_hash = ?)';
            $params[] = strtolower($genesisHash);
        }

        return $this->db->fetchAll($sql . ' ORDER BY created_at, id', $params);
    }

    /**
     * Committing anchors that failed or reverted on one chain instance (or tied to none), newest first: records
     * whose commitment never reached the chain unless a later attempt did.
     *
     * @param list<string> $actions
     * @return list<array<string, mixed>>
     */
    public function failedCommitments(array $actions, ?string $genesisHash): array
    {
        $sql = 'SELECT id, record_type, record_id, action, record_key, content_hash, status, tx_hash, last_error, block_number,
                       confirmed_at, created_at
                  FROM chain_anchors
                 WHERE status IN (?, ?) AND salt IS NOT NULL
                   AND action IN (' . Database::placeholders($actions) . ')
                   AND record_type IN (' . Database::placeholders(self::RECORD_TYPES) . ')';
        $params = array_merge(['failed', 'reverted'], $actions, self::RECORD_TYPES);
        if ($genesisHash !== null) {
            $sql .= ' AND (genesis_hash IS NULL OR genesis_hash = ?)';
            $params[] = strtolower($genesisHash);
        }

        return $this->db->fetchAll($sql . ' ORDER BY created_at DESC, id DESC', $params);
    }

    /**
     * Every anchor of one record, newest first (the record page's history).
     *
     * @return list<array<string, mixed>>
     */
    public function anchorsOf(string $recordType, string $recordId): array
    {
        return $this->db->fetchAll(
            'SELECT id, action, signing_path, signer_address, status, record_key, content_hash, tx_hash, block_number, block_timestamp,
                    gas_used, last_error, applied_at, apply_error, created_at, submitted_at, confirmed_at, genesis_hash
               FROM chain_anchors WHERE record_type = ? AND record_id = ?
              ORDER BY created_at DESC, id DESC',
            [$recordType, $recordId],
        );
    }

    /**
     * Confirmed anchors that could not be applied to POTVMS for good ("confirmed on chain, not applied"), newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function unapplied(int $limit = 50): array
    {
        return $this->db->fetchAll(
            'SELECT id, record_type, record_id, action, record_key, tx_hash, block_number, apply_error, confirmed_at
               FROM chain_anchors
              WHERE status = ? AND applied_at IS NULL AND apply_error IS NOT NULL AND apply_next_at IS NULL
              ORDER BY confirmed_at DESC, id DESC
              LIMIT ?',
            ['confirmed', max(1, $limit)],
        );
    }

    /**
     * pending / submitted / failed / reverted anchor counts of one chain instance (or all when null).
     *
     * @return array<string, int>
     */
    public function anchorStatusCounts(?string $genesisHash): array
    {
        $sql = 'SELECT status, COUNT(*) AS n FROM chain_anchors';
        $params = [];
        if ($genesisHash !== null) {
            $sql .= ' WHERE genesis_hash IS NULL OR genesis_hash = ?';
            $params[] = strtolower($genesisHash);
        }
        $out = ['pending' => 0, 'submitted' => 0, 'confirmed' => 0, 'failed' => 0, 'reverted' => 0, 'orphaned' => 0];
        foreach ($this->db->fetchAll($sql . ' GROUP BY status', $params) as $row) {
            $out[(string) $row['status']] = (int) $row['n'];
        }

        return $out;
    }

    // ------------------------------------------------------------------ events

    /**
     * Every indexed event of the record contracts with the anchor that recorded its transaction (if any), in
     * chain order. Arguments are decoded into 'args' (keys, commitments, addresses and codes: never personal data).
     *
     * @return list<array<string, mixed>>
     */
    public function recordEvents(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT e.id, e.contract_name, e.event_name, e.tx_hash, e.log_index, e.block_number, e.tx_from, e.record_key, e.args_json,
                    a.id AS anchor_id, a.action AS anchor_action, a.record_type AS anchor_record_type,
                    a.record_id AS anchor_record_id, a.signing_path AS anchor_path, a.signer_address AS anchor_signer,
                    a.status AS anchor_status
               FROM chain_events e
               LEFT JOIN chain_anchors a ON a.tx_hash = e.tx_hash
              WHERE e.contract_name IN (' . Database::placeholders(self::RECORD_CONTRACTS) . ')
              ORDER BY e.block_number, e.log_index',
            self::RECORD_CONTRACTS,
        );

        return array_map([self::class, 'decodeArgs'], $rows);
    }

    /**
     * The newest indexed events about one record key (e.g. a certificate's issue and revocation), newest first.
     *
     * @param list<string> $events event names
     * @return list<array<string, mixed>>
     */
    public function eventsForKey(string $contract, string $recordKey, array $events): array
    {
        return array_map([self::class, 'decodeArgs'], $this->db->fetchAll(
            'SELECT id, contract_name, event_name, tx_hash, log_index, block_number, block_timestamp, tx_from, record_key, args_json, gas_used
               FROM chain_events
              WHERE contract_name = ? AND record_key = ? AND event_name IN (' . Database::placeholders($events) . ')
              ORDER BY block_number DESC, log_index DESC',
            array_merge([$contract, strtolower($recordKey)], $events),
        ));
    }

    /**
     * The latest role event (RoleGranted or RoleRevoked) of every account on the indexed chain, with how POTVMS
     * knows the wallet now: its binding's source ('signature', 'demo_seed') or null when nobody is linked to it.
     *
     * @return list<array{account: string, event: string, role: int, block_number: int, tx_hash: string, binding: string|null}>
     */
    public function latestRoleEvents(): array
    {
        $latest = [];
        $events = $this->db->fetchAll(
            'SELECT event_name, tx_hash, block_number, log_index, args_json FROM chain_events
              WHERE contract_name = ? AND event_name IN (?, ?) ORDER BY block_number, log_index',
            ['POTVMSRegistry', 'RoleGranted', 'RoleRevoked'],
        );
        foreach ($events as $event) {
            $args = json_decode((string) $event['args_json'], true);
            $account = is_array($args) && is_string($args['account'] ?? null) ? strtolower($args['account']) : '';
            if (preg_match('/^0x[0-9a-f]{40}$/D', $account) !== 1) {
                continue;
            }
            $latest[$account] = [
                'account' => $account,
                'event' => (string) $event['event_name'],
                'role' => (int) ($args['role'] ?? 0),
                'block_number' => (int) $event['block_number'],
                'tx_hash' => strtolower((string) $event['tx_hash']),
                'binding' => null,
            ];
        }
        if ($latest === []) {
            return [];
        }
        $addresses = array_keys($latest);
        $bindings = $this->db->fetchAll(
            'SELECT address, source FROM chain_accounts WHERE address IN (' . Database::placeholders($addresses) . ')',
            $addresses,
        );
        foreach ($bindings as $binding) {
            $address = strtolower((string) $binding['address']);
            if (isset($latest[$address])) {
                $latest[$address]['binding'] = (string) $binding['source'];
            }
        }

        return array_values($latest);
    }

    /**
     * How the wallet that sent a transaction is known to POTVMS: 'signature', 'demo_seed' or null.
     */
    public function bindingSourceOf(string $address): ?string
    {
        $source = $this->db->fetchValue('SELECT source FROM chain_accounts WHERE address = ?', [strtolower($address)]);

        return $source === null ? null : (string) $source;
    }

    // ------------------------------------------------------------------ audit batches

    /**
     * Audit batches anchored on one chain instance (their current anchor confirmed there), oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function anchoredBatches(?string $genesisHash): array
    {
        $sql = 'SELECT b.*, a.tx_hash, a.block_number, a.genesis_hash, a.status AS anchor_status
                  FROM audit_merkle_batches b
                  JOIN chain_anchors a ON a.id = b.anchor_id
                 WHERE b.status = ? AND a.status = ?';
        $params = ['anchored', 'confirmed'];
        if ($genesisHash !== null) {
            $sql .= ' AND a.genesis_hash = ?';
            $params[] = strtolower($genesisHash);
        }

        return $this->db->fetchAll($sql . ' ORDER BY b.from_seq', $params);
    }

    /**
     * One audit entry's leaf, its batch and the anchor of that batch (ProofService). Null when the entry has not
     * been collected into a batch yet.
     *
     * @return array<string, mixed>|null
     */
    public function leafOf(string $auditLogId): ?array
    {
        return $this->db->fetchOne(
            'SELECT l.seq, l.audit_log_id, l.leaf_hash, l.batch_id, l.leaf_index, l.proof_json, l.collected_at,
                    b.merkle_root, b.from_seq, b.to_seq, b.leaf_count, b.status AS batch_status, b.built_at, b.anchored_at,
                    b.anchor_id, a.status AS anchor_status, a.tx_hash, a.block_number, a.block_timestamp, a.gas_used,
                    a.genesis_hash, a.chain_id, a.confirmed_at, a.contract_name
               FROM audit_merkle_leaves l
               LEFT JOIN audit_merkle_batches b ON b.id = l.batch_id
               LEFT JOIN chain_anchors a ON a.id = b.anchor_id
              WHERE l.audit_log_id = ?',
            [$auditLogId],
        );
    }

    // ---- integrity-viz (stage 7): the audit log's "Proof" links ---------------------------------------------------

    /**
     * Where each of these audit entries stands in the Merkle batches (docs/CHAIN-ARCHITECTURE.md §8): its batch's
     * status and the anchoring transaction's status and block. Entries not collected into a batch yet are absent.
     *
     * @param list<string> $auditLogIds
     * @return array<string, array{batch_status: string|null, anchor_status: string|null, block_number: int|null}>
     */
    public function proofStatesOf(array $auditLogIds): array
    {
        $ids = array_values(array_unique($auditLogIds));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $rows = $this->db->fetchAll(
                'SELECT l.audit_log_id, b.status AS batch_status, a.status AS anchor_status, a.block_number
                   FROM audit_merkle_leaves l
                   LEFT JOIN audit_merkle_batches b ON b.id = l.batch_id
                   LEFT JOIN chain_anchors a ON a.id = b.anchor_id
                  WHERE l.audit_log_id IN (' . Database::placeholders($chunk) . ')',
                $chunk,
            );
            foreach ($rows as $row) {
                $out[(string) $row['audit_log_id']] = [
                    'batch_status' => $row['batch_status'] === null ? null : (string) $row['batch_status'],
                    'anchor_status' => $row['anchor_status'] === null ? null : (string) $row['anchor_status'],
                    'block_number' => $row['block_number'] === null ? null : (int) $row['block_number'],
                ];
            }
        }

        return $out;
    }

    // ---- end integrity-viz ------------------------------------------------------------------------------------------

    // ------------------------------------------------------------------ labels for the admin views

    /**
     * Human references of records by type (a property's stand number, a tenancy's or certificate's reference, a ZRP
     * request's reference, an institution's code): never personal data. id => label.
     *
     * @param list<string> $ids
     * @return array<string, string>
     */
    public function labels(string $recordType, array $ids): array
    {
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return [];
        }
        [$table, $column] = match ($recordType) {
            'property' => ['properties', 'stand_number'],
            'tenancy' => ['tenancies', 'reference'],
            'certificate' => ['certificates', 'reference'],
            'zrp_request' => ['investigative_access_requests', 'reference'],
            'institution' => ['institutions', 'code'],
            default => throw new \InvalidArgumentException('Unknown record type.'),
        };
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $rows = $this->db->fetchAll(
                'SELECT id, ' . $column . ' AS label FROM ' . $table . ' WHERE id IN (' . Database::placeholders($chunk) . ')',
                $chunk,
            );
            foreach ($rows as $row) {
                $out[(string) $row['id']] = (string) $row['label'];
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ integrity_checks

    /**
     * @param array<string, mixed> $row integrity_checks columns
     */
    public function insertCheck(array $row): void
    {
        $this->db->insert('integrity_checks', $row);
    }

    /**
     * @param array<string, mixed> $changes
     */
    public function updateCheck(string $id, array $changes): int
    {
        return $this->db->updateById('integrity_checks', $id, $changes);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findCheck(string $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM integrity_checks WHERE id = ?', [$id]);
    }

    /**
     * The newest runs, newest first (report_json left out).
     *
     * @return list<array<string, mixed>>
     */
    public function recentChecks(int $limit): array
    {
        return $this->db->fetchAll(
            'SELECT id, run_at, finished_at, trigger_source, records_checked, mismatches_found, pending_anchors, status
               FROM integrity_checks ORDER BY run_at DESC, id DESC LIMIT ?',
            [max(1, $limit)],
        );
    }

    /**
     * The newest finished run of the given triggers (every trigger when empty), with its report.
     *
     * @param list<string> $triggers e.g. ['cron'] for the nightly schedule, ['cron', 'manual'] for whole-register runs
     * @return array<string, mixed>|null
     */
    public function latestFinished(array $triggers = []): ?array
    {
        $sql = 'SELECT *, TIMESTAMPDIFF(SECOND, run_at, NOW()) AS age_seconds FROM integrity_checks WHERE status <> ?';
        $params = ['running'];
        if ($triggers !== []) {
            $sql .= ' AND trigger_source IN (' . Database::placeholders($triggers) . ')';
            $params = array_merge($params, $triggers);
        }

        return $this->db->fetchOne($sql . ' ORDER BY run_at DESC, finished_at DESC, id DESC LIMIT 1', $params);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function decodeArgs(array $row): array
    {
        $args = json_decode((string) ($row['args_json'] ?? ''), true);
        $row['args'] = is_array($args) ? $args : [];
        unset($row['args_json']);

        return $row;
    }
}
