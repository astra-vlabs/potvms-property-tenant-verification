// The Merkle visualiser's recomputation (public/assets/js/chain/merkle-viz.js; docs/CHAIN-INTEGRITY.md §7, TC33),
// held to the same fixtures as merkle.js and App\Services\Chain\MerkleTree (tests/fixtures/merkle): the step
// function the page animates must reproduce each fixture tree's root from the entry itself, level by level, and a
// one-character change to the entry must make the same proof fail.

import test from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { join } from 'node:path';
import { assertReason, canonical, fixture, fixtureFiles, jsDir, keccak, merkle } from './helpers.mjs';

const require = createRequire(import.meta.url);
const viz = require(join(jsDir, 'chain', 'merkle-viz.js'));

const treeFiles = fixtureFiles('merkle', /^tree-.*\.json$/);

test('the visualiser loads under Node without a DOM and exposes its pure core', () => {
    assert.equal(typeof viz.pathShape, 'function');
    assert.equal(typeof viz.recompute, 'function');
    assert.equal(typeof viz.recomputeLeaf, 'function');
    assert.equal(typeof viz.tamper, 'function');
    assert.equal(viz.bindAll, undefined, 'the page binding exists only in a browser');
});

for (const file of treeFiles) {
    const c = fixture('merkle/' + file);

    test(`${file}: the path's shape is the tree's, for every leaf`, () => {
        const tree = merkle.fromLeaves(c.leaves, keccak);
        c.leaves.forEach((leaf, i) => {
            const shape = viz.pathShape(i, c.leaves.length);
            const steps = tree.steps(i);
            assert.equal(shape.length, steps.length, `levels of leaf ${i}`);
            shape.forEach((s, level) => {
                assert.deepEqual(
                    [s.level, s.index, s.sibling_index, s.position],
                    [steps[level].level, steps[level].index, steps[level].sibling_index, steps[level].position],
                    `leaf ${i}, level ${level}`,
                );
            });
        });
    });

    test(`${file}: the step function reproduces the root from each leaf and its stored proof`, () => {
        const tree = merkle.fromLeaves(c.leaves, keccak);
        c.leaves.forEach((leaf, i) => {
            const out = viz.recomputeLeaf(leaf, c.proofs[i], i, c.leaves.length, keccak);
            assert.equal(out.root, c.root, `root from leaf ${i}`);
            assert.equal(out.leaf, leaf.toLowerCase());
            assert.deepEqual(out.steps, tree.steps(i), `every step of leaf ${i}, promotions included`);
        });
    });
}

const auditTrees = treeFiles.filter((f) => fixture('merkle/' + f).entries !== undefined);

test('the audit tree fixtures are present (5 entries, and stored bytes that are not UTF-8)', () => {
    assert.ok(auditTrees.includes('tree-05-audit.json'));
    assert.ok(auditTrees.includes('tree-06-audit-stored-bytes.json'));
});

for (const file of auditTrees) {
    const c = fixture('merkle/' + file);

    test(`${file}: recomputed from each ENTRY (not from a leaf value), the path reaches the anchored root`, () => {
        c.entries.forEach((entry, i) => {
            const out = viz.recompute(entry, c.proofs[i], i, c.leaves.length, keccak);
            assert.equal(out.leaf, c.leaves[i], `leaf ${i} is keccak256 of the entry's RCS-1 bytes`);
            assert.equal(out.leaf, canonical.hashRecord(entry, keccak));
            assert.equal(out.root, c.root, `root from entry ${i}`);
            const last = out.steps.length ? out.steps[out.steps.length - 1].parent : out.leaf;
            assert.equal(last, c.root, 'the last step arrives at the root');
        });
    });

    test(`${file}: "tamper this leaf" changes one character and the same proof then fails`, () => {
        c.entries.forEach((entry, i) => {
            const t = viz.tamper(entry);
            assert.notEqual(t.record, entry, 'a copy: the entry shown is untouched');
            assert.deepEqual(entry, c.entries[i]);
            const changed = Object.keys(entry).filter((k) => JSON.stringify(entry[k]) !== JSON.stringify(t.record[k]));
            assert.deepEqual(changed, [t.field], 'exactly one field');
            const before = String(entry[t.field]);
            const after = String(t.record[t.field]);
            assert.equal(before.length, after.length);
            const diffs = [...before].filter((ch, k) => ch !== after[k]).length;
            assert.equal(diffs, 1, 'exactly one character');
            assert.equal(t.before, before);
            assert.equal(t.after, after);
            assert.notEqual(before.charAt(t.at), after.charAt(t.at));

            const out = viz.recompute(t.record, c.proofs[i], i, c.leaves.length, keccak);
            assert.notEqual(out.leaf, c.leaves[i]);
            assert.notEqual(out.root, c.root, 'the proof fails');
            assert.equal(merkle.verifyRecord(t.record, c.proofs[i], c.root, keccak), false);
        });
    });
}

test('tamper() flips the last digit of created_at\'s seconds, wrapping 9 to 0', () => {
    const entry = { ...fixture('merkle/tree-05-audit.json').entries[0], created_at: '2026-09-26 10:00:09.000001' };
    const t = viz.tamper(entry);
    assert.equal(t.field, 'created_at');
    assert.equal(t.at, 18);
    assert.equal(t.after, '2026-09-26 10:00:00.000001');
});

test('the path is refused outside the batch, and a proof of the wrong length is refused', () => {
    assertReason(() => viz.pathShape(4, 4), 'index');
    assertReason(() => viz.pathShape(-1, 4), 'index');
    assertReason(() => viz.pathShape(0, 0), 'index');
    const c = fixture('merkle/tree-05-audit.json');
    assertReason(() => viz.recomputeLeaf(c.leaves[0], c.proofs[0].slice(1), 0, c.leaves.length, keccak), 'index');
    assertReason(() => viz.recomputeLeaf(c.leaves[0], c.proofs[0].concat([c.leaves[1]]), 0, c.leaves.length, keccak), 'index');
});

test('a one-leaf batch: the leaf is the root, with no steps', () => {
    const c = fixture('merkle/tree-01.json');
    assert.equal(c.leaves.length, 1);
    const out = viz.recomputeLeaf(c.leaves[0], [], 0, 1, keccak);
    assert.deepEqual(out.steps, []);
    assert.equal(out.root, c.root);
});

test('as a plain <script> after sha3, canonical.js and merkle.js, it recomputes with window.keccak256 alone', async () => {
    const vm = await import('node:vm');
    const { readFileSync } = await import('node:fs');
    const context = vm.createContext({});
    vm.runInContext('var window = this; var self = this;', context);
    for (const script of ['vendor/sha3.min.js', 'chain/canonical.js', 'chain/merkle.js', 'chain/merkle-viz.js']) {
        vm.runInContext(readFileSync(join(jsDir, script), 'utf8'), context, { filename: script });
    }
    assert.equal(vm.runInContext('typeof module + typeof require + typeof process', context), 'undefinedundefinedundefined');
    const pageViz = context.POTVMSChain.merkleViz;
    assert.equal(typeof pageViz.recompute, 'function');
    const c = fixture('merkle/tree-05-audit.json');
    // Parsed inside the page realm, as the page parses data-mv-entry.
    const entry = vm.runInContext(`JSON.parse(${JSON.stringify(JSON.stringify(c.entries[3]))})`, context);
    const out = pageViz.recompute(entry, c.proofs[3], 3, c.leaves.length);
    assert.equal(out.root, c.root);
    assert.equal(out.leaf, c.leaves[3]);
});
