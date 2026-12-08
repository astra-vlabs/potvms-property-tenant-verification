'use strict';

/**
 * Backfill correctness (docs/CHAIN-ARCHITECTURE.md §6 Path C): on first run the indexer stores the
 * chain identity and indexes every log of the six contracts from the deploy block, exactly once,
 * with the decoded fields the PHP side reads (§13).
 */

const assert = require('node:assert/strict');
const { after, before, describe, it } = require('node:test');
const { Interface } = require('ethers');

const chain = require('./support/chain');
const db = require('./support/db');
const { Harness } = require('./support/harness');

/** Every event of the six contracts (29 types). */
const ALL_EVENTS = {
  POTVMSRegistry: ['AdminTransferStarted', 'AdminTransferred', 'ImportsSealed', 'InstitutionCommitted', 'RegistryPaused', 'RegistryUnpaused', 'RoleGranted', 'RoleRevoked'],
  PropertyAnchor: ['ManagementTransferred', 'PropertyAnchored', 'PropertyEndorsed', 'PropertyImported', 'PropertyRecommitted'],
  TenancyAttestation: ['TenancyConfirmed', 'TenancyEnded', 'TenancyImported', 'TenancyProposed', 'TenancyRecommitted', 'TenancyRejected'],
  CertificateRegistry: ['CertificateImported', 'CertificateIssued', 'CertificateRevoked'],
  AuditAnchor: ['BatchAnchored', 'BatchVoided'],
  InvestigativeAccess: ['AccessDecided', 'AccessExpired', 'AccessExtended', 'AccessRequested', 'AccessRevoked'],
};

/** What the indexer should have stored for a raw log, computed independently with ethers. */
function expectedRow(log, deployment, blocks, receipts) {
  const name = Object.keys(deployment.contracts).find((n) => deployment.contracts[n].address.toLowerCase() === log.address.toLowerCase());
  const iface = new Interface(deployment.contracts[name].abi);
  const parsed = iface.parseLog(log);
  const args = {};
  let recordKey = null;
  parsed.fragment.inputs.forEach((input, i) => {
    const v = parsed.args[i];
    let out;
    if (input.type === 'address' || input.type.startsWith('bytes')) out = String(v).toLowerCase();
    else if (input.type === 'bool') out = v;
    else if (input.type === 'tuple') out = v;
    else out = v.toString();
    args[input.name] = out;
    if (recordKey === null && input.type === 'bytes32') recordKey = out;
  });
  const blockNumber = Number(log.blockNumber);
  const receipt = receipts.get(log.transactionHash.toLowerCase());
  return {
    contract_name: name,
    contract_address: log.address.toLowerCase(),
    event_name: parsed.name,
    tx_hash: log.transactionHash.toLowerCase(),
    log_index: String(Number(log.logIndex)),
    block_number: String(blockNumber),
    block_hash: log.blockHash.toLowerCase(),
    block_timestamp: String(blocks.get(blockNumber).timestamp),
    tx_from: receipt.from.toLowerCase(),
    record_key: recordKey,
    args,
    gas_used: String(receipt.gasUsed),
    chain_id: '1337',
  };
}

