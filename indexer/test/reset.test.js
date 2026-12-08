'use strict';

/**
 * Chain resets (docs/CHAIN-ARCHITECTURE.md §6 Path C, §13): a restarted Ganache has a new genesis
 * hash. The indexer must then, in one transaction, clear chain_events, orphan the anchors confirmed
 * or submitted on the old chain (last_error 'chain_reset'), reset its cursor to the new deploy block
 * (after re-reading deployment.json) and count the reset, and never serve stale events. The same
 * applies to a redeploy on the same chain, and a rewind under the same genesis (evm_revert) is
 * re-indexed from the last block both chains share.
 */

const assert = require('node:assert/strict');
const { afterEach, beforeEach, describe, it } = require('node:test');
const { randomBytes } = require('crypto');

const chain = require('./support/chain');
const db = require('./support/db');
const { Harness } = require('./support/harness');

const ZERO32 = `0x${'00'.repeat(32)}`;

async function nodeLogKeys(h) {
  const head = await h.s.provider.getBlockNumber();
  const logs = await chain.logsFromNode(h.s.provider, h.s.deployment, 0, head);
  return logs.map((l) => `${l.transactionHash.toLowerCase()}:${Number(l.logIndex)}:${l.blockHash.toLowerCase()}`).sort();
}

async function indexedKeys(h) {
  return (await db.events(h.pool)).map((r) => `${r.tx_hash}:${r.log_index}:${r.block_hash}`).sort();
}

