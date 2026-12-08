'use strict';

/**
 * The chain side of the bridge: one JSON-RPC provider, one system signer, one submission queue.
 *
 * Guarantees:
 *  - Guarded: before every signature the RPC's chain id must equal CHAIN_ID, the chain's genesis hash
 *    must equal deployment.json's, and the target contract must have code. After a Ganache restart
 *    without a redeploy the old addresses hold no code, and a transaction to them would "confirm"
 *    while doing nothing; the guard answers 503 DEPLOYMENT_MISMATCH instead.
 *  - Preflighted: every write is first run as an eth_call from the signer. A revert comes back as
 *    HTTP 409 with the decoded custom error (e.g. TenancyNotActive) and nothing is signed.
 *  - Serialised: submissions run one at a time through a queue, so nonces never race inside the bridge.
 *  - Nonce-safe: the next nonce is the node's own count for the signer, except while the node still
 *    knows the bridge's previous transaction (it may sit in a pool the count ignores). Any other gap
 *    (a Ganache restart, a dropped transaction) resynchronises to the node. A nonce error from the
 *    node (another process used the key, e.g. the seed script) resets the tracker and retries.
 *  - Honest: the response carries the transaction hash as soon as the node accepted it; the caller
 *    (PHP) records it as submitted, and only the indexer's event or GET /status confirms it. Once
 *    eth_sendRawTransaction may have reached the node, no answer is ever an error without the hash:
 *    a lost reply is 504 SUBMIT_UNCERTAIN with txHash, and a failed wait (?wait=1) is 202 pending.
 */

const { ethers } = require('ethers');
const { HttpError } = require('./errors');
const { CONTRACT_NAMES } = require('./deployment');
const { decodeRevert, findRevertData } = require('./revert');

/** Attempts per submission when the node reports a nonce conflict. */
const MAX_NONCE_ATTEMPTS = 3;

/** Receipt polling interval while waiting (?wait=1). */
const RECEIPT_POLL_MS = 200;

/** Gas headroom over the estimate, in percent. */
const GAS_HEADROOM_PERCENT = 20n;

const UNREACHABLE_CODES = new Set([
  'ECONNREFUSED', 'ECONNRESET', 'ECONNABORTED', 'EHOSTUNREACH', 'ENETUNREACH', 'ENOTFOUND', 'EAI_AGAIN',
  'ETIMEDOUT', 'EPIPE', 'TIMEOUT', 'NETWORK_ERROR', 'UND_ERR_SOCKET', 'UND_ERR_CONNECT_TIMEOUT',
]);

const NONCE_ERROR_RE = /nonce too low|nonce too high|invalid nonce|incorrect nonce|correct nonce|nonce has already been used|replacement transaction underpriced|replacement fee too low|transaction underpriced/i;

const ALREADY_KNOWN_RE = /already known|known transaction|already imported/i;

const INSUFFICIENT_FUNDS_RE = /insufficient funds|enough funds/i;

/**
 * Every message string found in an error chain (ethers wraps the node's error).
 * @param {*} err
 * @returns {string}
 */
function messagesOf(err) {
  const out = [];
  const seen = new Set();
  const visit = (node, depth) => {
    if (node === null || typeof node !== 'object' || depth > 5 || seen.has(node)) {
      return;
    }
    seen.add(node);
    for (const k of ['message', 'shortMessage', 'reason']) {
      if (typeof node[k] === 'string') {
        out.push(node[k]);
      }
    }
    for (const k of ['error', 'info', 'cause', 'data']) {
      visit(node[k], depth + 1);
    }
  };
  visit(err, 0);
  return out.join(' | ');
}

/**
 * @param {*} err
 * @returns {boolean} True when the RPC endpoint could not be reached (or timed out).
 */
function isUnreachable(err) {
  if (!err || typeof err !== 'object') {
    return false;
  }
  if (UNREACHABLE_CODES.has(err.code) || (err.cause && UNREACHABLE_CODES.has(err.cause.code))) {
    return true;
  }
  return /request timeout|ECONNREFUSED|ECONNRESET|socket hang up|fetch failed/i.test(messagesOf(err));
}

/**
 * @param {*} err
 * @returns {boolean} True when the connection was refused, so the request certainly never arrived.
 */
