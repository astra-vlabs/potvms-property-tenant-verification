'use strict';

/**
 * Failure handling (docs/CHAIN-ARCHITECTURE.md §7, TC35): the startup guard against the live RPC,
 * a degraded start while the chain is down, nonce recovery (another process using the signer key, a
 * nonce the node rejects, a Ganache restart), and the runtime chain-id guard. Ganache runs in-process
 * on port 8546 and is restarted on the same port to simulate `Ctrl+C; npx ganache -d` mid-demo.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs');
const http = require('http');
const net = require('net');
const path = require('path');
const { ethers } = require('ethers');
const { startGanache, DEMO_ADDRESSES } = require('./helpers/ganache');
const { deploySuite, tempDir, writeDeployment, contractsFor } = require('./helpers/deploy');
const { makeConfig, startTestBridge } = require('./helpers/bridge');
const { startBridge } = require('../src/app');
const { NonceTracker } = require('../src/chain');
const { silentLogger } = require('../src/logger');
const keys = require('./helpers/keys');

const { describe, before, after, it } = test;

let dir;

before(() => {
  dir = tempDir();
});

after(() => {
  fs.rmSync(dir, { recursive: true, force: true });
});

/** @returns {Promise<number>} A TCP port nothing listens on. */
function closedPort() {
  return new Promise((resolve, reject) => {
    const server = net.createServer();
    server.once('error', reject);
    server.listen(0, '127.0.0.1', () => {
      const { port } = server.address();
      server.close(() => resolve(port));
    });
  });
}

/**
 * Starts a chain and deploys the suite with Ganache key 0.
 * @param {{chainId?: number}} [options]
 * @returns {Promise<{chain: object, deployment: object, file: string}>}
 */
async function chainWithDeployment({ chainId = 1337, file = path.join(dir, `deployment-${chainId}.json`) } = {}) {
  const chain = await startGanache({ chainId });
  const deployment = await deploySuite(new ethers.Wallet(chain.keys[0], chain.provider));
  writeDeployment(deployment, file);
  return { chain, deployment, file };
}

/**
 * @param {Promise<*>} promise
 * @param {string} code
 */
async function refusesToStart(promise, code) {
  await assert.rejects(promise, (err) => {
    assert.equal(err.name, 'ConfigError', err.stack);
    assert.equal(err.code, code, err.message);
    return true;
  });
}

