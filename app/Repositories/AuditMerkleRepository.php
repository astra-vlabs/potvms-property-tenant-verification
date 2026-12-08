<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * audit_merkle_leaves and audit_merkle_batches (CHAIN-ARCHITECTURE.md §2 C6/C7, §8, §12). audit_logs stays
 * strictly append-only; batch membership, order (seq) and proofs live here instead.
 *
 * seq is assigned explicitly when an audit row is collected, contiguous from 1 in collection order
 * (created_at, id), because AuditAnchor.anchorBatch requires each batch's fromSeq to follow the previous
 * batch's toSeq exactly; an AUTO_INCREMENT value could skip numbers after a rolled-back insert.
 */
final class AuditMerkleRepository
{
    public const AUDIT_COLUMNS = 'a.id, a.actor_user_id, a.actor_institution_id, a.actor_role, a.action, a.subject_type, a.subject_id,
                a.outcome, a.purpose, a.query_digest, a.ip_address, a.user_agent, a.context, a.created_at';

    /** Suffix of the named lock that serialises batch builders ("<database>:audit_merkle_batch"). */
    public const BATCH_LOCK = ':audit_merkle_batch';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Takes the database's named lock for building audit batches, waiting up to $timeoutSeconds. Two
     * builders that both read MAX(seq) FOR UPDATE and then insert would deadlock (MariaDB 1213: each holds
     * the gap lock the other's insert needs), so builders queue on this lock instead. The name includes the
     * database, because named locks are server-wide. Session-level: release it with releaseBatchLock().
     */
    public function acquireBatchLock(int $timeoutSeconds): bool
    {
        return (int) $this->db->fetchValue('SELECT GET_LOCK(CONCAT(DATABASE(), ?), ?)', [self::BATCH_LOCK, max(0, $timeoutSeconds)]) === 1;
    }

    public function releaseBatchLock(): void
    {
        $this->db->fetchValue('SELECT RELEASE_LOCK(CONCAT(DATABASE(), ?))', [self::BATCH_LOCK]);
    }

    /**
     * Whether no session holds the batch-building lock.
     */
    public function batchLockIsFree(): bool
    {
        return (int) $this->db->fetchValue('SELECT IS_FREE_LOCK(CONCAT(DATABASE(), ?))', [self::BATCH_LOCK]) === 1;
    }

    /**
     * The highest collected seq (0 when none), locking the end of the sequence for the rest of the
     * transaction so two batch builders cannot hand out the same numbers.
     */
    public function lockLastSeq(): int
    {
        return (int) $this->db->fetchValue('SELECT COALESCE(MAX(seq), 0) FROM audit_merkle_leaves FOR UPDATE');
    }

    public function lastSeq(): int
    {
        return (int) $this->db->fetchValue('SELECT COALESCE(MAX(seq), 0) FROM audit_merkle_leaves');
    }

    /**
     * The oldest audit_logs rows not collected into a batch yet, every column as stored (RCS-1 audit_entry).
     *
     * @return list<array<string, mixed>>
     */
    public function uncollectedAuditLogs(int $limit): array
    {
        return $this->db->fetchAll(
            'SELECT ' . self::AUDIT_COLUMNS . '
               FROM audit_logs a
              WHERE NOT EXISTS (SELECT 1 FROM audit_merkle_leaves l WHERE l.audit_log_id = a.id)
              ORDER BY a.created_at, a.id
              LIMIT ?',
            [max(1, $limit)],
        );
    }

    /**
     * The audit rows of a batch in leaf order, every column as stored.
     *
     * @return list<array<string, mixed>>
     */
    public function auditLogsOfBatch(string $batchId): array
    {
        return $this->db->fetchAll(
            'SELECT ' . self::AUDIT_COLUMNS . ', l.seq, l.leaf_index, l.leaf_hash, l.proof_json
               FROM audit_merkle_leaves l
               JOIN audit_logs a ON a.id = l.audit_log_id
              WHERE l.batch_id = ?
              ORDER BY l.leaf_index',
            [$batchId],
        );
    }

    /**
     * @param array<string, mixed> $row audit_merkle_batches columns
     */
    public function insertBatch(array $row): void
    {
        $this->db->insert('audit_merkle_batches', $row);
    }

    /**
     * @param array<string, mixed> $row audit_merkle_leaves columns, seq included
     */
    public function insertLeaf(array $row): void
    {
        $this->db->insert('audit_merkle_leaves', $row);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function batch(string $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM audit_merkle_batches WHERE id = ?', [$id]);
    }

    /**
     * The batch whose range starts at $fromSeq (the one a chain expecting that seq must anchor next).
     *
     * @return array<string, mixed>|null
     */
    public function batchStartingAt(int $fromSeq): ?array
    {
        return $this->db->fetchOne('SELECT * FROM audit_merkle_batches WHERE from_seq = ?', [$fromSeq]);
    }

    /**
     * Batches overall and how many are confirmed on one chain instance (their current anchor), with the last
     * batched seq and the number of collected leaves.
     *
     * @return array{batches: int, anchored_here: int, last_seq: int, leaves: int}
     */
    public function summary(string $genesisHash): array
    {
        $row = $this->db->fetchOne(
            'SELECT COUNT(*) AS batches,
                    COALESCE(SUM(CASE WHEN a.status = ? AND a.genesis_hash = ? THEN 1 ELSE 0 END), 0) AS anchored_here,
                    COALESCE(MAX(b.to_seq), 0) AS last_seq
               FROM audit_merkle_batches b
               LEFT JOIN chain_anchors a ON a.id = b.anchor_id',
            ['confirmed', strtolower($genesisHash)],
        ) ?? [];

        return [
            'batches' => (int) ($row['batches'] ?? 0),
            'anchored_here' => (int) ($row['anchored_here'] ?? 0),
            'last_seq' => (int) ($row['last_seq'] ?? 0),
            'leaves' => (int) $this->db->fetchValue('SELECT COUNT(*) FROM audit_merkle_leaves'),
        ];
    }

    /**
     * Seconds since the newest batch was built, or null when none has been (the anchor-chain job's interval).
     */
    public function secondsSinceLastBuild(): ?int
    {
        $value = $this->db->fetchValue('SELECT TIMESTAMPDIFF(SECOND, MAX(built_at), NOW()) FROM audit_merkle_batches');

        return $value === null ? null : (int) $value;
    }

    public function setAnchor(string $batchId, string $anchorId): int
    {
        return $this->db->run('UPDATE audit_merkle_batches SET anchor_id = ? WHERE id = ?', [$anchorId, $batchId])->rowCount();
    }

    /**
     * built → anchored once its anchor is confirmed (a batch re-anchored after a chain reset is anchored again).
     */
    public function markAnchored(string $batchId): int
    {
        return $this->db->run(
            'UPDATE audit_merkle_batches SET status = ?, anchored_at = NOW() WHERE id = ? AND status <> ?',
            ['anchored', $batchId, 'voided'],
        )->rowCount();
    }
}