function isConnectionRefused(err) {
  return Boolean(err) && (err.code === 'ECONNREFUSED' || (err.cause && err.cause.code === 'ECONNREFUSED'));
}

/**
 * @param {*} err
 * @returns {boolean} True when the node rejected a transaction for its nonce.
 */
function isNonceError(err) {
  return err && (err.code === 'NONCE_EXPIRED' || err.code === 'REPLACEMENT_UNDERPRICED' || NONCE_ERROR_RE.test(messagesOf(err)));
}

/**
 * Maps a provider error to an HttpError (503 when unreachable, 502 otherwise).
 * @param {*} err
 * @returns {HttpError}
 */
function rpcFailure(err) {
  if (err instanceof HttpError) {
    return err;
  }
  if (isUnreachable(err)) {
    return new HttpError(503, 'CHAIN_UNREACHABLE', 'The chain RPC endpoint is unreachable; retry later.');
  }
  return new HttpError(502, 'CHAIN_ERROR', `The chain node returned an error (${err && err.code ? err.code : 'unknown'}).`);
}

/**
 * Runs tasks one at a time, in submission order.
 */
class SerialQueue {
  constructor() {
    this.tail = Promise.resolve();
  }

  /**
   * @template T
   * @param {() => Promise<T>} task
   * @returns {Promise<T>}
   */
  run(task) {
    const result = this.tail.then(() => task());
    this.tail = result.then(() => undefined, () => undefined);
    return result;
  }
}

/**
 * Chooses the nonce of the next system transaction. Only ever called inside the submission queue.
 */
class NonceTracker {
  /**
   * @param {import('ethers').JsonRpcProvider} provider
   * @param {string} address The signer's address.
   * @param {import('./logger').Logger} logger
   */
  constructor(provider, address, logger) {
    this.provider = provider;
    this.address = address;
    this.logger = logger;
    this.next = null;
    this.lastHash = null;
  }

  /** @returns {Promise<number>} The nonce to use. */
  async acquire() {
    const onChain = await this.provider.getTransactionCount(this.address, 'pending');
    if (this.next === null || onChain >= this.next) {
      this.next = onChain;
      return onChain;
    }
    // The node counts fewer transactions than the bridge has sent. Either the last one is still
    // waiting in a pool the count ignores (keep going), or the node no longer knows it: the chain
    // was reset (Ganache restart) or the transaction was dropped, so the node's count is the truth.
    const known = this.lastHash === null ? null : await this.provider.getTransaction(this.lastHash);
    if (known !== null) {
      return this.next;
    }
    this.logger.warn('nonce.resync', { expected: this.next, node: onChain, reason: 'previous transaction unknown to the node' });
    this.next = onChain;
    this.lastHash = null;
    return onChain;
  }

  /**
   * Records a transaction the node accepted.
   * @param {number} nonce
   * @param {string} hash
   */
  commit(nonce, hash) {
    this.next = nonce + 1;
    this.lastHash = hash;
  }

  /**
   * Forgets the local state; the next acquire() takes the node's count.
   * @param {string} reason
   */
  reset(reason) {
    if (this.next !== null) {
      this.logger.warn('nonce.reset', { reason, previous: this.next });
    }
    this.next = null;
    this.lastHash = null;
  }
}

class ChainClient {
  /**
   * @param {object} deps
   * @param {Readonly<object>} deps.config See config.js.
   * @param {import('./deployment').DeploymentStore} deps.deployments
   * @param {import('./logger').Logger} deps.logger
   * @param {(provider: import('ethers').JsonRpcProvider, address: string, logger: object) => NonceTracker} [deps.nonceTrackerFactory]
   */
  constructor({ config, deployments, logger, nonceTrackerFactory }) {
    this.config = config;
    this.deployments = deployments;
    this.logger = logger;

    const request = new ethers.FetchRequest(config.rpcUrl);
    request.timeout = config.rpcTimeoutMs;
    // staticNetwork: never auto-detect (the guard checks eth_chainId explicitly, and a detection loop
    // would spam the console while the node is down). cacheTimeout -1: never serve a cached nonce.
    this.provider = new ethers.JsonRpcProvider(request, ethers.Network.from(config.chainId), {
      staticNetwork: true,
      batchMaxCount: 1,
      cacheTimeout: -1,
    });
    this.wallet = new ethers.Wallet(config.signerKey, this.provider);
    this.address = this.wallet.address;
    const factory = nonceTrackerFactory || ((p, a, l) => new NonceTracker(p, a, l));
    this.nonces = factory(this.provider, this.address, logger);
    this.queue = new SerialQueue();
    this.lastGenesis = null;
  }

