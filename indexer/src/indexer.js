'use strict';

/**
 * The POTVMS event indexer, Path C of docs/CHAIN-ARCHITECTURE.md (§6, §12, §13).
 *
 * Every loop ("tick"):
 *  1. Probes the node: chain id (the §7 guard), head block, genesis block hash.
 *  2. Reconciles the chain identity with chain_state (one row, id = 1):
 *     - first run: stores chain id, genesis hash and deploy block; the cursor starts just before
 *       the deploy block, so the whole deployment is backfilled;
 *     - a different genesis hash (Ganache restarted or reset): in ONE transaction clears
 *       chain_events, marks anchors confirmed or submitted on the old chain, and pending ones
 *       planned for it, 'orphaned' (last_error 'chain_reset'), resets the cursor to the new deploy block (deployment.json is
 *       re-read: the contracts are redeployed) and increments reset_count;
 *     - the same genesis but a new deployment (contracts redeployed without a restart): the same,
 *       with last_error 'chain_redeployed';
 *     - the same genesis but the chain went backwards (evm_revert, a reorg): events above the last
 *       block that still matches are deleted and re-indexed (last_error 'chain_reorg'). The check
 *       compares the node's block at the cursor with chain_state.last_indexed_hash, so a fresh
 *       process (--once) notices a rewind even when the rewound blocks held no events.
 *     Until deployment.json describes the node's chain (its genesisHash), nothing is indexed.
 *  3. Indexes from the cursor to head - INDEXER_CONFIRMATIONS in ranges of at most 2000 blocks:
 *     every log of the six contracts is decoded into chain_events, idempotently on
 *     (tx_hash, log_index), in the same transaction that moves the cursor (and stores its hash).
 *  4. Settles 'submitted' chain_anchors whose transaction is mined within the indexed range
 *     (anchors.js), and returns to 'pending' those whose transaction the node has forgotten. Anchors
 *     whose transaction has indexed events go first; the rest rotate (last_checked_at).
 *  5. Writes the heartbeat and head block, so PHP can show the lag (head - last indexed), and marks
 *     the node reachable (rpc_ok_at).
 *
 * It survives node and database outages: a failed tick is retried with exponential backoff, the
 * heartbeat keeps being written while the node is down (with rpc_error_since, so PHP reports the
 * chain as unreachable and the lag as unknown rather than 0), and each outage is logged once (when it
 * starts) and once more when it ends. It never writes a domain table.
 */

const { assertChainAllowed, ConfigError } = require('./config');
const { Codes, evaluateAnchor } = require('./anchors');
const { DeploymentSource } = require('./deployment');
const { UNKNOWN_EVENT, decodeLog, decodeRevertName } = require('./decode');
const { createPool, isConnectionError, withTransaction } = require('./db');
const { createLogger } = require('./log');
const {
  JsonRpcClient, RpcError, RpcUnavailableError, displayUrl, hexToNumber, numberToHex, revertDataOf,
} = require('./rpc');
const store = require('./store');

/** Backoff ceiling after repeated failures. */
const MAX_BACKOFF_MS = 30000;

/** Ranges indexed per tick before the heartbeat and anchors get their turn. */
const MAX_RANGES_PER_TICK = 10;

/** Submitted anchors examined per tick. */
const ANCHOR_BATCH = 200;

/** Event blocks compared per step when looking for the last block a rewound chain still shares. */
const FORK_SEARCH_PAGE = 100;

/** The node's view of the chain changed while a range was being read; the next tick reconciles. */
class ChainChangedError extends Error {
  constructor(message) {
    super(message);
    this.name = 'ChainChangedError';
  }
}

/** Another writer changed chain_state between our read and our transaction; retry next tick. */
class StaleStateError extends Error {
  constructor(message) {
    super(message);
    this.name = 'StaleStateError';
  }
}

const lower = (v) => (typeof v === 'string' ? v.toLowerCase() : v);

