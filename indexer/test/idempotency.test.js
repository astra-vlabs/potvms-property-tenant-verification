'use strict';

/**
 * Idempotency (docs/CHAIN-ARCHITECTURE.md §6 Path C, prompt "Indexer idempotency: replay the same
 * block range, assert no duplicate rows"): chain_events is keyed on (tx_hash, log_index), and a range's
 * events and the cursor move are committed in one transaction, so a replay, a restart in the middle
 * of a range, or a crash between the insert and the cursor update never duplicates or loses a row.
 */

const assert = require('node:assert/strict');
const { after, before, beforeEach, describe, it } = require('node:test');

const chain = require('./support/chain');
const db = require('./support/db');
const { Harness } = require('./support/harness');

describe('idempotency', () => {
  let h;
  let truth;

  before(async () => {
    h = await Harness.create();
    await chain.emitEveryEvent(h.s);
    const head = await h.s.provider.getBlockNumber();
    truth = (await chain.logsFromNode(h.s.provider, h.s.deployment, 0, head))
      .map((l) => `${l.transactionHash.toLowerCase()}:${Number(l.logIndex)}`).sort();
  });

  beforeEach(async () => {
    await db.resetChainTables(h.pool);
  });

  after(async () => {
    await h.close();
  });

  async function keys() {
    return (await db.events(h.pool)).map((r) => `${r.tx_hash}:${r.log_index}`).sort();
  }

  /**
   * Puts the cursor back to `block` as a process that had stopped there would have left it: the block
   * number with that block's hash (chain_state.last_indexed_hash, the continuity check of the next run).
   */
  async function moveCursor(block) {
    const header = await h.s.provider.getBlock(block);
    await h.pool.query('UPDATE chain_state SET last_indexed_block = ?, last_indexed_hash = ? WHERE id = 1', [block, header.hash.toLowerCase()]);
  }

  it('replaying the whole range twice leaves the same rows, with the same ids', async () => {
    await h.indexer().runOnce();
    const first = await db.events(h.pool);
    assert.deepEqual(await keys(), truth);

    // Rewind the cursor to before the deploy block and replay everything.
    await moveCursor(h.s.deployment.deployBlock - 1);
    const replay = h.indexer();
    await replay.runOnce();
    assert.equal(replay.stats.eventsInserted, 0, 'nothing new inserted');
    const second = await db.events(h.pool);
    assert.deepEqual(second.map((r) => [r.id, r.tx_hash, r.log_index, r.args_json, r.indexed_at]),
      first.map((r) => [r.id, r.tx_hash, r.log_index, r.args_json, r.indexed_at]));
  });

  it('replaying a range directly (indexRange twice) inserts nothing the second time', async () => {
    const indexer = h.indexer();
    await indexer.runOnce();
    const state = await indexer.status();
    const view = {
      chainId: 1337,
      genesisHash: state.genesisHash,
      head: state.headBlock,
      deployment: indexer.deployments.get(),
    };
    const rawState = { genesisHash: state.genesisHash, deployBlock: state.deployBlock };
    const before = indexer.stats.eventsInserted;
    await indexer.indexRange(state.deployBlock, state.lastIndexedBlock, view, rawState);
    await indexer.indexRange(state.deployBlock, state.lastIndexedBlock, view, rawState);
    assert.equal(indexer.stats.eventsInserted, before);
    assert.deepEqual(await keys(), truth);
  });

  it('a crash between inserting a range and moving the cursor rolls the range back; the restart completes it once', async () => {
    let ranges = 0;
    const crashing = h.indexer({ INDEXER_BLOCK_RANGE: '5' }, {
      hooks: {
        afterInsert: ({ rows }) => {
          ranges += 1;
          if (ranges === 4) {
            assert.ok(rows.length > 0, 'the crash hits a range with events');
            throw new Error('simulated crash mid-range');
          }
        },
      },
    });
    await assert.rejects(crashing.runOnce({ retries: 0 }), /simulated crash/);

    const state = await db.state(h.pool);
    const cursor = Number(state.last_indexed_block);
    const rows = await db.events(h.pool);
    assert.ok(rows.length > 0 && rows.length < truth.length, 'part of the chain is indexed');
    assert.ok(rows.every((r) => Number(r.block_number) <= cursor), 'nothing past the cursor survived the crash');

    // Restart: a new process picks up at the cursor.
    const restarted = h.indexer({ INDEXER_BLOCK_RANGE: '5' });
    await restarted.runOnce();
    assert.deepEqual(await keys(), truth, 'every event exactly once');
  });

  it('a cursor left in the middle of a block range (restart mid-range) re-reads the overlap without duplicates', async () => {
    await h.indexer().runOnce();
    const rows = await db.events(h.pool);
    const middle = Number(rows[Math.floor(rows.length / 2)].block_number);
    // As if the process had stopped after committing only the first half.
    await h.pool.query('DELETE FROM chain_events WHERE block_number > ?', [middle]);
    await moveCursor(middle - 3);
    const survivors = (await db.events(h.pool)).map((r) => r.id);

    await h.indexer({ INDEXER_BLOCK_RANGE: '7' }).runOnce();
    assert.deepEqual(await keys(), truth);
    const ids = new Set((await db.events(h.pool)).map((r) => r.id));
    assert.ok(survivors.every((id) => ids.has(id)), 'rows already stored are kept, not rewritten');
  });

  it('two indexers running at once still store every event exactly once', async () => {
    const a = h.indexer({ INDEXER_BLOCK_RANGE: '4' });
    const b = h.indexer({ INDEXER_BLOCK_RANGE: '6' });
    const results = await Promise.allSettled([a.runOnce({ retries: 5 }), b.runOnce({ retries: 5 })]);
    assert.ok(results.some((r) => r.status === 'fulfilled'));
    await h.indexer().runOnce();
    assert.deepEqual(await keys(), truth);
    const state = await db.state(h.pool);
    assert.equal(state.last_indexed_block, String(await h.s.provider.getBlockNumber()));
  });
});
