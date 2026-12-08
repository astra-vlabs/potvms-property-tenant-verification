'use strict';

/**
 * The local development chain behind `php bin/chain-demo.php up` (docs/CHAIN-ARCHITECTURE.md §14, §15):
 * Ganache 7.9.2 with the documented settings (-d, chain 1337, shanghai), its accounts LOCKED, and in
 * front of it a loopback-only JSON-RPC guard on the CHAIN_RPC_URL port.
 *
 * Why the guard. Ganache answers every web origin with permissive CORS. On a development chain whose
 * keys are published, any web page open in the demo browser could otherwise drive the chain directly:
 * sign pause() or grantRole with the public admin key and send it raw, or call evm_increaseTime (every
 * certificate EXPIRED), evm_revert (history rewound), miner_stop. So:
 *  - the guard listens on 127.0.0.1 only, and the Host header must be 127.0.0.1:<port> or
 *    localhost:<port> (no DNS rebinding);
 *  - a request WITHOUT an Origin header passes unchanged. Browsers always send Origin on cross-origin
 *    POSTs, so these are local programs: PHP (ChainReader), the bridge, the indexer, Hardhat, seed-demo;
 *  - a request from a browser extension (MetaMask: chrome-extension://…, moz-extension://…) passes,
 *    except methods a wallet never needs: evm_*, miner_*, personal_*, debug_*, admin_*, txpool_*,
 *    eth_sendTransaction, eth_sign, eth_signTransaction, eth_signTypedData*. MetaMask signs locally and
 *    sends eth_sendRawTransaction;
 *  - every other Origin (a web page, "null") gets 403 with no CORS headers: the page learns nothing.
 * Ganache itself listens on an ephemeral loopback port under a random 256-bit path (server.rpcEndpoint);
 * every other path answers 404 without CORS, so a page that scans local ports cannot reach it either.
 * Its accounts are locked (wallet.lock): Ganache never signs with its own keys (every POTVMS tool signs
 * locally), so eth_sendTransaction fails even for a local caller.
 *
 * Residual exposure (documented in §15): local programs are trusted. Anyone who can run code on this
 * machine can call evm_* or sign with the public keys; that is what a development chain with public keys
 * is. The public keys hold no value and are refused on any chain id but 1337.
 *
 * A current clock for simulations (docs/CHAIN-E2E.md). Ganache mines only when a transaction arrives
 * (instamine), so on an idle development chain the latest block can be minutes old, and eth_call and
 * eth_estimateGas run with THAT block's timestamp as block.timestamp. A certificate issued a moment ago then
 * "is issued in the future" (CertificateRegistry InvalidValidity: the bridge's preflight refuses the issue), a
 * 30-day ZRP expiry is "more than 30 days out" (the wallet's preflight refuses the request), and a certificate
 * that expired an hour ago still reads VALID on the public verify page. A live chain produces a block every
 * few seconds, so none of this happens there. The guard therefore keeps the clock current: before it forwards
 * an eth_call or eth_estimateGas, when the latest block is from an earlier second than now, it mines one empty
 * block (upstream evm_mine, which only the guard itself reaches). Nothing else changes: no transaction, nonce or
 * balance is touched, and a clock moved ahead with evm_increaseTime (the TC34 demo) is simply ahead already.
 * startDevChain({ freshClock: false }) turns it off.
 *
 *   node bridge/scripts/dev-chain.js [--port=8545] [--db=<directory>] [--host=0.0.0.0] [--allow-host=<name:port>,…]
 * Prints one line "dev-chain listening on http://127.0.0.1:<port> (chain 1337)" when ready.
 *
 * In a container (docker-compose.yml, profile "chain"; docs/CHAIN-ARCHITECTURE.md §19) "127.0.0.1" is the
 * container itself, so the other containers and a port published to the host could never reach the guard:
 *  - --host=0.0.0.0 makes the GUARD listen on every interface of its container. It is refused outside a
 *    container (no /.dockerenv or /run/.containerenv), where it would mean every interface of the machine.
 *    Ganache itself stays on the container's loopback under its random path;
 *  - --allow-host adds Host header values: the service name other containers use (ganache:8545) and the
 *    published port when it differs from 8545 (localhost:<port>, 127.0.0.1:<port>). Each is a name of one
 *    DNS label, "localhost" or "127.0.0.1", with a port: DNS rebinding stays impossible.
 * The Origin rules above do not change: web pages are refused, wallet extensions cannot call evm_* etc.
 *
 * --db keeps the chain in that directory (Ganache database.dbPath) instead of in memory: stopping and starting
 * again with the same directory resumes the SAME chain instance (same genesis hash, blocks, contracts and
 * state), so an outage is only an outage and not a chain reset (`php bin/chain-demo.php up --persist`,
 * docs/CHAIN-E2E.md "TC35"). Without it every start is a new chain.
 */