class Indexer {
  /**
   * @param {object} options
   * @param {ReturnType<import('./config').buildConfig>} options.config
   * @param {ReturnType<typeof createLogger>} [options.logger]
   * @param {import('mysql2/promise').Pool} [options.pool] an existing pool (not closed by close())
   * @param {JsonRpcClient} [options.rpc]
   * @param {{ afterInsert?: (info: { from: number, to: number, rows: object[] }) => (void|Promise<void>) }} [options.hooks]
   *   test hooks; afterInsert runs inside the range transaction, after the events are inserted
   */
  constructor(options) {
    this.config = options.config;
    this.log = options.logger || createLogger({ level: this.config.logLevel });
    this.rpc = options.rpc || new JsonRpcClient(this.config.rpcUrl, { timeoutMs: this.config.rpcTimeoutMs });
    this.pool = options.pool || createPool(this.config.db);
    this.ownsPool = !options.pool;
    this.hooks = options.hooks || {};
    this.deployments = new DeploymentSource(this.config.deploymentPath);

    this.stopped = false;
    this.wake = null;
    /** { number, hash } of the last block this process indexed (continuity check). */
    this.lastBlock = null;
    this.continuityChecked = false;
    this.checkedFingerprint = null;
    this.outage = { rpc: null, db: null };
    this.lastErrorMessage = null;
    this.notices = new Set();
    this.stats = {
      ticks: 0, ranges: 0, eventsInserted: 0, anchorsSettled: 0, anchorsRequeued: 0, resets: 0,
    };
  }

  // ------------------------------------------------------------------------------------ loop

  /** Follows the head until stop() is called. Rejects only on a fatal (configuration) error. */
  async run() {
    this.log.info('indexer started', {
      rpc: displayUrl(this.config.rpcUrl),
      database: this.config.db.database,
      deployment: this.config.deploymentPath,
      pollMs: this.config.pollMs,
      confirmations: this.config.confirmations,
    });
    let failures = 0;
    while (!this.stopped) {
      let delay = this.config.pollMs;
      try {
        // eslint-disable-next-line no-await-in-loop
        const result = await this.tick();
        this.recovered();
        failures = 0;
        if (!result.caughtUp && !result.waiting) {
          delay = 0;
        }
      } catch (error) {
        if (error instanceof ConfigError) {
          this.log.error(`refusing to run: ${error.message}`);
          throw error;
        }
        failures += 1;
        this.reportFailure(error);
        delay = Math.min(this.config.pollMs * 2 ** Math.min(failures, 8), MAX_BACKOFF_MS);
      }
      if (delay > 0 && !this.stopped) {
        // eslint-disable-next-line no-await-in-loop
        await this.sleep(delay);
      }
    }
    this.log.info('indexer stopped', { ...this.stats });
  }

  /**
   * Indexes up to the head (minus confirmations), settles anchors, and returns (--once).
   * @param {{ retries?: number }} [options] transient failures retried before giving up
   * @returns {Promise<{ ok: boolean, reason?: string, head?: number, lastIndexedBlock?: number|null }>}
   */
  async runOnce(options = {}) {
    const retries = options.retries ?? 3;
    let failures = 0;
    for (;;) {
      try {
        // eslint-disable-next-line no-await-in-loop
        const result = await this.tick();
        this.recovered();
        if (result.waiting) {
          return { ok: false, reason: result.waiting, head: result.head, lastIndexedBlock: result.lastIndexedBlock };
        }
        if (result.caughtUp) {
          return { ok: true, head: result.head, lastIndexedBlock: result.lastIndexedBlock };
        }
      } catch (error) {
        if (error instanceof ConfigError) {
          throw error;
        }
        failures += 1;
        this.reportFailure(error);
        if (failures > retries) {
          throw error;
        }
        // eslint-disable-next-line no-await-in-loop
        await this.sleep(Math.min(this.config.pollMs * 2 ** failures, MAX_BACKOFF_MS));
      }
    }
  }

  stop() {
    this.stopped = true;
    if (this.wake) {
      this.wake();
    }
  }

  async close() {
    if (this.ownsPool) {
      await this.pool.end().catch(() => {});
    }
  }

  sleep(ms) {
    return new Promise((resolve) => {
      const timer = setTimeout(() => {
        this.wake = null;
        resolve();
      }, ms);
      this.wake = () => {
        clearTimeout(timer);
        this.wake = null;
        resolve();
      };
    });
  }

  /** Logs a failure once per outage (or once per distinct error). */
  reportFailure(error) {
    if (error instanceof RpcUnavailableError) {
      if (!this.outage.rpc) {
        this.outage.rpc = Date.now();
        this.log.warn('chain node unreachable; retrying with backoff, heartbeat continues', { error: error.message });
      }
      return;
    }
    if (isConnectionError(error)) {
      if (!this.outage.db) {
        this.outage.db = Date.now();
        this.log.warn('database unreachable; retrying with backoff', { error: error.code || error.message });
      }
      return;
    }
    if (error instanceof ChainChangedError || error instanceof StaleStateError) {
      this.log.info(`${error.message}; reconciling on the next loop`);
      return;
    }
    const message = error && error.message ? error.message : String(error);
    if (message !== this.lastErrorMessage) {
      this.lastErrorMessage = message;
      const fields = { error: message };
      if (error && error.code === 'ER_NO_SUCH_TABLE') {
        fields.hint = 'the chain tables are missing: apply migration 171 (php database/migrate.php)';
      } else if (error && error.code === 'ER_BAD_FIELD_ERROR') {
        fields.hint = 'the chain tables are out of date: apply the pending migrations (php database/migrate.php)';
      }
      this.log.error('indexing failed; retrying with backoff', fields);
    }
  }

