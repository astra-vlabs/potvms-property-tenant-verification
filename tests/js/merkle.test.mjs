// Audit-batch Merkle trees in JS (public/assets/js/chain/merkle.js), held to the same fixtures as
// App\Services\Chain\MerkleTree (CHAIN-ARCHITECTURE.md §8; OpenZeppelin MerkleProof semantics).

import test from 'node:test';
import assert from 'node:assert/strict';
import { assertReason, canonical, fixture, fixtureFiles, keccak, merkle } from './helpers.mjs';

const treeFiles = fixtureFiles('merkle', /^tree-.*\.json$/);

for (const file of treeFiles) {
    const c = fixture('merkle/' + file);
    test(`${file}: root, levels and every proof`, () => {
        const tree = merkle.MerkleTree.fromLeaves(c.leaves, keccak);
        assert.equal(tree.leafCount(), c.leaves.length);
        assert.equal(tree.root(), c.root);
        assert.deepEqual(tree.levels(), c.levels);
        assert.deepEqual(tree.leaves(), c.leaves);
        c.leaves.forEach((leaf, i) => {
            assert.deepEqual(tree.proof(i), c.proofs[i], `proof ${i}`);
            assert.equal(merkle.verify(leaf, c.proofs[i], c.root, keccak), true, `verify ${i}`);
            assert.equal(merkle.processProof(leaf, c.proofs[i], keccak), c.root);
        });
    });

    test(`${file}: steps replay each proof for the visualiser`, () => {
        const tree = merkle.fromLeaves(c.leaves, keccak);
        c.leaves.forEach((leaf, i) => {
            const steps = tree.steps(i);
            assert.equal(steps.length, c.levels.length - 1);
            let node = leaf;
            const siblings = [];
            steps.forEach((step, level) => {
                assert.equal(step.level, level);
                assert.equal(step.node, node);
                assert.equal(c.levels[level][step.index], node);
                if (step.sibling === null) {
                    assert.equal(step.sibling_index, null);
                    assert.equal(step.position, null);
                    assert.equal(step.parent, node);
                } else {
                    assert.equal(c.levels[level][step.sibling_index], step.sibling);
                    assert.equal(step.position, step.index % 2 === 0 ? 'left' : 'right');
                    assert.equal(merkle.hashPair(node, step.sibling, keccak), step.parent);
                    siblings.push(step.sibling);
                }
                assert.equal(c.levels[level + 1][step.index >> 1], step.parent);
                node = step.parent;
            });
            assert.equal(node, c.root);
            assert.deepEqual(siblings, c.proofs[i]);
            const replay = merkle.replay(leaf, c.proofs[i], keccak);
            assert.equal(replay.length, c.proofs[i].length);
            assert.equal(replay.length === 0 ? leaf : replay[replay.length - 1].parent, c.root);
        });
    });
}

const auditTrees = treeFiles.filter((f) => fixture('merkle/' + f).entries !== undefined);

// tree-06 holds stored bytes that are not UTF-8 as {"bytes": hex} (review finding 1).
for (const file of auditTrees) {
    test(`${file}: audit leaves are keccak256 of the canonical audit_entry, and verifyRecord accepts each entry`, () => {
        const c = fixture('merkle/' + file);
        c.entries.forEach((entry, i) => {
            assert.equal(merkle.leafOf(entry, keccak), c.leaves[i]);
            assert.equal(canonical.hashRecord(entry, keccak), c.leaves[i]);
            assert.equal(merkle.verifyRecord(entry, c.proofs[i], c.root, keccak), true);
        });
    });
}

test('the audit tree fixtures include a batch with stored bytes', () => {
    assert.ok(auditTrees.includes('tree-06-audit-stored-bytes.json'));
});

const invalid = fixture('merkle/invalid.json');

for (const c of invalid.cases) {
    test(`proof check: ${c.name}`, () => {
        assert.equal(merkle.verify(c.leaf, c.proof, c.root, keccak), c.valid);
    });
}

for (const c of invalid.record_cases) {
    test(`record proof check: ${c.name}`, () => {
        assert.equal(merkle.verifyRecord(c.entry, c.proof, c.root, keccak), c.valid);
    });
}

test('only audit_entry records are leaves', () => {
    const property = fixture('canonical/records.json').cases.find((c) => c.type === 'property');
    assertReason(() => merkle.leafOf(property.record, keccak), 'schema_type');
    assertReason(() => merkle.verifyRecord(null, [], property.keccak256, keccak), 'schema_type');
});

// Review finding 8: what a proof does NOT show, so later stages rely on the right checks.
test('proofs show membership, not position or completeness', () => {
    const c = fixture('merkle/tree-07.json');
    const tree = merkle.fromLeaves(c.leaves, keccak);
    assert.equal(merkle.verify(tree.levels()[1][0], tree.proof(0).slice(1), tree.root(), keccak), true, 'an inner node passes verify');

    const swapped = [c.leaves[1], c.leaves[0], ...c.leaves.slice(2)];
    assert.equal(merkle.fromLeaves(swapped, keccak).root(), c.root, 'sibling order is not committed');

    const remaining = c.leaves.filter((_, i) => i !== 5);
    assert.equal(merkle.verify(c.leaves[0], c.proofs[0], c.root, keccak), true, 'other proofs stay valid after a deletion');
    const recomputed = merkle.fromLeaves(remaining, keccak);
    assert.notEqual(recomputed.root(), c.root, 'the recomputed batch root differs');
    assert.equal(recomputed.leafCount(), c.leaves.length - 1);
});

test('fixtures cover 1, 2, 3, 4, 5, 6, 7, 8 and 33 leaves', () => {
    const sizes = treeFiles.map((f) => fixture('merkle/' + f).leaves.length);
    for (const n of [1, 2, 3, 4, 5, 6, 7, 8, 33]) {
        assert.ok(sizes.includes(n), `${n}-leaf tree`);
    }
});

test('one leaf: the root is the leaf and the proof is empty', () => {
    const leaf = canonical.hashText('only', keccak);
    const tree = merkle.fromLeaves([leaf]);
    assert.equal(tree.root(), leaf);
    assert.deepEqual(tree.proof(0), []);
    assert.deepEqual(tree.steps(0), []);
    assert.equal(merkle.verify(leaf, [], leaf), true);
});

test('hashPair sorts its inputs; upper-case hex is accepted and normalised', () => {
    const a = canonical.hashText('a', keccak);
    const b = canonical.hashText('b', keccak);
    assert.equal(merkle.hashPair(a, b), merkle.hashPair(b, a));
    const c = fixture('merkle/tree-03.json');
    const upper = c.leaves.map((h) => '0x' + h.slice(2).toUpperCase());
    assert.equal(merkle.fromLeaves(upper).root(), c.root);
    assertReason(() => merkle.verify(c.leaves[1], c.proofs[1], c.root.toUpperCase()), 'hex');
});

test('errors: empty batch, malformed hashes, index outside the tree', () => {
    const good = canonical.hashText('x', keccak);
    assertReason(() => merkle.fromLeaves([]), 'empty');
    assertReason(() => merkle.fromLeaves(['0x1234']), 'hex');
    assertReason(() => merkle.fromLeaves([good.slice(2)]), 'hex');
    assertReason(() => merkle.fromLeaves([42]), 'hex');
    assertReason(() => merkle.verify(good, ['0xabc'], good), 'hex');
    const tree = merkle.fromLeaves([good, canonical.hashText('y', keccak)]);
    assertReason(() => tree.proof(2), 'index');
    assertReason(() => tree.steps(-1), 'index');
    assertReason(() => tree.steps(0.5), 'index');
});
