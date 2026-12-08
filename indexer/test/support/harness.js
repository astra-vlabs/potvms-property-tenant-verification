'use strict';

/**
 * Wires a test: a private Ganache (port 8547), the contracts deployed to it with the real deploy
 * script, a deployment.json in a temp directory, the private test database with empty chain tables,
 * and Indexer instances configured for all of that.
 */

const fs = require('fs');
const net = require('net');
const os = require('os');
const path = require('path');

const { buildConfig } = require('../../src/config');
const { Indexer } = require('../../src/indexer');
const { createMemoryLogger } = require('../../src/log');
const chain = require('./chain');
const db = require('./db');
const { startGanache } = require('./ganache');

/** Ganache flags on top of the documented command: two extra accounts (an extra issuer, a nominee). */
const GANACHE_ARGS = ['--wallet.totalAccounts', '12'];

class Harness {
  static async create(options = {}) {
    const h = new Harness();
    h.tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'potvms-indexer-'));
    h.deploymentPath = path.join(h.tmp, 'deployment.json');
    h.pool = await db.openTestPool();
    await db.resetChainTables(h.pool);
    h.ganache = await startGanache({ args: GANACHE_ARGS });
    if (options.deploy !== false) {
      await h.deploy();
    }
    return h;
  }

  /** Deploys the suite to the current Ganache and grants the demo roles. */
  async deploy({ roles = true } = {}) {
    if (this.s && this.s.provider) {
      this.s.provider.destroy();
    }
    const s = await chain.deploySuite(this.ganache.url, this.deploymentPath);
    s.a = chain.actors(s.signers);
    if (roles) {
      await chain.grantDemoRoles(s);
    }
    this.s = s;
    return s;
  }

  /** Restarts Ganache (a new genesis: a chain reset). The deployment file is left stale. */
  async restartChain() {
    if (this.s && this.s.provider) {
      this.s.provider.destroy();
    }
    await this.ganache.stop();
    this.ganache = await startGanache({ args: GANACHE_ARGS });
    this.s = null;
  }

  config(overrides = {}) {
    return buildConfig({
      CHAIN_RPC_URL: this.ganache.url,
      CHAIN_ID: '1337',
      DEPLOYMENT_PATH: this.deploymentPath,
      DB_HOST: db.TEST_DB.host,
      DB_PORT: String(db.TEST_DB.port),
      DB_NAME: db.TEST_DB.database,
      DB_USER: db.TEST_DB.user,
      DB_PASSWORD: db.TEST_DB.password,
      INDEXER_POLL_MS: '100',
      INDEXER_CONFIRMATIONS: '0',
      INDEXER_LOG_LEVEL: 'silent',
      ...overrides,
    });
  }

  /** A new Indexer (its own pool) with an in-memory logger. */
  indexer(overrides = {}, options = {}) {
    const logger = createMemoryLogger();
    const indexer = new Indexer({ config: this.config(overrides), logger, ...options });
    (this.indexers || (this.indexers = [])).push(indexer);
    return indexer;
  }

  /** Writes an indexer .env file (for CLI tests). */
  writeEnvFile(overrides = {}) {
    const vars = {
      CHAIN_RPC_URL: this.ganache.url,
      CHAIN_ID: '1337',
      DEPLOYMENT_PATH: this.deploymentPath,
      ALLOW_PRODUCTION_CHAIN: '0',
      DB_HOST: db.TEST_DB.host,
      DB_PORT: String(db.TEST_DB.port),
      DB_NAME: db.TEST_DB.database,
      DB_USER: db.TEST_DB.user,
      DB_PASSWORD: db.TEST_DB.password,
      INDEXER_POLL_MS: '100',
      INDEXER_CONFIRMATIONS: '0',
      ...overrides,
    };
    const file = path.join(this.tmp, `indexer-${Date.now()}.env`);
    fs.writeFileSync(file, `${Object.entries(vars).map(([k, v]) => `${k}=${v}`).join('\n')}\n`);
    return file;
  }

  async close() {
    for (const indexer of this.indexers || []) {
      indexer.stop();
      // eslint-disable-next-line no-await-in-loop
      await indexer.close();
    }
    if (this.s && this.s.provider) {
      this.s.provider.destroy();
    }
    if (this.ganache) {
      await this.ganache.stop();
    }
    if (this.pool) {
      await this.pool.end();
    }
    fs.rmSync(this.tmp, { recursive: true, force: true });
  }
}

/**
 * A TCP proxy in front of a service, which a test can cut (every connection dropped, new ones
 * refused) and restore: a node or database outage without touching the real server.
 */
async function startProxy(targetPort, targetHost = '127.0.0.1') {
  const sockets = new Set();
  let server = null;
  let port = 0;
  const listen = () => new Promise((resolve, reject) => {
    server = net.createServer((client) => {
      const upstream = net.connect({ port: targetPort, host: targetHost });
      sockets.add(client);
      sockets.add(upstream);
      const drop = () => {
        client.destroy();
        upstream.destroy();
        sockets.delete(client);
        sockets.delete(upstream);
      };
      client.on('error', drop);
      upstream.on('error', drop);
      client.on('close', drop);
      upstream.on('close', drop);
      client.pipe(upstream);
      upstream.pipe(client);
    });
    server.once('error', reject);
    server.listen(port, '127.0.0.1', () => {
      port = server.address().port;
      resolve();
    });
  });
  await listen();
  return {
    get port() {
      return port;
    },
    async cut() {
      // Stop accepting, then drop every open connection (keep-alive ones included); close()
      // resolves only once they are all gone.
      const closed = new Promise((resolve) => server.close(() => resolve()));
      for (const s of sockets) {
        s.destroy();
      }
      sockets.clear();
      await closed;
    },
    async restore() {
      await listen();
    },
    async close() {
      for (const s of sockets) {
        s.destroy();
      }
      if (server.listening) {
        await new Promise((resolve) => server.close(() => resolve()));
      }
    },
  };
}

/** Waits until `predicate()` resolves truthy (polling), or fails after `timeoutMs`. */
async function waitFor(predicate, { timeoutMs = 20000, intervalMs = 100, message = 'condition' } = {}) {
  const deadline = Date.now() + timeoutMs;
  for (;;) {
    // eslint-disable-next-line no-await-in-loop
    const value = await predicate();
    if (value) {
      return value;
    }
    if (Date.now() > deadline) {
      throw new Error(`Timed out waiting for ${message}`);
    }
    // eslint-disable-next-line no-await-in-loop
    await new Promise((r) => setTimeout(r, intervalMs));
  }
}

module.exports = {
  GANACHE_ARGS, Harness, startProxy, waitFor,
};
