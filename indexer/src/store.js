'use strict';

/**
 * Every SQL statement the indexer runs. The indexer writes only chain_events, chain_state and
 * chain_anchors (docs/CHAIN-ARCHITECTURE.md §13); it reads chain_accounts to know which wallet a
 * user bound. It never reads or writes a domain table (tenancies, properties, ...): applying a
 * confirmed anchor to the domain is App\Services\Chain\ChainSyncService's job, in PHP.
 *
 * Every write to chain_anchors is conditional on the row still being in the state the indexer read
 * (status and tx_hash), so a concurrent PHP update, or a second indexer, is never overwritten.
 */

const { run } = require('./db');
const { FOREIGN_TX_CODES } = require('./anchors');

/** Rows per multi-row INSERT into chain_events. */
const INSERT_CHUNK = 200;

const STATE_COLUMNS = 'id, chain_id, genesis_hash, deploy_block, last_indexed_block, last_indexed_hash, head_block, '
  + 'indexer_heartbeat_at, rpc_ok_at, rpc_error_since, reset_count';

/** chain_state converted to numbers (BIGINTs arrive as strings). */
function normaliseState(row) {
  if (!row) {
    return null;
  }
  const num = (v) => (v === null || v === undefined ? null : Number(v));
  return {
    chainId: num(row.chain_id),
    genesisHash: row.genesis_hash ? String(row.genesis_hash).toLowerCase() : null,
    deployBlock: num(row.deploy_block),
    lastIndexedBlock: num(row.last_indexed_block),
    lastIndexedHash: row.last_indexed_hash ? String(row.last_indexed_hash).toLowerCase() : null,
    headBlock: num(row.head_block),
    heartbeatAt: row.indexer_heartbeat_at || null,
    rpcOkAt: row.rpc_ok_at || null,
    rpcErrorSince: row.rpc_error_since || null,
    resetCount: num(row.reset_count) || 0,
  };
}

async function getState(db) {
  const rows = await run(db, `SELECT ${STATE_COLUMNS} FROM chain_state WHERE id = 1`);
  return normaliseState(rows[0]);
}

/** Locks the chain_state row for the rest of the transaction (creating it if it is missing). */
async function lockState(conn) {
  await run(conn, 'INSERT INTO chain_state (id) VALUES (1) ON DUPLICATE KEY UPDATE id = id');
  const rows = await run(conn, `SELECT ${STATE_COLUMNS} FROM chain_state WHERE id = 1 FOR UPDATE`);
  return normaliseState(rows[0]);
}

/**
 * The heartbeat after a successful probe of the node: the head it reported, and the node marked
 * reachable (rpc_ok_at now, no outage). PHP shows the lag (head_block - last_indexed_block) only while
 * rpc_ok_at is recent.
 * @param {number} head
 */
async function heartbeat(db, head) {
  await run(
    db,
    'INSERT INTO chain_state (id, head_block, indexer_heartbeat_at, rpc_ok_at) VALUES (1, ?, NOW(), NOW()) '
      + 'ON DUPLICATE KEY UPDATE head_block = ?, indexer_heartbeat_at = NOW(), rpc_ok_at = NOW(), rpc_error_since = NULL',
    [head, head],
  );
}

/**
 * The heartbeat while the node is unreachable: the indexer is alive, the head is unknown (left as it
 * was) and the start of the outage is kept (rpc_error_since), so PHP can say "chain unreachable since …"
 * and report the lag as unknown instead of the stale head's 0 (§7, TC35).
 */
async function rpcDown(db) {
  await run(
    db,
    'INSERT INTO chain_state (id, indexer_heartbeat_at, rpc_error_since) VALUES (1, NOW(), NOW()) '
      + 'ON DUPLICATE KEY UPDATE indexer_heartbeat_at = NOW(), rpc_error_since = COALESCE(rpc_error_since, NOW())',
  );
}

