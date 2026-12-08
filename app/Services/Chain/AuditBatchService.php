<?php

declare(strict_types=1);

namespace App\Services\Chain;

use App\Core\Database;
use App\Core\Uuid;
use App\Repositories\AuditMerkleRepository;
use App\Repositories\ChainAnchorRepository;
use App\Services\Audit;

/**
 * Builds audit Merkle batches and their chain anchors (CHAIN-ARCHITECTURE.md §2 C6/C7, §8, §12).
 *
 * buildNext() collects the oldest audit_logs rows not in a batch yet, in (created_at, id) order, numbers
 * them with the next contiguous seq values, hashes each as an RCS-1 audit_entry leaf, builds the sorted-pair
 * tree, and stores in ONE transaction: the leaves with their proofs, the batch (status 'built'), a pending
 * AuditAnchor.anchorBatch anchor (record_key and content_hash = the root) and an audit entry. Nothing is
 * sent here: the anchor is submitted through the bridge (Path B) and confirmed by the indexer, and
 * markAnchored() records that once the anchor is confirmed.
 *
 * anchorExisting() gives an already-built batch a new pending anchor: after a chain reset (a new chain
 * instance) every batch is re-anchored in seq order under the same root and range, because the new
 * AuditAnchor expects fromSeq to start at 1 again.
 *
 * An audit row that cannot be canonicalised raises ChainEncodingException and nothing is stored: that is a
 * permanent failure for an integrity alert, never something to retry (§12).
 *
 * Builders are serialised by a named database lock (§15), and recordBridgeFailure() turns a failed bridge
 * call into the right anchor state: submitted when the transaction may be mined, pending when nothing was
 * sent, the landed transaction when the root turns out to be anchored already, failed otherwise.
 */
final class AuditBatchService
{
    /** AuditAnchor.MAX_BATCH_SIZE. */
    public const MAX_BATCH_SIZE = 10_000;

    /** How long buildNext() waits for another builder to finish. */
    public const LOCK_WAIT_SECONDS = 30;

    /** recordBridgeFailure() outcomes. */
    public const OUTCOME_SUBMITTED = 'submitted';
    public const OUTCOME_ALREADY_ANCHORED = 'already_anchored';
    public const OUTCOME_PENDING = 'pending';
    public const OUTCOME_FAILED = 'failed';

    public function __construct(
        private readonly Database $db,
        private readonly AuditMerkleRepository $merkle,
        private readonly ChainAnchorRepository $anchors,
        private readonly ChainRecordBuilder $builder,
        private readonly Audit $audit,
    ) {
    }

    /**
     * Collects up to $maxLeaves audit rows into the next batch with its pending anchor.
     *
     * Builders are serialised by a named database lock (concurrent cron and worker runs would otherwise
     * deadlock on the seq gap lock); a builder that cannot get it within $lockWaitSeconds throws.
     *
     * @param bool $queue true: next_attempt_at = now, so the anchor-chain job sends it; false: the caller
     *                    submits it itself (it stays out of the job's queue)
     * @return array{batch: array<string, mixed>, anchor: array<string, mixed>}|null null when every audit row
     *                                                                                is already in a batch
     * @throws \RuntimeException when another builder holds the lock for longer than $lockWaitSeconds
     */
    public function buildNext(
        ChainDeployment $deployment,
        int $maxLeaves,
        bool $queue = false,
        int $lockWaitSeconds = self::LOCK_WAIT_SECONDS,
    ): ?array {
        if ($maxLeaves < 1 || $maxLeaves > self::MAX_BATCH_SIZE) {
            throw new \InvalidArgumentException('A batch holds 1 to ' . self::MAX_BATCH_SIZE . ' audit entries.');
        }
        if (!$this->merkle->acquireBatchLock($lockWaitSeconds)) {
            throw new \RuntimeException('Another audit batch is being built; try again later.');
        }
        try {
            return $this->build($deployment, $maxLeaves, $queue);
        } finally {
            $this->merkle->releaseBatchLock();
        }
    }

