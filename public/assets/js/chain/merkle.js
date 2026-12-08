/*
 * Audit-batch Merkle trees (docs/CHAIN-ARCHITECTURE.md §8), compatible with OpenZeppelin MerkleProof
 * (AuditAnchor.verifyEntry). Twin of App\Services\Chain\MerkleTree; both are held to
 * tests/fixtures/merkle/*.json. Used by the Merkle visualiser, the bridge and the tests.
 *
 *   - leaf   = keccak256(RCS-1 bytes of the audit_entry) = merkle.leafOf(record) = canonical.hashRecord(record)
 *   - parent = keccak256(min(a, b) ‖ max(a, b)) over the raw 32-byte values (sorted pair)
 *   - an odd node at the end of a level is promoted unchanged; a one-leaf tree's root is the leaf
 *   - leaves keep the order given (batch order, audit_merkle_leaves.seq); they are not sorted
 *
 * Needs canonical.js (and, for keccak, the vendored js-sha3):
 *   Browser: <script src="/assets/js/vendor/sha3.min.js"></script>
 *            <script src="/assets/js/chain/canonical.js"></script>
 *            <script src="/assets/js/chain/merkle.js"></script>        (window.POTVMSChain.merkle)
 *   Node:    const merkle = require('…/public/assets/js/chain/merkle.js');
 *
 *   var tree = merkle.MerkleTree.fromLeaves(leaves [, keccak]);   // '0x…' bytes32 hex, any case
 *   tree.root();  tree.leaves();  tree.levels();  tree.leafCount();
 *   tree.proof(i);    // sibling hashes leaf → root (what audit_merkle_leaves.proof_json stores)
 *   tree.steps(i);    // [{level, index, node, sibling|null, sibling_index|null, position 'left'|'right'|null, parent}]
 *   merkle.leafOf(auditRecord [, keccak]);            // the leaf of an audit_entry record
 *   merkle.verifyRecord(auditRecord, proof, root [, keccak]);   // what a verifier should call
 *   merkle.verify(leaf, proof, root [, keccak]);      // OpenZeppelin MerkleProof.verify semantics
 *   merkle.processProof(leaf, proof [, keccak]);      // the implied root
 *   merkle.hashPair(a, b [, keccak]);
 *   merkle.replay(leaf, proof [, keccak]);            // [{node, sibling, parent}] to animate a proof without the tree
 *
 * keccak is optional (see canonical.js). Hashes come back as 0x-prefixed lowercase hex. Errors are
 * canonical.ChainEncodingError with reason hex, empty, index or schema_type (leafOf of a non-audit record).
 *
 * What a proof does and does not show (as on chain, AuditAnchor.verifyEntry): verify() takes a leaf hash,
 * and an inner node with its shorter proof also passes, so a verifier derives the leaf from the entry
 * itself (verifyRecord / leafOf) and never accepts a leaf value from the party being checked. A proof shows
 * membership, not position (sorted pairs: swapping siblings keeps the root) and nothing about the rest of
 * the batch (deleting a row leaves the other proofs valid). A batch check recomputes
 * fromLeaves(all leaves of its seq range, in order).root() and compares the anchored root and count.
 */