const crypto = require('crypto');
const http = require('http');

const LOCAL_HOST = '127.0.0.1';
const CHAIN_ID = 1337;
const MAX_BODY_BYTES = 10 * 1024 * 1024;

/** Origins of browser extensions (MetaMask and friends). */
const EXTENSION_ORIGIN_RE = /^(chrome-extension|moz-extension|safari-web-extension|ms-browser-extension):\/\/[A-Za-z0-9._-]+$/;

/** Methods a wallet extension never needs; refused whenever an Origin header is present. */
const WALLET_DENIED_RE = /^(evm_|miner_|personal_|debug_|admin_|txpool_)|^eth_(sendTransaction|sign|signTransaction|signTypedData(_v\d)?)$/;

/** Methods that run against the latest block's timestamp (see "A current clock for simulations"). */
const SIMULATION_RE = /^eth_(call|estimateGas)$/;

/** --host in a container: every interface of the container (see "In a container" above). */
const CONTAINER_BIND = '0.0.0.0';

/** An extra Host header value: one DNS label (a compose service name), localhost or 127.0.0.1, and a port. */
const ALLOWED_HOST_RE = /^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?|127\.0\.0\.1):\d{1,5}$/;

/**
 * Whether this process runs inside a container (the marker files Docker and Podman create).
 * @returns {boolean}
 */
function inContainer() {
  // eslint-disable-next-line global-require
  const fs = require('fs');
  return fs.existsSync('/.dockerenv') || fs.existsSync('/run/.containerenv');
}

/**
 * Validates --allow-host values; returns them lowercased.
 * @param {string[]} hosts
 * @returns {string[]}
 */
function checkAllowedHosts(hosts) {
  const out = hosts.map((h) => String(h).trim().toLowerCase()).filter((h) => h !== '');
  const bad = out.find((h) => !ALLOWED_HOST_RE.test(h) || Number(h.slice(h.lastIndexOf(':') + 1)) > 65535);
  if (bad !== undefined) {
    throw new Error(`--allow-host takes <service name>:<port>, localhost:<port> or 127.0.0.1:<port> (got "${bad}")`);
  }
  return out;
}

/**
 * Loads Ganache, muting its notice that µWS has no binary for this Node version (it then uses Node's
 * own HTTP server).
 * @returns {typeof import('ganache')}
 */
function loadGanache() {
  const saved = { log: console.log, warn: console.warn, error: console.error };
  console.log = () => {};
  console.warn = () => {};
  console.error = () => {};
  try {
    // eslint-disable-next-line global-require
    return require('ganache');
  } finally {
    Object.assign(console, saved);
  }
}

/**
 * @param {http.ServerResponse} res
 * @param {number} status
 * @param {string} message
 * @param {object} [headers]
 */
function refuse(res, status, message, headers = {}) {
  const body = JSON.stringify({ jsonrpc: '2.0', id: null, error: { code: -32000, message } });
  res.writeHead(status, {
    'content-type': 'application/json', 'cache-control': 'no-store', 'content-length': Buffer.byteLength(body), ...headers,
  });
  res.end(body);
}

/**
 * The JSON-RPC method names of a request body, or null when it is not JSON-RPC.
 * @param {Buffer} body
 * @returns {string[]|null}
 */
function methodsOf(body) {
  let parsed;
  try {
    parsed = JSON.parse(body.toString('utf8'));
  } catch {
    return null;
  }
  const calls = Array.isArray(parsed) ? parsed : [parsed];
  if (calls.length === 0 || calls.some((c) => c === null || typeof c !== 'object' || typeof c.method !== 'string')) {
    return null;
  }
  return calls.map((c) => c.method);
}

/**
 * Starts Ganache and the guard.
 * @param {object} [options]
 * @param {number} [options.port] Guard port on 127.0.0.1 (0 = any free port).
 * @param {object} [options.ganache] Extra Ganache options (tests), merged over the documented ones.
 * @param {boolean} [options.freshClock] Mine an empty block before a simulation on a stale clock (default true).
 * @param {(event: string, fields?: object) => void} [options.log]
 * @param {string} [options.host] Guard bind address: 127.0.0.1, or 0.0.0.0 inside a container only.
 * @param {string[]} [options.allowHosts] Extra Host header values (see "In a container").
 * @param {() => boolean} [options.inContainer] Container detection (tests inject it).
 * @returns {Promise<{url: string, port: number, close: () => Promise<void>}>}
 */