describe('chain reset', () => {
  let h;

  beforeEach(async () => {
    h = await Harness.create();
  });

  afterEach(async () => {
    await h.close();
  });

  it('orphans the old chain\'s anchors, clears its events, waits for the redeploy, then re-indexes cleanly', async () => {
    const { s } = h;
    const oldGenesis = (await s.provider.getBlock(0)).hash.toLowerCase();

    // Old chain: a confirmed certificate-style anchor (via a key-less grant for simplicity) ...
    const grant = await chain.send(s.c.POTVMSRegistry.grantRole(`0x${randomBytes(20).toString('hex')}`, chain.Role.TENANT, ZERO32, 0));
    const confirmedId = await db.insertAnchor(h.pool, {
      record_type: 'account', contract_name: 'POTVMSRegistry', function_name: 'grantRole', calldata: await chain.inputOf(s.provider, grant.hash), tx_hash: grant.hash.toLowerCase(),
    });
    const indexer = h.indexer();
    assert.equal((await indexer.runOnce()).ok, true);
    assert.equal((await db.anchor(h.pool, confirmedId)).status, 'confirmed');
    const oldEvents = await db.events(h.pool);
    assert.ok(oldEvents.length > 0);

    // ... one submitted after the last pass (not yet settled), one pending, one already reverted.
    const second = await chain.send(s.c.POTVMSRegistry.grantRole(`0x${randomBytes(20).toString('hex')}`, chain.Role.TENANT, ZERO32, 0));
    const submittedId = await db.insertAnchor(h.pool, {
      record_type: 'account', contract_name: 'POTVMSRegistry', function_name: 'grantRole', tx_hash: second.hash.toLowerCase(),
    });
    const pendingId = await db.insertAnchor(h.pool, { status: 'pending', tx_hash: null });
    // A step of a seed plan made for this chain instance that never ran: it can never be sent to it now.
    const plannedId = await db.insertAnchor(h.pool, { status: 'pending', tx_hash: null, chain_id: 1337, genesis_hash: oldGenesis });
    const revertedId = await db.insertAnchor(h.pool, { status: 'reverted', tx_hash: `0x${randomBytes(32).toString('hex')}`, last_error: 'ProposalMismatch' });

    // Ganache restarts: a new genesis; deployment.json still describes the old chain.
    await h.restartChain();
    const provider = chain.makeProvider(h.ganache.url);
    const newGenesis = (await provider.getBlock(0)).hash.toLowerCase();
    assert.notEqual(newGenesis, oldGenesis);

    const waiting = await indexer.runOnce();
    assert.deepEqual({ ok: waiting.ok, reason: waiting.reason }, { ok: false, reason: 'deployment' });

    assert.equal((await db.events(h.pool)).length, 0, 'no stale events are served');
    const c = await db.anchor(h.pool, confirmedId);
    assert.equal(c.status, 'orphaned');
    assert.equal(c.last_error, 'chain_reset');
    const sub = await db.anchor(h.pool, submittedId);
    assert.equal(sub.status, 'orphaned');
    assert.equal(sub.last_error, 'chain_reset');
    assert.equal((await db.anchor(h.pool, pendingId)).status, 'pending', 'a pending anchor tied to no chain waits for the current one');
    const planned = await db.anchor(h.pool, plannedId);
    assert.equal(planned.status, 'orphaned', 'a pending anchor planned for the old chain instance is orphaned');
    assert.equal(planned.last_error, 'chain_reset');
    const rev = await db.anchor(h.pool, revertedId);
    assert.equal(rev.status, 'reverted');
    assert.equal(rev.last_error, 'ProposalMismatch');

    let state = await db.state(h.pool);
    assert.equal(state.genesis_hash, newGenesis);
    assert.equal(state.reset_count, 1);
    assert.equal(state.deploy_block, null);
    assert.equal(state.last_indexed_block, null);
    assert.ok(indexer.log.lines.some((l) => l.includes('chain reset detected')));

    // Waiting is idempotent: a second pass neither resets again nor indexes.
    await indexer.runOnce();
    assert.equal((await db.state(h.pool)).reset_count, 1);

    // The contracts are redeployed (deployment.json rewritten): indexing resumes from the new deploy block.
    provider.destroy();
    await h.deploy();
    await chain.emitEveryEvent(h.s);
    assert.equal((await indexer.runOnce()).ok, true);
    state = await db.state(h.pool);
    assert.equal(state.reset_count, 1, 'finding the deployment is not another reset');
    assert.equal(state.deploy_block, String(h.s.deployment.deployBlock));
    assert.equal(state.last_indexed_block, String(await h.s.provider.getBlockNumber()));
    assert.deepEqual(await indexedKeys(h), await nodeLogKeys(h), 'exactly the new chain\'s events');
    const oldHashes = new Set(oldEvents.map((e) => e.block_hash));
    assert.ok((await db.events(h.pool)).every((e) => !oldHashes.has(e.block_hash)));
  });

  it('keeps a submitted anchor whose transaction exists on the new chain, and confirms it there', async () => {
    // With Ganache's deterministic keys, replaying the same transactions yields the same hashes.
    const indexer = h.indexer();
    await indexer.runOnce();
    const replayed = await chain.send(h.s.c.POTVMSRegistry.grantRole(h.s.a.nominee.address, chain.Role.TENANT, ZERO32, 0));

    await h.restartChain();
    await h.deploy();
    const again = await chain.send(h.s.c.POTVMSRegistry.grantRole(h.s.a.nominee.address, chain.Role.TENANT, ZERO32, 0));
    assert.equal(again.hash, replayed.hash, 'deterministic replay gives the same transaction hash');

    const id = await db.insertAnchor(h.pool, {
      record_type: 'account', contract_name: 'POTVMSRegistry', function_name: 'grantRole', calldata: await chain.inputOf(h.s.provider, again.hash), tx_hash: again.hash.toLowerCase(),
    });
    assert.equal((await indexer.runOnce()).ok, true);
    const row = await db.anchor(h.pool, id);
    assert.equal(row.status, 'confirmed');
    assert.equal(row.genesis_hash, (await h.s.provider.getBlock(0)).hash.toLowerCase());
    assert.equal((await db.state(h.pool)).reset_count, 1);
  });

  it('detects a reset on startup too (a fresh process, chain restarted and redeployed while it was stopped)', async () => {
    await h.indexer().runOnce();
    const before = await db.state(h.pool);
    await h.restartChain();
    await h.deploy();
    await chain.emitEveryEvent(h.s);

    const fresh = h.indexer();
    assert.equal((await fresh.runOnce()).ok, true);
    const state = await db.state(h.pool);
    assert.notEqual(state.genesis_hash, before.genesis_hash);
    assert.equal(state.reset_count, 1);
    assert.deepEqual(await indexedKeys(h), await nodeLogKeys(h));
  });

  it('treats a redeploy on the same chain as a reset (new contracts, chain_redeployed)', async () => {
    const indexer = h.indexer();
    const grant = await chain.send(h.s.c.POTVMSRegistry.grantRole(`0x${randomBytes(20).toString('hex')}`, chain.Role.TENANT, ZERO32, 0));
    const id = await db.insertAnchor(h.pool, {
      record_type: 'account', contract_name: 'POTVMSRegistry', function_name: 'grantRole', calldata: await chain.inputOf(h.s.provider, grant.hash), tx_hash: grant.hash.toLowerCase(),
    });
    await indexer.runOnce();
    assert.equal((await db.anchor(h.pool, id)).status, 'confirmed');
    const genesis = (await db.state(h.pool)).genesis_hash;
    const oldAddresses = new Set((await db.events(h.pool)).map((e) => e.contract_address));

    await h.deploy();
    assert.equal((await indexer.runOnce()).ok, true);

    const state = await db.state(h.pool);
    assert.equal(state.genesis_hash, genesis, 'same chain');
    assert.equal(state.reset_count, 1);
    assert.equal(state.deploy_block, String(h.s.deployment.deployBlock));
    const row = await db.anchor(h.pool, id);
    assert.equal(row.status, 'orphaned');
    assert.equal(row.last_error, 'chain_redeployed');
    const rows = await db.events(h.pool);
    assert.ok(rows.length > 0);
    assert.ok(rows.every((e) => !oldAddresses.has(e.contract_address)), 'only the new contracts\' events');
    assert.ok(rows.every((e) => Number(e.block_number) >= h.s.deployment.deployBlock));
  });

  it('spots foreign contract addresses even when the deploy block is unchanged', async () => {
    const indexer = h.indexer();
    await indexer.runOnce();
    const first = h.s.deployment;
    // A second deployment on the same chain, described with the FIRST deploy block.
    await h.deploy();
    const second = h.s.deployment;
    const doc = { ...second, deployBlock: first.deployBlock };
    require('node:fs').writeFileSync(h.deploymentPath, JSON.stringify(doc));

    assert.equal((await indexer.runOnce()).ok, true);
    const state = await db.state(h.pool);
    assert.equal(state.reset_count, 1);
    const addresses = new Set(Object.values(second.contracts).map((c) => c.address.toLowerCase()));
    const rows = await db.events(h.pool);
    assert.ok(rows.length > 0);
    assert.ok(rows.every((e) => addresses.has(e.contract_address)));
    assert.ok(indexer.log.lines.some((l) => l.includes('contracts redeployed')));
  });

  it('re-indexes from the last shared block when the chain is rewound under the same genesis (evm_revert)', async () => {
    const indexer = h.indexer();
    await indexer.runOnce();
    const snapshot = await h.s.provider.send('evm_snapshot', []);
    const doomed = await chain.send(h.s.c.POTVMSRegistry.grantRole(`0x${randomBytes(20).toString('hex')}`, chain.Role.TENANT, ZERO32, 0));
    const doomedId = await db.insertAnchor(h.pool, {
      record_type: 'account', contract_name: 'POTVMSRegistry', function_name: 'grantRole', calldata: await chain.inputOf(h.s.provider, doomed.hash), tx_hash: doomed.hash.toLowerCase(),
    });
    await indexer.runOnce();
    assert.equal((await db.anchor(h.pool, doomedId)).status, 'confirmed');

    await h.s.provider.send('evm_revert', [snapshot]);
    // New, different history past the old cursor: the head alone does not reveal the rewind.
    for (let i = 0; i < 3; i += 1) {
      // eslint-disable-next-line no-await-in-loop
      await chain.send(h.s.c.POTVMSRegistry.grantRole(`0x${randomBytes(20).toString('hex')}`, chain.Role.TENANT, ZERO32, 0));
    }
    assert.equal((await indexer.runOnce()).ok, true);

    const row = await db.anchor(h.pool, doomedId);
    assert.equal(row.status, 'orphaned');
    assert.equal(row.last_error, 'chain_reorg');
    assert.deepEqual(await indexedKeys(h), await nodeLogKeys(h), 'exactly the surviving chain\'s events');
    assert.equal((await db.state(h.pool)).reset_count, 1);
  });

  it('spots a rewind after a restart of the indexer itself (no in-memory state)', async () => {
    await h.indexer().runOnce();
    const snapshot = await h.s.provider.send('evm_snapshot', []);
    await chain.send(h.s.c.POTVMSRegistry.grantRole(`0x${randomBytes(20).toString('hex')}`, chain.Role.TENANT, ZERO32, 0));
    await h.indexer().runOnce();
    await h.s.provider.send('evm_revert', [snapshot]);
    for (let i = 0; i < 2; i += 1) {
      // eslint-disable-next-line no-await-in-loop
      await chain.send(h.s.c.POTVMSRegistry.grantRole(`0x${randomBytes(20).toString('hex')}`, chain.Role.TENANT, ZERO32, 0));
    }
    assert.equal((await h.indexer().runOnce()).ok, true);
    assert.deepEqual(await indexedKeys(h), await nodeLogKeys(h));
  });

  it('spots a rewind in fresh --once processes even when the rewound blocks held no events (review F4)', async () => {
    const { provider } = h.s;
    // An event, then empty blocks: the last event block is not the cursor block.
    await chain.send(h.s.c.POTVMSRegistry.grantRole(`0x${randomBytes(20).toString('hex')}`, chain.Role.TENANT, ZERO32, 0));
    await provider.send('evm_mine', []);
    await provider.send('evm_mine', []);
    const snapshot = await provider.send('evm_snapshot', []);
    for (let i = 0; i < 3; i += 1) {
      // eslint-disable-next-line no-await-in-loop
      await provider.send('evm_mine', []);
    }
    assert.equal((await h.indexer().runOnce()).ok, true, 'a first process indexes up to the head (empty blocks)');
    const before = await db.state(h.pool);
    assert.equal(before.last_indexed_block, String(await provider.getBlockNumber()));
    assert.equal(before.last_indexed_hash, (await provider.getBlock('latest')).hash.toLowerCase(), 'the cursor block hash is stored');

    // The chain is rewound to the snapshot, and three transactions are mined in the re-mined blocks: the
    // head comes back to the old cursor, and the last event block (the grant above) is unchanged.
    await provider.send('evm_revert', [snapshot]);
    const receipts = [];
    for (let i = 0; i < 3; i += 1) {
      // eslint-disable-next-line no-await-in-loop
      receipts.push(await chain.send(h.s.c.POTVMSRegistry.grantRole(`0x${randomBytes(20).toString('hex')}`, chain.Role.TENANT, ZERO32, 0)));
    }
    assert.equal(String(await provider.getBlockNumber()), before.last_indexed_block, 'the head alone does not reveal the rewind');
    const last = receipts[receipts.length - 1];
    const anchorId = await db.insertAnchor(h.pool, {
      record_type: 'account', contract_name: 'POTVMSRegistry', function_name: 'grantRole', calldata: await chain.inputOf(provider, last.hash), tx_hash: last.hash.toLowerCase(),
    });

    // A fresh process (as `chain-demo index` runs it) must notice, re-index and confirm.
    assert.equal((await h.indexer().runOnce()).ok, true);
    const after = await db.state(h.pool);
    assert.equal(Number(after.reset_count), Number(before.reset_count) + 1, 'the rewind was detected');
    assert.deepEqual(await indexedKeys(h), await nodeLogKeys(h), 'no mined event is skipped');
    for (const r of receipts) {
      // eslint-disable-next-line no-await-in-loop
      const [rows] = await h.pool.query('SELECT id FROM chain_events WHERE tx_hash = ?', [r.hash.toLowerCase()]);
      assert.equal(rows.length, 1);
    }
    const row = await db.anchor(h.pool, anchorId);
    assert.equal(row.status, 'confirmed', 'not event_missing: the transaction is mined on the current chain');
    assert.equal(after.last_indexed_hash, (await provider.getBlock('latest')).hash.toLowerCase());
  });
});
