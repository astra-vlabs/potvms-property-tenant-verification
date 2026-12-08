<?php

declare(strict_types=1);

namespace App\Services\Chain;

use App\Core\AuthUser;
use App\Core\Database;
use App\Core\HttpException;
use App\Repositories\ChainRecordRepository;
use App\Repositories\IntegrityRepository;
use App\Services\Audit;
use App\Services\Guards\ChainIntegrityGuard;

/**
 * The Merkle proof of one audit entry (docs/CHAIN-ARCHITECTURE.md §8, §12; TC33), for the Merkle visualiser:
 * the leaf, the path of sibling hashes, each step of the recomputation, the batch root, the transaction and block
 * that anchored the root, and the chain's own answer (AuditAnchor.verifyEntry, a free eth_call).
 *
 * The leaf is ALWAYS recomputed from the audit row as stored now (RCS-1 audit_entry, keccak256), never taken from
 * audit_merkle_leaves: a proof checked against a stored leaf would prove nothing about the entry. So:
 *   - an unaltered entry: recomputed leaf = stored leaf, the stored path leads to the batch root, and the chain
 *     (which holds that root) answers true;
 *   - an entry edited after batching (someone with raw database access who bypassed the append-only triggers):
 *     its recomputed leaf differs, the path leads elsewhere, and verifyEntry answers false (TC33);
 *   - a tampered path (proof_json) also fails, locally and on chain.
 * A proof shows membership only, not position or count: IntegrityChecker recomputes whole batches for that.
 *
 * forAuditEntry() is guarded (ChainIntegrityGuard proof.view: the platform admin, or an oversight auditor, who may
 * read the audit log anyway) and audited (chain.proof.view). prove() and verifyOnChain() are the pure halves.
 * No audit content is returned: hashes, indexes, block numbers and transaction hashes only.
 */
final class ProofService
{
    public function __construct(
        private readonly Database $db,
        private readonly ChainIntegrityGuard $guard,
        private readonly IntegrityRepository $repo,
        private readonly ChainRecordRepository $records,
        private readonly ChainRecordBuilder $builder,
        private readonly ChainMode $mode,
        private readonly ChainClients $clients,
        private readonly Audit $audit,
    ) {
    }

    /**
     * @return array<string, mixed> see prove(), plus 'on_chain'
     */
    public function forAuditEntry(AuthUser $viewer, string $auditLogId): array
    {
        $this->guard->authorize($viewer, 'proof.view', []);
        $proof = $this->db->transaction(function () use ($auditLogId): array {
            $row = $this->records->auditLog($auditLogId) ?? throw HttpException::notFound('Audit entry not found.');

            return $this->prove($row, $this->repo->leafOf($auditLogId));
        });
        $proof['on_chain'] = $this->verifyOnChain($proof);
        $this->db->transaction(function () use ($auditLogId, $proof): void {
            $this->audit->record('chain.proof.view', 'audit_log', $auditLogId, context: [
                'batched' => $proof['batched'],
                'batch_id' => $proof['batch']['id'] ?? null,
                'verified' => $proof['verified'],
                'on_chain' => $proof['on_chain']['verified'],
            ]);
        });

        return $proof;
    }

