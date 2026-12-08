// Keccak-256 in JS is the vendored js-sha3 0.9.3 (public/assets/js/vendor/sha3.min.js, MIT). These
// tests pin it to the same fixtures the pure-PHP App\Core\Keccak must reproduce, so PHP and JS agree
// on every hash (CHAIN-ARCHITECTURE.md §3), and check the keccak injection of canonical.js.

import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { canonical, fixture, generateBytes, hexToBytes, jsDir, keccak, sha3 } from './helpers.mjs';

const vectors = fixture('canonical/keccak.json');
const random = fixture('canonical/keccak-random.json');

test('architecture vectors (§3): empty string and "abc"', () => {
    assert.equal('0x' + keccak(''), '0xc5d2460186f7233c927e7db2dcc703c0e500b653ca82273b7bfad8045d85a470');
    assert.equal('0x' + keccak('abc'), '0x4e03657aea45a94fc7d47ba826c8d667c0d1e6e33a64a036ec44f58fa12d6c45');
});

test('keccak256 is not NIST SHA3-256', () => {
    assert.notEqual(sha3.keccak256(''), sha3.sha3_256(''));
});

for (const v of vectors.vectors) {
    test(`vector: ${v.name}`, () => {
        const bytes = v.input_utf8 !== undefined ? canonical.utf8Bytes(v.input_utf8) : hexToBytes(v.input_hex);
        assert.equal(bytes.length, v.length);
        assert.equal('0x' + keccak(bytes), v.keccak256);
    });
}

for (const g of vectors.generated) {
    test(`generated: ${g.name}`, () => {
        assert.equal('0x' + keccak(generateBytes(g.generate)), g.keccak256);
    });
}

test('200 random inputs (the PHP cross-check set)', () => {
    assert.equal(random.cases.length, 200);
    for (const [i, c] of random.cases.entries()) {
        assert.equal('0x' + keccak(hexToBytes(c.input_hex)), c.keccak256, `random #${i}`);
    }
});

test('the vendored file is js-sha3 0.9.3 with its MIT licence header intact', () => {
    const source = readFileSync(join(jsDir, 'vendor', 'sha3.min.js'), 'utf8');
    assert.match(source, /^\/\*\*\n \* \[js-sha3\]\{@link https:\/\/github\.com\/emn178\/js-sha3\}/);
    assert.match(source, /@version 0\.9\.3/);
    assert.match(source, /@license MIT/);
    assert.doesNotMatch(source, /\beval\(|new Function\(/, 'CSP-safe');
});

test('canonical.keccakBytes accepts hex, 0x-hex and byte-returning keccak functions', () => {
    const bytes = canonical.utf8Bytes('abc');
    const expected = '0x4e03657aea45a94fc7d47ba826c8d667c0d1e6e33a64a036ec44f58fa12d6c45';
    assert.equal(canonical.keccakBytes(bytes, keccak), expected);
    assert.equal(canonical.keccakBytes(bytes, (b) => '0x' + keccak(b).toUpperCase()), expected);
    assert.equal(canonical.keccakBytes(bytes, (b) => Uint8Array.from(Buffer.from(keccak(b), 'hex'))), expected);
    assert.equal(canonical.keccakBytes(bytes), expected, 'defaults to the vendored js-sha3 under Node');
    assert.throws(() => canonical.keccakBytes(bytes, () => 'abcd'), { reason: 'keccak' });
});

test('utf8Bytes matches TextEncoder for every kind of code point', () => {
    const text = 'a\u00e9\u0800\uffff\u{10000}\u{1D413}\u{10FFFF}\u2028Mu\u0300tasa M\u00f9tasa';
    assert.deepEqual(canonical.utf8Bytes(text), new TextEncoder().encode(text));
    assert.throws(() => canonical.utf8Bytes('\ud800'), { reason: 'utf8' });
    assert.throws(() => canonical.utf8Bytes('\udc00x'), { reason: 'utf8' });
});