  recovered() {
    const now = Date.now();
    if (this.outage.rpc) {
      this.log.info('chain node reachable again', { downSeconds: Math.round((now - this.outage.rpc) / 1000) });
      this.outage.rpc = null;
    }
    if (this.outage.db) {
      this.log.info('database reachable again', { downSeconds: Math.round((now - this.outage.db) / 1000) });
      this.outage.db = null;
    }
    this.lastErrorMessage = null;
  }

  /** Logs a message once until it is cleared (e.g. "waiting for deployment"). */
  notice(key, level, message, fields) {
    if (!this.notices.has(key)) {
      this.notices.add(key);
      this.log[level](message, fields);
    }
  }

  // ------------------------------------------------------------------------------------ tick

  /**
   * One pass. Resolves { caughtUp, head, lastIndexedBlock, waiting? }.
   */
  async tick() {
    this.stats.ticks += 1;
    const probe = await this.probe();
    const { chainId, genesisHash, head } = probe;
    assertChainAllowed(chainId, this.config);

    const deployment = this.deployments.get();
    const deploymentMatches = Boolean(deployment
      && deployment.chainId === chainId
      && (!deployment.genesisHash || deployment.genesisHash === genesisHash));
    const view = {
      chainId, genesisHash, head, deployment: deploymentMatches ? deployment : null,
    };

    let state = await store.getState(this.pool);
    state = await this.reconcile(state, view, probe);

    if (!view.deployment || state.deployBlock === null) {
      await store.heartbeat(this.pool, head);
      const reason = this.deployments.lastError ? this.deployments.lastError.message
        : `deployment.json describes ${deployment ? `chain ${deployment.chainId} genesis ${deployment.genesisHash}` : 'nothing'}`;
      this.notice(`waiting:${genesisHash}`, 'warn', 'waiting for a deployment.json that matches the node (redeploy the contracts)', {
        nodeGenesis: genesisHash, reason,
      });
      return {
        caughtUp: true, waiting: 'deployment', head, lastIndexedBlock: state.lastIndexedBlock,
      };
    }
    this.notices.delete(`waiting:${genesisHash}`);

    const target = head - this.config.confirmations;
    let cursor = state.lastIndexedBlock;
    let next = cursor === null ? state.deployBlock : cursor + 1;
    let ranges = 0;
    while (next <= target && ranges < MAX_RANGES_PER_TICK && !this.stopped) {
      const to = Math.min(next + this.config.blockRange - 1, target);
      // eslint-disable-next-line no-await-in-loop
      cursor = await this.indexRange(next, to, view, state);
      next = cursor + 1;
      ranges += 1;
    }

    await this.settleAnchors(view, cursor);
    await store.heartbeat(this.pool, head);
    return { caughtUp: next > target, head, lastIndexedBlock: cursor };
  }

  /** Chain id, head and genesis in one batch, plus the hash of our last indexed block. */
  async probe() {
    const calls = [
      { method: 'eth_chainId' },
      { method: 'eth_blockNumber' },
      { method: 'eth_getBlockByNumber', params: ['0x0', false] },
    ];
    if (this.lastBlock) {
      calls.push({ method: 'eth_getBlockByNumber', params: [numberToHex(this.lastBlock.number), false] });
    }
    let results;
    try {
      results = await this.rpc.batch(calls);
    } catch (error) {
      if (error instanceof RpcUnavailableError || error instanceof RpcError) {
        // The node is down: keep the heartbeat, and record the outage, so PHP can tell "indexer alive,
        // chain down" (lag unknown) from "caught up".
        await store.rpcDown(this.pool).catch((dbError) => this.reportFailure(dbError));
      }
      throw error;
    }
    const [chainIdHex, headHex, genesis, last] = results;
    if (!genesis || !genesis.hash) {
      await store.rpcDown(this.pool).catch((dbError) => this.reportFailure(dbError));
      throw new RpcUnavailableError('the node returned no genesis block');
    }
    return {
      chainId: hexToNumber(chainIdHex),
      head: hexToNumber(headHex),
      genesisHash: genesis.hash.toLowerCase(),
      lastBlockHash: this.lastBlock ? (last && last.hash ? last.hash.toLowerCase() : null) : undefined,
    };
  }