async function startDevChain({
  port = 8545,
  ganache: extra = {},
  freshClock = true,
  log = () => {},
  host = LOCAL_HOST,
  allowHosts = [],
  inContainer: detectContainer = inContainer,
} = {}) {
  if (host !== LOCAL_HOST && host !== CONTAINER_BIND) {
    throw new Error(`The guard listens on ${LOCAL_HOST}, or on ${CONTAINER_BIND} inside a container; not on "${host}".`);
  }
  if (host === CONTAINER_BIND && !detectContainer()) {
    throw new Error(`Refusing to listen on ${CONTAINER_BIND} outside a container: that is every interface of this machine.`);
  }
  const extraHosts = checkAllowedHosts(allowHosts);
  const endpoint = `/${crypto.randomBytes(32).toString('hex')}`;
  const chain = loadGanache().server({
    ...extra,
    wallet: { deterministic: true, lock: true, ...(extra.wallet || {}) },
    chain: { chainId: CHAIN_ID, hardfork: 'shanghai', ...(extra.chain || {}) },
    logging: { quiet: true, ...(extra.logging || {}) },
    server: { rpcEndpoint: endpoint },
  });
  await chain.listen(0, LOCAL_HOST);
  const upstreamPort = chain.address().port;

  /** One JSON-RPC call to Ganache itself (the guard's own calls; nothing outside can reach this). */
  const upstreamCall = (method, params = []) => new Promise((resolve, reject) => {
    const payload = JSON.stringify({ jsonrpc: '2.0', id: 1, method, params });
    const req = http.request({
      host: LOCAL_HOST,
      port: upstreamPort,
      path: endpoint,
      method: 'POST',
      headers: { 'content-type': 'application/json', 'content-length': Buffer.byteLength(payload) },
    }, (up) => {
      const parts = [];
      up.on('data', (c) => parts.push(c));
      up.on('end', () => {
        try {
          const parsed = JSON.parse(Buffer.concat(parts).toString('utf8'));
          if (parsed.error) {
            reject(new Error(parsed.error.message));
          } else {
            resolve(parsed.result);
          }
        } catch (err) {
          reject(err);
        }
      });
    });
    req.on('error', reject);
    req.end(payload);
  });

  // The highest latest-block timestamp seen, so the simulations of one second ask Ganache once.
  let clockSeen = 0;
  let freshening = null;
  /** Mines one empty block when the latest block is from an earlier second than now (never throws). */
  const keepClockCurrent = () => {
    const now = Math.floor(Date.now() / 1000);
    if (!freshClock || clockSeen >= now) {
      return Promise.resolve();
    }
    if (freshening === null) {
      freshening = (async () => {
        const latest = await upstreamCall('eth_getBlockByNumber', ['latest', false]);
        clockSeen = Math.max(clockSeen, Number.parseInt(latest.timestamp, 16));
        if (clockSeen < now) {
          await upstreamCall('evm_mine', []);
          clockSeen = Math.max(clockSeen, now);
          log('clock', { mined: 'empty block', timestamp: now });
        }
      })().catch(() => {}).finally(() => {
        freshening = null;
      });
    }
    return freshening;
  };

  /** Relays one request body to Ganache and its answer back. */
  const forward = (body, res, cors) => {
    const upstream = http.request({
      host: LOCAL_HOST,
      port: upstreamPort,
      path: endpoint,
      method: 'POST',
      headers: { 'content-type': 'application/json', 'content-length': body.length },
    }, (up) => {
      // Ganache's own CORS headers are dropped: only the guard decides who may read an answer.
      res.writeHead(up.statusCode || 502, { 'content-type': up.headers['content-type'] || 'application/json', 'cache-control': 'no-store', ...cors });
      up.pipe(res);
    });
    upstream.on('error', () => refuse(res, 502, 'The development chain did not answer.', cors));
    upstream.end(body);
  };

  let allowedHosts = new Set();
  const server = http.createServer((req, res) => {
    const origin = req.headers.origin;
    const host = typeof req.headers.host === 'string' ? req.headers.host.toLowerCase() : '';
    if (!allowedHosts.has(host)) {
      log('refused', { reason: 'host' });
      refuse(res, 403, 'Unexpected Host header.');
      return;
    }
    const extension = typeof origin === 'string' && EXTENSION_ORIGIN_RE.test(origin);
    if (origin !== undefined && !extension) {
      log('refused', { reason: 'web origin' });
      refuse(res, 403, 'Web pages may not use the development chain directly; use a wallet extension.');
      return;
    }
    const cors = extension ? { 'access-control-allow-origin': origin, vary: 'Origin' } : {};
    if (req.method === 'OPTIONS') {
      res.writeHead(204, {
        ...cors, 'access-control-allow-methods': 'POST', 'access-control-allow-headers': 'content-type', 'access-control-max-age': '600',
      });
      res.end();
      return;
    }
    if (req.method !== 'POST') {
      refuse(res, 405, 'JSON-RPC over POST only.', cors);
      return;
    }
    const chunks = [];
    let size = 0;
    let tooLarge = false;
    req.on('data', (chunk) => {
      size += chunk.length;
      if (size > MAX_BODY_BYTES) {
        tooLarge = true;
        req.destroy();
        return;
      }
      chunks.push(chunk);
    });
    req.on('error', () => {});
    req.on('end', () => {
      if (tooLarge) {
        return;
      }
      const body = Buffer.concat(chunks);
      const methods = methodsOf(body);
      if (extension) {
        if (methods === null) {
          refuse(res, 400, 'Not a JSON-RPC request.', cors);
          return;
        }
        const denied = methods.find((m) => WALLET_DENIED_RE.test(m));
        if (denied !== undefined) {
          log('refused', { reason: 'method', method: denied });
          refuse(res, 403, `${denied} is not available to browser extensions on the development chain.`, cors);
          return;
        }
      }
      const simulates = methods !== null && methods.some((m) => SIMULATION_RE.test(m));
      (simulates ? keepClockCurrent() : Promise.resolve()).then(() => forward(body, res, cors));
    });
  });
  server.on('upgrade', (req, socket) => socket.destroy());

  try {
    await new Promise((resolve, reject) => {
      server.once('error', reject);
      server.listen(port, host, resolve);
    });
  } catch (err) {
    await chain.close();
    throw err;
  }
  const actual = server.address().port;
  allowedHosts = new Set([`${LOCAL_HOST}:${actual}`, `localhost:${actual}`, ...extraHosts]);

  let closed = false;
  return {
    url: `http://${LOCAL_HOST}:${actual}`,
    port: actual,
    close: async () => {
      if (closed) {
        return;
      }
      closed = true;
      await new Promise((resolve) => {
        server.close(() => resolve());
        server.closeAllConnections();
      });
      await chain.close();
    },
  };
}

