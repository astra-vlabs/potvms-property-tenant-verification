// The chain scripts must work as plain <script> tags (CSP script-src 'self', no bundler): loaded into a
// fresh realm with only a `window`, in page order, they must define window.keccak256 (js-sha3),
// window.POTVMSChain.canonical and window.POTVMSChain.merkle, find keccak on their own, and agree with
// the fixtures. There is no module, require, process or TextEncoder in this realm.

import test from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { fixture, jsDir, keccak } from './helpers.mjs';

function browserRealm(scripts) {
    const context = vm.createContext({});
    vm.runInContext('var window = this; var self = this;', context);
    for (const script of scripts) {
        vm.runInContext(readFileSync(join(jsDir, script), 'utf8'), context, { filename: script });
    }
    return context;
}

const PAGE = ['vendor/sha3.min.js', 'chain/canonical.js', 'chain/merkle.js'];

test('script tags define the globals, with no Node or TextEncoder in the page', () => {
    const window = browserRealm(PAGE);
    assert.equal(vm.runInContext('typeof module + typeof require + typeof process + typeof TextEncoder', window), 'undefinedundefinedundefinedundefined');
    assert.equal(typeof window.keccak256, 'function');
    assert.equal(typeof window.POTVMSChain.canonical.canonicalise, 'function');
    assert.equal(typeof window.POTVMSChain.merkle.MerkleTree.fromLeaves, 'function');
});

test('in the page, hashes use window.keccak256 without injection and match the fixtures', () => {
    const window = browserRealm(PAGE);
    const { canonical, merkle } = window.POTVMSChain;
    const record = fixture('canonical/records.json').cases[0];
    // Parse inside the page realm, as the browser would.
    const pageRecord = vm.runInContext(`(${JSON.stringify(record.record)})`, window);
    assert.equal(canonical.hashRecord(pageRecord), record.keccak256);
    assert.equal(canonical.canonicaliseRecord(pageRecord), record.canonical);

    const keyCase = fixture('canonical/keys.json').cases.find((c) => c.fn === 'certificateKey');
    assert.equal(canonical.certificateKey(keyCase.args[0]), keyCase.expected);

    const tree = fixture('merkle/tree-33.json');
    assert.equal(merkle.MerkleTree.fromLeaves(tree.leaves).root(), tree.root);
    assert.equal(merkle.verify(tree.leaves[32], tree.proofs[32], tree.root), true);
});

test('without js-sha3 on the page, hashing fails with reason keccak (and an injected function still works)', () => {
    const window = browserRealm(['chain/canonical.js']);
    const { canonical } = window.POTVMSChain;
    assert.throws(() => canonical.hash({ a: 1 }), { reason: 'keccak' });
    assert.equal(canonical.canonicalise({ a: 1 }), '{"a":1}', 'serialisation needs no keccak');
    assert.equal(canonical.hash({ a: 1 }, keccak), '0x' + keccak('{"a":1}'));
});

test('merkle.js refuses to load before canonical.js', () => {
    assert.throws(() => browserRealm(['vendor/sha3.min.js', 'chain/merkle.js']), /canonical\.js/);
});