  // ------------------------------------------------------------------------------- identity

  /**
   * Brings chain_state in line with the node (first run, reset, redeploy, rewind, deployment
   * found). Returns the state to index from.
   */
  async reconcile(state, view, probe) {
    const { genesisHash, head, deployment } = view;

    if (!state || !state.genesisHash) {
      await this.firstRun(view);
      return store.getState(this.pool);
    }
    if (state.genesisHash !== genesisHash || state.chainId !== view.chainId) {
      await this.reset(Codes.CHAIN_RESET, state, view);
      return store.getState(this.pool);
    }
    if (deployment && state.deployBlock !== null && deployment.deployBlock !== state.deployBlock) {
      await this.reset(Codes.CHAIN_REDEPLOYED, state, view);
      return store.getState(this.pool);
    }
    if (deployment && this.checkedFingerprint !== deployment.fingerprint) {
      // Same deploy block: make sure the indexed events belong to these contract addresses.
      if (await store.hasForeignEvents(this.pool, deployment.addresses)) {
        await this.reset(Codes.CHAIN_REDEPLOYED, state, view);
        this.checkedFingerprint = deployment.fingerprint;
        return store.getState(this.pool);
      }
      this.checkedFingerprint = deployment.fingerprint;
    }
    if (deployment && state.deployBlock === null) {
      await withTransaction(this.pool, async (conn) => {
        const locked = await store.lockState(conn);
        if (locked.genesisHash !== genesisHash || locked.deployBlock !== null) {
          return;
        }
        await store.writeIdentity(conn, {
          chainId: view.chainId,
          genesisHash,
          deployBlock: deployment.deployBlock,
          lastIndexedBlock: deployment.deployBlock > 0 ? deployment.deployBlock - 1 : null,
          head,
          incrementReset: false,
        });
      });
      this.lastBlock = null;
      this.log.info('deployment found; indexing from its deploy block', { deployBlock: deployment.deployBlock });
      return store.getState(this.pool);
    }

    // Same chain, same deployment: did the chain go backwards under us?
    if (state.lastIndexedBlock !== null) {
      let diverged = head < state.lastIndexedBlock;
      if (!diverged && this.lastBlock && probe.lastBlockHash !== undefined) {
        diverged = probe.lastBlockHash !== this.lastBlock.hash;
      }
      if (!diverged && state.lastIndexedHash
        && !(this.lastBlock && this.lastBlock.number === state.lastIndexedBlock && this.lastBlock.hash === state.lastIndexedHash)) {
        // The persisted cursor hash (what a fresh process, or a cursor another indexer moved, relies on):
        // a rewind whose re-mined blocks held no events is invisible to the event-block check below.
        const block = await this.rpc.call('eth_getBlockByNumber', [numberToHex(state.lastIndexedBlock), false]);
        diverged = !block || lower(block.hash) !== state.lastIndexedHash;
      }
      if (!diverged && !this.continuityChecked) {
        const latest = await store.latestEventBlock(this.pool);
        if (latest && latest.number <= head) {
          const block = await this.rpc.call('eth_getBlockByNumber', [numberToHex(latest.number), false]);
          diverged = !block || lower(block.hash) !== latest.hash;
        }
      }
      this.continuityChecked = true;
      if (diverged) {
        await this.rewind(state, view);
        return store.getState(this.pool);
      }
    }
    return state;
  }

  async firstRun(view) {
    const { deployment } = view;
    let cleared = 0;
    const done = await withTransaction(this.pool, async (conn) => {
      const locked = await store.lockState(conn);
      if (locked.genesisHash) {
        return false;
      }
      // Rows without a recorded chain identity cannot be trusted to belong to this chain.
      cleared = await store.clearEvents(conn);
      await store.writeIdentity(conn, {
        chainId: view.chainId,
        genesisHash: view.genesisHash,
        deployBlock: deployment ? deployment.deployBlock : null,
        lastIndexedBlock: deployment && deployment.deployBlock > 0 ? deployment.deployBlock - 1 : null,
        head: view.head,
        incrementReset: false,
      });
      return true;
    });
    this.lastBlock = null;
    this.continuityChecked = true;
    if (done) {
      this.log.info('first run: chain identity stored; backfilling from the deploy block', {
        chainId: view.chainId,
        genesis: view.genesisHash,
        deployBlock: deployment ? deployment.deployBlock : null,
        clearedEvents: cleared,
      });
    }
  }

