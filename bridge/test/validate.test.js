'use strict';

/**
 * Input validation (every endpoint): bytes32, addresses, uint ranges, booleans, roles, tuples,
 * signatures and messages. A failure is a 400 with a stable code and the offending field.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const { ethers } = require('ethers');
const v = require('../src/validate');
const { ValidationError } = require('../src/errors');

const K = `0x${'ab'.repeat(32)}`;
const ZERO = `0x${'0'.repeat(64)}`;

/**
 * @param {() => *} fn
 * @param {string} code
 * @param {string} [field]
 */
function rejects(fn, code, field) {
  assert.throws(fn, (err) => {
    assert.ok(err instanceof ValidationError, `expected a ValidationError, got ${err && err.name}`);
    assert.equal(err.status, 400);
    assert.equal(err.code, code);
    if (field !== undefined) {
      assert.equal(err.extra.field, field);
    }
    return true;
  });
}

test('bytes32: 0x + 64 hex, lowercased; zero refused where required', () => {
  assert.equal(v.bytes32(K.toUpperCase().replace('0X', '0x'), 'key'), K);
  for (const bad of [undefined, null, 1, '', 'ab'.repeat(32), `0x${'ab'.repeat(31)}`, `0x${'ab'.repeat(33)}`, `0x${'zz'.repeat(32)}`, ` ${K}`]) {
    rejects(() => v.bytes32(bad, 'key'), 'INVALID_BYTES32', 'key');
  }
  assert.equal(v.bytes32(ZERO, 'institutionKey'), ZERO);
  rejects(() => v.bytes32(ZERO, 'key', { nonZero: true }), 'ZERO_VALUE', 'key');
});

test('address: 40 hex, checksum enforced for mixed case, zero refused where required', () => {
  const addr = '0x90F8bf6A479f320ead074411a4B0e7944Ea8c9C1';
  assert.equal(v.address(addr.toLowerCase(), 'a'), addr);
  assert.equal(v.address(addr, 'a'), addr);
  rejects(() => v.address('0x90F8bf6A479f320ead074411a4B0e7944Ea8c9c1', 'a'), 'INVALID_ADDRESS', 'a');
  rejects(() => v.address('0x1234', 'a'), 'INVALID_ADDRESS');
  rejects(() => v.address(42, 'a'), 'INVALID_ADDRESS');
  assert.equal(v.address(ethers.ZeroAddress, 'manager'), ethers.ZeroAddress);
  rejects(() => v.address(ethers.ZeroAddress, 'address', { nonZero: true }), 'ZERO_VALUE', 'address');
});

test('uint: integers or decimal strings within the type range', () => {
  assert.equal(v.uint(0, 'n', 64), 0n);
  assert.equal(v.uint(Number.MAX_SAFE_INTEGER, 'n', 64), BigInt(Number.MAX_SAFE_INTEGER));
  assert.equal(v.uint('18446744073709551615', 'n', 64), 18446744073709551615n);
  rejects(() => v.uint('18446744073709551616', 'n', 64), 'OUT_OF_RANGE', 'n');
  rejects(() => v.uint(256, 'n', 8), 'OUT_OF_RANGE');
  rejects(() => v.uint(0, 'reasonCode', 8, { min: 1 }), 'OUT_OF_RANGE', 'reasonCode');
  for (const bad of [-1, 1.5, Number.MAX_SAFE_INTEGER + 1, NaN, Infinity, '-1', '01', '1e3', '0x10', ' 1', '', true, null, [1]]) {
    rejects(() => v.uint(bad, 'n', 64), 'INVALID_UINT', 'n');
  }
});