async function main() {
  const arg = process.argv.find((a) => a.startsWith('--port='));
  const port = arg ? Number(arg.slice('--port='.length)) : 8545;
  if (!Number.isInteger(port) || port < 0 || port > 65535) {
    console.error('--port must be 0-65535');
    process.exitCode = 2;
    return;
  }
  const dbArg = process.argv.find((a) => a.startsWith('--db='));
  const dbPath = dbArg ? dbArg.slice('--db='.length) : '';
  if (dbArg && dbPath === '') {
    console.error('--db needs a directory');
    process.exitCode = 2;
    return;
  }
  if (dbPath !== '') {
    // eslint-disable-next-line global-require
    require('fs').mkdirSync(dbPath, { recursive: true });
  }
  const hostArg = process.argv.find((a) => a.startsWith('--host='));
  const host = hostArg ? hostArg.slice('--host='.length) : LOCAL_HOST;
  const allowHosts = process.argv.filter((a) => a.startsWith('--allow-host='))
    .flatMap((a) => a.slice('--allow-host='.length).split(','));
  const log = (event, fields = {}) => console.log(JSON.stringify({ ts: new Date().toISOString(), event, ...fields }));
  const dev = await startDevChain({ port, log, host, allowHosts, ganache: dbPath === '' ? {} : { database: { dbPath } } });
  console.log('=== DEVELOPMENT CHAIN 1337: public Ganache test keys, no real value. Accounts locked; browser pages refused. ===');
  console.log(`dev-chain listening on ${dev.url} (chain ${CHAIN_ID})${dbPath === '' ? ', in memory' : `, persisted in ${dbPath}`}`
    + `${host === CONTAINER_BIND ? `; container network: every interface of this container, Host also ${allowHosts.join(', ') || '(none extra)'}` : ''}`);
  const stop = () => {
    dev.close().finally(() => process.exit(0));
  };
  process.on('SIGINT', stop);
  process.on('SIGTERM', stop);
}

if (require.main === module) {
  main().catch((err) => {
    console.error(`dev-chain failed to start: ${err && err.message ? err.message : err}`);
    process.exitCode = 1;
  });
}

module.exports = { EXTENSION_ORIGIN_RE, SIMULATION_RE, WALLET_DENIED_RE, startDevChain };
