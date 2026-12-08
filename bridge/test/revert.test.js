'use strict';

/**
 * Revert decoding against the real contract ABIs (contracts/artifacts): POTVMS custom errors with
 * named arguments, Error(string), Panic(uint256), unknown selectors, and revert data buried where
 * Ganache puts it.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const { ethers } = require('ethers');
const { combinedErrorInterface, decodeRevert, findRevertData } = require('../src/revert');
const { artifact, CONTRACT_NAMES } = require('./helpers/deploy');

const abis = Object.fromEntries(CONTRACT_NAMES.map((name) => [name, artifact(name).abi]));
const all = combinedErrorInterface(Object.values(abis));
const certificates = new ethers.Interface(abis.CertificateRegistry);
const tenancies = new ethers.Interface(abis.TenancyAttestation);
const K = `0x${'cd'.repeat(32)}`;

test('decodes a POTVMS custom error with its named arguments', () => {
  const data = certificates.encodeErrorResult('TenancyNotActive', [K]);
  const decoded = decodeRevert(data, [certificates, all]);
  assert.equal(decoded.name, 'TenancyNotActive');
  assert.equal(decoded.signature, 'TenancyNotActive(bytes32)');
  assert.deepEqual(decoded.args, { tenancyKey: K });
  assert.equal(decoded.selector, data.slice(0, 10));

  // The same selector read with TenancyAttestation's ABI names its argument "key".
  assert.deepEqual(decodeRevert(data, [tenancies]).args, { key: K });
});

test('turns enum and integer arguments into JSON-safe values', () => {
  const data = certificates.encodeErrorResult('CertificateNotValid', [K, 3]);
  const decoded = decodeRevert(data, [all]);
  assert.equal(decoded.name, 'CertificateNotValid');
  assert.deepEqual(decoded.args, { key: K, status: '3' });
  const registry = new ethers.Interface(abis.POTVMSRegistry);
  const caller = '0x22d491Bde2303f2f43325b2108D26f1eAbA1e32b';
  const missing = decodeRevert(registry.encodeErrorResult('RoleAlreadyAssigned', [caller, 4]), [all]);
  assert.deepEqual(missing.args, { account: caller, current: '4' });
  JSON.stringify(missing);
});

test('every custom error of the six contracts decodes by name', () => {
  let count = 0;
  for (const name of CONTRACT_NAMES) {
    const iface = new ethers.Interface(abis[name]);
    iface.forEachError((fragment) => {
      const values = fragment.inputs.map((input) => {
        if (input.type === 'address') return ethers.ZeroAddress;
        if (input.type === 'bytes32') return ethers.ZeroHash;
        return 0;
      });
      const decoded = decodeRevert(iface.encodeErrorResult(fragment, values), [all]);
      assert.equal(decoded.name, fragment.name, `${name}.${fragment.name}`);
      count += 1;
    });
  }
  assert.ok(count > 50, `expected the full error catalogue, got ${count}`);
});

test('Error(string), Panic(uint256), unknown selectors and empty data', () => {
  const coder = ethers.AbiCoder.defaultAbiCoder();
  const errorData = ethers.concat(['0x08c379a0', coder.encode(['string'], ['not allowed'])]);
  assert.deepEqual(decodeRevert(errorData, [all]).args, { message: 'not allowed' });
  assert.equal(decodeRevert(errorData, [all]).name, 'Error');
  const panic = decodeRevert(ethers.concat(['0x4e487b71', coder.encode(['uint256'], [0x11])]), [all]);
  assert.equal(panic.name, 'Panic');
  assert.deepEqual(panic.args, { code: '0x11' });
  const unknown = decodeRevert('0xdeadbeef', [all]);
  assert.equal(unknown.name, null);
  assert.equal(unknown.selector, '0xdeadbeef');
  assert.equal(decodeRevert('0x', [all]).name, null);
  assert.equal(decodeRevert(null, [all]).name, null);
  assert.equal(decodeRevert('garbage', [all]).name, null);
});

test('finds revert data where ethers and Ganache put it', () => {
  const data = certificates.encodeErrorResult('NotIssuer', ['0xd03ea8624C8C5987235048901fB614fDcA89b117']);
  assert.equal(findRevertData({ code: 'CALL_EXCEPTION', data }), data);
  // Ganache eth_estimateGas: {error: {data: {result: '0x…', programCounter, …}}}
  assert.equal(findRevertData({ info: { error: { code: -32000, data: { hash: null, result: data, reason: null } } } }), data);
  assert.equal(findRevertData({ error: { body: JSON.stringify({ error: { data } }) } }), data);
  assert.equal(findRevertData({ code: 'CALL_EXCEPTION', data: null }), null);
  assert.equal(findRevertData(new Error('boom')), null);
  const cyclic = {};
  cyclic.error = cyclic;
  assert.equal(findRevertData(cyclic), null);
});