    /**
     * @return array{batch: array<string, mixed>, anchor: array<string, mixed>}|null
     */
    private function build(ChainDeployment $deployment, int $maxLeaves, bool $queue): ?array
    {
        return $this->db->transaction(function () use ($deployment, $maxLeaves, $queue): ?array {
            $last = $this->merkle->lockLastSeq();
            $rows = $this->merkle->uncollectedAuditLogs($maxLeaves);
            if ($rows === []) {
                return null;
            }
            $leaves = [];
            foreach ($rows as $row) {
                $leaves[] = MerkleTree::leafOf($this->builder->auditEntry($row));
            }
            $tree = MerkleTree::fromLeaves($leaves);
            $batchId = Uuid::v4();
            $from = $last + 1;
            $to = $last + count($rows);
            $batch = [
                'id' => $batchId,
                'merkle_root' => $tree->root(),
                'from_seq' => $from,
                'to_seq' => $to,
                'leaf_count' => count($rows),
                'anchor_id' => null,
                'status' => 'built',
            ];
            $this->merkle->insertBatch($batch);
            foreach ($rows as $i => $row) {
                $this->merkle->insertLeaf([
                    'seq' => $from + $i,
                    'audit_log_id' => (string) $row['id'],
                    'leaf_hash' => $leaves[$i],
                    'batch_id' => $batchId,
                    'leaf_index' => $i,
                    'proof_json' => json_encode($tree->proof($i), JSON_THROW_ON_ERROR),
                ]);
            }
            $anchor = $this->insertAnchor($deployment, $batch, $queue);
            $this->audit->record('chain.audit_batch.build', 'audit_batch', $batchId, context: [
                'from_seq' => $from,
                'to_seq' => $to,
                'count' => count($rows),
                'root' => $tree->root(),
                'anchor_id' => $anchor['id'],
            ]);

            return ['batch' => $this->merkle->batch($batchId) ?? $batch, 'anchor' => $anchor];
        });
    }

    /**
     * A new pending anchor for a batch built earlier (re-anchoring after a chain reset).
     *
     * @param array<string, mixed> $batch audit_merkle_batches row
     * @return array<string, mixed> the anchor row
     */
    public function anchorExisting(ChainDeployment $deployment, array $batch, bool $queue = false): array
    {
        if ($batch['status'] === 'voided') {
            throw new \InvalidArgumentException('A voided batch is never anchored again.');
        }

        return $this->db->transaction(function () use ($deployment, $batch, $queue): array {
            $anchor = $this->insertAnchor($deployment, $batch, $queue);
            $this->audit->record('chain.audit_batch.reanchor', 'audit_batch', (string) $batch['id'], context: [
                'from_seq' => (int) $batch['from_seq'],
                'to_seq' => (int) $batch['to_seq'],
                'root' => (string) $batch['merkle_root'],
                'anchor_id' => $anchor['id'],
                'genesis_hash' => $deployment->genesisHash(),
            ]);

            return $anchor;
        });
    }

    /**
     * Records the bridge's transaction hash on a batch anchor (pending → submitted); the indexer confirms it
     * from the mined BatchAnchored event. Returns false when the anchor was no longer pending.
     *
     * @param string|null $from the bridge's signer address (stored as signer_address, which the indexer checks)
     */
    public function recordSubmitted(string $anchorId, string $txHash, ?string $from, ChainDeployment $deployment): bool
    {
        if (!Abi::isBytes32($txHash) || ($from !== null && !Abi::isAddress($from))) {
            throw new \InvalidArgumentException('A transaction hash is 32 bytes of hex and a sender an address.');
        }

        return $this->db->transaction(function () use ($anchorId, $txHash, $from, $deployment): bool {
            $this->anchors->releaseTxHashFromOtherChains($txHash, $deployment->genesisHash());
            // The bridge's own transaction is never lost to a user-signed anchor that claimed its hash (§18).
            foreach ($this->anchors->releaseTxHashFromUnconfirmedPathA($txHash, $anchorId) as $squatter) {
                $this->audit->record('chain.anchor.release', 'chain_anchor', $squatter, Audit::OUTCOME_DENIED, context: [
                    'reason' => 'tx_released',
                    'tx_hash' => strtolower($txHash),
                    'holder_of' => $anchorId,
                ]);
            }
            $changed = $this->anchors->markSubmitted($anchorId, $txHash, $from, $deployment->chainId(), $deployment->genesisHash()) === 1;
            if ($changed) {
                $this->audit->record('chain.anchor.submit', 'chain_anchor', $anchorId, context: [
                    'action' => ChainActions::ANCHOR_AUDIT_BATCH,
                    'tx_hash' => strtolower($txHash),
                    'chain_id' => $deployment->chainId(),
                ]);
            }

            return $changed;
        });
    }

