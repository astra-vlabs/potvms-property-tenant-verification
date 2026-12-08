<?php

declare(strict_types=1);

namespace App\Services\Chain;

use App\Core\Keccak;

/**
 * Merkle tree of an audit batch (CHAIN-ARCHITECTURE.md §8), compatible with OpenZeppelin MerkleProof
 * (AuditAnchor.verifyEntry). public/assets/js/chain/merkle.js builds the identical tree in the browser;
 * both are held to tests/fixtures/merkle/*.json.
 *
 *   - leaf   = keccak256(RCS-1 bytes of the audit_entry) = RecordCanonicaliser::hashRecord($record);
 *   - parent = keccak256(min(a, b) ‖ max(a, b)) over the raw 32-byte values (sorted pair);
 *   - an odd node at the end of a level is promoted unchanged; a one-leaf tree's root is the leaf;
 *   - leaves keep the order given (batch order, audit_merkle_leaves.seq), and are not sorted.
 *
 *   $tree  = MerkleTree::fromLeaves($leaves);        // list of '0x…' bytes32 hex (any case)
 *   $tree->root();                                   // '0x…' (lowercase)
 *   $tree->proof($i);                                // sibling hashes leaf → root (audit_merkle_leaves.proof_json)
 *   $tree->steps($i);                                // per-level replay for the Merkle visualiser
 *   MerkleTree::leafOf($auditRecord);                // the leaf of an audit_entry record
 *   MerkleTree::verifyRecord($auditRecord, $proof, $root);   // what a verifier should call
 *   MerkleTree::verify($leaf, $proof, $root);        // OpenZeppelin MerkleProof.verify semantics
 *
 * steps($i) returns one entry per level below the root:
 *   ['level' => int, 'index' => int, 'node' => hash, 'sibling' => hash|null, 'sibling_index' => int|null,
 *    'position' => 'left'|'right'|null (where node sits in the pair; null when promoted), 'parent' => hash]
 * The non-null siblings, in order, are exactly proof($i).
 *
 * What a proof does and does not show (as on chain, AuditAnchor.verifyEntry):
 *   - verify() takes a leaf hash, and an inner node with its shorter proof also passes. So a verifier
 *     derives the leaf from the entry itself (verifyRecord / leafOf) and never accepts a leaf value from
 *     the party being checked;
 *   - a proof shows membership, not position: pairs are sorted, so swapping siblings keeps the root, and
 *     the order within a batch is not committed (each entry's created_at is);
 *   - a proof says nothing about the rest of the batch: deleting a row leaves every other proof valid.
 * So an integrity check of a batch recomputes fromLeaves(every leaf of its seq range, in order)->root()
 * and compares both the anchored root and the anchored count. That is also far cheaper than checking
 * every proof (about log2(n) times fewer hashes).
 */
final class MerkleTree
{
    /**
     * @param list<list<string>> $levels levels[0] = leaves, last level = [root]
     */
    private function __construct(private readonly array $levels)
    {
    }

    /**
     * @param array<mixed> $leaves 0x-prefixed 32-byte hex values, in batch order
     */
    public static function fromLeaves(array $leaves): self
    {
        if ($leaves === []) {
            throw new ChainEncodingException('empty', 'A Merkle tree needs at least one leaf.');
        }
        $level = array_map([self::class, 'normalise'], array_values($leaves));
        $levels = [$level];
        while (count($level) > 1) {
            $next = [];
            for ($i = 0, $n = count($level); $i < $n; $i += 2) {
                $next[] = $i + 1 < $n ? self::pair($level[$i], $level[$i + 1]) : $level[$i];
            }
            $levels[] = $level = $next;
        }

        return new self($levels);
    }

    public function root(): string
    {
        return $this->levels[count($this->levels) - 1][0];
    }

    public function leafCount(): int
    {
        return count($this->levels[0]);
    }

    /**
     * @return list<string>
     */
    public function leaves(): array
    {
        return $this->levels[0];
    }

    /**
     * Every level from the leaves up to [root].
     *
     * @return list<list<string>>
     */
    public function levels(): array
    {
        return $this->levels;
    }

