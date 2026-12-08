// The provenance timeline's script (public/assets/js/chain/provenance.js; chain.css §5a) as the browser loads it:
// a plain script in a realm with only a `window` (no module, no bundler, no document). It must define its API and
// bind nothing without a document, and decide which nodes of a new rendering settled (pending → on chain), which
// are new and which stay put, so only what changed moves on the page.

import test from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { jsDir } from './helpers.mjs';

function load() {
    const context = vm.createContext({});
    vm.runInContext('var window = this; var self = this;', context);
    vm.runInContext(readFileSync(join(jsDir, 'chain', 'provenance.js'), 'utf8'), context, { filename: 'chain/provenance.js' });
    return context;
}

test('loads as a plain script: defines window.POTVMSProvenance and binds nothing without a document', () => {
    const context = load();
    assert.equal(vm.runInContext('typeof module + typeof require + typeof document', context), 'undefinedundefinedundefined');
    for (const fn of ['bindCopy', 'swap', 'classify']) {
        assert.equal(typeof context.POTVMSProvenance[fn], 'function', fn);
    }
});

test('a second copy on the page keeps the first one', () => {
    const context = load();
    const first = context.POTVMSProvenance;
    vm.runInContext(readFileSync(join(jsDir, 'chain', 'provenance.js'), 'utf8'), context);
    assert.equal(context.POTVMSProvenance, first);
});

test('classify(): a pending step that reached the chain settles; new steps rise; the rest stay put', () => {
    const { classify } = load().POTVMSProvenance;
    assert.equal(classify('pending', 'confirmed'), 'settled');
    assert.equal(classify('pending', 'imported'), 'settled');
    assert.equal(classify('pending', 'verified'), 'settled');
    assert.equal(classify(null, 'confirmed'), 'new');
    assert.equal(classify('confirmed', 'confirmed'), 'kept');
    assert.equal(classify('pending', 'pending'), 'kept');
    assert.equal(classify('pending', 'failed'), 'kept', 'a failure is not a settlement');
});