  /**
   * A chain reset (new genesis) or a redeploy on the same chain: clear chain_events, orphan the
   * anchors that belonged to the old chain or contracts, and restart the cursor at the new deploy
   * block, all in one transaction.
   */
  async reset(reason, state, view) {
    const { deployment } = view;
    const redeploy = reason === Codes.CHAIN_REDEPLOYED;

    // Submitted anchors are orphaned unless their transaction exists on the current chain (and,
    // after a redeploy, targets one of the current contracts). Looked up before the transaction.
    const candidates = await store.submittedForReset(this.pool, !redeploy);
    const orphanIds = [];
    if (candidates.length > 0) {
      const txs = await this.rpc.batch(candidates.map((c) => ({ method: 'eth_getTransactionByHash', params: [c.txHash] })));
      candidates.forEach((c, i) => {
        const tx = txs[i];
        const stillValid = tx && (!redeploy || (deployment && tx.to && deployment.byAddress.has(lower(tx.to))));
        if (!stillValid) {
          orphanIds.push(c.id);
        }
      });
    }

    let cleared = 0;
    let orphaned = 0;
    const done = await withTransaction(this.pool, async (conn) => {
      // Act only if chain_state is still what the decision was based on (another indexer may
      // have handled the reset already).
      const locked = await store.lockState(conn);
      if (locked.genesisHash !== state.genesisHash || locked.deployBlock !== state.deployBlock) {
        return false;
      }
      cleared = await store.clearEvents(conn);
      orphaned = redeploy
        ? await store.orphanAllConfirmed(conn, orphanIds, reason)
        : await store.orphanAnchors(conn, view.genesisHash, orphanIds, reason);
      await store.writeIdentity(conn, {
        chainId: view.chainId,
        genesisHash: view.genesisHash,
        deployBlock: deployment ? deployment.deployBlock : null,
        lastIndexedBlock: deployment && deployment.deployBlock > 0 ? deployment.deployBlock - 1 : null,
        head: view.head,
        incrementReset: true,
      });
      return true;
    });
    this.lastBlock = null;
    this.continuityChecked = true;
    if (done) {
      this.stats.resets += 1;
      this.log.warn(redeploy ? 'contracts redeployed: re-indexing cleanly' : 'chain reset detected: re-indexing cleanly', {
        previousGenesis: state.genesisHash,
        genesis: view.genesisHash,
        previousDeployBlock: state.deployBlock,
        deployBlock: deployment ? deployment.deployBlock : null,
        clearedEvents: cleared,
        orphanedAnchors: orphaned,
      });
    }
  }

  /**
   * The chain went backwards under the same genesis (evm_revert, a reorg): delete the events above
   * the last block whose hash still matches, orphan anchors confirmed above it, and re-index.
   */
  async rewind(state, view) {
    const { number: fork, hash: forkHash } = await this.findForkBlock(state, view.head);
    let deleted = 0;
    let orphaned = 0;
    await withTransaction(this.pool, async (conn) => {
      const locked = await store.lockState(conn);
      if (locked.genesisHash !== view.genesisHash || locked.deployBlock !== state.deployBlock) {
        throw new StaleStateError('chain_state changed during a rewind');
      }
      deleted = await store.deleteEventsAbove(conn, fork === null ? -1 : fork);
      orphaned = await store.orphanConfirmedAbove(conn, fork === null ? -1 : fork, Codes.CHAIN_REORG);
      await store.writeIdentity(conn, {
        chainId: view.chainId,
        genesisHash: view.genesisHash,
        deployBlock: state.deployBlock,
        lastIndexedBlock: fork,
        lastIndexedHash: forkHash,
        head: view.head,
        incrementReset: true,
      });
    });
    this.lastBlock = null;
    this.stats.resets += 1;
    this.log.warn('chain rewound under the same genesis: re-indexing from the last shared block', {
      previousLastIndexedBlock: state.lastIndexedBlock,
      forkBlock: fork,
      head: view.head,
      deletedEvents: deleted,
      orphanedAnchors: orphaned,
    });
  }

  /**
   * The newest indexed event block whose hash the node still has (or the block before deploy, hash
   * unknown), as { number, hash }.
   */
  async findForkBlock(state, head) {
    const floor = state.deployBlock > 0 ? state.deployBlock - 1 : null;
    let upper = Math.min(state.lastIndexedBlock, head);
    while (upper !== null && upper >= 0) {
      // eslint-disable-next-line no-await-in-loop
      const pairs = await store.eventBlocksAtOrBelow(this.pool, upper, FORK_SEARCH_PAGE);
      if (pairs.length === 0) {
        break;
      }
      // eslint-disable-next-line no-await-in-loop
      const blocks = await this.rpc.batch(pairs.map((p) => ({ method: 'eth_getBlockByNumber', params: [numberToHex(p.number), false] })));
      for (let i = 0; i < pairs.length; i += 1) {
        if (blocks[i] && lower(blocks[i].hash) === pairs[i].hash) {
          return { number: pairs[i].number, hash: pairs[i].hash };
        }
      }
      upper = pairs[pairs.length - 1].number - 1;
    }
    return { number: floor, hash: null };
  }