  /** Releases the provider. */
  close() {
    this.provider.destroy();
  }

  /** @returns {Promise<number>} The chain id the RPC endpoint reports. */
  async rpcChainId() {
    return Number(BigInt(await this.provider.send('eth_chainId', [])));
  }

  /**
   * Checks that the node is the configured chain.
   * @returns {Promise<number>}
   * @throws {HttpError} 503 CHAIN_UNREACHABLE / CHAIN_ID_MISMATCH, 502 CHAIN_ERROR
   */
  async assertChainId() {
    let chainId;
    try {
      chainId = await this.rpcChainId();
    } catch (err) {
      throw rpcFailure(err);
    }
    if (chainId !== this.config.chainId) {
      this.logger.error('chain.id_mismatch', { expected: this.config.chainId, actual: chainId });
      throw new HttpError(503, 'CHAIN_ID_MISMATCH', `The RPC endpoint is chain ${chainId}, not the configured chain ${this.config.chainId}; refusing to sign.`);
    }
    return chainId;
  }

  /**
   * The genesis block hash, remembering it so a chain reset is noticed (and the nonce state reset).
   * @returns {Promise<string>}
   */
  async genesisHash() {
    const block = await this.provider.getBlock(0);
    const hash = block.hash.toLowerCase();
    if (this.lastGenesis !== null && this.lastGenesis !== hash) {
      this.logger.warn('chain.reset_detected', { previousGenesis: this.lastGenesis, genesis: hash });
      this.nonces.reset('chain reset (genesis changed)');
    }
    this.lastGenesis = hash;
    return hash;
  }

  /**
   * The full guard run before every signature.
   * @param {string} contractName The target contract.
   * @returns {Promise<object>} The deployment.
   */
  async guard(contractName) {
    const deployment = this.deployments.current();
    if (deployment.chainId !== this.config.chainId) {
      throw new HttpError(503, 'DEPLOYMENT_MISMATCH', `deployment.json is for chain ${deployment.chainId}, not the configured chain ${this.config.chainId}.`);
    }
    await this.assertChainId();
    let genesis;
    let code;
    try {
      genesis = await this.genesisHash();
      code = genesis === deployment.genesisHash ? await this.provider.getCode(deployment.contracts[contractName].address) : null;
    } catch (err) {
      throw rpcFailure(err);
    }
    if (genesis !== deployment.genesisHash) {
      throw new HttpError(503, 'DEPLOYMENT_MISMATCH', 'The chain was reset since deployment.json was written (genesis differs); redeploy the contracts.');
    }
    if (code === '0x') {
      throw new HttpError(503, 'DEPLOYMENT_MISMATCH', `${contractName} has no code at its deployed address; redeploy the contracts.`);
    }
    return deployment;
  }

  /**
   * Decodes revert data with the target contract's errors first, then every POTVMS error.
   * @param {string|null} data
   * @param {string|null} contractName
   * @returns {object}
   */
  decode(data, contractName = null) {
    let deployment = null;
    try {
      deployment = this.deployments.current();
    } catch {
      deployment = null;
    }
    const interfaces = [];
    if (deployment !== null) {
      if (contractName && deployment.contracts[contractName]) {
        interfaces.push(deployment.contracts[contractName].iface);
      }
      interfaces.push(deployment.errors);
    }
    return decodeRevert(data, interfaces);
  }

  /**
   * @param {string} contractName
   * @param {string} fn
   * @param {object} revert Decoded revert.
   * @param {string} stage preflight | estimate | broadcast | mined
   * @param {object} [extra]
   * @returns {HttpError}
   */
  revertError(contractName, fn, revert, stage, extra = {}) {
    this.logger.info('tx.reverted', { contract: contractName, fn, stage, revert: revert.name, ...(extra.txHash ? { txHash: extra.txHash } : {}) });
    const name = revert.name || 'unknown reason';
    return new HttpError(409, 'CONTRACT_REVERT', `${contractName}.${fn} reverted: ${name}.`, { ...extra, revert });
  }