describe('startup guard against the files and the live RPC', () => {
  let chain;
  let file;

  before(async () => {
    ({ chain, file } = await chainWithDeployment());
  });

  after(async () => {
    await chain.close();
  });

  it('refuses a missing or unreadable deployment.json', async () => {
    const base = { CHAIN_RPC_URL: chain.url, BRIDGE_SIGNER_KEY: chain.keys[0] };
    await refusesToStart(startBridge(makeConfig({ ...base, DEPLOYMENT_PATH: path.join(dir, 'missing.json') }), { logger: silentLogger }), 'DEPLOYMENT_UNAVAILABLE');
    const broken = path.join(dir, 'broken.json');
    fs.writeFileSync(broken, '{"chainId": 1337, "contracts": ');
    await refusesToStart(startBridge(makeConfig({ ...base, DEPLOYMENT_PATH: broken }), { logger: silentLogger }), 'DEPLOYMENT_UNAVAILABLE');
  });

  it('refuses a deployment.json written for another chain id', async () => {
    const other = path.join(dir, 'other-chain.json');
    writeDeployment({ ...JSON.parse(fs.readFileSync(file, 'utf8')), chainId: 31337 }, other);
    await refusesToStart(
      startBridge(makeConfig({ CHAIN_RPC_URL: chain.url, BRIDGE_SIGNER_KEY: chain.keys[0], DEPLOYMENT_PATH: other }), { logger: silentLogger }),
      'DEPLOYMENT_CHAIN_MISMATCH',
    );
  });

  it('refuses ABIs that no longer match the allow-list, at startup and when deployment.json is rewritten', async () => {
    const base = { CHAIN_RPC_URL: chain.url, BRIDGE_SIGNER_KEY: chain.keys[0] };
    const original = JSON.parse(fs.readFileSync(file, 'utf8'));
    const changed = structuredClone(original);
    changed.contracts.InvestigativeAccess.abi = changed.contracts.InvestigativeAccess.abi.filter((item) => item.name !== 'expire');
    const bad = writeDeployment(changed, path.join(dir, 'abi-mismatch.json'));
    await refusesToStart(startBridge(makeConfig({ ...base, DEPLOYMENT_PATH: bad }), { logger: silentLogger }), 'ALLOWLIST_ABI_MISMATCH');

    const live = writeDeployment(original, path.join(dir, 'abi-reload.json'));
    const harness = await startTestBridge({ ...base, DEPLOYMENT_PATH: live });
    try {
      assert.equal((await harness.request('GET', '/health')).body.ok, true);
      writeDeployment(changed, live);
      const res = await harness.request('POST', '/call/InvestigativeAccess/expire', { args: [keys.commitment('x')] });
      assert.equal(res.status, 503);
      assert.equal(res.body.error, 'DEPLOYMENT_UNAVAILABLE');
      assert.match(res.body.message, /allow-list/);
      assert.deepEqual((await harness.request('GET', '/health')).body.problems.slice(0, 1), ['DEPLOYMENT_UNAVAILABLE']);
      writeDeployment(original, live);
      assert.equal((await harness.request('GET', '/health')).body.ok, true, 'a valid file is picked up again');
    } finally {
      await harness.close();
    }
  });

  it('refuses to start when the RPC reports a chain id other than CHAIN_ID', async () => {
    const forged = path.join(dir, 'forged-1338.json');
    writeDeployment({ ...JSON.parse(fs.readFileSync(file, 'utf8')), chainId: 1338 }, forged);
    await refusesToStart(startBridge(makeConfig({
      CHAIN_RPC_URL: chain.url,
      CHAIN_ID: '1338',
      ALLOW_PRODUCTION_CHAIN: '1',
      BRIDGE_SIGNER_KEY: ethers.Wallet.createRandom().privateKey,
      DEPLOYMENT_PATH: forged,
    }), { logger: silentLogger }), 'CHAIN_ID_MISMATCH');
  });

  it('refuses a non-local bind even when handed a hand-built configuration', async () => {
    const good = makeConfig({ CHAIN_RPC_URL: chain.url, BRIDGE_SIGNER_KEY: chain.keys[0], DEPLOYMENT_PATH: file });
    const forged = { ...good, host: '0.0.0.0' };
    Object.defineProperty(forged, 'secret', { value: good.secret });
    Object.defineProperty(forged, 'signerKey', { value: good.signerKey });
    await refusesToStart(startBridge(forged, { logger: silentLogger }), 'NON_LOCAL_BIND');
  });

  it('starts on a matching chain and listens on 127.0.0.1 only', async () => {
    const harness = await startTestBridge({ CHAIN_RPC_URL: chain.url, BRIDGE_SIGNER_KEY: chain.keys[0], DEPLOYMENT_PATH: file });
    try {
      assert.equal(harness.bridge.server.address().address, '127.0.0.1');
      assert.equal((await harness.request('GET', '/health')).body.ok, true);
      const started = harness.events('bridge.started');
      assert.equal(started.length, 1);
      assert.equal(started[0].rpcReachable, true);
      assert.equal(started[0].signer, DEMO_ADDRESSES[0]);
    } finally {
      await harness.close();
    }
  });
});

describe('chain unreachable: degraded start, honest 503s (TC35)', () => {
  it('starts, reports CHAIN_UNREACHABLE, refuses writes and status, still recovers signatures', async () => {
    const { chain, file } = await chainWithDeployment({ file: path.join(dir, 'degraded.json') });
    await chain.close();
    const port = await closedPort();
    const harness = await startTestBridge({ CHAIN_RPC_URL: `http://127.0.0.1:${port}`, BRIDGE_SIGNER_KEY: chain.keys[0], DEPLOYMENT_PATH: file });
    try {
      assert.equal(harness.events('chain.unreachable_at_startup').length, 1);
      const health = await harness.request('GET', '/health');
      assert.equal(health.status, 503);
      assert.equal(health.body.ok, false);
      assert.deepEqual(health.body.problems, ['CHAIN_UNREACHABLE']);
      assert.equal(health.body.signer, DEMO_ADDRESSES[0]);

      const write = await harness.request('POST', '/anchor/batch', { root: keys.commitment('r'), fromSeq: 1, toSeq: 1, count: 1 });
      assert.equal(write.status, 503);
      assert.equal(write.body.error, 'CHAIN_UNREACHABLE');
      const status = await harness.request('GET', `/status/${keys.commitment('tx')}`);
      assert.equal(status.status, 503);
      assert.equal(status.body.error, 'CHAIN_UNREACHABLE');

      const wallet = ethers.Wallet.createRandom();
      const signature = await wallet.signMessage('bind me');
      const recovered = await harness.request('POST', '/recover', { message: 'bind me', signature });
      assert.equal(recovered.status, 200);
      assert.equal(recovered.body.address, wallet.address);
    } finally {
      await harness.close();
    }
  });
});

