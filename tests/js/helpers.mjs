// Shared loader for the chain JS tests (tests/js/*.test.mjs). No npm dependencies: keccak comes from
// the vendored js-sha3 (public/assets/js/vendor/sha3.min.js), exactly as the browser uses it.

import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { readFileSync, readdirSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

export const repoRoot = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
export const jsDir = join(repoRoot, 'public', 'assets', 'js');

const require = createRequire(import.meta.url);

export const sha3 = require(join(jsDir, 'vendor', 'sha3.min.js'));
/** The injected keccak for every call under test: js-sha3's keccak256 (Uint8Array → hex, no 0x). */
export const keccak = sha3.keccak256;
export const canonical = require(join(jsDir, 'chain', 'canonical.js'));
export const merkle = require(join(jsDir, 'chain', 'merkle.js'));

export function fixture(relative) {
    return JSON.parse(readFileSync(join(repoRoot, 'tests', 'fixtures', relative), 'utf8'));
}

export function fixtureFiles(dir, pattern) {
    return readdirSync(join(repoRoot, 'tests', 'fixtures', dir)).filter((name) => pattern.test(name)).sort();
}

const LONE = /\{\$lone_surrogate:([0-9a-f]{4})\}/g;
const untagString = (s) => s.replace(LONE, (_, hex) => String.fromCharCode(parseInt(hex, 16)));

/**
 * Resolves the fixtures' tagged values for JS (tests/Support/ChainFixtures.php untag is the PHP twin):
 * {"$lone_surrogate": "d800"} and "…{$lone_surrogate:d800}…" (in any string or object key) are that
 * UTF-16 code unit; {"$bytes": "hex"} is a Uint8Array of the stored bytes (the JS form of a PHP byte
 * string; only audit_entry builders and generic PHP-only cases use it).
 */
export function untag(value) {
    if (typeof value === 'string') {
        return untagString(value);
    }
    if (Array.isArray(value)) {
        return value.map(untag);
    }
    if (value !== null && typeof value === 'object') {
        const keys = Object.keys(value);
        if (keys.length === 1 && keys[0] === '$lone_surrogate') {
            return String.fromCharCode(parseInt(value.$lone_surrogate, 16));
        }
        if (keys.length === 1 && keys[0] === '$bytes') {
            return hexToBytes(value.$bytes);
        }
        return Object.fromEntries(keys.map((k) => [untagString(k), untag(value[k])]));
    }
    return value;
}

/** Asserts fn throws a ChainEncodingError with this reason. */
export function assertReason(fn, reason) {
    assert.throws(fn, (error) => {
        assert.ok(error instanceof canonical.ChainEncodingError, `expected ChainEncodingError, got ${error}`);
        assert.ok(error instanceof Error);
        assert.equal(error.reason, reason, error.message);
        return true;
    });
}

/** Byte generator of keccak.json "generate" specs. */
export function generateBytes({ pattern, length }) {
    const out = new Uint8Array(length);
    for (let i = 0; i < length; i++) {
        out[i] = pattern === 'mod251' ? i % 251 : 0x61;
    }
    return out;
}

export const hexToBytes = (hex) => Uint8Array.from(hex.replace(/^0x/, '').match(/../g) ?? [], (b) => parseInt(b, 16));