    /**
     * Records what a failed bridge call means for a batch anchor (CHAIN-ARCHITECTURE.md §15; the order of
     * ChainBridgeException):
     *  - the answer carries a transaction hash (504 SUBMIT_UNCERTAIN): the transaction may be mined, so the
     *    anchor is recorded as submitted with it; the indexer settles it, or requeues it when the node never
     *    saw the hash. It is never sent again as a new transaction;
     *  - transient (nothing was sent): the anchor stays pending for a retry;
     *  - RootAlreadyAnchored: an earlier attempt landed although its answer was lost. The chain is asked
     *    (AuditAnchor.batchOf) whether it holds this root with exactly this range; if so the BatchAnchored
     *    log names the transaction, which is recorded as submitted, and the indexer confirms it with the
     *    usual calldata, sender and event checks. A root on chain with another range is a failure
     *    (root_range_mismatch), never "anchored";
     *  - anything else: failed, with the revert name or the bridge's code.
     *
     * @param array<string, mixed> $batch audit_merkle_batches row the anchor belongs to
     * @return string one of the OUTCOME_* constants
     */
    public function recordBridgeFailure(
        string $anchorId,
        array $batch,
        ChainBridgeException $e,
        ChainDeployment $deployment,
        ChainReader $reader,
    ): string {
        if ($e->mayBeMined()) {
            $this->recordSubmitted($anchorId, (string) $e->txHash, $e->from, $deployment);

            return self::OUTCOME_SUBMITTED;
        }
        if ($e->isTransient()) {
            return self::OUTCOME_PENDING;
        }
        if ($e->revertName === 'RootAlreadyAnchored') {
            return $this->reconcileAnchoredRoot($anchorId, $batch, $deployment, $reader);
        }
        $this->recordFailed($anchorId, $e->revertName ?? strtolower($e->errorCode));

        return self::OUTCOME_FAILED;
    }

    /**
     * RootAlreadyAnchored: find the transaction that anchored this batch's root with this batch's range.
     *
     * @param array<string, mixed> $batch
     */
    private function reconcileAnchoredRoot(string $anchorId, array $batch, ChainDeployment $deployment, ChainReader $reader): string
    {
        $root = strtolower((string) $batch['merkle_root']);
        try {
            $onChain = $reader->view($deployment, 'AuditAnchor', 'batchOf', [$root])[0];
            $block = (int) $onChain['blockNumber'];
            $sameRange = (int) $onChain['fromSeq'] === (int) $batch['from_seq'] && (int) $onChain['toSeq'] === (int) $batch['to_seq']
                && (int) $onChain['count'] === (int) $batch['leaf_count'];
            if ($block === 0) {
                return self::OUTCOME_PENDING; // the node contradicts its own revert: ask again on the next attempt
            }
            if (!$sameRange || (bool) $onChain['voided']) {
                $this->recordFailed($anchorId, $sameRange ? 'root_voided' : 'root_range_mismatch');

                return self::OUTCOME_FAILED;
            }
            $topic = Abi::eventTopic(Abi::signature($deployment->event('AuditAnchor', 'BatchAnchored')));
            $logs = $reader->logs($deployment->address('AuditAnchor'), [$topic, $root], $block, $block);
            $txHash = is_string($logs[0]['transactionHash'] ?? null) && Abi::isBytes32($logs[0]['transactionHash'])
                ? strtolower($logs[0]['transactionHash']) : null;
            $from = $txHash === null ? null : ($reader->receipt($txHash)['from'] ?? null);
        } catch (ChainUnavailableException | ChainRpcException) {
            return self::OUTCOME_PENDING;
        }
        if ($txHash === null) {
            return self::OUTCOME_PENDING;
        }
        $holder = $this->anchors->findByTxHash($txHash);
        if (
            $holder !== null && $holder['id'] !== $anchorId && $holder['genesis_hash'] === $deployment->genesisHash()
            && !ChainAnchorRepository::isUnconfirmedUserClaim($holder)
        ) {
            // Another anchor of this chain instance already records that transaction: this one is a duplicate.
            $this->recordFailed($anchorId, 'already_anchored');

            return self::OUTCOME_FAILED;
        }
        $this->recordSubmitted($anchorId, $txHash, is_string($from) && Abi::isAddress($from) ? $from : null, $deployment);

        return self::OUTCOME_ALREADY_ANCHORED;
    }

