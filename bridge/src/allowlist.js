'use strict';

/**
 * The ONLY contract functions the bridge will ever sign (docs/CHAIN-ARCHITECTURE.md §6 Path B).
 *
 * Path B is for automated, non-attributable system actions. Everything a person attests (tenancy
 * propose/confirm/reject/end/renew, council endorsement, property anchoring, ZRP request/decide/
 * extend/revoke) is Path A and signed in the user's own wallet; the bridge must never be able to
 * sign those, or the operator could manufacture a "two-party" record the chain is meant to prevent.
 *
 * Dedicated endpoints:
 *   POST /anchor/certificate  CertificateRegistry.issueCertificate
 *   POST /revoke/certificate  CertificateRegistry.revokeCertificate
 *   POST /anchor/batch        AuditAnchor.anchorBatch
 *   POST /grant-role          POTVMSRegistry.grantRole (after PHP verified a wallet binding)
 *   POST /revoke-role         POTVMSRegistry.revokeRole (a wallet unlinked, replaced or no longer fitting its role)
 * Generic endpoint POST /call/:contract/:fn, for this explicit list and nothing else:
 *   imports (pre-chain history, §2 C10), sealImports, commitInstitution, expire (housekeeping,
 *   §2 C13), voidBatch, pause and unpause.
 *
 * Every entry names each ABI parameter with its type. At startup (and whenever the deployment file
 * changes) {@link assertAbiMatches} checks the list against the deployed ABIs, so a contract change
 * cannot silently shift an argument.
 */

const { ConfigError } = require('./errors');

/**
 * @param {string} name
 * @param {string} type
 * @param {object} [options]
 * @returns {import('./validate').Param}
 */
const param = (name, type, options = {}) => Object.freeze({ name, type, ...options });

/** A bytes32 key, commitment or root: zero is reserved for "absent" and never valid here. */
const key = (name) => param(name, 'bytes32', { nonZero: true });

/** Functions behind the dedicated endpoints. */
const SYSTEM_FUNCTIONS = Object.freeze({
  issueCertificate: Object.freeze({
    contract: 'CertificateRegistry',
    fn: 'issueCertificate',
    params: [key('key'), key('tenancyKey'), key('contentHash'), param('issuedAt', 'uint64'), param('expiresAt', 'uint64')],
  }),
  revokeCertificate: Object.freeze({
    contract: 'CertificateRegistry',
    fn: 'revokeCertificate',
    // 0 means "no reason" and is never valid (contracts/REASON-CODES.md); the contract enforces the defined codes.
    params: [key('key'), param('reasonCode', 'uint8', { min: 1 })],
  }),
  anchorBatch: Object.freeze({
    contract: 'AuditAnchor',
    fn: 'anchorBatch',
    params: [key('root'), param('fromSeq', 'uint64'), param('toSeq', 'uint64'), param('count', 'uint32', { min: 1 })],
  }),
  grantRole: Object.freeze({
    contract: 'POTVMSRegistry',
    fn: 'grantRole',
    params: [
      param('account', 'address', { nonZero: true, field: 'address' }),
      param('role', 'role'),
      param('institutionKey', 'bytes32'),
      param('accessLevel', 'uint8'),
    ],
  }),
  // Stage 5 (docs/CHAIN-ARCHITECTURE.md §16): a wallet that is unlinked or replaced, or whose account no longer
  // fits its role, loses the role. A revocation only removes a capability (it can never create an
  // attestation), and the registry itself refuses to revoke the admin (CannotRevokeAdmin). It stays off /call.
  revokeRole: Object.freeze({
    contract: 'POTVMSRegistry',
    fn: 'revokeRole',
    params: [param('account', 'address', { nonZero: true, field: 'address' })],
  }),
});