/**
 * Sets the chain identity and the cursor (first run, reset, deployment found after a reset, rewind).
 * lastIndexedHash is the hash of the cursor block when known (a rewind's fork block), else null.
 * @param {{ chainId: number, genesisHash: string, deployBlock: number|null, lastIndexedBlock: number|null, lastIndexedHash?: string|null, head: number|null, incrementReset: boolean }} s
 */
async function writeIdentity(conn, s) {
  await run(
    conn,
    'UPDATE chain_state SET chain_id = ?, genesis_hash = ?, deploy_block = ?, last_indexed_block = ?, last_indexed_hash = ?, '
      + 'head_block = COALESCE(?, head_block), indexer_heartbeat_at = NOW(), '
      + 'reset_count = reset_count + ? WHERE id = 1',
    [s.chainId, s.genesisHash, s.deployBlock, s.lastIndexedBlock, s.lastIndexedHash || null, s.head, s.incrementReset ? 1 : 0],
  );
}

/**
 * Moves the cursor after a committed range, with the hash of the cursor block (what the next process
 * checks the node against). `hash` undefined keeps the stored one: the cursor stayed where another
 * indexer had already put it.
 */
async function advanceCursor(conn, lastIndexedBlock, head, hash) {
  if (hash === undefined) {
    await run(
      conn,
      'UPDATE chain_state SET last_indexed_block = ?, head_block = ?, indexer_heartbeat_at = NOW() WHERE id = 1',
      [lastIndexedBlock, head],
    );
    return;
  }
  await run(
    conn,
    'UPDATE chain_state SET last_indexed_block = ?, last_indexed_hash = ?, head_block = ?, indexer_heartbeat_at = NOW() WHERE id = 1',
    [lastIndexedBlock, hash, head],
  );
}

/**
 * Inserts decoded events; a (tx_hash, log_index) that is already there is left untouched, so
 * replaying a range never duplicates or rewrites a row.
 * @param {object[]} events rows as built by the indexer
 * @returns {Promise<number>} rows actually inserted
 */
async function insertEvents(conn, events) {
  let inserted = 0;
  for (let start = 0; start < events.length; start += INSERT_CHUNK) {
    const chunk = events.slice(start, start + INSERT_CHUNK);
    const values = chunk.map((e) => [
      e.chainId,
      e.contractName,
      e.contractAddress,
      e.eventName,
      e.txHash,
      e.logIndex,
      e.blockNumber,
      e.blockHash,
      e.blockTimestamp,
      e.txFrom,
      e.recordKey,
      e.argsJson,
      e.gasUsed,
    ]);
    // eslint-disable-next-line no-await-in-loop
    const result = await run(
      conn,
      'INSERT INTO chain_events (chain_id, contract_name, contract_address, event_name, tx_hash, log_index, '
        + 'block_number, block_hash, block_timestamp, tx_from, record_key, args_json, gas_used) VALUES ? '
        + 'ON DUPLICATE KEY UPDATE id = id',
      [values],
    );
    // With ON DUPLICATE KEY UPDATE, an unchanged duplicate counts 0 affected rows, an insert 1.
    inserted += result.affectedRows;
  }
  return inserted;
}

/** Deletes every event (a chain reset: nothing from the old chain may be served). */
async function clearEvents(conn) {
  const result = await run(conn, 'DELETE FROM chain_events');
  return result.affectedRows;
}

/** Deletes the events above a block (the chain was rewound under the same genesis). */
async function deleteEventsAbove(conn, blockNumber) {
  const result = await run(conn, 'DELETE FROM chain_events WHERE block_number > ?', [blockNumber]);
  return result.affectedRows;
}

async function countEvents(db) {
  const rows = await run(db, 'SELECT COUNT(*) AS n FROM chain_events');
  return Number(rows[0].n);
}

/** The newest indexed block that has events, with its hash (continuity check after a restart). */
async function latestEventBlock(db) {
  const rows = await run(
    db,
    'SELECT block_number, block_hash FROM chain_events ORDER BY block_number DESC, log_index DESC LIMIT 1',
  );
  return rows[0] ? { number: Number(rows[0].block_number), hash: String(rows[0].block_hash).toLowerCase() } : null;
}