describe('backfill', () => {
  let h;
  let scenario;

  before(async () => {
    h = await Harness.create();
    scenario = await chain.emitEveryEvent(h.s);
  });

  after(async () => {
    await h.close();
  });

  it('stores the chain identity on first run and indexes every emitted event exactly once', async () => {
    const indexer = h.indexer();
    const result = await indexer.runOnce();
    assert.equal(result.ok, true);

    const { deployment, provider } = h.s;
    const head = await provider.getBlockNumber();
    const genesis = await provider.getBlock(0);

    const state = await db.state(h.pool);
    assert.equal(state.chain_id, '1337');
    assert.equal(state.genesis_hash, genesis.hash.toLowerCase());
    assert.equal(state.deploy_block, String(deployment.deployBlock));
    assert.equal(state.last_indexed_block, String(head));
    assert.equal(state.head_block, String(head));
    assert.equal(state.reset_count, 0);
    assert.ok(state.indexer_heartbeat_at, 'heartbeat written');

    // Ground truth: every log of the six contracts, straight from the node.
    const logs = await chain.logsFromNode(provider, deployment, 0, head);
    const blocks = new Map();
    const receipts = new Map();
    for (const log of logs) {
      const n = Number(log.blockNumber);
      if (!blocks.has(n)) blocks.set(n, await provider.getBlock(n));
      const tx = log.transactionHash.toLowerCase();
      if (!receipts.has(tx)) receipts.set(tx, await provider.getTransactionReceipt(tx));
    }

    const rows = await db.events(h.pool);
    assert.equal(rows.length, logs.length, 'one row per log');
    const keyed = new Map(rows.map((r) => [`${r.tx_hash}:${r.log_index}`, r]));
    assert.equal(keyed.size, rows.length, 'no duplicate (tx_hash, log_index)');

    for (const log of logs) {
      const want = expectedRow(log, deployment, blocks, receipts);
      const got = keyed.get(`${want.tx_hash}:${want.log_index}`);
      assert.ok(got, `log ${want.tx_hash}:${want.log_index} (${want.event_name}) indexed`);
      for (const field of ['contract_name', 'contract_address', 'event_name', 'block_number', 'block_hash', 'block_timestamp', 'tx_from', 'record_key', 'gas_used', 'chain_id']) {
        assert.equal(got[field], want[field], `${want.event_name}.${field}`);
      }
      assert.deepEqual(JSON.parse(got.args_json), want.args, `${want.event_name} args`);
    }

    // Every one of the 29 event types was seen.
    for (const [contract, names] of Object.entries(ALL_EVENTS)) {
      for (const name of names) {
        assert.ok(rows.some((r) => r.contract_name === contract && r.event_name === name), `${contract}.${name} indexed`);
      }
    }
    assert.ok(!rows.some((r) => r.event_name === 'Unknown'));
  });

  it('formats args as the PHP side reads them: lowercase hex, decimal strings, booleans', async () => {
    const rows = await db.events(h.pool);
    const granted = rows.find((r) => r.event_name === 'RoleGranted' && JSON.parse(r.args_json).role === '5');
    const args = JSON.parse(granted.args_json);
    assert.match(args.account, /^0x[0-9a-f]{40}$/);
    assert.equal(args.institutionKey, `0x${'00'.repeat(32)}`);
    assert.equal(args.accessLevel, '0');
    assert.equal(granted.record_key, args.institutionKey, 'record_key is the first bytes32 argument');

    const imported = rows.find((r) => r.event_name === 'PropertyImported');
    assert.equal(JSON.parse(imported.args_json).endorsed, true);
    assert.equal(imported.record_key, chain.recordKey('property', '22222222-2222-4222-8222-222222222222'));

    const batch = rows.find((r) => r.event_name === 'BatchAnchored');
    assert.equal(batch.record_key, chain.commitment('root1'));
    assert.deepEqual(JSON.parse(batch.args_json), {
      root: chain.commitment('root1'), index: '0', fromSeq: '1', toSeq: '3', count: '3',
    });

    const paused = rows.find((r) => r.event_name === 'RegistryPaused');
    assert.equal(paused.record_key, null, 'no bytes32 argument, no record key');

    const confirmed = rows.find((r) => r.event_name === 'TenancyConfirmed' && r.record_key === scenario.t1.key);
    assert.equal(confirmed.tx_from, h.s.a.tenantA.address.toLowerCase(), 'tx_from is the tenant who signed');
  });

  it('indexes the same rows with small ranges as with one large range', async () => {
    const before = (await db.events(h.pool)).map((r) => `${r.tx_hash}:${r.log_index}:${r.event_name}:${r.args_json}`);
    await h.pool.query('DELETE FROM chain_events');
    await h.pool.query('DELETE FROM chain_state');
    const indexer = h.indexer({ INDEXER_BLOCK_RANGE: '3' });
    const result = await indexer.runOnce();
    assert.equal(result.ok, true);
    assert.ok(indexer.stats.ranges > 10, 'many small ranges');
    const afterRows = (await db.events(h.pool)).map((r) => `${r.tx_hash}:${r.log_index}:${r.event_name}:${r.args_json}`);
    assert.deepEqual(afterRows, before);
  });

  it('follows the head: new events are indexed by the next pass', async () => {
    const indexer = h.indexer();
    await indexer.runOnce();
    const count = (await db.events(h.pool)).length;
    const { c, a } = h.s;
    const receipt = await chain.send(c.POTVMSRegistry.grantRole(a.nominee.address, chain.Role.TENANT, `0x${'00'.repeat(32)}`, 0));
    await indexer.runOnce();
    const rows = await db.events(h.pool);
    assert.equal(rows.length, count + 1);
    const last = rows[rows.length - 1];
    assert.equal(last.tx_hash, receipt.hash.toLowerCase());
    assert.equal(last.event_name, 'RoleGranted');
    const state = await db.state(h.pool);
    assert.equal(state.last_indexed_block, String(receipt.blockNumber));
  });

  it('never writes a domain table', async () => {
    const [rows] = await h.pool.query('SELECT (SELECT COUNT(*) FROM tenancies) + (SELECT COUNT(*) FROM properties) + (SELECT COUNT(*) FROM certificates) AS n');
    assert.equal(Number(rows[0].n), 0);
  });
});
