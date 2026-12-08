'use strict';

/**
 * The /call allow-list (docs/CHAIN-ARCHITECTURE.md §6 Path B): exactly the documented system
 * functions, matching the compiled ABIs, and none of the functions a person must sign (Path A).
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const { CALL_ALLOW_LIST, SYSTEM_FUNCTIONS, allowedCall, assertAbiMatches } = require('../src/allowlist');
const { parseDeployment } = require('../src/deployment');
const { artifact, CONTRACT_NAMES } = require('./helpers/deploy');
const { ConfigError } = require('../src/errors');

/** A deployment description built from the compiled artifacts (addresses are placeholders). */
function artifactDeployment(mutate = (abi) => abi) {
  const contracts = {};
  CONTRACT_NAMES.forEach((name, i) => {
    contracts[name] = { address: `0x${String(i + 1).padStart(40, '0')}`, abi: mutate(artifact(name).abi, name) };
  });
  return parseDeployment({ chainId: 1337, genesisHash: `0x${'11'.repeat(32)}`, deployBlock: 1, contracts });
}

test('the allow-list is exactly the documented system functions', () => {
  const listed = Object.entries(CALL_ALLOW_LIST).flatMap(([c, fns]) => Object.keys(fns).map((fn) => `${c}.${fn}`)).sort();
  assert.deepEqual(listed, [
    'AuditAnchor.voidBatch',
    'CertificateRegistry.importCertificate',
    'InvestigativeAccess.expire',
    'POTVMSRegistry.commitInstitution',
    'POTVMSRegistry.pause',
    'POTVMSRegistry.sealImports',
    'POTVMSRegistry.unpause',
    'PropertyAnchor.importProperty',
    'TenancyAttestation.importTenancy',
  ]);
  const dedicated = Object.values(SYSTEM_FUNCTIONS).map((s) => `${s.contract}.${s.fn}`).sort();
  assert.deepEqual(dedicated, [
    'AuditAnchor.anchorBatch',
    'CertificateRegistry.issueCertificate',
    'CertificateRegistry.revokeCertificate',
    'POTVMSRegistry.grantRole',
    'POTVMSRegistry.revokeRole',
  ]);
});

test('person-signed (Path A) and admin-power functions are never callable through /call', () => {
  const forbidden = [
    ['TenancyAttestation', 'proposeTenancy'],
    ['TenancyAttestation', 'confirmTenancy'],
    ['TenancyAttestation', 'rejectTenancy'],
    ['TenancyAttestation', 'endTenancy'],
    ['TenancyAttestation', 'recommit'],
    ['PropertyAnchor', 'anchorProperty'],
    ['PropertyAnchor', 'endorseProperty'],
    ['PropertyAnchor', 'transferManagement'],
    ['PropertyAnchor', 'recommit'],
    ['InvestigativeAccess', 'requestAccess'],
    ['InvestigativeAccess', 'decide'],
    ['InvestigativeAccess', 'extend'],
    ['InvestigativeAccess', 'revoke'],
    ['POTVMSRegistry', 'grantRole'],
    ['POTVMSRegistry', 'revokeRole'],
    ['POTVMSRegistry', 'transferAdmin'],
    ['POTVMSRegistry', 'acceptAdmin'],
    ['CertificateRegistry', 'issueCertificate'],
    ['CertificateRegistry', 'revokeCertificate'],
    ['AuditAnchor', 'anchorBatch'],
    ['POTVMSRegistry', '__proto__'],
    ['POTVMSRegistry', 'constructor'],
    ['POTVMSRegistry', 'hasOwnProperty'],
    ['__proto__', 'pause'],
    ['Object', 'pause'],
    ['potvmsregistry', 'pause'],
    ['POTVMSRegistry', 'Pause'],
  ];
  for (const [contract, fn] of forbidden) {
    assert.equal(allowedCall(contract, fn), null, `${contract}.${fn} must not be allowed`);
  }
  assert.deepEqual(allowedCall('POTVMSRegistry', 'pause'), []);
});

test('every allow-listed and dedicated function matches the compiled ABI', () => {
  assert.doesNotThrow(() => assertAbiMatches(artifactDeployment()));
});

test('a changed ABI is refused at startup (ALLOWLIST_ABI_MISMATCH)', () => {
  const renamed = artifactDeployment((abi, name) => (name !== 'CertificateRegistry' ? abi : abi.map((item) => (
    item.type === 'function' && item.name === 'issueCertificate'
      ? { ...item, inputs: item.inputs.map((input, i) => (i === 3 ? { ...input, type: 'uint32', internalType: 'uint32' } : input)) }
      : item
  ))));
  assert.throws(() => assertAbiMatches(renamed), (err) => err instanceof ConfigError && err.code === 'ALLOWLIST_ABI_MISMATCH');

  const missing = artifactDeployment((abi, name) => (name !== 'InvestigativeAccess' ? abi : abi.filter((item) => item.name !== 'expire')));
  assert.throws(() => assertAbiMatches(missing), (err) => err.code === 'ALLOWLIST_ABI_MISMATCH');

  const reordered = artifactDeployment((abi, name) => (name !== 'TenancyAttestation' ? abi : abi.map((item) => (
    item.type === 'function' && item.name === 'importTenancy'
      ? { ...item, inputs: [{ ...item.inputs[0], components: [...item.inputs[0].components].reverse() }] }
      : item
  ))));
  assert.throws(() => assertAbiMatches(reordered), (err) => err.code === 'ALLOWLIST_ABI_MISMATCH');
});
