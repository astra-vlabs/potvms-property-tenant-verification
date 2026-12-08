'use strict';

/**
 * Reads storage/chain/deployment.json (written by contracts/scripts/deploy.js): chain id, genesis
 * hash, deploy block, and each contract's address and ABI. The indexer takes addresses and ABIs
 * from this file and nowhere else (docs/CHAIN-ARCHITECTURE.md §5).
 *
 * The file is re-read whenever it changes on disk, because a chain reset comes with a redeploy
 * (Ganache restarted, contracts deployed again, deployment.json rewritten).
 */

const crypto = require('crypto');
const fs = require('fs');
const { Interface } = require('ethers');

/** The six POTVMS contracts, in deployment order. */
const CONTRACT_NAMES = [
  'POTVMSRegistry',
  'PropertyAnchor',
  'TenancyAttestation',
  'CertificateRegistry',
  'AuditAnchor',
  'InvestigativeAccess',
];

class DeploymentError extends Error {
  constructor(message) {
    super(message);
    this.name = 'DeploymentError';
  }
}

const HEX32 = /^0x[0-9a-fA-F]{64}$/;
const ADDRESS = /^0x[0-9a-fA-F]{40}$/;

/**
 * Parses and validates a deployment description.
 * @param {string} text the file content
 * @param {string} [source] a label for error messages
 */
function parseDeployment(text, source = 'deployment.json') {
  let doc;
  try {
    doc = JSON.parse(text);
  } catch (error) {
    throw new DeploymentError(`${source} is not valid JSON: ${error.message}`);
  }
  if (!doc || typeof doc !== 'object') {
    throw new DeploymentError(`${source} is not an object`);
  }
  if (!Number.isSafeInteger(doc.chainId) || doc.chainId <= 0) {
    throw new DeploymentError(`${source} has no valid chainId`);
  }
  if (!Number.isSafeInteger(doc.deployBlock) || doc.deployBlock < 0) {
    throw new DeploymentError(`${source} has no valid deployBlock`);
  }
  if (doc.genesisHash !== undefined && doc.genesisHash !== null && !HEX32.test(doc.genesisHash)) {
    throw new DeploymentError(`${source} has an invalid genesisHash`);
  }
  if (!doc.contracts || typeof doc.contracts !== 'object') {
    throw new DeploymentError(`${source} lists no contracts`);
  }

  const contracts = [];
  const byName = new Map();
  const byAddress = new Map();
  const errorFragments = new Map();
  for (const name of CONTRACT_NAMES) {
    const entry = doc.contracts[name];
    if (!entry || !ADDRESS.test(entry.address || '') || !Array.isArray(entry.abi)) {
      throw new DeploymentError(`${source} has no address and ABI for ${name}`);
    }
    const address = entry.address.toLowerCase();
    if (byAddress.has(address)) {
      throw new DeploymentError(`${source} gives ${name} the same address as ${byAddress.get(address).name}`);
    }
    let iface;
    try {
      iface = new Interface(entry.abi);
    } catch (error) {
      throw new DeploymentError(`${source} has an unusable ABI for ${name}: ${error.message}`);
    }
    iface.forEachError((fragment) => {
      const signature = fragment.format('sighash');
      if (!errorFragments.has(signature)) {
        errorFragments.set(signature, fragment.format('json'));
      }
    });
    const contract = { name, address, abi: entry.abi, iface };
    contracts.push(contract);
    byName.set(name, contract);
    byAddress.set(address, contract);
  }

  return {
    chainId: doc.chainId,
    genesisHash: doc.genesisHash ? doc.genesisHash.toLowerCase() : null,
    deployBlock: doc.deployBlock,
    deployer: typeof doc.deployer === 'string' ? doc.deployer.toLowerCase() : null,
    contracts,
    byName,
    byAddress,
    addresses: contracts.map((c) => c.address),
    /** Every custom error of every contract, for decoding revert data. */
    errorIface: new Interface([...errorFragments.values()].map((json) => JSON.parse(json))),
    fingerprint: crypto.createHash('sha256').update(text).digest('hex'),
  };
}

/**
 * Loads the deployment file on demand and re-parses it only when it changed. A file that is being
 * rewritten (unparseable for a moment) keeps the last good deployment until the next read.
 */
class DeploymentSource {
  /** @param {string} filePath */
  constructor(filePath) {
    this.filePath = filePath;
    this.current = null;
    this.stamp = null;
    this.lastError = null;
  }

  /**
   * @returns {ReturnType<typeof parseDeployment> | null} the deployment, or null when there is none
   */
  get() {
    let stat;
    try {
      stat = fs.statSync(this.filePath);
    } catch (error) {
      this.lastError = new DeploymentError(`${this.filePath} does not exist (deploy the contracts first)`);
      this.current = null;
      this.stamp = null;
      return null;
    }
    const stamp = `${stat.mtimeMs}:${stat.size}`;
    if (this.current && stamp === this.stamp) {
      return this.current;
    }
    try {
      const text = fs.readFileSync(this.filePath, 'utf8');
      const parsed = parseDeployment(text, this.filePath);
      this.current = parsed;
      this.stamp = stamp;
      this.lastError = null;
    } catch (error) {
      this.lastError = error;
      // Keep the previous good deployment only if the file is mid-rewrite; a stale one is checked
      // against the chain's genesis by the indexer anyway.
    }
    return this.current;
  }
}

module.exports = { CONTRACT_NAMES, DeploymentError, DeploymentSource, parseDeployment };