  // -------------------------------------------------------------------------------- indexing

  /**
   * Indexes blocks from..to (inclusive) and moves the cursor to `to`, in one transaction.
   * @returns {Promise<number>} the new cursor
   */
  async indexRange(from, to, view, state) {
    const { deployment } = view;
    const logs = (await this.getLogs(from, to, deployment.addresses))
      .filter((log) => !log.removed)
      .sort((a, b) => (hexToNumber(a.blockNumber) - hexToNumber(b.blockNumber)) || (hexToNumber(a.logIndex) - hexToNumber(b.logIndex)));

    const blockNumbers = [...new Set([...logs.map((l) => hexToNumber(l.blockNumber)), to])];
    const txHashes = [...new Set(logs.map((l) => lower(l.transactionHash)))];
    const results = await this.rpc.batch([
      ...blockNumbers.map((n) => ({ method: 'eth_getBlockByNumber', params: [numberToHex(n), false] })),
      ...txHashes.map((h) => ({ method: 'eth_getTransactionReceipt', params: [h] })),
    ]);
    const headers = new Map();
    blockNumbers.forEach((n, i) => {
      if (!results[i]) {
        throw new ChainChangedError(`block ${n} disappeared while indexing ${from}-${to}`);
      }
      headers.set(n, { hash: lower(results[i].hash), timestamp: hexToNumber(results[i].timestamp) });
    });
    const receipts = new Map();
    txHashes.forEach((h, i) => {
      const receipt = results[blockNumbers.length + i];
      if (!receipt) {
        throw new ChainChangedError(`receipt of ${h} disappeared while indexing ${from}-${to}`);
      }
      receipts.set(h, receipt);
    });

    const rows = [];
    for (const log of logs) {
      const blockNumber = hexToNumber(log.blockNumber);
      const header = headers.get(blockNumber);
      if (header.hash !== lower(log.blockHash)) {
        throw new ChainChangedError(`block ${blockNumber} changed while indexing ${from}-${to}`);
      }
      const decoded = decodeLog(log, deployment);
      if (!decoded) {
        continue;
      }
      if (!decoded.decoded) {
        this.notice(`unknown:${decoded.contractAddress}:${lower(log.topics[0] || '')}`, 'warn',
          'a log did not match its contract ABI (stale deployment.json?); stored as Unknown', {
            contract: decoded.contractName, topic0: lower(log.topics[0] || null), event: UNKNOWN_EVENT,
          });
      }
      const receipt = receipts.get(lower(log.transactionHash));
      rows.push({
        chainId: view.chainId,
        contractName: decoded.contractName,
        contractAddress: decoded.contractAddress,
        eventName: decoded.eventName,
        txHash: lower(log.transactionHash),
        logIndex: hexToNumber(log.logIndex),
        blockNumber,
        blockHash: header.hash,
        blockTimestamp: header.timestamp,
        txFrom: receipt.from ? lower(receipt.from) : null,
        recordKey: decoded.recordKey,
        argsJson: JSON.stringify(decoded.args),
        gasUsed: receipt.gasUsed ? hexToNumber(receipt.gasUsed) : null,
      });
    }

    let cursor = to;
    const inserted = await withTransaction(this.pool, async (conn) => {
      const locked = await store.lockState(conn);
      if (locked.genesisHash !== view.genesisHash || locked.deployBlock !== state.deployBlock) {
        throw new StaleStateError('chain_state changed while a range was being indexed');
      }
      const count = await store.insertEvents(conn, rows);
      if (this.hooks.afterInsert) {
        await this.hooks.afterInsert({ from, to, rows });
      }
      // Never move the cursor backwards (a second indexer may already be further on; its hash stays).
      cursor = locked.lastIndexedBlock !== null && locked.lastIndexedBlock > to ? locked.lastIndexedBlock : to;
      await store.advanceCursor(conn, cursor, view.head, cursor === to ? headers.get(to).hash : undefined);
      return count;
    });

    this.lastBlock = { number: to, hash: headers.get(to).hash };
    this.stats.ranges += 1;
    this.stats.eventsInserted += inserted;
    if (rows.length > 0) {
      this.log.info('indexed', {
        from, to, logs: rows.length, inserted, head: view.head,
      });
    } else {
      this.log.debug('indexed', { from, to, logs: 0, head: view.head });
    }
    return cursor;
  }