/** The allow-list of POST /call/:contract/:fn. Anything not listed here is refused with 403. */
const CALL_ALLOW_LIST = Object.freeze({
  POTVMSRegistry: Object.freeze({
    commitInstitution: [key('institutionKey'), key('commitment')],
    sealImports: [],
    pause: [],
    unpause: [],
  }),
  PropertyAnchor: Object.freeze({
    importProperty: [key('key'), key('standHash'), key('contentHash'), param('manager', 'address'), param('endorsed', 'bool')],
  }),
  TenancyAttestation: Object.freeze({
    importTenancy: [
      param('r', 'tuple', {
        components: [
          key('key'),
          key('propertyKey'),
          key('spaceKey'),
          param('tenant', 'address'),
          key('contentHash'),
          param('startDate', 'uint64'),
          param('endDate', 'uint64'),
          param('endedAt', 'uint64'),
          param('endReason', 'uint8'),
        ],
      }),
    ],
  }),
  CertificateRegistry: Object.freeze({
    importCertificate: [
      key('key'),
      key('tenancyKey'),
      key('contentHash'),
      param('issuedAt', 'uint64'),
      param('expiresAt', 'uint64'),
      param('revokedAt', 'uint64'),
      param('revokeReason', 'uint8'),
    ],
  }),
  AuditAnchor: Object.freeze({
    voidBatch: [key('root')],
  }),
  InvestigativeAccess: Object.freeze({
    expire: [key('key')],
  }),
});

/**
 * The parameter list of an allow-listed /call function, or null when it is not allowed.
 * Lookups use own properties only, so "__proto__", "constructor" and friends are never allowed.
 * @param {string} contract
 * @param {string} fn
 * @returns {import('./validate').Param[]|null}
 */
function allowedCall(contract, fn) {
  if (!Object.prototype.hasOwnProperty.call(CALL_ALLOW_LIST, contract)) {
    return null;
  }
  const functions = CALL_ALLOW_LIST[contract];
  if (!Object.prototype.hasOwnProperty.call(functions, fn)) {
    return null;
  }
  return functions[fn];
}

/**
 * The ABI type an allow-list parameter must have.
 * @param {import('./validate').Param} p
 * @returns {string}
 */
function abiTypeOf(p) {
  if (p.type === 'role') {
    return 'uint8';
  }
  if (p.type === 'tuple') {
    return `(${p.components.map(abiTypeOf).join(',')})`;
  }
  return p.type;
}

/**
 * Checks one entry against the deployed ABI: same function, same parameter names and types, not payable.
 * @param {object} deployment
 * @param {string} contract
 * @param {string} fn
 * @param {import('./validate').Param[]} params
 */
function checkEntry(deployment, contract, fn, params) {
  const entry = deployment.contracts[contract];
  if (!entry) {
    throw new ConfigError('ALLOWLIST_ABI_MISMATCH', `Allow-listed contract ${contract} is not in the deployment.`);
  }
  const fragments = entry.iface.fragments.filter((f) => f.type === 'function' && f.name === fn);
  if (fragments.length !== 1) {
    throw new ConfigError('ALLOWLIST_ABI_MISMATCH', `${contract}.${fn} is missing or overloaded in the deployed ABI.`);
  }
  const [fragment] = fragments;
  const expected = `${fn}(${params.map(abiTypeOf).join(',')})`;
  const actual = fragment.format('sighash');
  const expectedNames = params.map((p) => p.name).join(',');
  const actualNames = fragment.inputs.map((i) => i.name).join(',');
  const componentsMatch = params.every((p, i) => p.type !== 'tuple'
    || p.components.map((c) => c.name).join(',') === fragment.inputs[i].components.map((c) => c.name).join(','));
  if (expected !== actual || expectedNames !== actualNames || !componentsMatch) {
    throw new ConfigError('ALLOWLIST_ABI_MISMATCH', `${contract}.${fn}: allow-list ${expected} does not match the deployed ABI ${actual}.`);
  }
  if (fragment.stateMutability !== 'nonpayable') {
    throw new ConfigError('ALLOWLIST_ABI_MISMATCH', `${contract}.${fn} is ${fragment.stateMutability}; only nonpayable writes are allow-listed.`);
  }
}

/**
 * Checks every dedicated and allow-listed function against the deployed ABIs.
 * @param {object} deployment A parsed deployment (deployment.js).
 * @throws {ConfigError} ALLOWLIST_ABI_MISMATCH
 */
function assertAbiMatches(deployment) {
  for (const spec of Object.values(SYSTEM_FUNCTIONS)) {
    checkEntry(deployment, spec.contract, spec.fn, spec.params);
  }
  for (const [contract, functions] of Object.entries(CALL_ALLOW_LIST)) {
    for (const [fn, params] of Object.entries(functions)) {
      checkEntry(deployment, contract, fn, params);
    }
  }
}

module.exports = { CALL_ALLOW_LIST, SYSTEM_FUNCTIONS, abiTypeOf, allowedCall, assertAbiMatches };
