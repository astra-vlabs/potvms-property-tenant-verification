'use strict';

/**
 * The deployment description written by contracts/scripts/deploy.js (docs/CHAIN-ARCHITECTURE.md §5):
 * chainId, genesisHash, deployBlock, deployer and each contract's address and ABI. The bridge reads
 * contract addresses from this file and nowhere else.
 *
 * The file is re-read whenever it changes on disk (a redeploy after a Ganache restart rewrites it),
 * so the running bridge follows a redeploy without a restart. A file that is missing or does not
 * parse makes every write answer 503 DEPLOYMENT_UNAVAILABLE until a valid file appears.
 */

const fs = require('fs');
const { ethers } = require('ethers');
const { HttpError } = require('./errors');
const { combinedErrorInterface } = require('./revert');

/** Contract names, in deployment order. */
const CONTRACT_NAMES = Object.freeze([
  'POTVMSRegistry',
  'PropertyAnchor',
  'TenancyAttestation',
  'CertificateRegistry',
  'AuditAnchor',
  'InvestigativeAccess',
]);

/**
 * Validates and indexes a parsed deployment description.
 * @param {*} json
 * @returns {object} `{ chainId, genesisHash, deployBlock, deployer, contracts: {name: {address, abi, iface}}, errors, byAddress }`
 */
function parseDeployment(json) {
  if (json === null || typeof json !== 'object' || Array.isArray(json)) {
    throw new Error('deployment is not a JSON object');
  }
  if (!Number.isSafeInteger(json.chainId) || json.chainId <= 0) {
    throw new Error('deployment.chainId is not a positive integer');
  }
  if (typeof json.genesisHash !== 'string' || !/^0x[0-9a-fA-F]{64}$/.test(json.genesisHash)) {
    throw new Error('deployment.genesisHash is not a 32-byte hex string');
  }
  if (json.contracts === null || typeof json.contracts !== 'object') {
    throw new Error('deployment.contracts is missing');
  }
  const contracts = {};
  const byAddress = new Map();
  for (const name of CONTRACT_NAMES) {
    const entry = json.contracts[name];
    if (!entry || typeof entry.address !== 'string' || !Array.isArray(entry.abi)) {
      throw new Error(`deployment.contracts.${name} is missing its address or ABI`);
    }
    const address = ethers.getAddress(entry.address);
    const iface = new ethers.Interface(entry.abi);
    contracts[name] = Object.freeze({ name, address, abi: entry.abi, iface });
    byAddress.set(address.toLowerCase(), name);
  }
  return Object.freeze({
    chainId: json.chainId,
    genesisHash: json.genesisHash.toLowerCase(),
    deployBlock: Number.isSafeInteger(json.deployBlock) ? json.deployBlock : null,
    deployer: typeof json.deployer === 'string' ? json.deployer : null,
    contracts: Object.freeze(contracts),
    errors: combinedErrorInterface(CONTRACT_NAMES.map((name) => contracts[name].abi)),
    byAddress,
  });
}

class DeploymentStore {
  /**
   * @param {string} filePath Absolute path of deployment.json.
   * @param {object} deps
   * @param {import('./logger').Logger} deps.logger
   * @param {(deployment: object) => void} [deps.validate] Extra check run on every (re)load, e.g. the
   *        allow-list against the ABIs; a throw makes the file count as invalid.
   */
  constructor(filePath, { logger, validate = null }) {
    this.filePath = filePath;
    this.logger = logger;
    this.validate = validate;
    this.stamp = null;
    this.deployment = null;
    this.problem = null;
    this.problemCode = null;
  }

  /**
   * The current deployment, re-read when the file changed.
   * @returns {object}
   * @throws {HttpError} 503 DEPLOYMENT_UNAVAILABLE when the file is missing or invalid.
   */
  current() {
    let stat;
    try {
      stat = fs.statSync(this.filePath);
    } catch {
      this.#fail('missing');
    }
    const stamp = `${stat.mtimeMs}:${stat.ctimeMs}:${stat.size}`;
    if (stamp !== this.stamp) {
      this.stamp = stamp;
      try {
        const deployment = parseDeployment(JSON.parse(fs.readFileSync(this.filePath, 'utf8')));
        if (this.validate !== null) {
          this.validate(deployment);
        }
        this.deployment = deployment;
        this.problem = null;
        this.problemCode = null;
        this.logger.info('deployment.loaded', {
          chainId: deployment.chainId,
          genesisHash: deployment.genesisHash,
          deployBlock: deployment.deployBlock,
        });
      } catch (err) {
        this.deployment = null;
        this.problem = err.message;
        this.problemCode = typeof err.code === 'string' ? err.code : 'INVALID';
        this.logger.warn('deployment.invalid', { code: this.problemCode, reason: err.message });
      }
    }
    if (this.deployment === null) {
      this.#fail(this.problem || 'invalid');
    }
    return this.deployment;
  }

  /**
   * The contract name deployed at `address`, or null (also when no deployment is loaded).
   * @param {string|null} address
   * @returns {string|null}
   */
  nameOf(address) {
    if (typeof address !== 'string') {
      return null;
    }
    try {
      return this.current().byAddress.get(address.toLowerCase()) || null;
    } catch {
      return null;
    }
  }

  /**
   * @param {string} reason
   * @returns {never}
   */
  #fail(reason) {
    if (reason === 'missing') {
      this.stamp = null;
      this.deployment = null;
      this.problemCode = 'MISSING';
    }
    if (this.problemCode === 'ALLOWLIST_ABI_MISMATCH') {
      throw new HttpError(503, 'DEPLOYMENT_UNAVAILABLE', 'The deployed ABIs no longer match the bridge allow-list; update bridge/src/allowlist.js.');
    }
    throw new HttpError(503, 'DEPLOYMENT_UNAVAILABLE', `The deployment file is ${reason === 'missing' ? 'missing' : 'invalid'}; deploy the contracts first.`);
  }
}

module.exports = { CONTRACT_NAMES, DeploymentStore, parseDeployment };