describe('nonce recovery and chain restarts', () => {
  let chain;
  let deployment;
  let file;
  let harness;

  before(async () => {
    ({ chain, deployment, file } = await chainWithDeployment({ file: path.join(dir, 'restart.json') }));
    harness = await startTestBridge({ CHAIN_RPC_URL: chain.url, BRIDGE_SIGNER_KEY: chain.keys[0], DEPLOYMENT_PATH: file });
  });

  after(async () => {
    await harness.close();
    await chain.close();
  });

  const commit = (label, query = '') => harness.request('POST', `/call/POTVMSRegistry/commitInstitution${query}`, {
    args: [keys.institutionKey(label), keys.commitment(label)],
  });

  it('follows the node when another process uses the signer key between submissions', async () => {
    const first = await commit('ext-1', '?wait=1');
    assert.equal(first.status, 200, JSON.stringify(first.body));
    const admin = new ethers.Wallet(chain.keys[0], chain.provider);
    const outside = await contractsFor(deployment, admin).POTVMSRegistry.commitInstitution(keys.institutionKey('outside'), keys.commitment('outside'));
    await outside.wait();
    assert.equal(outside.nonce, first.body.nonce + 1);
    const next = await commit('ext-2', '?wait=1');
    assert.equal(next.status, 200, JSON.stringify(next.body));
    assert.equal(next.body.nonce, outside.nonce + 1);
  });

  it('retries with a fresh nonce when the node rejects a stale one', async () => {
    /** Hands out one stale nonce, as if another process had just used it. */
    class StaleOnce extends NonceTracker {
      async acquire() {
        const n = await super.acquire();
        if (!this.staleDone && n > 0) {
          this.staleDone = true;
          return n - 1;
        }
        return n;
      }
    }
    const stale = await startTestBridge(
      { CHAIN_RPC_URL: chain.url, BRIDGE_SIGNER_KEY: chain.keys[0], DEPLOYMENT_PATH: file },
      { nonceTrackerFactory: (p, a, l) => new StaleOnce(p, a, l) },
    );
    try {
      const expected = await chain.provider.getTransactionCount(DEMO_ADDRESSES[0], 'latest');
      const res = await stale.request('POST', '/call/POTVMSRegistry/commitInstitution?wait=1', { args: [keys.institutionKey('stale'), keys.commitment('stale')] });
      assert.equal(res.status, 200, JSON.stringify(res.body));
      assert.equal(res.body.nonce, expected);
      const retries = stale.events('nonce.retry');
      assert.equal(retries.length, 1);
      assert.equal(retries[0].nonce, expected - 1);
      assert.equal(stale.events('nonce.reset').length, 1);
    } finally {
      await stale.close();
    }
  });

  it('survives a Ganache restart: 503 while down, DEPLOYMENT_MISMATCH until redeployed, then the node nonce', async () => {
    for (let i = 0; i < 3; i += 1) {
      assert.equal((await commit(`pre-restart-${i}`)).status, 202);
    }
    const nonceBefore = await chain.provider.getTransactionCount(DEMO_ADDRESSES[0], 'latest');
    assert.ok(nonceBefore > 10);
    const oldGenesis = deployment.genesisHash;

    await chain.close();
    const down = await commit('while-down');
    assert.equal(down.status, 503);
    assert.equal(down.body.error, 'CHAIN_UNREACHABLE');
    assert.equal((await harness.request('GET', '/health')).body.problems[0], 'CHAIN_UNREACHABLE');

    // Ganache is back, fresh: new genesis, empty state, the signer's nonce is 0 again.
    chain = await startGanache();
    const health = await harness.request('GET', '/health');
    assert.equal(health.status, 503);
    assert.equal(health.body.deploymentMatches, false);
    assert.deepEqual(health.body.problems, ['DEPLOYMENT_MISMATCH']);
    const stale = await commit('before-redeploy');
    assert.equal(stale.status, 503, 'never sign against addresses that hold no code on the new chain');
    assert.equal(stale.body.error, 'DEPLOYMENT_MISMATCH');
    assert.equal(await chain.provider.getTransactionCount(DEMO_ADDRESSES[0], 'latest'), 0, 'nothing was sent');

    // Redeploy (6 transactions from the same key) and rewrite deployment.json: the bridge follows.
    deployment = await deploySuite(new ethers.Wallet(chain.keys[0], chain.provider));
    assert.notEqual(deployment.genesisHash, oldGenesis);
    writeDeployment(deployment, file);
    const res = await harness.request('POST', '/grant-role?wait=1', {
      address: DEMO_ADDRESSES[4], role: 'TENANT', institutionKey: ethers.ZeroHash, accessLevel: 0, binding: await keys.bindingFor(new ethers.Wallet(chain.keys[4])),
    });
    assert.equal(res.status, 200, JSON.stringify(res.body));
    assert.equal(res.body.nonce, 6, 'the nonce restarts from the node, not from the old local count');
    assert.equal((await chain.provider.getTransaction(res.body.txHash)).nonce, 6);
    assert.ok(harness.events('chain.reset_detected').length >= 1);
    assert.ok(harness.events('nonce.resync').length + harness.events('nonce.reset').length >= 1);
    assert.equal((await harness.request('GET', '/health')).body.ok, true);
    assert.equal((await commit('after-redeploy', '?wait=1')).body.nonce, 7);
  });

  it('refuses to sign or report when the node turns out to be another chain id', async () => {
    await chain.close();
    chain = await startGanache({ chainId: 1338 });
    const write = await commit('wrong-chain');
    assert.equal(write.status, 503);
    assert.equal(write.body.error, 'CHAIN_ID_MISMATCH');
    const status = await harness.request('GET', `/status/${keys.commitment('any')}`);
    assert.equal(status.status, 503);
    assert.equal(status.body.error, 'CHAIN_ID_MISMATCH');
    const health = await harness.request('GET', '/health');
    assert.equal(health.status, 503);
    assert.equal(health.body.chainId, 1338);
    assert.ok(health.body.problems.includes('CHAIN_ID_MISMATCH'));
    assert.equal(await chain.provider.getTransactionCount(DEMO_ADDRESSES[0], 'latest'), 0, 'nothing was signed');
    assert.ok(harness.events('chain.id_mismatch').length >= 1);

    await refusesToStart(
      startBridge(makeConfig({ CHAIN_RPC_URL: chain.url, BRIDGE_SIGNER_KEY: chain.keys[0], DEPLOYMENT_PATH: file }), { logger: silentLogger }),
      'CHAIN_ID_MISMATCH',
    );
  });

  it('with ALLOW_PRODUCTION_CHAIN=1 accepts another chain id, but only with a non-public key', async () => {
    const prodFile = path.join(dir, 'deployment-1338.json');
    writeDeployment(await deploySuite(new ethers.Wallet(chain.keys[0], chain.provider)), prodFile);
    const vars = { CHAIN_RPC_URL: chain.url, CHAIN_ID: '1338', ALLOW_PRODUCTION_CHAIN: '1', DEPLOYMENT_PATH: prodFile };
    assert.throws(() => makeConfig({ ...vars, BRIDGE_SIGNER_KEY: chain.keys[0] }), (err) => err.code === 'PUBLIC_KEY_ON_PRODUCTION_CHAIN');

    const signer = ethers.Wallet.createRandom();
    const prod = await startTestBridge({ ...vars, BRIDGE_SIGNER_KEY: signer.privateKey });
    try {
      assert.equal(prod.events('chain.development').length, 0, 'no dev banner off chain 1337');
      const health = await prod.request('GET', '/health');
      assert.equal(health.body.chainId, 1338);
      assert.equal(health.body.developmentChain, false);
      assert.equal(health.body.deploymentMatches, true);
      assert.equal(health.body.signerIsIssuer, false);
      assert.deepEqual(health.body.problems, ['SIGNER_NOT_ISSUER']);
      const res = await prod.request('POST', '/anchor/batch', { root: keys.commitment('prod'), fromSeq: 1, toSeq: 1, count: 1 });
      assert.equal(res.status, 409);
      assert.equal(res.body.revert.name, 'NotIssuer');
      assert.deepEqual(res.body.revert.args, { caller: signer.address });
    } finally {
      await prod.close();
    }
  });
});