/** Distinct (block_number, block_hash) pairs at or below a block, newest first. */
async function eventBlocksAtOrBelow(db, blockNumber, limit) {
  const rows = await run(
    db,
    'SELECT DISTINCT block_number, block_hash FROM chain_events WHERE block_number <= ? '
      + 'ORDER BY block_number DESC LIMIT ?',
    [blockNumber, limit],
  );
  return rows.map((r) => ({ number: Number(r.block_number), hash: String(r.block_hash).toLowerCase() }));
}

/** Whether chain_events holds an event of a contract outside `addresses` (a redeploy on the same chain). */
async function hasForeignEvents(db, addresses) {
  const rows = await run(db, 'SELECT id FROM chain_events WHERE contract_address NOT IN (?) LIMIT 1', [addresses]);
  return rows.length > 0;
}

/** Events of one transaction, in log order. */
async function eventsForTx(db, txHash) {
  const rows = await run(
    db,
    'SELECT id, contract_name, contract_address, event_name, log_index, block_number, block_hash, '
      + 'block_timestamp, record_key FROM chain_events WHERE tx_hash = ? ORDER BY log_index',
    [txHash],
  );
  return rows.map((r) => ({
    id: Number(r.id),
    contractName: r.contract_name,
    contractAddress: String(r.contract_address).toLowerCase(),
    eventName: r.event_name,
    logIndex: Number(r.log_index),
    blockNumber: Number(r.block_number),
    blockHash: String(r.block_hash).toLowerCase(),
    blockTimestamp: Number(r.block_timestamp),
    recordKey: r.record_key ? String(r.record_key).toLowerCase() : null,
  }));
}

// ---------------------------------------------------------------------------------------------
// chain_anchors

const ANCHOR_COLUMNS = 'id, record_type, record_id, action, record_key, content_hash, signing_path, contract_name, function_name, '
  + 'calldata, expected_digest, signer_address, actor_user_id, tx_hash, chain_id, genesis_hash, attempts, '
  + 'TIMESTAMPDIFF(SECOND, COALESCE(submitted_at, updated_at), NOW()) AS age_seconds';

function normaliseAnchor(r) {
  const lower = (v) => (v === null || v === undefined ? null : String(v).toLowerCase());
  return {
    id: r.id,
    recordType: r.record_type,
    recordId: r.record_id,
    action: r.action,
    recordKey: lower(r.record_key),
    contentHash: lower(r.content_hash),
    signingPath: r.signing_path,
    contractName: r.contract_name,
    functionName: r.function_name,
    calldata: lower(r.calldata),
    expectedDigest: lower(r.expected_digest),
    signerAddress: lower(r.signer_address),
    actorUserId: r.actor_user_id,
    txHash: lower(r.tx_hash),
    chainId: r.chain_id === null ? null : Number(r.chain_id),
    genesisHash: lower(r.genesis_hash),
    attempts: Number(r.attempts),
    ageSeconds: r.age_seconds === null ? null : Number(r.age_seconds),
  };
}

/**
 * Anchors waiting for the indexer: status 'submitted' with a transaction hash, at most `limit`.
 *
 * The order is fair, so no pile of hashes can starve the rest (e.g. hundreds of browser-posted hashes
 * the node never saw, each kept INDEXER_SUBMIT_TIMEOUT_MINUTES before it is requeued):
 *  1. anchors whose transaction already has indexed events come first (they can settle now);
 *  2. the rest go round-robin: never examined first, then the least recently examined
 *     (last_checked_at, which markChecked bumps for every anchor a pass could not settle).
 */
async function submittedAnchors(db, limit) {
  const rows = await run(
    db,
    `SELECT ${ANCHOR_COLUMNS} FROM chain_anchors WHERE status = 'submitted' AND tx_hash IS NOT NULL `
      + 'ORDER BY EXISTS (SELECT 1 FROM chain_events e WHERE e.tx_hash = chain_anchors.tx_hash) DESC, '
      + 'last_checked_at IS NOT NULL, last_checked_at, submitted_at, id LIMIT ?',
    [limit],
  );
  return rows.map(normaliseAnchor);
}