  /** eth_getLogs over from..to, halving the range when the node refuses one that is too large. */
  async getLogs(from, to, addresses) {
    try {
      return await this.rpc.call('eth_getLogs', [{ fromBlock: numberToHex(from), toBlock: numberToHex(to), address: addresses }]);
    } catch (error) {
      if (error instanceof RpcError && to > from && /too many|more than|limit|range|exceed/i.test(error.message)) {
        const mid = Math.floor((from + to) / 2);
        const left = await this.getLogs(from, mid, addresses);
        const right = await this.getLogs(mid + 1, to, addresses);
        return left.concat(right);
      }
      throw error;
    }
  }

  // --------------------------------------------------------------------------------- anchors

  /**
   * Settles submitted anchors whose transaction is mined at or below the cursor, and returns to
   * 'pending' those whose transaction the node does not know after INDEXER_SUBMIT_TIMEOUT_MINUTES.
   * At most ANCHOR_BATCH per tick, in the fair order of store.submittedAnchors; every anchor examined
   * but not settled is marked checked, so the next tick moves on to others.
   * @param {number|null} cursor last indexed block
   */
  async settleAnchors(view, cursor) {
    const anchors = await store.submittedAnchors(this.pool, ANCHOR_BATCH);
    if (anchors.length === 0) {
      return;
    }
    const receipts = await this.rpc.batch(anchors.map((a) => ({ method: 'eth_getTransactionReceipt', params: [a.txHash] })));

    const mined = [];
    const unmined = [];
    const waiting = [];
    anchors.forEach((anchor, i) => {
      const receipt = receipts[i];
      if (receipt && receipt.blockNumber) {
        const blockNumber = hexToNumber(receipt.blockNumber);
        if (cursor !== null && blockNumber <= cursor) {
          mined.push({ anchor, receipt });
        } else {
          waiting.push(anchor.id);
        }
      } else {
        unmined.push(anchor);
      }
    });
    // Examined, not settleable yet: to the back of the rotation (a requeued one leaves 'submitted' anyway).
    await store.markChecked(this.pool, [...waiting, ...unmined.map((a) => a.id)]);

    // Not mined: requeue only when the node has forgotten the transaction and it has timed out.
    const overdue = unmined.filter((a) => a.ageSeconds !== null && a.ageSeconds * 1000 >= this.config.submitTimeoutMs);
    if (overdue.length > 0) {
      const txs = await this.rpc.batch(overdue.map((a) => ({ method: 'eth_getTransactionByHash', params: [a.txHash] })));
      for (let i = 0; i < overdue.length; i += 1) {
        if (!txs[i]) {
          // eslint-disable-next-line no-await-in-loop
          if (await store.requeueAnchor(this.pool, overdue[i])) {
            this.stats.anchorsRequeued += 1;
            this.log.warn('anchor transaction unknown to the node; back to pending', {
              anchor: overdue[i].id, attempts: overdue[i].attempts + 1, lastError: Codes.TX_DROPPED,
            });
          }
        }
      }
    }
    if (mined.length === 0) {
      return;
    }

    const blockNumbers = [...new Set(mined.map((m) => hexToNumber(m.receipt.blockNumber)))];
    const details = await this.rpc.batch([
      ...mined.map((m) => ({ method: 'eth_getTransactionByHash', params: [m.anchor.txHash] })),
      ...blockNumbers.map((n) => ({ method: 'eth_getBlockByNumber', params: [numberToHex(n), false] })),
    ]);
    const blocks = new Map(blockNumbers.map((n, i) => [n, details[mined.length + i]]));

    for (let i = 0; i < mined.length; i += 1) {
      const { anchor, receipt } = mined[i];
      const tx = details[i];
      const blockNumber = hexToNumber(receipt.blockNumber);
      const block = blocks.get(blockNumber);
      if (!tx || !block || lower(block.hash) !== lower(receipt.blockHash)) {
        continue; // the chain moved under us; the next tick sees it settled or reconciles
      }
      const normalisedReceipt = {
        status: receipt.status === undefined || receipt.status === null ? 1 : hexToNumber(receipt.status),
        from: lower(receipt.from),
        to: receipt.to ? lower(receipt.to) : null,
        blockNumber,
        gasUsed: hexToNumber(receipt.gasUsed),
      };
      const normalisedTx = {
        from: lower(tx.from), to: tx.to ? lower(tx.to) : null, input: lower(tx.input || tx.data || '0x'), gas: hexToNumber(tx.gas), value: tx.value || '0x0',
      };
      /* eslint-disable no-await-in-loop */
      const revertName = normalisedReceipt.status === 1 ? null
        : await this.revertReason(normalisedTx, normalisedReceipt, view.deployment);
      // Path A: always the acting user's bound wallet, whatever signer_address says (§12 F3, §15).
      const bound = anchor.signingPath === 'A' ? await store.boundAddress(this.pool, anchor.actorUserId) : null;
      const events = await store.eventsForTx(this.pool, anchor.txHash);
      const outcome = evaluateAnchor(anchor, {
        deployment: view.deployment,
        chainId: view.chainId,
        genesisHash: view.genesisHash,
        receipt: normalisedReceipt,
        tx: normalisedTx,
        blockTimestamp: hexToNumber(block.timestamp),
        events,
        boundAddress: bound,
        revertName,
      });
      const changed = await store.settleAnchor(this.pool, anchor, outcome);
      /* eslint-enable no-await-in-loop */
      if (changed) {
        this.stats.anchorsSettled += 1;
        const fields = {
          anchor: anchor.id, contract: anchor.contractName, fn: anchor.functionName, block: blockNumber,
        };
        if (outcome.status === 'confirmed') {
          this.log.info('anchor confirmed', { ...fields, eventId: outcome.eventId });
        } else {
          this.log.warn(`anchor ${outcome.status}`, { ...fields, lastError: outcome.lastError });
        }
      }
    }
  }

