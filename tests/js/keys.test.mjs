// On-chain keys and conversions in JS (canonical.js), held to the same fixture as
// App\Services\Chain\ChainKeys (CHAIN-ARCHITECTURE.md §2 C1, C2, C4, C5; §4; §5.6).

import test from 'node:test';
import assert from 'node:assert/strict';
import { assertReason, canonical, fixture, keccak, untag } from './helpers.mjs';

const keys = fixture('canonical/keys.json');

for (const c of keys.cases) {
    const skip = c.only !== undefined && c.only !== 'js' ? `${c.only} only: ${c.why}` : false;
    test(`${c.fn}: ${c.name}`, { skip }, () => {
        assert.equal(typeof canonical[c.fn], 'function', `canonical.${c.fn} exists`);
        // Every hashing function takes an optional trailing keccak; the others ignore the extra argument.
        const args = untag(c.args);
        const call = () => canonical[c.fn](...args, keccak);
        if (c.error !== undefined) {
            assertReason(call, c.error);
            return;
        }
        assert.deepEqual(call(), c.expected);
        if (c.preimage !== undefined) {
            assert.equal(canonical.hashText(c.preimage, keccak), c.expected);
            assert.equal(canonical[c.fn](...args), c.expected, 'default keccak (vendored js-sha3) gives the same key');
        }
    });
}

test('fixture has the required key derivations: certificate key from a token, space key, stand hash', () => {
    const fns = new Set(keys.cases.filter((c) => c.preimage !== undefined).map((c) => c.fn));
    for (const fn of ['certificateKey', 'spaceKey', 'standHash', 'blindedStandHash']) {
        assert.ok(fns.has(fn), fn);
    }
});

test('dates round-trip and agree with Date.UTC at UTC+2', () => {
    for (const date of ['1970-01-02', '2000-02-29', '2026-01-01', '2026-09-26', '2100-03-01', '9999-12-31']) {
        const ts = canonical.dateToChain(date);
        const [y, m, d] = date.split('-').map(Number);
        assert.equal(ts, Date.UTC(y, m - 1, d) / 1000 - 7200);
        assert.equal(canonical.chainToDate(ts), date);
    }
    for (const dt of ['2026-09-26 00:00:00', '2026-09-26 01:59:59', '2038-01-19 05:14:08']) {
        assert.equal(canonical.chainToDatetime(canonical.datetimeToChain(dt)), dt);
    }
});

test('scope masks round-trip', () => {
    for (let mask = 0; mask <= 7; mask++) {
        assert.equal(canonical.scopeMask(canonical.scopeFromMask(mask)), mask);
    }
    assertReason(() => canonical.scopeFromMask(1.5), 'scope');
    assertReason(() => canonical.chainToDate(2 ** 60), 'range');
});

test('keys are bytes32 lowercase hex and depend on the type', () => {
    const id = '3f0c2d9e-8a41-4b7e-9d15-6c2f0e7a1b34';
    for (const key of [canonical.propertyKey(id), canonical.spaceKey(id, null), canonical.certificateKey('abc_DEF-123')]) {
        assert.match(key, /^0x[0-9a-f]{64}$/);
    }
    assert.notEqual(canonical.propertyKey(id), canonical.tenancyKey(id));
    assert.notEqual(canonical.certificateKey('AbC'), canonical.certificateKey('ABC'));
    // Review finding 6: ids are lowercase, as stored.
    assertReason(() => canonical.propertyKey(id.toUpperCase()), 'id');
    assertReason(() => canonical.tenancyKey(id.slice(0, -1) + 'B'), 'id');
});
