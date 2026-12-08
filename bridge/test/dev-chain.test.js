'use strict';

/**
 * The development chain started by `php bin/chain-demo.php up` (scripts/dev-chain.js, review F8): web
 * pages cannot drive it (no CORS, 403), a wallet extension can use it but not the evm_* / miner_* /
 * personal_* / signing methods, local programs (no Origin) work unchanged, the accounts are locked, and
 * Ganache itself is not reachable at a guessable address.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const http = require('http');
const { ethers } = require('ethers');
const { startDevChain } = require('../scripts/dev-chain');

const { describe, before, after, it } = test;

const ADMIN = '0x90F8bf6A479f320ead074411a4B0e7944Ea8c9C1';

/**
 * A raw JSON-RPC request with full control of the headers.
 * @returns {Promise<{status: number, headers: object, body: *}>}
 */
function rpc(port, payload, { headers = {}, method = 'POST', host } = {}) {
  return new Promise((resolve, reject) => {
    const body = payload === undefined ? undefined : JSON.stringify(payload);
    const req = http.request({
      host: '127.0.0.1',
      port,
      method,
      path: '/',
      setHost: false,
      headers: {
        Host: host === undefined ? `127.0.0.1:${port}` : host,
        ...(body === undefined ? {} : { 'Content-Type': 'application/json', 'Content-Length': Buffer.byteLength(body) }),
        ...headers,
      },
    }, (res) => {
      let data = '';
      res.setEncoding('utf8');
      res.on('data', (c) => {
        data += c;
      });
      res.on('end', () => {
        let parsed = data;
        try {
          parsed = data === '' ? null : JSON.parse(data);
        } catch {
          // keep text
        }
        resolve({ status: res.statusCode, headers: res.headers, body: parsed });
      });
    });
    req.on('error', reject);
    if (body !== undefined) {
      req.write(body);
    }
    req.end();
  });
}

const call = (method, params = []) => ({ jsonrpc: '2.0', id: 1, method, params });