  /**
   * Runs the call from the signer against the latest state; a revert becomes HTTP 409.
   * @param {string} contractName
   * @param {string} fn
   * @param {string} to
   * @param {string} data
   */
  async preflight(contractName, fn, to, data) {
    try {
      await this.provider.call({ from: this.address, to, data });
    } catch (err) {
      const revertData = findRevertData(err);
      if (revertData !== null || err.code === 'CALL_EXCEPTION') {
        throw this.revertError(contractName, fn, this.decode(revertData, contractName), 'preflight');
      }
      throw rpcFailure(err);
    }
  }

  /**
   * @param {string} contractName
   * @param {string} fn
   * @param {string} to
   * @param {string} data
   * @returns {Promise<bigint>} Gas limit with headroom.
   */
  async gasLimit(contractName, fn, to, data) {
    let estimate;
    try {
      estimate = await this.provider.estimateGas({ from: this.address, to, data });
    } catch (err) {
      const revertData = findRevertData(err);
      if (revertData !== null || err.code === 'CALL_EXCEPTION') {
        throw this.revertError(contractName, fn, this.decode(revertData, contractName), 'estimate');
      }
      throw rpcFailure(err);
    }
    return estimate + (estimate * GAS_HEADROOM_PERCENT) / 100n;
  }

  /**
   * Signs and broadcasts one allow-listed call (inside the queue).
   * @param {string} contractName
   * @param {string} fn
   * @param {Array<*>} args Validated ABI arguments.
   * @returns {Promise<{txHash: string, nonce: number, from: string, contract: string, fn: string}>}
   */
  async submitLocked(contractName, fn, args) {
    for (let attempt = 1; ; attempt += 1) {
      const deployment = await this.guard(contractName);
      const { address: to, iface } = deployment.contracts[contractName];
      const data = iface.encodeFunctionData(fn, args);
      await this.preflight(contractName, fn, to, data);
      const gasLimit = await this.gasLimit(contractName, fn, to, data);

      let nonce;
      let signed;
      try {
        nonce = await this.nonces.acquire();
        const populated = await this.wallet.populateTransaction({ to, data, nonce, gasLimit, chainId: this.config.chainId });
        signed = await this.wallet.signTransaction(populated);
      } catch (err) {
        throw rpcFailure(err);
      }
      const txHash = ethers.Transaction.from(signed).hash;

      try {
        await this.provider.send('eth_sendRawTransaction', [signed]);
      } catch (err) {
        if (ALREADY_KNOWN_RE.test(messagesOf(err))) {
          // The node already holds exactly this signed transaction: it is submitted.
          this.nonces.commit(nonce, txHash);
        } else if (isNonceError(err) && attempt < MAX_NONCE_ATTEMPTS) {
          this.logger.warn('nonce.retry', { contract: contractName, fn, nonce, attempt });
          this.nonces.reset('node rejected the nonce');
          continue;
        } else if (isUnreachable(err) && !isConnectionRefused(err)) {
          // A timeout or a reset after the request left: the node may have accepted the transaction.
          // Keep the nonce as used and hand the hash back, so the caller tracks it with GET /status
          // (a duplicate retry is harmless: every POTVMS write reverts on an existing key or root).
          this.nonces.commit(nonce, txHash);
          this.logger.warn('tx.submit_uncertain', { contract: contractName, fn, txHash, nonce });
          throw new HttpError(504, 'SUBMIT_UNCERTAIN', 'The node did not confirm receipt; the transaction may still be mined. Track it with GET /status.', { txHash, nonce, from: this.address });
        } else {
          const revertData = findRevertData(err);
          if (revertData !== null) {
            throw this.revertError(contractName, fn, this.decode(revertData, contractName), 'broadcast');
          }
          if (isNonceError(err)) {
            this.nonces.reset('node rejected the nonce');
            throw new HttpError(503, 'NONCE_CONFLICT', 'The node kept rejecting the nonce (another process is using the signer key?); retry later.');
          }
          if (INSUFFICIENT_FUNDS_RE.test(messagesOf(err)) || err.code === 'INSUFFICIENT_FUNDS') {
            this.logger.error('signer.unfunded', { signer: this.address });
            throw new HttpError(503, 'SIGNER_UNFUNDED', 'The system signer cannot pay for gas; fund its address.');
          }
          throw rpcFailure(err);
        }
      }

      this.nonces.commit(nonce, txHash);
      this.logger.info('tx.submitted', { contract: contractName, fn, txHash, nonce, attempt });
      return { txHash, nonce, from: this.address, contract: contractName, fn };
    }
  }

