// The block explorer's live layer (public/assets/js/chain/explorer.js; prompt "Embedded Block Explorer") as the
// browser loads it: a plain script in a realm with only a `window`. Its pure parts decide what the page does with
// each poll: the URL it asks, which blocks it adds and in what order (so the newest ends on top, never twice), what
// it announces to assistive technology, and how it says the time since the last answer.

import test from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { jsDir } from './helpers.mjs';

function load() {
    const context = vm.createContext({});
    vm.runInContext('var window = this; var self = this;', context);
    vm.runInContext(readFileSync(join(jsDir, 'chain', 'explorer.js'), 'utf8'), context, { filename: 'chain/explorer.js' });
    return { explorer: context.POTVMSExplorer, context };
}

test('loads as a plain script: defines window.POTVMSExplorer and binds nothing without a document', () => {
    const { explorer, context } = load();
    assert.equal(vm.runInContext('typeof module + typeof require + typeof document', context), 'undefinedundefinedundefined');
    for (const fn of ['bind', 'bindAll', 'pollUrl', 'newBlocks', 'announcement', 'relative']) {
        assert.equal(typeof explorer[fn], 'function', fn);
    }
    assert.doesNotThrow(() => explorer.bindAll(null));
    assert.equal(explorer.MAX_BLOCKS, 36);
});

test('pollUrl() asks for the blocks after the newest one shown, keeping the filter', () => {
    const { explorer } = load();
    assert.equal(explorer.pollUrl('/admin/chain/explorer/blocks', 272), '/admin/chain/explorer/blocks?after=272');
    assert.equal(explorer.pollUrl('/admin/chain/explorer/blocks?filter=events', 12), '/admin/chain/explorer/blocks?filter=events&after=12');
    assert.equal(explorer.pollUrl('/x/blocks?after=3&filter=events', 9), '/x/blocks?filter=events&after=9', 'an old cursor is replaced');
    assert.equal(explorer.pollUrl('/x/blocks?filter=all&after=3', 9), '/x/blocks?filter=all&after=9');
    assert.equal(explorer.pollUrl('/x/blocks', -4.7), '/x/blocks?after=0');
});

test('newBlocks() keeps new, unseen rows with markup, oldest first, so each lands on top in turn', () => {
    const { explorer } = load();
    const row = (n) => ({ number: n, html: `<li data-block="${n}"></li>`, summary: `Block ${n}` });
    const present = (n) => n === 272;
    const fresh = explorer.newBlocks([row(275), row(273), row(271), row(272), row(274), row(275), { number: 276 }, null, { number: 'x', html: '' }], 271, present);
    assert.deepEqual(Array.from(fresh, (b) => b.number), [273, 274, 275], 'newer than the cursor, not already shown, once each, with html');
    assert.deepEqual(Array.from(explorer.newBlocks(undefined, 0)), []);
    assert.deepEqual(Array.from(explorer.newBlocks([row(5)], 5)), [], 'the cursor itself is not new');
});

test('announcement() says what was mined, politely and in words', () => {
    const { explorer } = load();
    assert.equal(explorer.announcement([]), '');
    assert.equal(
        explorer.announcement([{ number: 273, summary: 'Tenant A (Tendai Moyo) confirmed tenancy TN-DEMO-0001' }]),
        'Block 273 mined: Tenant A (Tendai Moyo) confirmed tenancy TN-DEMO-0001.',
    );
    assert.equal(explorer.announcement([{ number: 273, summary: 'Empty block' }, { number: 274, summary: '' }]), '2 new blocks, the latest 274.');
});

test('relative() says how long ago the server last answered', () => {
    const { explorer } = load();
    assert.equal(explorer.relative(0), 'just now');
    assert.equal(explorer.relative(4.9), 'just now');
    assert.equal(explorer.relative(12), '12 s ago');
    assert.equal(explorer.relative(125), '2 min ago');
    assert.equal(explorer.relative(7300), '2 h ago');
    assert.equal(explorer.relative(-3), 'just now');
});