    /**
     * A batch anchor the bridge refused for good (a decoded revert name or a fixed code, never content).
     */
    public function recordFailed(string $anchorId, string $code): bool
    {
        $code = preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/D', $code) === 1 ? $code : 'bridge_failed';

        return $this->db->transaction(function () use ($anchorId, $code): bool {
            $changed = $this->anchors->markFailed($anchorId, $code) === 1;
            if ($changed) {
                $this->audit->record('chain.anchor.submit', 'chain_anchor', $anchorId, Audit::OUTCOME_FAILED, context: [
                    'action' => ChainActions::ANCHOR_AUDIT_BATCH,
                    'error' => $code,
                ]);
            }

            return $changed;
        });
    }

    /**
     * Records that a batch's anchor is confirmed on chain (the indexer settled it). Returns false when the
     * anchor is not (or no longer) confirmed, or belongs to another batch.
     */
    public function markAnchored(string $batchId, string $anchorId): bool
    {
        return $this->db->transaction(function () use ($batchId, $anchorId): bool {
            $anchor = $this->anchors->find($anchorId);
            if (
                $anchor === null || $anchor['status'] !== 'confirmed'
                || $anchor['record_type'] !== 'audit_batch' || $anchor['record_id'] !== $batchId
            ) {
                return false;
            }
            $this->merkle->setAnchor($batchId, $anchorId);
            $this->merkle->markAnchored($batchId);

            return true;
        });
    }

    /**
     * Recomputes a batch from the audit rows as they are now: every leaf from its row, the root from all
     * leaves in seq order, and each stored proof against the stored root (§12: position and count, not just
     * membership). Returns the problems found (empty = the batch still matches what was anchored).
     *
     * @param array<string, mixed> $batch audit_merkle_batches row
     * @return list<string> fixed codes with the seq they concern, never audit content
     */
    public function recheck(array $batch): array
    {
        $rows = $this->merkle->auditLogsOfBatch((string) $batch['id']);
        $problems = [];
        if (count($rows) !== (int) $batch['leaf_count']) {
            $problems[] = 'leaf_count';
        }
        $leaves = [];
        foreach ($rows as $row) {
            try {
                $leaf = MerkleTree::leafOf($this->builder->auditEntry($row));
            } catch (ChainEncodingException) {
                $problems[] = 'unencodable:' . $row['seq'];
                continue;
            }
            $leaves[] = $leaf;
            if ($leaf !== $row['leaf_hash']) {
                $problems[] = 'leaf_mismatch:' . $row['seq'];
            }
            // A stored proof, leaf or root that is not even well-formed hex is a mismatch too (§12), not a crash.
            $proof = json_decode((string) $row['proof_json'], true);
            try {
                $proven = is_array($proof) && MerkleTree::verify((string) $row['leaf_hash'], $proof, (string) $batch['merkle_root']);
            } catch (ChainEncodingException) {
                $proven = false;
            }
            if (!$proven) {
                $problems[] = 'proof_invalid:' . $row['seq'];
            }
        }
        if ($leaves !== [] && MerkleTree::fromLeaves($leaves)->root() !== $batch['merkle_root']) {
            $problems[] = 'root_mismatch';
        }

        return $problems;
    }

    /**
     * @param array<string, mixed> $batch
     * @return array<string, mixed>
     */
    private function insertAnchor(ChainDeployment $deployment, array $batch, bool $queue): array
    {
        $spec = ChainActions::describe(ChainActions::ANCHOR_AUDIT_BATCH);
        $root = (string) $batch['merkle_root'];
        $anchor = [
            'id' => Uuid::v4(),
            'record_type' => $spec['record_type'],
            'record_id' => (string) $batch['id'],
            'action' => ChainActions::ANCHOR_AUDIT_BATCH,
            'record_key' => $root,
            'content_hash' => $root,
            'salt' => null,
            'canonical_encrypted' => null,
            'schema_version' => RecordCanonicaliser::VERSION,
            'signing_path' => $spec['signing_path'],
            'contract_name' => $spec['contract'],
            'function_name' => $spec['function'],
            'calldata' => $deployment->encodeCall($spec['contract'], $spec['function'], [
                $root, (int) $batch['from_seq'], (int) $batch['to_seq'], (int) $batch['leaf_count'],
            ]),
            'expected_digest' => null,
            'signer_address' => null,
            'actor_user_id' => null,
            'chain_id' => $deployment->chainId(),
            'genesis_hash' => $deployment->genesisHash(),
            'status' => 'pending',
            'attempts' => 0,
            'next_attempt_at' => $queue ? $this->db->now() : null,
        ];
        $this->anchors->insert($anchor);
        $this->merkle->setAnchor((string) $batch['id'], $anchor['id']);

        return $anchor;
    }
}