  /**
   * Submits an allow-listed call and optionally waits for its receipt.
   * @param {string} contractName
   * @param {string} fn
   * @param {Array<*>} args Validated ABI arguments.
   * @param {{wait?: boolean}} [options]
   * @returns {Promise<object>} `{ txHash, nonce, from, contract, fn, status, blockNumber?, gasUsed? }`
   */
  async submit(contractName, fn, args, { wait = false } = {}) {
    if (!CONTRACT_NAMES.includes(contractName)) {
      throw new Error(`Unknown contract ${contractName}`);
    }
    const sent = await this.queue.run(() => this.submitLocked(contractName, fn, args));
    if (!wait) {
      return { ...sent, status: 'submitted' };
    }
    let receipt;
    try {
      receipt = await this.waitForReceipt(sent.txHash, this.config.waitTimeoutMs);
    } catch (err) {
      // The node accepted the transaction; only the wait for its receipt failed (the RPC dropped a
      // call, timed out, went away). Never answer an error without the hash once the transaction may
      // be on its way: the caller records it as submitted and the indexer (or GET /status) settles it.
      // A retry as a new transaction would revert (RootAlreadyAnchored, CertificateExists, ...) and
      // could mark a mined anchor failed.
      this.logger.warn('tx.wait_failed', { contract: contractName, fn, txHash: sent.txHash, code: rpcFailure(err).code });
      return { ...sent, status: 'pending' };
    }
    if (receipt === null) {
      return { ...sent, status: 'pending' };
    }
    const mined = { blockNumber: receipt.blockNumber, gasUsed: Number(receipt.gasUsed) };
    if (receipt.status !== 1) {
      const revert = await this.replayRevert(sent.txHash, receipt, contractName);
      throw this.revertError(contractName, fn, revert, 'mined', { ...sent, status: 'reverted', ...mined });
    }
    this.logger.info('tx.confirmed', { contract: contractName, fn, txHash: sent.txHash, blockNumber: receipt.blockNumber });
    return { ...sent, status: 'confirmed', ...mined };
  }

  /**
   * Polls for a receipt.
   * @param {string} hash
   * @param {number} timeoutMs
   * @returns {Promise<import('ethers').TransactionReceipt|null>} Null on timeout.
   */
  async waitForReceipt(hash, timeoutMs) {
    const deadline = Date.now() + timeoutMs;
    for (;;) {
      let receipt;
      try {
        receipt = await this.provider.getTransactionReceipt(hash);
      } catch (err) {
        throw rpcFailure(err);
      }
      if (receipt !== null) {
        return receipt;
      }
      if (Date.now() >= deadline) {
        return null;
      }
      await new Promise((resolve) => {
        setTimeout(resolve, Math.min(RECEIPT_POLL_MS, Math.max(0, deadline - Date.now())));
      });
    }
  }

  /**
   * Recovers the revert reason of a mined, failed transaction by replaying it against the state
   * just before its block (exact on an instamining dev chain, where each block holds one transaction).
   * @param {string} hash
   * @param {import('ethers').TransactionReceipt} receipt
   * @param {string|null} [contractName]
   * @returns {Promise<object>} Decoded revert; `name` null when it cannot be reproduced.
   */
  async replayRevert(hash, receipt, contractName = null) {
    const name = contractName || this.deployments.nameOf(receipt.to);
    let tx;
    try {
      tx = await this.provider.getTransaction(hash);
    } catch {
      tx = null;
    }
    if (tx === null) {
      return this.decode(null, name);
    }
    try {
      await this.provider.call({
        from: tx.from,
        to: tx.to,
        data: tx.data,
        value: tx.value,
        gasLimit: tx.gasLimit,
        blockTag: Math.max(0, receipt.blockNumber - 1),
      });
      return this.decode(null, name);
    } catch (err) {
      return this.decode(findRevertData(err), name);
    }
  }