/**
 * A JSON-RPC proxy in front of Ganache that can make chosen methods fail as a dropped connection (the
 * socket is destroyed before any answer), e.g. only eth_getTransactionReceipt.
 * @param {string} target Ganache's URL.
 * @returns {Promise<{url: string, fail: Set<string>, close: () => Promise<void>}>}
 */
async function faultProxy(target) {
  const fail = new Set();
  const server = http.createServer((req, res) => {
    const chunks = [];
    req.on('data', (c) => chunks.push(c));
    req.on('end', () => {
      const body = Buffer.concat(chunks);
      let methods = [];
      try {
        const parsed = JSON.parse(body.toString('utf8'));
        methods = (Array.isArray(parsed) ? parsed : [parsed]).map((c) => c && c.method);
      } catch {
        methods = [];
      }
      if (methods.some((m) => fail.has(m))) {
        req.socket.destroy();
        return;
      }
      const upstream = http.request(target, { method: 'POST', headers: { 'content-type': 'application/json' } }, (up) => {
        res.writeHead(up.statusCode, { 'content-type': up.headers['content-type'] || 'application/json' });
        up.pipe(res);
      });
      upstream.on('error', () => req.socket.destroy());
      upstream.end(body);
    });
  });
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  return {
    url: `http://127.0.0.1:${server.address().port}`,
    fail,
    close: () => new Promise((resolve) => {
      server.close(() => resolve());
      server.closeAllConnections();
    }),
  };
}