/** Records that a pass examined these submitted anchors without settling them (the rotation above). */
async function markChecked(db, ids) {
  for (let start = 0; start < ids.length; start += 500) {
    // eslint-disable-next-line no-await-in-loop
    await run(
      db,
      "UPDATE chain_anchors SET last_checked_at = NOW() WHERE status = 'submitted' AND id IN (?)",
      [ids.slice(start, start + 500)],
    );
  }
}

/** The wallet a user bound (chain_accounts), lowercase, or null. */
async function boundAddress(db, userId) {
  if (!userId) {
    return null;
  }
  const rows = await run(db, 'SELECT address FROM chain_accounts WHERE user_id = ?', [userId]);
  return rows[0] ? String(rows[0].address).toLowerCase() : null;
}

/**
 * Settles a submitted anchor: 'confirmed', 'reverted' or 'failed'. Only a row still 'submitted'
 * with the same tx_hash changes. A user-signed anchor that failed because the transaction is not its
 * own (anchors.FOREIGN_TX_CODES) gives the hash up (tx_hash NULL): it was a post-back of someone else's
 * transaction, which that transaction's own step must still be able to record (§18).
 * @returns {Promise<boolean>} whether the row changed
 */
async function settleAnchor(db, anchor, outcome) {
  const release = anchor.signingPath === 'A' && outcome.status === 'failed' && FOREIGN_TX_CODES.has(outcome.lastError);
  const result = await run(
    db,
    'UPDATE chain_anchors SET status = ?, last_error = ?, block_number = ?, block_timestamp = ?, gas_used = ?, '
      + 'event_id = ?, chain_id = ?, genesis_hash = ?, '
      + "confirmed_at = CASE WHEN ? = 'confirmed' THEN NOW() ELSE confirmed_at END, next_attempt_at = NULL, "
      + 'tx_hash = CASE WHEN ? THEN NULL ELSE tx_hash END '
      + "WHERE id = ? AND status = 'submitted' AND tx_hash = ?",
    [
      outcome.status,
      outcome.lastError,
      outcome.blockNumber,
      outcome.blockTimestamp,
      outcome.gasUsed,
      outcome.eventId,
      outcome.chainId,
      outcome.genesisHash,
      outcome.status,
      release ? 1 : 0,
      anchor.id,
      anchor.txHash,
    ],
  );
  return result.affectedRows === 1;
}

/**
 * A submitted transaction the node no longer knows (dropped, or sent to a chain since reset): back
 * to 'pending' so the PHP queue resubmits it (Path B) or the page offers a retry (Path A). The old
 * hash is cleared: a pending anchor has no transaction.
 */
async function requeueAnchor(db, anchor) {
  const result = await run(
    db,
    "UPDATE chain_anchors SET status = 'pending', attempts = attempts + 1, tx_hash = NULL, submitted_at = NULL, "
      + "next_attempt_at = NOW(), last_error = 'tx_dropped' "
      + "WHERE id = ? AND status = 'submitted' AND tx_hash = ?",
    [anchor.id, anchor.txHash],
  );
  return result.affectedRows === 1;
}

/**
 * Chain reset: anchors confirmed on another chain (or with no recorded chain), and anchors submitted
 * to another chain, become 'orphaned'. Submitted anchors with no recorded chain are decided by the
 * caller (their transaction is looked up on the new chain) and passed in `submittedIds`. Pending
 * anchors created for another chain instance (a recorded genesis_hash, e.g. the steps of a demo seed
 * plan that never ran) can never be sent there any more: they are orphaned too. Pending anchors with
 * no recorded chain wait for whatever chain is current.
 * @returns {Promise<number>} rows orphaned
 */