  /**
   * GET /status/:txHash
   * @param {string} hash
   * @returns {Promise<object>}
   */
  async status(hash) {
    await this.assertChainId();
    try {
      const receipt = await this.provider.getTransactionReceipt(hash);
      if (receipt !== null) {
        const head = await this.provider.getBlockNumber();
        const confirmed = receipt.status === 1;
        return {
          txHash: hash,
          status: confirmed ? 'confirmed' : 'reverted',
          blockNumber: receipt.blockNumber,
          blockHash: receipt.blockHash,
          gasUsed: Number(receipt.gasUsed),
          confirmations: Math.max(0, head - receipt.blockNumber + 1),
          from: receipt.from,
          to: receipt.to,
          contract: this.deployments.nameOf(receipt.to),
          revertReason: confirmed ? null : await this.replayRevert(hash, receipt),
        };
      }
      const tx = await this.provider.getTransaction(hash);
      if (tx !== null) {
        return {
          txHash: hash,
          status: 'pending',
          blockNumber: null,
          blockHash: null,
          gasUsed: null,
          confirmations: 0,
          from: tx.from,
          to: tx.to,
          contract: this.deployments.nameOf(tx.to),
          revertReason: null,
        };
      }
      return {
        txHash: hash,
        status: 'unknown',
        blockNumber: null,
        blockHash: null,
        gasUsed: null,
        confirmations: 0,
        from: null,
        to: null,
        contract: null,
        revertReason: null,
      };
    } catch (err) {
      throw rpcFailure(err);
    }
  }

  /**
   * GET /health
   * @returns {Promise<object>} `{ ok, chainId, blockNumber, signer, deploymentMatches, … , problems[] }`
   */
  async health() {
    const out = {
      ok: false,
      chainId: null,
      blockNumber: null,
      signer: this.address,
      deploymentMatches: false,
      configuredChainId: this.config.chainId,
      developmentChain: this.config.developmentChain,
      signerIsIssuer: null,
      paused: null,
      importsSealed: null,
      problems: [],
    };
    let deployment = null;
    try {
      deployment = this.deployments.current();
    } catch {
      out.problems.push('DEPLOYMENT_UNAVAILABLE');
    }
    try {
      out.chainId = await this.rpcChainId();
      out.blockNumber = await this.provider.getBlockNumber();
    } catch (err) {
      out.problems.push(isUnreachable(err) ? 'CHAIN_UNREACHABLE' : 'CHAIN_ERROR');
      return out;
    }
    if (out.chainId !== this.config.chainId) {
      out.problems.push('CHAIN_ID_MISMATCH');
    }
    if (deployment === null) {
      return out;
    }
    try {
      const genesis = await this.genesisHash();
      let codeOk = genesis === deployment.genesisHash;
      for (const name of CONTRACT_NAMES) {
        if (!codeOk) {
          break;
        }
        codeOk = (await this.provider.getCode(deployment.contracts[name].address)) !== '0x';
      }
      out.deploymentMatches = codeOk && deployment.chainId === this.config.chainId && out.chainId === deployment.chainId;
      if (!out.deploymentMatches) {
        out.problems.push('DEPLOYMENT_MISMATCH');
        return out;
      }
      const registry = new ethers.Contract(deployment.contracts.POTVMSRegistry.address, deployment.contracts.POTVMSRegistry.abi, this.provider);
      out.signerIsIssuer = await registry.isIssuer(this.address);
      out.paused = await registry.paused();
      out.importsSealed = await registry.importsSealed();
      if (!out.signerIsIssuer) {
        out.problems.push('SIGNER_NOT_ISSUER');
      }
    } catch (err) {
      out.problems.push(isUnreachable(err) ? 'CHAIN_UNREACHABLE' : 'CHAIN_ERROR');
      return out;
    }
    out.ok = out.problems.length === 0;
    return out;
  }
}

module.exports = {
  ChainClient,
  NonceTracker,
  SerialQueue,
  isConnectionRefused,
  isNonceError,
  isUnreachable,
  messagesOf,
  rpcFailure,
};