describe('a lost receipt never loses a mined transaction (review F2)', () => {
  let chain;
  let deployment;
  let proxy;
  let harness;

  before(async () => {
    let file;
    ({ chain, deployment, file } = await chainWithDeployment({ file: path.join(dir, 'lost-receipt.json') }));
    proxy = await faultProxy(chain.url);
    harness = await startTestBridge({ CHAIN_RPC_URL: proxy.url, BRIDGE_SIGNER_KEY: chain.keys[0], DEPLOYMENT_PATH: file });
  });

  after(async () => {
    await harness.close();
    await proxy.close();
    await chain.close();
  });

  it('answers 202 pending WITH the hash when ?wait=1 cannot read the receipt, and the batch is on chain', async () => {
    const anchor = contractsFor(deployment, chain.provider).AuditAnchor;
    const nextSeq = Number(await anchor.nextSeq());
    const root = keys.commitment('lost-receipt');
    proxy.fail.add('eth_getTransactionReceipt');
    const res = await harness.request('POST', '/anchor/batch?wait=1', {
      root, fromSeq: nextSeq, toSeq: nextSeq + 3, count: 4,
    });
    assert.equal(res.status, 202, JSON.stringify(res.body));
    assert.equal(res.body.status, 'pending');
    assert.match(res.body.txHash, /^0x[0-9a-f]{64}$/, 'the hash is never withheld once the node may have the transaction');
    assert.equal(res.body.from, DEMO_ADDRESSES[0]);
    assert.equal(harness.events('tx.wait_failed').length, 1);

    // The chain has it: recording the hash lets the indexer settle the anchor, where a retry would revert.
    const mined = await chain.provider.getTransactionReceipt(res.body.txHash);
    assert.equal(mined.status, 1);
    assert.equal(Number(await anchor.nextSeq()), nextSeq + 4);
    proxy.fail.clear();
    const retry = await harness.request('POST', '/anchor/batch?wait=1', {
      root, fromSeq: nextSeq, toSeq: nextSeq + 3, count: 4,
    });
    assert.equal(retry.status, 409);
    assert.equal(retry.body.revert.name, 'RootAlreadyAnchored');
    const status = await harness.request('GET', `/status/${res.body.txHash}`);
    assert.equal(status.body.status, 'confirmed');
  });
});