(function (root, factory) {
    'use strict';
    if (typeof module === 'object' && module.exports) {
        module.exports = factory(require('./canonical.js'));
    } else {
        root.POTVMSChain = root.POTVMSChain || {};
        if (!root.POTVMSChain.canonical) {
            throw new Error('merkle.js needs /assets/js/chain/canonical.js loaded first.');
        }
        root.POTVMSChain.merkle = factory(root.POTVMSChain.canonical);
    }
}(typeof globalThis !== 'undefined' ? globalThis : this, function (canonical) {
    'use strict';

    var fail = function (reason, message) {
        throw new canonical.ChainEncodingError(reason, message);
    };

    function normalise(hash) {
        if (typeof hash !== 'string' || !/^0x[0-9a-fA-F]{64}$/.test(hash)) {
            fail('hex', 'Merkle nodes must be 0x-prefixed 32-byte hex.');
        }
        return hash.toLowerCase();
    }

    /** a and b are normalised; same-length lowercase hex compares like the bytes. */
    function pair(a, b, keccak) {
        var low = a <= b ? a : b;
        var high = a <= b ? b : a;
        var bytes = new Uint8Array(64);
        bytes.set(canonical.hexToBytes(low), 0);
        bytes.set(canonical.hexToBytes(high), 32);
        return canonical.keccakBytes(bytes, keccak);
    }

    function hashPair(a, b, keccak) {
        return pair(normalise(a), normalise(b), keccak);
    }

    function processProof(leaf, proof, keccak) {
        var computed = normalise(leaf);
        for (var i = 0; i < proof.length; i++) {
            computed = pair(computed, normalise(proof[i]), keccak);
        }
        return computed;
    }

    function verify(leaf, proof, root, keccak) {
        return processProof(leaf, proof, keccak) === normalise(root);
    }

    /** The recomputation of a proof on its own, step by step, for animating it without the whole tree. */
    function replay(leaf, proof, keccak) {
        var node = normalise(leaf);
        return proof.map(function (sibling) {
            var step = { node: node, sibling: normalise(sibling), parent: pair(node, normalise(sibling), keccak) };
            node = step.parent;
            return step;
        });
    }

    function MerkleTree(levels) {
        this._levels = levels;
    }

    MerkleTree.fromLeaves = function (leaves, keccak) {
        if (!Array.isArray(leaves) || leaves.length === 0) {
            fail('empty', 'A Merkle tree needs at least one leaf.');
        }
        var level = leaves.map(normalise);
        var levels = [level];
        while (level.length > 1) {
            var next = [];
            for (var i = 0; i < level.length; i += 2) {
                next.push(i + 1 < level.length ? pair(level[i], level[i + 1], keccak) : level[i]);
            }
            levels.push(next);
            level = next;
        }
        return new MerkleTree(levels);
    };

    MerkleTree.prototype.root = function () {
        return this._levels[this._levels.length - 1][0];
    };

    MerkleTree.prototype.leafCount = function () {
        return this._levels[0].length;
    };

    MerkleTree.prototype.leaves = function () {
        return this._levels[0].slice();
    };

    MerkleTree.prototype.levels = function () {
        return this._levels.map(function (level) {
            return level.slice();
        });
    };

    MerkleTree.prototype.steps = function (index) {
        if (typeof index !== 'number' || !Number.isInteger(index) || index < 0 || index >= this.leafCount()) {
            fail('index', 'Leaf index outside the tree.');
        }
        var steps = [];
        for (var level = 0; level < this._levels.length - 1; level++) {
            var nodes = this._levels[level];
            var siblingIndex = index ^ 1;
            var hasSibling = siblingIndex < nodes.length;
            steps.push({
                level: level,
                index: index,
                node: nodes[index],
                sibling: hasSibling ? nodes[siblingIndex] : null,
                sibling_index: hasSibling ? siblingIndex : null,
                position: hasSibling ? (index % 2 === 0 ? 'left' : 'right') : null,
                parent: this._levels[level + 1][index >> 1]
            });
            index >>= 1;
        }
        return steps;
    };

    MerkleTree.prototype.proof = function (index) {
        return this.steps(index).filter(function (step) {
            return step.sibling !== null;
        }).map(function (step) {
            return step.sibling;
        });
    };

    /** keccak256 of the RCS-1 bytes of an audit_entry record (§8); only audit entries are leaves. */
    function leafOf(auditRecord, keccak) {
        if (auditRecord === null || typeof auditRecord !== 'object' || auditRecord.t !== 'audit_entry') {
            fail('schema_type', 'Only audit_entry records are Merkle leaves.');
        }
        return canonical.hashRecord(auditRecord, keccak);
    }

    /** True when the audit entry, hashed here, is proven by proof to belong to the batch with root. */
    function verifyRecord(auditRecord, proof, root, keccak) {
        return verify(leafOf(auditRecord, keccak), proof, root, keccak);
    }

    MerkleTree.hashPair = hashPair;
    MerkleTree.processProof = processProof;
    MerkleTree.verify = verify;
    MerkleTree.leafOf = leafOf;
    MerkleTree.verifyRecord = verifyRecord;

    return {
        MerkleTree: MerkleTree,
        fromLeaves: MerkleTree.fromLeaves,
        hashPair: hashPair,
        processProof: processProof,
        verify: verify,
        replay: replay,
        leafOf: leafOf,
        verifyRecord: verifyRecord
    };
}));