    /**
     * Sibling hashes from leaf $index up to the root (a promoted level contributes nothing).
     *
     * @return list<string>
     */
    public function proof(int $index): array
    {
        $proof = [];
        foreach ($this->steps($index) as $step) {
            if ($step['sibling'] !== null) {
                $proof[] = $step['sibling'];
            }
        }

        return $proof;
    }

    /**
     * The recomputation of leaf $index, level by level (see the class comment).
     *
     * @return list<array{level: int, index: int, node: string, sibling: string|null, sibling_index: int|null,
     *     position: string|null, parent: string}>
     */
    public function steps(int $index): array
    {
        if ($index < 0 || $index >= $this->leafCount()) {
            throw new ChainEncodingException('index', 'Leaf index outside the tree.');
        }
        $steps = [];
        for ($level = 0, $top = count($this->levels) - 1; $level < $top; $level++) {
            $nodes = $this->levels[$level];
            $siblingIndex = $index ^ 1;
            $hasSibling = $siblingIndex < count($nodes);
            $steps[] = [
                'level' => $level,
                'index' => $index,
                'node' => $nodes[$index],
                'sibling' => $hasSibling ? $nodes[$siblingIndex] : null,
                'sibling_index' => $hasSibling ? $siblingIndex : null,
                'position' => $hasSibling ? ($index % 2 === 0 ? 'left' : 'right') : null,
                'parent' => $this->levels[$level + 1][$index >> 1],
            ];
            $index >>= 1;
        }

        return $steps;
    }

    /**
     * keccak256 of the sorted pair, as OpenZeppelin Hashes.commutativeKeccak256.
     */
    public static function hashPair(string $a, string $b): string
    {
        return self::pair(self::normalise($a), self::normalise($b));
    }

    /**
     * The root implied by a leaf and its proof (OpenZeppelin MerkleProof.processProof).
     *
     * @param array<mixed> $proof
     */
    public static function processProof(string $leaf, array $proof): string
    {
        $computed = self::normalise($leaf);
        foreach ($proof as $sibling) {
            $computed = self::pair($computed, self::normalise($sibling));
        }

        return $computed;
    }

    /**
     * True when $proof links $leaf to $root (OpenZeppelin MerkleProof.verify). $leaf must be derived by
     * the caller (leafOf), see the class comment; prefer verifyRecord().
     *
     * @param array<mixed> $proof
     */
    public static function verify(string $leaf, array $proof, string $root): bool
    {
        return hash_equals(self::normalise($root), self::processProof($leaf, $proof));
    }

    /**
     * The leaf of an audit entry: keccak256 of its RCS-1 bytes (§8). Only audit_entry records are leaves.
     *
     * @param array<array-key, mixed> $auditRecord a complete audit_entry record (RecordCanonicaliser::forAuditEntry)
     */
    public static function leafOf(array $auditRecord): string
    {
        if (($auditRecord['t'] ?? null) !== RecordCanonicaliser::TYPE_AUDIT_ENTRY) {
            throw new ChainEncodingException('schema_type', 'Only audit_entry records are Merkle leaves.');
        }

        return RecordCanonicaliser::hashRecord($auditRecord);
    }

    /**
     * True when the audit entry, hashed here, is proven by $proof to belong to the batch with $root.
     *
     * @param array<array-key, mixed> $auditRecord
     * @param array<mixed> $proof
     */
    public static function verifyRecord(array $auditRecord, array $proof, string $root): bool
    {
        return self::verify(self::leafOf($auditRecord), $proof, $root);
    }

    /**
     * @param string $a normalised 0x hex
     * @param string $b normalised 0x hex
     */
    private static function pair(string $a, string $b): string
    {
        // Same-length lowercase hex compares like the underlying bytes.
        [$low, $high] = strcmp($a, $b) <= 0 ? [$a, $b] : [$b, $a];

        return '0x' . Keccak::hash((string) hex2bin(substr($low, 2) . substr($high, 2)));
    }

    private static function normalise(mixed $hash): string
    {
        if (!is_string($hash) || preg_match('/^0x[0-9a-fA-F]{64}$/D', $hash) !== 1) {
            throw new ChainEncodingException('hex', 'Merkle nodes must be 0x-prefixed 32-byte hex.');
        }

        return strtolower($hash);
    }
}
