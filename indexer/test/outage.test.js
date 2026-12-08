'use strict';

/**
 * Outages (docs/CHAIN-ARCHITECTURE.md §7 degradation): the indexer keeps running when the node or
 * the database goes away, retries with backoff, keeps the heartbeat while only the node is down (so
 * PHP can tell "indexer alive, chain unreachable"), logs each outage once, and catches up afterwards.
 * Outages are simulated with TCP proxies in front of Ganache and MariaDB, which the test cuts and
 * restores; the real servers are never stopped.
 */

const assert = require('node:assert/strict');
const fs = require('node:fs');
const { after, before, describe, it } = require('node:test');

const chain = require('./support/chain');
const db = require('./support/db');
const { Harness, startProxy, waitFor } = require('./support/harness');

const ZERO32 = `0x${'00'.repeat(32)}`;
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

function count(lines, text) {
  return lines.filter((l) => l.includes(text)).length;
}

describe('outages', () => {
  let h;

  before(async () => {
    h = await Harness.create();
  });

  after(async () => {
    await h.close();
  });

  it('survives a node outage: heartbeat continues, one log line per outage, catches up after', async () => {
    await db.resetChainTables(h.pool);
    const proxy = await startProxy(h.ganache.port);
    const indexer = h.indexer({ CHAIN_RPC_URL: `http://127.0.0.1:${proxy.port}`, INDEXER_RPC_TIMEOUT_MS: '1000' });
    const running = indexer.run();
    try {
      await waitFor(async () => {
        const s = await db.state(h.pool);
        return s && s.last_indexed_block === String(await h.s.provider.getBlockNumber());
      }, { message: 'initial catch-up' });

      await proxy.cut();
      const [before] = await h.pool.query('SELECT indexer_heartbeat_at AS at FROM chain_state WHERE id = 1');
      // Meanwhile the chain moves on (straight to Ganache, not through the proxy).
      const receipt = await chain.send(h.s.c.POTVMSRegistry.grantRole('0x000000000000000000000000000000000000c0de', chain.Role.TENANT, ZERO32, 0));
      await sleep(3200);
      const [during] = await h.pool.query('SELECT indexer_heartbeat_at AS at, TIMESTAMPDIFF(SECOND, indexer_heartbeat_at, NOW()) AS age, rpc_error_since FROM chain_state WHERE id = 1');
      assert.notEqual(during[0].at, before[0].at, 'the heartbeat is still written while the node is down');
      assert.ok(Number(during[0].age) <= 3);
      assert.equal(count(indexer.log.lines, 'chain node unreachable'), 1, 'logged once for the whole outage');
      // Review F3: the stale head must not read as "caught up" (lag 0) while the chain is unreachable.
      assert.ok(during[0].rpc_error_since, 'the outage is recorded');
      const down = await indexer.status();
      assert.equal(down.chainReachable, false);
      assert.equal(down.lag, null, 'the lag is unknown while the node cannot be probed');
      assert.ok(down.headBlock < await h.s.provider.getBlockNumber(), 'the stored head is stale');

      await proxy.restore();
      await waitFor(async () => {
        const [rows] = await h.pool.query('SELECT id FROM chain_events WHERE tx_hash = ?', [receipt.hash.toLowerCase()]);
        return rows.length === 1;
      }, { timeoutMs: 40000, message: 'catch-up after the outage' });
      assert.equal(count(indexer.log.lines, 'chain node reachable again'), 1);
      const up = await indexer.status();
      assert.equal(up.chainReachable, true);
      assert.equal(up.rpcErrorSince, null, 'the outage is over');
      assert.equal(typeof up.lag, 'number');
    } finally {
      indexer.stop();
      await running;
      await proxy.close();
    }
  });

  it('survives a database outage and catches up after', async () => {
    await db.resetChainTables(h.pool);
    const proxy = await startProxy(db.TEST_DB.port, db.TEST_DB.host);
    const indexer = h.indexer({ DB_PORT: String(proxy.port) });
    const running = indexer.run();
    try {
      await waitFor(async () => {
        const s = await db.state(h.pool);
        return s && s.last_indexed_block === String(await h.s.provider.getBlockNumber());
      }, { message: 'initial catch-up' });

      await proxy.cut();
      const receipt = await chain.send(h.s.c.POTVMSRegistry.grantRole('0x000000000000000000000000000000000000da7a', chain.Role.TENANT, ZERO32, 0));
      await sleep(2500);
      assert.equal(count(indexer.log.lines, 'database unreachable'), 1, 'logged once for the whole outage');

      await proxy.restore();
      await waitFor(async () => {
        const [rows] = await h.pool.query('SELECT id FROM chain_events WHERE tx_hash = ?', [receipt.hash.toLowerCase()]);
        return rows.length === 1;
      }, { timeoutMs: 40000, message: 'catch-up after the outage' });
      assert.equal(count(indexer.log.lines, 'database reachable again'), 1);
      const [dupes] = await h.pool.query('SELECT tx_hash, log_index, COUNT(*) AS n FROM chain_events GROUP BY tx_hash, log_index HAVING n > 1');
      assert.equal(dupes.length, 0);
    } finally {
      indexer.stop();
      await running;
      await proxy.close();
    }
  });

  it('starts while the node is down and backfills once it appears', async () => {
    await db.resetChainTables(h.pool);
    const proxy = await startProxy(h.ganache.port);
    await proxy.cut();
    const indexer = h.indexer({ CHAIN_RPC_URL: `http://127.0.0.1:${proxy.port}`, INDEXER_RPC_TIMEOUT_MS: '1000' });
    const running = indexer.run();
    try {
      await waitFor(async () => {
        const s = await db.state(h.pool);
        return s && s.indexer_heartbeat_at;
      }, { message: 'a heartbeat before the first contact with the node' });
      const s = await db.state(h.pool);
      assert.equal(s.genesis_hash, null, 'no chain identity yet');
      await proxy.restore();
      await waitFor(async () => {
        const st = await db.state(h.pool);
        return st && st.last_indexed_block === String(await h.s.provider.getBlockNumber());
      }, { timeoutMs: 40000, message: 'backfill after the node appeared' });
    } finally {
      indexer.stop();
      await running;
      await proxy.close();
    }
  });

  it('stores a log that does not match a stale ABI as Unknown instead of losing it', async () => {
    await db.resetChainTables(h.pool);
    const receipt = await chain.send(h.s.c.POTVMSRegistry.pause());
    await chain.send(h.s.c.POTVMSRegistry.unpause());
    const deployment = JSON.parse(fs.readFileSync(h.deploymentPath, 'utf8'));
    const reg = deployment.contracts.POTVMSRegistry;
    reg.abi = reg.abi.filter((f) => !(f.type === 'event' && f.name === 'RegistryPaused'));
    const stalePath = `${h.deploymentPath}.stale.json`;
    fs.writeFileSync(stalePath, JSON.stringify(deployment));

    const indexer = h.indexer({ DEPLOYMENT_PATH: stalePath });
    assert.equal((await indexer.runOnce()).ok, true);
    const [rows] = await h.pool.query('SELECT * FROM chain_events WHERE tx_hash = ?', [receipt.hash.toLowerCase()]);
    assert.equal(rows.length, 1);
    assert.equal(rows[0].event_name, 'Unknown');
    const args = JSON.parse(rows[0].args_json);
    assert.equal(args.topics.length, 2);
    assert.match(args.data, /^0x/);
    assert.equal(count(indexer.log.lines, 'did not match its contract ABI'), 1);
    const [unpaused] = await h.pool.query("SELECT COUNT(*) AS n FROM chain_events WHERE event_name = 'RegistryUnpaused'");
    assert.equal(Number(unpaused[0].n), 1, 'the rest still decodes');
  });
});