test('bool, role, tx hash, wait flag', () => {
  assert.equal(v.bool(true, 'b'), true);
  assert.equal(v.bool(false, 'b'), false);
  for (const bad of [0, 1, 'true', null]) {
    rejects(() => v.bool(bad, 'b'), 'INVALID_BOOL', 'b');
  }
  assert.equal(v.role('TENANT', 'role'), 5);
  assert.equal(v.role('ISSUER', 'role'), 2);
  assert.equal(v.role(9, 'role'), 9);
  for (const bad of ['tenant', 'ADMIN', 10, -1, 2.5, '5', '__proto__', 'constructor']) {
    rejects(() => v.role(bad, 'role'), 'INVALID_ROLE', 'role');
  }
  assert.equal(v.txHash(K.toUpperCase().replace('0X', '0x')), K);
  rejects(() => v.txHash('0x123'), 'INVALID_TX_HASH');
  assert.equal(v.waitFlag(undefined), false);
  assert.equal(v.waitFlag('1'), true);
  assert.equal(v.waitFlag('true'), true);
  assert.equal(v.waitFlag('0'), false);
  rejects(() => v.waitFlag('yes'), 'INVALID_QUERY', 'wait');
  rejects(() => v.waitFlag(['1', '1']), 'INVALID_QUERY', 'wait');
});

test('fields: exactly the allowed keys, every required key', () => {
  assert.deepEqual(v.fields({ a: 1, b: 2 }, ['a', 'b']), { a: 1, b: 2 });
  rejects(() => v.fields({ a: 1 }, ['a', 'b']), 'MISSING_FIELD', 'b');
  rejects(() => v.fields({ a: 1, b: 2, c: 3 }, ['a', 'b']), 'UNKNOWN_FIELD', 'c');
  rejects(() => v.fields(JSON.parse('{"a":1,"b":2,"__proto__":{"x":1}}'), ['a', 'b']), 'UNKNOWN_FIELD', '__proto__');
  for (const bad of [null, [], 'x', 1]) {
    rejects(() => v.fields(bad, ['a']), 'INVALID_BODY');
  }
});

test('named and positional parameter lists, including a tuple', () => {
  const params = [
    { name: 'account', type: 'address', nonZero: true, field: 'address' },
    { name: 'role', type: 'role' },
    { name: 'institutionKey', type: 'bytes32' },
    { name: 'accessLevel', type: 'uint8' },
  ];
  const addr = '0xd03ea8624C8C5987235048901fB614fDcA89b117';
  assert.deepEqual(
    v.parseNamed(params, { address: addr, role: 'TENANT', institutionKey: ZERO, accessLevel: 0 }),
    [addr, 5, ZERO, 0n],
  );
  rejects(() => v.parseNamed(params, { account: addr, role: 'TENANT', institutionKey: ZERO, accessLevel: 0 }), 'UNKNOWN_FIELD', 'account');

  const tuple = [{
    name: 'r',
    type: 'tuple',
    components: [
      { name: 'key', type: 'bytes32', nonZero: true },
      { name: 'endDate', type: 'uint64' },
    ],
  }];
  assert.deepEqual(v.parsePositional(tuple, [{ key: K, endDate: '0' }]), [[K, 0n]]);
  rejects(() => v.parsePositional(tuple, [{ key: K }]), 'MISSING_FIELD', 'endDate');
  rejects(() => v.parsePositional(tuple, [{ key: K, endDate: 0, extra: 1 }]), 'UNKNOWN_FIELD', 'extra');
  rejects(() => v.parsePositional(tuple, [[K, 0]]), 'INVALID_BODY');
  rejects(() => v.parsePositional(tuple, []), 'INVALID_ARGS', 'args');
  rejects(() => v.parsePositional(tuple, { 0: 1 }), 'INVALID_ARGS', 'args');
  rejects(() => v.parsePositional(tuple, [{ key: ZERO, endDate: 0 }]), 'ZERO_VALUE');
});

test('message and signature for /recover', () => {
  assert.equal(v.message('POTVMS wallet binding\nNonce: 123'), 'POTVMS wallet binding\nNonce: 123');
  rejects(() => v.message(''), 'INVALID_MESSAGE', 'message');
  rejects(() => v.message(42), 'INVALID_MESSAGE', 'message');
  rejects(() => v.message('x'.repeat(v.MAX_MESSAGE_BYTES + 1)), 'INVALID_MESSAGE', 'message');
  rejects(() => v.message('bad � byte'), 'INVALID_MESSAGE', 'message');
  const sig = `0x${'11'.repeat(65)}`;
  assert.equal(v.signature(sig), sig);
  rejects(() => v.signature(`0x${'11'.repeat(64)}`), 'INVALID_SIGNATURE', 'signature');
  rejects(() => v.signature('11'.repeat(65)), 'INVALID_SIGNATURE', 'signature');
});
