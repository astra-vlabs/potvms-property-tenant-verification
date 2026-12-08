'use strict';

/**
 * Docker's chain profile (docs/setup-docker.md, docs/CHAIN-ARCHITECTURE.md §19). Inside a container "127.0.0.1" is
 * the container itself, so the bridge and the dev-chain guard have an explicit container network mode:
 *  - the bridge (BRIDGE_CONTAINER_NETWORK=1) binds every interface of ITS container, accepts private-network peers
 *    and its service name as a Host header; refused outside a container, where 0.0.0.0 would be the machine's
 *    every interface; BRIDGE_HOST itself stays 127.0.0.1-only;
 *  - the guard (--host=0.0.0.0, container only) and extra Host values (--allow-host) for the service name and a
 *    re-mapped published port; the Origin rules do not change.
 * Nothing here binds 0.0.0.0 on the test machine: the positive container cases run for real in Docker.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const http = require('http');
const path = require('path');
const { spawnSync } = require('child_process');
const { ethers } = require('ethers');
const { parseConfig } = require('../src/config');
const { ConfigError } = require('../src/errors');
const { isPrivateNetwork, requestGate } = require('../src/auth');
const { startBridge } = require('../src/app');
const { silentLogger } = require('../src/logger');
const { startDevChain } = require('../scripts/dev-chain');

const { describe, before, after, it } = test;

const SECRET = 'c'.repeat(20) + '-container-network-test-secret';

const base = (overrides = {}) => ({
  CHAIN_RPC_URL: 'http://ganache:8545',
  CHAIN_ID: '1337',
  BRIDGE_SECRET: SECRET,
  BRIDGE_SIGNER_KEY: ethers.Wallet.createRandom().privateKey,
  ...overrides,
});

const inside = { inContainer: () => true };
const outside = { inContainer: () => false };

/**
 * @param {() => unknown} fn
 * @param {string} code
 */
function refuses(fn, code) {
  assert.throws(fn, (err) => err instanceof ConfigError && err.code === code, `expected ${code}`);
}

describe('the bridge configuration (container network mode)', () => {
  it('is off by default: 127.0.0.1, no private peers, no service names', () => {
    const config = parseConfig(base(), inside);
    assert.deepEqual([config.bindAddress, config.containerNetwork, [...config.containerHostnames]], ['127.0.0.1', false, []]);
  });

  it('binds the container\'s interfaces with the flag, inside a container only', () => {
    const config = parseConfig(base({ BRIDGE_CONTAINER_NETWORK: '1' }), inside);
    assert.deepEqual([config.bindAddress, config.containerNetwork, [...config.containerHostnames]], ['0.0.0.0', true, ['bridge']]);
    assert.equal(config.host, '127.0.0.1', 'BRIDGE_HOST keeps its meaning');
    refuses(() => parseConfig(base({ BRIDGE_CONTAINER_NETWORK: '1' }), outside), 'NOT_IN_CONTAINER');
  });

  it('takes service names of one DNS label, lowercased and deduplicated', () => {
    const config = parseConfig(base({ BRIDGE_CONTAINER_NETWORK: '1', BRIDGE_CONTAINER_HOSTNAMES: 'Bridge, potvms-bridge-1,bridge' }), inside);
    assert.deepEqual([...config.containerHostnames], ['bridge', 'potvms-bridge-1']);
    for (const names of ['bridge.example.com', '10.0.0.5', 'bri dge', '-bridge', ',', 'x'.repeat(64)]) {
      refuses(() => parseConfig(base({ BRIDGE_CONTAINER_NETWORK: '1', BRIDGE_CONTAINER_HOSTNAMES: names }), inside), 'INVALID_SETTING');
    }
  });

  it('refuses other flag values, and BRIDGE_HOST other than 127.0.0.1 even in the mode', () => {
    refuses(() => parseConfig(base({ BRIDGE_CONTAINER_NETWORK: 'yes' }), inside), 'INVALID_SETTING');
    refuses(() => parseConfig(base({ BRIDGE_CONTAINER_NETWORK: '1', BRIDGE_HOST: '0.0.0.0' }), inside), 'NON_LOCAL_BIND');
  });

  it('refuses at start a hand-built configuration in the mode outside a container, before binding anything', async () => {
    const forged = { ...parseConfig(base({ BRIDGE_CONTAINER_NETWORK: '1' }), inside) };
    Object.defineProperty(forged, 'secret', { value: SECRET });
    await assert.rejects(startBridge(forged, { logger: silentLogger, ...outside }), (err) => err.code === 'NOT_IN_CONTAINER');
  });
});