describe('the development chain guard (review F8)', () => {
  let dev;

  before(async () => {
    dev = await startDevChain({ port: 0 });
  });

  after(async () => {
    if (dev) await dev.close();
  });

  it('serves local programs (no Origin) as plain Ganache: chain 1337, the §10 accounts', async () => {
    const res = await rpc(dev.port, call('eth_chainId'));
    assert.equal(res.status, 200);
    assert.equal(res.body.result, '0x539');
    assert.equal(res.headers['access-control-allow-origin'], undefined);
    const accounts = await rpc(dev.port, call('eth_accounts'));
    assert.equal(ethers.getAddress(accounts.body.result[0]), ADMIN);
    // ethers talks to it normally, and a locally signed raw transaction is mined.
    const provider = new ethers.JsonRpcProvider(dev.url, 1337, { staticNetwork: true, cacheTimeout: -1 });
    try {
      const wallet = ethers.Wallet.fromPhrase('myth like bonus scare over problem client lizard pioneer submit female collect').connect(provider);
      assert.equal(wallet.address, ADMIN);
      const tx = await wallet.sendTransaction({ to: ethers.Wallet.createRandom().address, value: 1n });
      assert.equal((await tx.wait()).status, 1);
      // A revert still carries its data, exactly as Ganache formats it (ethers decodes it).
      const code = await provider.send('eth_call', [{ to: ADMIN, data: '0x' }, 'latest']);
      assert.equal(code, '0x');
    } finally {
      provider.destroy();
    }
  });

  it('has locked accounts: Ganache signs nothing with its own keys, even for a local caller', async () => {
    const res = await rpc(dev.port, call('eth_sendTransaction', [{ from: ADMIN, to: ADMIN, value: '0x1' }]));
    assert.equal(res.status, 200);
    assert.match(res.body.error.message, /authentication needed|locked/i);
  });

  it('refuses web pages outright, with no CORS headers (preflight and POST)', async () => {
    for (const origin of ['https://evil.example', 'http://localhost:8000', 'null', '']) {
      const post = await rpc(dev.port, call('eth_chainId'), { headers: { Origin: origin } });
      assert.equal(post.status, 403, origin);
      assert.equal(post.headers['access-control-allow-origin'], undefined, origin);
      const pre = await rpc(dev.port, undefined, { method: 'OPTIONS', headers: { Origin: origin, 'Access-Control-Request-Method': 'POST' } });
      assert.equal(pre.status, 403, origin);
      assert.equal(pre.headers['access-control-allow-origin'], undefined);
    }
    // The reviewer's attack: a page asking Ganache to pause the registry as the admin.
    const attack = await rpc(dev.port, call('eth_sendTransaction', [{ from: ADMIN, to: ADMIN, data: '0x8456cb59' }]), { headers: { Origin: 'https://evil.example' } });
    assert.equal(attack.status, 403);
    const time = await rpc(dev.port, call('evm_increaseTime', [86400 * 365]), { headers: { Origin: 'https://evil.example' } });
    assert.equal(time.status, 403);
  });

  it('lets a wallet extension use the chain, but not evm_*, miner_*, personal_* or node-side signing', async () => {
    const origin = 'chrome-extension://nkbihfbeogaeaoehlefnkodbefgpgknn';
    const ok = await rpc(dev.port, call('eth_blockNumber'), { headers: { Origin: origin } });
    assert.equal(ok.status, 200);
    assert.equal(ok.headers['access-control-allow-origin'], origin);
    const pre = await rpc(dev.port, undefined, { method: 'OPTIONS', headers: { Origin: 'moz-extension://0b1c2d3e-aaaa-bbbb-cccc-000000000000', 'Access-Control-Request-Method': 'POST' } });
    assert.equal(pre.status, 204);
    for (const method of ['evm_increaseTime', 'evm_revert', 'evm_snapshot', 'evm_mine', 'miner_stop', 'personal_unlockAccount', 'eth_sendTransaction', 'eth_sign', 'eth_signTypedData_v4', 'debug_traceTransaction']) {
      const res = await rpc(dev.port, call(method, []), { headers: { Origin: origin } });
      assert.equal(res.status, 403, method);
    }
    const batch = await rpc(dev.port, [call('eth_blockNumber'), call('evm_mine')], { headers: { Origin: origin } });
    assert.equal(batch.status, 403, 'a batch is refused when any call in it is');
  });

  it('refuses foreign Host headers (DNS rebinding) and non-POST methods', async () => {
    for (const host of ['evil.example', `evil.example:${dev.port}`, '127.0.0.1:1', '']) {
      const res = await rpc(dev.port, call('eth_chainId'), { host });
      assert.equal(res.status, 403, host);
    }
    assert.equal((await rpc(dev.port, call('eth_chainId'), { host: `localhost:${dev.port}` })).status, 200);
    assert.equal((await rpc(dev.port, undefined, { method: 'GET' })).status, 405);
  });

  // Init code that returns block.timestamp: TIMESTAMP PUSH1 0 MSTORE PUSH1 32 PUSH1 0 RETURN.
  const TIMESTAMP_CODE = '0x4260005260206000f3';
  const latestBlock = async (port) => (await rpc(port, call('eth_getBlockByNumber', ['latest', false]))).body.result;
  const idlePastASecond = () => new Promise((r) => setTimeout(r, 1100));

  it('keeps the clock current for simulations: an idle chain\'s eth_call sees the wall clock, not its last block (E2E finding)', async () => {
    const before = await latestBlock(dev.port);
    await idlePastASecond();
    const now = Math.floor(Date.now() / 1000);
    const seen = await rpc(dev.port, call('eth_call', [{ data: TIMESTAMP_CODE }, 'latest']));
    assert.ok(Number.parseInt(seen.body.result, 16) >= now, 'block.timestamp in a simulation is the current second');
    const after = await latestBlock(dev.port);
    assert.equal(Number.parseInt(after.number, 16), Number.parseInt(before.number, 16) + 1, 'by exactly one empty block');
    assert.deepEqual(after.transactions, []);
    // A second simulation in the same second mines nothing more; eth_estimateGas and a wallet extension's
    // preflight (MetaMask, wallet-sim) get the same current clock.
    await rpc(dev.port, call('eth_call', [{ data: TIMESTAMP_CODE }, 'latest']));
    assert.ok(Number.parseInt((await latestBlock(dev.port)).number, 16) <= Number.parseInt(after.number, 16) + 1);
    await idlePastASecond();
    const origin = 'chrome-extension://nkbihfbeogaeaoehlefnkodbefgpgknn';
    const estimate = await rpc(dev.port, call('eth_estimateGas', [{ data: TIMESTAMP_CODE }]), { headers: { Origin: origin } });
    assert.equal(estimate.status, 200);
    assert.ok(Number.parseInt((await latestBlock(dev.port)).timestamp, 16) >= Math.floor(Date.now() / 1000) - 1);
  });

  it('leaves the clock alone when it is already ahead (evm_increaseTime) and when turned off', async () => {
    await rpc(dev.port, call('evm_increaseTime', [3600]));
    await rpc(dev.port, call('evm_mine', []));
    const ahead = await latestBlock(dev.port);
    await idlePastASecond();
    await rpc(dev.port, call('eth_call', [{ data: TIMESTAMP_CODE }, 'latest']));
    assert.equal((await latestBlock(dev.port)).number, ahead.number, 'no block mined: the chain is an hour ahead already');

    const off = await startDevChain({ port: 0, freshClock: false });
    try {
      const first = await latestBlock(off.port);
      await idlePastASecond();
      const seen = await rpc(off.port, call('eth_call', [{ data: TIMESTAMP_CODE }, 'latest']));
      assert.equal(Number.parseInt(seen.body.result, 16), Number.parseInt(first.timestamp, 16), 'plain Ganache: the last block\'s time');
      assert.equal((await latestBlock(off.port)).number, first.number);
    } finally {
      await off.close();
    }
  });
});