  /**
   * Re-derives why a mined transaction reverted: replays it with eth_call at the parent block and
   * decodes the revert data against every POTVMS contract error. Returns an error name or a code.
   */
  async revertReason(tx, receipt, deployment) {
    if (receipt.blockNumber === 0 || !tx.to) {
      return Codes.REVERTED;
    }
    const call = {
      from: tx.from, to: tx.to, data: tx.input, gas: numberToHex(tx.gas), value: tx.value,
    };
    try {
      await this.rpc.call('eth_call', [call, numberToHex(receipt.blockNumber - 1)]);
    } catch (error) {
      if (error instanceof RpcUnavailableError) {
        throw error;
      }
      const name = decodeRevertName(revertDataOf(error), deployment.errorIface);
      if (name) {
        return name;
      }
      if (/out of gas/i.test(error.message)) {
        return Codes.OUT_OF_GAS;
      }
      return Codes.REVERTED;
    }
    // The replay succeeded, so the failure depended on the block's earlier transactions or on gas.
    return receipt.gasUsed >= tx.gas ? Codes.OUT_OF_GAS : Codes.REVERTED;
  }

  // ---------------------------------------------------------------------------------- status

  /** chain_state with the lag, for --status and the tests. */
  async status() {
    const state = await store.getState(this.pool);
    if (!state) {
      return { indexed: false };
    }
    const rows = await this.pool.query(
      'SELECT TIMESTAMPDIFF(SECOND, indexer_heartbeat_at, NOW()) AS age, TIMESTAMPDIFF(SECOND, rpc_ok_at, NOW()) AS rpc_age '
        + 'FROM chain_state WHERE id = 1',
    );
    const age = rows[0][0] ? rows[0][0].age : null;
    const rpcAge = rows[0][0] ? rows[0][0].rpc_age : null;
    const reachable = state.rpcErrorSince === null && state.rpcOkAt !== null;
    return {
      indexed: state.lastIndexedBlock !== null,
      chainId: state.chainId,
      genesisHash: state.genesisHash,
      deployBlock: state.deployBlock,
      lastIndexedBlock: state.lastIndexedBlock,
      lastIndexedHash: state.lastIndexedHash,
      headBlock: state.headBlock,
      // The head is only as fresh as the last successful probe: while the node is unreachable the lag is unknown.
      lag: reachable && state.headBlock !== null && state.lastIndexedBlock !== null
        ? Math.max(0, state.headBlock - state.lastIndexedBlock) : null,
      chainReachable: state.rpcErrorSince !== null ? false : (state.rpcOkAt !== null ? true : null),
      rpcOkAt: state.rpcOkAt,
      rpcOkAgeSeconds: rpcAge === null ? null : Number(rpcAge),
      rpcErrorSince: state.rpcErrorSince,
      heartbeatAt: state.heartbeatAt,
      heartbeatAgeSeconds: age === null ? null : Number(age),
      resetCount: state.resetCount,
      events: await store.countEvents(this.pool),
    };
  }
}

module.exports = {
  ChainChangedError, Indexer, MAX_BACKOFF_MS, StaleStateError,
};
