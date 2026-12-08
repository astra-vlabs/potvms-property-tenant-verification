<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * What bin/demo-reset.php reads and prunes (docs/DEMO-SCRIPT.md, CHAIN-ARCHITECTURE.md §19). Development only:
 * App\Services\Chain\DemoResetService refuses production and every chain but 1337 before calling it.
 *
 * "Dead" anchors are those tied to a chain instance other than the running one (genesis_hash set and
 * different). The indexer has already orphaned them (chain_reset) or they failed as stale_chain; they are never
 * confirmed again. Anchors not tied to any instance (genesis_hash NULL: queued before any deployment) are live
 * work and are never touched. Neither is an anchor an audit Merkle batch still points at: batches, and so the
 * audit trail's proofs, are kept whatever happens to the chain (they are re-anchored under the same root).
 */
final class ChainDemoResetRepository
{
    /** The anchors a prune may delete: another instance's, and not the anchor of an audit batch. */
    private const DEAD = 'a.genesis_hash IS NOT NULL AND a.genesis_hash <> ?
        AND NOT EXISTS (SELECT 1 FROM audit_merkle_batches b WHERE b.anchor_id = a.id)';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Dead anchors by status, and how many of another instance are kept for their audit batch.
     *
     * @return array{by_status: array<string, int>, kept_for_batches: int}
     */
    public function deadAnchorCounts(string $runningGenesis): array
    {
        $rows = $this->db->fetchAll(
            'SELECT a.status, COUNT(*) AS n FROM chain_anchors a WHERE ' . self::DEAD . ' GROUP BY a.status ORDER BY a.status',
            [$runningGenesis],
        );
        $byStatus = [];
        foreach ($rows as $row) {
            $byStatus[(string) $row['status']] = (int) $row['n'];
        }
        $kept = (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM chain_anchors a
              WHERE a.genesis_hash IS NOT NULL AND a.genesis_hash <> ?
                AND EXISTS (SELECT 1 FROM audit_merkle_batches b WHERE b.anchor_id = a.id)',
            [$runningGenesis],
        );

        return ['by_status' => $byStatus, 'kept_for_batches' => $kept];
    }

    /**
     * Deletes the dead anchors and the step details that hang off them (a tenancy decline or move-out, a ZRP
     * decision or extension prepared on the dead instance: chain_tenancy_intents, investigative_chain_steps).
     * Call inside the caller's transaction.
     *
     * @return array{anchors: int, tenancy_intents: int, zrp_steps: int}
     */
    public function pruneDead(string $runningGenesis): array
    {
        $intents = $this->db->run(
            'DELETE i FROM chain_tenancy_intents i JOIN chain_anchors a ON a.id = i.anchor_id WHERE ' . self::DEAD,
            [$runningGenesis],
        )->rowCount();
        $steps = $this->db->run(
            'DELETE s FROM investigative_chain_steps s JOIN chain_anchors a ON a.id = s.anchor_id WHERE ' . self::DEAD,
            [$runningGenesis],
        )->rowCount();
        $anchors = $this->db->run(
            'DELETE FROM chain_anchors
              WHERE genesis_hash IS NOT NULL AND genesis_hash <> ?
                AND id NOT IN (SELECT anchor_id FROM audit_merkle_batches WHERE anchor_id IS NOT NULL)',
            [$runningGenesis],
        )->rowCount();

        return ['anchors' => $anchors, 'tenancy_intents' => $intents, 'zrp_steps' => $steps];
    }

    /**
     * The running instance's anchors by status, and how many confirmed ones still wait to be applied
     * (ChainSyncService) or could not be (apply_error: they show in the integrity views).
     *
     * @return array{by_status: array<string, int>, unapplied: int, apply_errors: int}
     */
    public function instanceSummary(string $runningGenesis): array
    {
        $rows = $this->db->fetchAll(
            'SELECT status, COUNT(*) AS n,
                    SUM(CASE WHEN status = ? AND applied_at IS NULL AND apply_error IS NULL THEN 1 ELSE 0 END) AS unapplied,
                    SUM(CASE WHEN status = ? AND applied_at IS NULL AND apply_error IS NOT NULL THEN 1 ELSE 0 END) AS apply_errors
               FROM chain_anchors WHERE genesis_hash = ? GROUP BY status ORDER BY status',
            ['confirmed', 'confirmed', $runningGenesis],
        );
        $out = ['by_status' => [], 'unapplied' => 0, 'apply_errors' => 0];
        foreach ($rows as $row) {
            $out['by_status'][(string) $row['status']] = (int) $row['n'];
            $out['unapplied'] += (int) $row['unapplied'];
            $out['apply_errors'] += (int) $row['apply_errors'];
        }

        return $out;
    }
}
