'use strict';

/**
 * Lag reporting and the command line (docs/CHAIN-ARCHITECTURE.md §6 "exposes its lag", §13):
 * chain_state carries head_block, last_indexed_block and indexer_heartbeat_at so PHP can show the
 * lag (head - last indexed) on the health dashboard; `--once` indexes up to the head and exits;
 * `--status` prints the lag; the §7 chain-id guard refuses any chain but 1337 by default.
 */

const assert = require('node:assert/strict');
const { spawn } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const { after, before, beforeEach, describe, it } = require('node:test');

const chain = require('./support/chain');
const db = require('./support/db');
const { Harness, waitFor } = require('./support/harness');

const ENTRY = path.join(__dirname, '..', 'src', 'index.js');

/** Runs the CLI; resolves { code, stdout, stderr }. */
function cli(args, { timeoutMs = 60000 } = {}) {
  return new Promise((resolve, reject) => {
    const child = spawn(process.execPath, [ENTRY, ...args], { windowsHide: true });
    let stdout = '';
    let stderr = '';
    child.stdout.on('data', (d) => {
      stdout += d;
    });
    child.stderr.on('data', (d) => {
      stderr += d;
    });
    const timer = setTimeout(() => {
      child.kill();
      reject(new Error(`CLI timed out: ${stderr}`));
    }, timeoutMs);
    child.on('exit', (code) => {
      clearTimeout(timer);
      resolve({ code, stdout, stderr });
    });
  });
}