describe('the bridge request gate: private peers only in the mode', () => {
  it('knows the private ranges (RFC 1918, IPv4-mapped, IPv6 ULA)', () => {
    for (const ip of ['10.0.0.1', '172.16.0.1', '172.31.255.254', '192.168.1.20', '::ffff:172.18.0.3', 'fd12:3456::1', 'fc00::1']) {
      assert.equal(isPrivateNetwork(ip), true, ip);
    }
    for (const ip of ['8.8.8.8', '172.15.0.1', '172.32.0.1', '192.169.0.1', '11.0.0.1', '::ffff:8.8.8.8', '2001:db8::1', 'fe80::1', '', undefined]) {
      assert.equal(isPrivateNetwork(ip), false, String(ip));
    }
  });

  /**
   * Runs the gate for a peer address with a valid secret and Host; returns the error code or 'passed'.
   */
  function gate(remote, privatePeers) {
    let outcome = 'passed';
    const middleware = requestGate({ secret: SECRET, allowedHosts: () => new Set(['bridge:3001']), logger: silentLogger, privatePeers });
    middleware(
      { socket: { remoteAddress: remote }, headers: { host: 'bridge:3001', 'x-bridge-secret': SECRET }, method: 'GET', path: '/health' },
      {},
      (err) => {
        if (err) outcome = err.code;
      },
    );
    return outcome;
  }

  it('accepts a compose-network peer only in the container network mode', () => {
    assert.equal(gate('172.18.0.5', true), 'passed');
    assert.equal(gate('127.0.0.1', true), 'passed');
    assert.equal(gate('172.18.0.5', false), 'FORBIDDEN_REMOTE');
    assert.equal(gate('8.8.8.8', true), 'FORBIDDEN_REMOTE');
  });
});

describe('the dev-chain guard: container options', () => {
  let dev;

  before(async () => {
    dev = await startDevChain({ port: 0, allowHosts: ['ganache:8545', 'LOCALHOST:18545'] });
  });

  after(async () => {
    if (dev) await dev.close();
  });

  /** One eth_chainId with the given Host header (and Origin). */
  function chainId(host, origin) {
    return new Promise((resolve, reject) => {
      const body = JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'eth_chainId', params: [] });
      const req = http.request({
        host: '127.0.0.1',
        port: dev.port,
        method: 'POST',
        path: '/',
        setHost: false,
        headers: {
          Host: host, 'Content-Type': 'application/json', 'Content-Length': Buffer.byteLength(body), ...(origin ? { Origin: origin } : {}),
        },
      }, (res) => {
        res.resume();
        res.on('end', () => resolve(res.statusCode));
      });
      req.on('error', reject);
      req.end(body);
    });
  }

  it('accepts the extra Host values and still refuses any other name', async () => {
    assert.equal(await chainId('ganache:8545'), 200);
    assert.equal(await chainId('localhost:18545'), 200);
    assert.equal(await chainId(`127.0.0.1:${dev.port}`), 200);
    assert.equal(await chainId('evil.example:8545'), 403);
    assert.equal(await chainId('ganache:9999'), 403);
  });

  it('keeps the Origin rules on the extra Host values', async () => {
    assert.equal(await chainId('ganache:8545', 'https://evil.example'), 403);
    assert.equal(await chainId('localhost:18545', 'chrome-extension://nkbihfbeogaeaoehlefnkodbefgpgknn'), 200);
  });

  it('refuses 0.0.0.0 outside a container, any other bind address, and malformed Host values', async () => {
    await assert.rejects(startDevChain({ port: 0, host: '0.0.0.0', inContainer: () => false }), /outside a container/);
    await assert.rejects(startDevChain({ port: 0, host: '192.168.1.5', inContainer: () => true }), /not on "192.168.1.5"/);
    for (const bad of ['ganache', 'evil.example:8545', 'ganache:99999', 'http://ganache:8545', '10.0.0.5:8545']) {
      await assert.rejects(startDevChain({ port: 0, allowHosts: [bad] }), /--allow-host/, bad);
    }
  });
});

test('the bridge refuses a settings file named by --env that does not exist', () => {
  const run = spawnSync(process.execPath, [path.join(__dirname, '..', 'src', 'index.js'), '--env=does-not-exist.env'], {
    encoding: 'utf8',
    timeout: 20000,
  });
  assert.equal(run.status, 1);
  assert.match(`${run.stdout}${run.stderr}`, /ENV_FILE_MISSING/);
});