async function orphanAnchors(conn, newGenesis, submittedIds, reason) {
  let orphaned = 0;
  const planned = await run(
    conn,
    "UPDATE chain_anchors SET status = 'orphaned', last_error = ?, next_attempt_at = NULL "
      + "WHERE status = 'pending' AND genesis_hash IS NOT NULL AND genesis_hash <> ?",
    [reason, newGenesis],
  );
  orphaned += planned.affectedRows;
  const confirmed = await run(
    conn,
    "UPDATE chain_anchors SET status = 'orphaned', last_error = ? "
      + "WHERE status = 'confirmed' AND (genesis_hash IS NULL OR genesis_hash <> ?)",
    [reason, newGenesis],
  );
  orphaned += confirmed.affectedRows;
  const submitted = await run(
    conn,
    "UPDATE chain_anchors SET status = 'orphaned', last_error = ? "
      + "WHERE status = 'submitted' AND genesis_hash IS NOT NULL AND genesis_hash <> ?",
    [reason, newGenesis],
  );
  orphaned += submitted.affectedRows;
  for (let start = 0; start < submittedIds.length; start += 500) {
    const ids = submittedIds.slice(start, start + 500);
    // eslint-disable-next-line no-await-in-loop
    const result = await run(
      conn,
      "UPDATE chain_anchors SET status = 'orphaned', last_error = ? "
        + "WHERE status = 'submitted' AND genesis_hash IS NULL AND id IN (?)",
      [reason, ids],
    );
    orphaned += result.affectedRows;
  }
  return orphaned;
}

/**
 * A redeploy on the same chain: every confirmed anchor (it points at the old contracts) and the
 * submitted anchors the caller found to target the old contracts become 'orphaned'.
 */
async function orphanAllConfirmed(conn, submittedIds, reason) {
  let orphaned = 0;
  const confirmed = await run(
    conn,
    "UPDATE chain_anchors SET status = 'orphaned', last_error = ? WHERE status = 'confirmed'",
    [reason],
  );
  orphaned += confirmed.affectedRows;
  for (let start = 0; start < submittedIds.length; start += 500) {
    const ids = submittedIds.slice(start, start + 500);
    // eslint-disable-next-line no-await-in-loop
    const result = await run(
      conn,
      "UPDATE chain_anchors SET status = 'orphaned', last_error = ? WHERE status = 'submitted' AND id IN (?)",
      [reason, ids],
    );
    orphaned += result.affectedRows;
  }
  return orphaned;
}

/** A rewind under the same genesis: anchors confirmed above the fork block become 'orphaned'. */
async function orphanConfirmedAbove(conn, blockNumber, reason) {
  const result = await run(
    conn,
    "UPDATE chain_anchors SET status = 'orphaned', last_error = ? WHERE status = 'confirmed' AND block_number > ?",
    [reason, blockNumber],
  );
  return result.affectedRows;
}

/**
 * Submitted anchors that a reset must decide on: with `withoutChainOnly`, those with no recorded
 * chain (a genesis reset orphans the others by their genesis_hash); otherwise all of them.
 */
async function submittedForReset(db, withoutChainOnly) {
  const rows = await run(
    db,
    "SELECT id, tx_hash FROM chain_anchors WHERE status = 'submitted' AND tx_hash IS NOT NULL"
      + (withoutChainOnly ? ' AND genesis_hash IS NULL' : ''),
  );
  return rows.map((r) => ({ id: r.id, txHash: String(r.tx_hash).toLowerCase() }));
}

module.exports = {
  advanceCursor,
  boundAddress,
  clearEvents,
  countEvents,
  deleteEventsAbove,
  eventBlocksAtOrBelow,
  eventsForTx,
  getState,
  heartbeat,
  hasForeignEvents,
  insertEvents,
  latestEventBlock,
  lockState,
  markChecked,
  orphanAllConfirmed,
  orphanAnchors,
  orphanConfirmedAbove,
  requeueAnchor,
  rpcDown,
  settleAnchor,
  submittedAnchors,
  submittedForReset,
  writeIdentity,
};