describe('lag reporting and the command line', () => {
  let h;

  before(async () => {
    h = await Harness.create();
    await chain.emitEveryEvent(h.s);
  });

  beforeEach(async () => {
    await db.resetChainTables(h.pool);
  });

  after(async () => {
    await h.close();
  });

  it('reports head, cursor and lag; with INDEXER_CONFIRMATIONS the cursor stays that many blocks behind', async () => {
    const indexer = h.indexer({ INDEXER_CONFIRMATIONS: '3' });
    await indexer.runOnce();
    let head = await h.s.provider.getBlockNumber();
    let status = await indexer.status();
    assert.equal(status.headBlock, head);
    assert.equal(status.lastIndexedBlock, head - 3);
    assert.equal(status.lag, 3);
    assert.ok(status.heartbeatAgeSeconds <= 1);

    // The chain moves on while nothing indexes: the next pass reports the new head and catches up.
    for (let i = 0; i < 5; i += 1) {
      // eslint-disable-next-line no-await-in-loop
      await h.s.provider.send('evm_mine', []);
    }
    status = await indexer.status();
    assert.equal(status.headBlock, head, 'nothing updates chain_state while the indexer is idle');
    await indexer.runOnce();
    head = await h.s.provider.getBlockNumber();
    status = await indexer.status();
    assert.equal(status.headBlock, head);
    assert.equal(status.lag, 3);
  });

  it('exposes a positive, shrinking lag while a backlog is being indexed', async () => {
    const indexer = h.indexer({ INDEXER_BLOCK_RANGE: '2' });
    const head = await h.s.provider.getBlockNumber();
    const lags = [];
    for (;;) {
      // eslint-disable-next-line no-await-in-loop
      const result = await indexer.tick();
      // eslint-disable-next-line no-await-in-loop
      const status = await indexer.status();
      lags.push(status.lag);
      assert.equal(status.headBlock, head, 'head_block is the node head at every step');
      if (result.caughtUp) break;
    }
    assert.ok(lags.length >= 3, `several steps (${lags.join(', ')})`);
    assert.ok(lags[0] > 0);
    for (let i = 1; i < lags.length; i += 1) {
      assert.ok(lags[i] < lags[i - 1], `lag shrinks (${lags.join(', ')})`);
    }
    assert.equal(lags[lags.length - 1], 0);
  });

  it('--once indexes up to the head, settles anchors and exits 0', async () => {
    const receipt = await chain.send(h.s.c.POTVMSRegistry.grantRole('0x000000000000000000000000000000000000dead', chain.Role.TENANT, `0x${'00'.repeat(32)}`, 0));
    const id = await db.insertAnchor(h.pool, {
      record_type: 'account', contract_name: 'POTVMSRegistry', function_name: 'grantRole', calldata: await chain.inputOf(h.s.provider, receipt.hash), tx_hash: receipt.hash.toLowerCase(),
    });
    const env = h.writeEnvFile();
    const run = await cli(['--once', `--env=${env}`]);
    assert.equal(run.code, 0, run.stderr);
    assert.match(run.stderr, /caught up/);
    const state = await db.state(h.pool);
    assert.equal(state.last_indexed_block, String(await h.s.provider.getBlockNumber()));
    assert.equal((await db.anchor(h.pool, id)).status, 'confirmed');

    const status = await cli(['--status', `--env=${env}`]);
    assert.equal(status.code, 0, status.stderr);
    const json = JSON.parse(status.stdout);
    assert.equal(json.lag, 0);
    assert.equal(json.chainReachable, true);
    assert.equal(json.rpcErrorSince, null);
    assert.equal(json.chainId, 1337);
    assert.equal(json.lastIndexedBlock, Number(state.last_indexed_block));
    assert.ok(json.events > 0);
  });

  it('runs as a long-lived process that follows the head', async () => {
    const env = h.writeEnvFile();
    const child = spawn(process.execPath, [ENTRY, `--env=${env}`], { windowsHide: true, stdio: 'ignore' });
    try {
      await waitFor(async () => {
        const s = await db.state(h.pool);
        return s && s.last_indexed_block === String(await h.s.provider.getBlockNumber());
      }, { message: 'initial catch-up' });
      const receipt = await chain.send(h.s.c.POTVMSRegistry.grantRole('0x000000000000000000000000000000000000beef', chain.Role.TENANT, `0x${'00'.repeat(32)}`, 0));
      await waitFor(async () => {
        const [rows] = await h.pool.query('SELECT id FROM chain_events WHERE tx_hash = ?', [receipt.hash.toLowerCase()]);
        return rows.length === 1;
      }, { message: 'the new event' });
    } finally {
      child.kill();
    }
  });

  it('refuses a chain other than 1337 unless ALLOW_PRODUCTION_CHAIN=1 (exit 2)', async () => {
    const refused = await cli(['--once', `--env=${h.writeEnvFile({ CHAIN_ID: '5' })}`]);
    assert.equal(refused.code, 2);
    assert.match(refused.stderr, /ALLOW_PRODUCTION_CHAIN/);

    // Allowed in principle, but the node reports 1337, not the configured 5: still refused.
    const mismatch = await cli(['--once', `--env=${h.writeEnvFile({ CHAIN_ID: '5', ALLOW_PRODUCTION_CHAIN: '1' })}`]);
    assert.equal(mismatch.code, 2);
    assert.match(mismatch.stderr, /reports chain id 1337, but CHAIN_ID is 5/);
    assert.equal(await db.state(h.pool), null, 'nothing was written');
  });

  it('exits 3 when deployment.json does not describe the node\'s chain, and 1 when the node is down', async () => {
    const stale = JSON.parse(fs.readFileSync(h.deploymentPath, 'utf8'));
    stale.genesisHash = `0x${'ab'.repeat(32)}`;
    const stalePath = path.join(h.tmp, 'stale-deployment.json');
    fs.writeFileSync(stalePath, JSON.stringify(stale));
    const waiting = await cli(['--once', `--env=${h.writeEnvFile({ DEPLOYMENT_PATH: stalePath })}`]);
    assert.equal(waiting.code, 3, waiting.stderr);
    assert.match(waiting.stderr, /matching deployment/);

    const down = await cli(['--once', `--env=${h.writeEnvFile({ CHAIN_RPC_URL: 'http://127.0.0.1:9', INDEXER_RPC_TIMEOUT_MS: '500' })}`]);
    assert.equal(down.code, 1);
    assert.equal((down.stderr.match(/chain node unreachable/g) || []).length, 1, 'the outage is logged once');
  });

  it('rejects unknown arguments (exit 2)', async () => {
    const run = await cli(['--bogus']);
    assert.equal(run.code, 2);
    assert.match(run.stderr, /Unknown argument/);
  });
});