    /**
     * The proof of an audit row against its stored leaf, path and batch. No database and no chain access.
     *
     * @param array<string, mixed> $auditRow every audit_logs column as stored
     * @param array<string, mixed>|null $leafRow IntegrityRepository::leafOf (null: not collected into a batch yet)
     * @return array<string, mixed>
     */
    public function prove(array $auditRow, ?array $leafRow): array
    {
        $proof = [
            'audit_log_id' => (string) ($auditRow['id'] ?? ''),
            'batched' => false,
            'leaf' => null,
            'stored_leaf' => null,
            'leaf_matches' => false,
            'seq' => null,
            'leaf_index' => null,
            'proof' => [],
            'steps' => [],
            'computed_root' => null,
            'root' => null,
            'root_matches' => false,
            'verified' => false,
            'problems' => [],
            'batch' => null,
            'anchor' => null,
        ];
        try {
            $proof['leaf'] = MerkleTree::leafOf($this->builder->auditEntry($auditRow));
        } catch (ChainEncodingException $e) {
            $proof['problems'][] = 'unencodable:' . $e->reason;
        }
        if ($leafRow === null || $leafRow['batch_id'] === null) {
            $proof['problems'][] = 'not_batched';

            return $proof;
        }
        $proof['batched'] = true;
        $proof['seq'] = (int) $leafRow['seq'];
        $proof['leaf_index'] = (int) $leafRow['leaf_index'];
        $proof['stored_leaf'] = strtolower((string) $leafRow['leaf_hash']);
        $proof['root'] = strtolower((string) $leafRow['merkle_root']);
        $proof['batch'] = [
            'id' => (string) $leafRow['batch_id'],
            'root' => $proof['root'],
            'from_seq' => (int) $leafRow['from_seq'],
            'to_seq' => (int) $leafRow['to_seq'],
            'leaf_count' => (int) $leafRow['leaf_count'],
            'status' => (string) $leafRow['batch_status'],
            'built_at' => $leafRow['built_at'],
            'anchored_at' => $leafRow['anchored_at'],
        ];
        $proof['anchor'] = $leafRow['anchor_id'] === null ? null : [
            'id' => (string) $leafRow['anchor_id'],
            'status' => (string) $leafRow['anchor_status'],
            'tx_hash' => $leafRow['tx_hash'] === null ? null : strtolower((string) $leafRow['tx_hash']),
            'block_number' => $leafRow['block_number'] === null ? null : (int) $leafRow['block_number'],
            'block_timestamp' => $leafRow['block_timestamp'] === null ? null : (int) $leafRow['block_timestamp'],
            'chain_id' => $leafRow['chain_id'] === null ? null : (int) $leafRow['chain_id'],
            'genesis_hash' => $leafRow['genesis_hash'] === null ? null : strtolower((string) $leafRow['genesis_hash']),
            'confirmed_at' => $leafRow['confirmed_at'],
        ];
        $path = json_decode((string) $leafRow['proof_json'], true);
        if (!is_array($path) || !array_is_list($path)) {
            $proof['problems'][] = 'proof_malformed';
            $path = [];
        }
        $proof['proof'] = array_map(static fn (mixed $h): string => is_string($h) ? strtolower($h) : '', $path);
        $proof['leaf_matches'] = $proof['leaf'] !== null && $proof['leaf'] === $proof['stored_leaf'];
        if (!$proof['leaf_matches'] && $proof['leaf'] !== null) {
            $proof['problems'][] = 'leaf_mismatch';
        }
        if ($proof['leaf'] === null) {
            return $proof;
        }
        try {
            $proof['steps'] = self::steps($proof['leaf'], $proof['proof'], $proof['leaf_index'], $proof['batch']['leaf_count']);
            $proof['computed_root'] = MerkleTree::processProof($proof['leaf'], $proof['proof']);
            $proof['root_matches'] = $proof['computed_root'] === $proof['root'];
            $proof['verified'] = MerkleTree::verify($proof['leaf'], $proof['proof'], $proof['root']);
        } catch (ChainEncodingException) {
            $proof['problems'][] = 'proof_malformed';
        }
        if (!$proof['verified'] && !in_array('proof_malformed', $proof['problems'], true)) {
            $proof['problems'][] = 'root_mismatch';
        }

        return $proof;
    }

    /**
     * The chain's own answer: AuditAnchor.verifyEntry(leaf, proof, root), a free view call (false for a root the
     * chain never anchored, or one it voided).
     *
     * @param array<string, mixed> $proof from prove()
     * @return array{checked: bool, verified: bool|null, reason: string|null, contract: string|null}
     */
    public function verifyOnChain(array $proof): array
    {
        $none = ['checked' => false, 'verified' => null, 'reason' => null, 'contract' => null];
        if (!$this->mode->enabled()) {
            return ['reason' => 'chain_disabled'] + $none;
        }
        if (!$proof['batched'] || $proof['leaf'] === null || $proof['root'] === null) {
            return ['reason' => 'not_batched'] + $none;
        }
        try {
            $deployment = $this->clients->deployment();
        } catch (ChainDeploymentException) {
            return ['reason' => 'deployment_missing'] + $none;
        }
        try {
            $answer = $this->clients->reader()->view($deployment, 'AuditAnchor', 'verifyEntry', [$proof['leaf'], $proof['proof'], $proof['root']]);
        } catch (ChainUnavailableException) {
            return ['reason' => 'chain_unreachable', 'contract' => $deployment->address('AuditAnchor')] + $none;
        } catch (ChainRpcException | AbiException) {
            return ['reason' => 'chain_read_error', 'contract' => $deployment->address('AuditAnchor')] + $none;
        }

        return ['checked' => true, 'verified' => (bool) $answer[0], 'reason' => null, 'contract' => $deployment->address('AuditAnchor')];
    }

    /**
     * The recomputation level by level, from the leaf's position in the batch (MerkleTree::steps without the
     * other leaves): the node, its sibling (null where an odd node is promoted), which side the node sits on and
     * the parent. The non-null siblings are the proof, in order.
     *
     * @param list<string> $proof
     * @return list<array{level: int, index: int, node: string, sibling: string|null, sibling_index: int|null,
     *     position: string|null, parent: string}>
     */
    public static function steps(string $leaf, array $proof, int $index, int $count): array
    {
        $steps = [];
        $node = strtolower($leaf);
        $next = 0;
        for ($level = 0, $n = max(1, $count); $n > 1; $level++) {
            $siblingIndex = $index ^ 1;
            if ($siblingIndex < $n) {
                $sibling = $proof[$next] ?? null;
                if (!is_string($sibling)) {
                    break;
                }
                $next++;
                $parent = MerkleTree::hashPair($node, $sibling);
                $steps[] = [
                    'level' => $level, 'index' => $index, 'node' => $node, 'sibling' => strtolower($sibling),
                    'sibling_index' => $siblingIndex, 'position' => $index % 2 === 0 ? 'left' : 'right', 'parent' => $parent,
                ];
            } else {
                $parent = $node;
                $steps[] = [
                    'level' => $level, 'index' => $index, 'node' => $node, 'sibling' => null,
                    'sibling_index' => null, 'position' => null, 'parent' => $parent,
                ];
            }
            $node = $parent;
            $index >>= 1;
            $n = intdiv($n + 1, 2);
        }

        return $steps;
    }
}
