'use strict';

/**
 * Anchor confirmation (docs/CHAIN-ARCHITECTURE.md §6, §12, §13, §15): a 'submitted' chain_anchors row
 * is settled only from a mined receipt that the indexer has indexed. It becomes 'confirmed' only when
 * the transaction succeeded, came from the expected wallet (Path A: the acting user's bound wallet,
 * always), called the expected function with exactly the calldata PHP recorded (every anchor records
 * one), committed the anchor's own content_hash, and emitted the expected event for the anchor's key
 * (TC29: never on a hash alone). A reverted transaction becomes 'reverted' with its decoded reason; a
 * forgotten one returns to 'pending'; unknown hashes never block the others.
 */

const assert = require('node:assert/strict');
const { after, before, beforeEach, describe, it } = require('node:test');
const { randomBytes, randomUUID } = require('crypto');

const chain = require('./support/chain');
const db = require('./support/db');
const { Harness } = require('./support/harness');

const ZERO32 = `0x${'00'.repeat(32)}`;

/** Sends raw calldata from `signer` with a fixed gas limit (so a reverting call is still mined). */
async function sendRaw(signer, to, data, gasLimit = 500000) {
  const tx = await signer.sendTransaction({ to, data, gasLimit });
  const receipt = await tx.wait().catch((error) => error.receipt);
  return { hash: tx.hash.toLowerCase(), receipt };
}

describe('anchor confirmation', () => {
  let h;
  let s;
  let property;
  let today;
  let tenantUser;
  let counter = 0;

  const nextId = () => {
    counter += 1;
    return `77777777-7777-4777-8777-${String(counter).padStart(12, '0')}`;
  };

  /** A fresh proposal by landlord A to `tenant` (default tenant A) on its own unit (no overlap between tests). */
  async function proposal(tenant = s.a.tenantA) {
    const id = nextId();
    return chain.proposeTenancy(s, {
      id, property, unitId: id, tenant, landlord: s.a.landlordA, start: today, end: today + 30 * chain.DAY,
    });
  }

  function confirmCalldata(t, digest = t.digest) {
    return s.c.TenancyAttestation.interface.encodeFunctionData('confirmTenancy', [t.key, digest]);
  }

  /** Issues a certificate on a freshly confirmed tenancy; returns its key, commitment and receipt. */
  async function issuedCertificate(label) {
    const t = await proposal();
    await chain.send(s.c.TenancyAttestation.connect(s.a.tenantA).confirmTenancy(t.key, t.digest));
    const key = chain.utf8Key(`potvms:certificate:${randomBytes(16).toString('hex')}`);
    const content = chain.commitment(label);
    const now = await chain.latestTime(s.provider);
    const receipt = await chain.send(s.c.CertificateRegistry.issueCertificate(key, t.key, content, now, now + 10 * chain.DAY));
    return { key, content, receipt };
  }

  async function settle() {
    const indexer = h.indexer();
    const result = await indexer.runOnce();
    assert.equal(result.ok, true);
    return indexer;
  }

  before(async () => {
    h = await Harness.create();
    s = h.s;
    property = await chain.endorsedProperty(s, '88888888-8888-4888-8888-888888888888', 'STAND 1 MILTON PARK');
    today = chain.harareMidnight(await chain.latestTime(s.provider));
    // The acting user of the Path A anchors below: a test user whose bound wallet is tenant A.
    tenantUser = await db.bindTestWallet(h.pool, s.a.tenantA.address);
  });

  beforeEach(async () => {
    await h.pool.query('DELETE FROM chain_anchors');
  });

  after(async () => {
    await db.removeTestWallet(h.pool);
    await h.close();
  });

  it('confirms a system-signed (Path B) certificate issue with the matching event', async () => {
    const cert = await issuedCertificate('cert');
    const id = await db.insertAnchor(h.pool, {
      record_key: cert.key,
      content_hash: cert.content,
      calldata: await chain.inputOf(s.provider, cert.receipt.hash),
      tx_hash: cert.receipt.hash.toLowerCase(),
      signer_address: s.a.admin.address.toLowerCase(),
    });
    await settle();

    const { receipt } = cert;
    const row = await db.anchor(h.pool, id);
    assert.equal(row.status, 'confirmed');
    assert.equal(row.last_error, null);
    assert.equal(row.block_number, String(receipt.blockNumber));
    const block = await s.provider.getBlock(receipt.blockNumber);
    assert.equal(row.block_timestamp, String(block.timestamp));
    assert.equal(row.gas_used, String(receipt.gasUsed));
    assert.equal(row.chain_id, '1337');
    assert.equal(row.genesis_hash, (await s.provider.getBlock(0)).hash.toLowerCase());
    assert.ok(row.confirmed_at);
    const [events] = await h.pool.query('SELECT * FROM chain_events WHERE id = ?', [row.event_id]);
    assert.equal(events[0].event_name, 'CertificateIssued');
    assert.equal(events[0].record_key, cert.key);
    assert.equal(events[0].tx_hash, receipt.hash.toLowerCase());
  });

  it('confirms a user-signed (Path A) tenancy confirmation sent with exactly the rendered calldata (TC29)', async () => {
    const t = await proposal();
    const data = confirmCalldata(t);
    const { hash } = await sendRaw(s.a.tenantA, await s.c.TenancyAttestation.getAddress(), data);
    const id = await db.insertAnchor(h.pool, {
      record_type: 'tenancy',
      action: 'confirm',
      record_key: t.key,
      signing_path: 'A',
      contract_name: 'TenancyAttestation',
      function_name: 'confirmTenancy',
      calldata: data,
      expected_digest: t.digest,
      signer_address: s.a.tenantA.address.toLowerCase(),
      actor_user_id: tenantUser,
      tx_hash: hash,
    });
    await settle();
    const row = await db.anchor(h.pool, id);
    assert.equal(row.status, 'confirmed');
    const [events] = await h.pool.query('SELECT event_name, tx_from FROM chain_events WHERE id = ?', [row.event_id]);
    assert.equal(events[0].event_name, 'TenancyConfirmed');
    assert.equal(events[0].tx_from, s.a.tenantA.address.toLowerCase());
  });

  it('marks a reverted transaction reverted, with the revert reason re-derived by replay, and never confirmed', async () => {
    const t = await proposal();
    const wrongDigest = chain.commitment('not what the tenant was shown');
    const data = confirmCalldata(t, wrongDigest);
    const { hash, receipt } = await sendRaw(s.a.tenantA, await s.c.TenancyAttestation.getAddress(), data);
    assert.equal(receipt.status, 0, 'the transaction was mined and reverted');
    const id = await db.insertAnchor(h.pool, {
      record_type: 'tenancy',
      record_key: t.key,
      signing_path: 'A',
      contract_name: 'TenancyAttestation',
      function_name: 'confirmTenancy',
      calldata: data,
      signer_address: s.a.tenantA.address.toLowerCase(),
      actor_user_id: tenantUser,
      tx_hash: hash,
    });
    await settle();
    const row = await db.anchor(h.pool, id);
    assert.equal(row.status, 'reverted');
    assert.equal(row.last_error, 'ProposalMismatch');
    assert.equal(row.block_number, String(receipt.blockNumber));
    assert.equal(row.confirmed_at, null);
    assert.equal(row.event_id, null);
  });

  it('decodes other custom errors, e.g. a non-tenant trying to confirm (NotTenancyTenant)', async () => {
    const t = await proposal();
    const data = confirmCalldata(t);
    const { hash } = await sendRaw(s.a.tenantB, await s.c.TenancyAttestation.getAddress(), data);
    const id = await db.insertAnchor(h.pool, {
      record_key: t.key, signing_path: 'A', contract_name: 'TenancyAttestation', function_name: 'confirmTenancy', calldata: data, signer_address: s.a.tenantA.address.toLowerCase(), actor_user_id: tenantUser, tx_hash: hash,
    });
    await settle();
    const row = await db.anchor(h.pool, id);
    assert.equal(row.status, 'reverted');
    assert.equal(row.last_error, 'NotTenancyTenant');
  });

  it('fails a successful transaction from the wrong wallet (sender_mismatch)', async () => {
    // The landlord withdraws the proposal: a successful rejectTenancy, but the anchor's acting user is the tenant.
    const t = await proposal();
    const data = s.c.TenancyAttestation.interface.encodeFunctionData('rejectTenancy', [t.key, ZERO32]);
    const { hash, receipt } = await sendRaw(s.a.landlordA, await s.c.TenancyAttestation.getAddress(), data);
    assert.equal(receipt.status, 1);
    const id = await db.insertAnchor(h.pool, {
      record_key: t.key, signing_path: 'A', contract_name: 'TenancyAttestation', function_name: 'rejectTenancy', calldata: data, signer_address: s.a.tenantA.address.toLowerCase(), actor_user_id: tenantUser, tx_hash: hash,
    });
    await settle();
    const row = await db.anchor(h.pool, id);
    assert.equal(row.status, 'failed');
    assert.equal(row.last_error, 'sender_mismatch');
    assert.equal(row.confirmed_at, null);
  });

  it('gives up the hash of a transaction that is not the anchor\'s own, so its rightful step can record it (§18)', async () => {
    // Review finding (transaction-hash squatting): the tenant's step claimed the landlord's mined withdrawal.
    const t = await proposal();
    const data = s.c.TenancyAttestation.interface.encodeFunctionData('rejectTenancy', [t.key, ZERO32]);
    const { hash } = await sendRaw(s.a.landlordA, await s.c.TenancyAttestation.getAddress(), data);
    const squatter = await db.insertAnchor(h.pool, {
      record_key: t.key, signing_path: 'A', contract_name: 'TenancyAttestation', function_name: 'rejectTenancy', calldata: data, signer_address: s.a.tenantA.address.toLowerCase(), actor_user_id: tenantUser, tx_hash: hash,
    });
    await settle();
    const failed = await db.anchor(h.pool, squatter);
    assert.equal(failed.status, 'failed');
    assert.equal(failed.last_error, 'sender_mismatch');
    assert.equal(failed.tx_hash, null, 'the claimed hash is released');

    // The landlord's own step records the same hash and is confirmed with it (the test user is bound to the
    // landlord's wallet for this, then back to tenant A for the other tests).
    const landlordUser = await db.bindTestWallet(h.pool, s.a.landlordA.address);
    try {
      const owner = await db.insertAnchor(h.pool, {
        record_key: t.key, signing_path: 'A', contract_name: 'TenancyAttestation', function_name: 'rejectTenancy', calldata: data, signer_address: s.a.landlordA.address.toLowerCase(), actor_user_id: landlordUser, tx_hash: hash,
      });
      await settle();
      const confirmed = await db.anchor(h.pool, owner);
      assert.equal(confirmed.status, 'confirmed');
      assert.equal(confirmed.tx_hash, hash);
    } finally {
      await db.bindTestWallet(h.pool, s.a.tenantA.address);
    }
  });

  it('checks every Path A sender against the wallet the acting user bound, whatever signer_address says (review F6)', async () => {
    const t1 = await proposal();
    const d1 = confirmCalldata(t1);
    const ok = await sendRaw(s.a.tenantA, await s.c.TenancyAttestation.getAddress(), d1);
    const good = await db.insertAnchor(h.pool, {
      record_key: t1.key, signing_path: 'A', contract_name: 'TenancyAttestation', function_name: 'confirmTenancy', calldata: d1, actor_user_id: tenantUser, tx_hash: ok.hash,
    });

    // Tenant B confirms its own proposal, but the anchor's acting user is bound to tenant A.
    const t2 = await proposal(s.a.tenantB);
    const d2 = confirmCalldata(t2);
    const other = await sendRaw(s.a.tenantB, await s.c.TenancyAttestation.getAddress(), d2);
    const wrong = await db.insertAnchor(h.pool, {
      record_key: t2.key, signing_path: 'A', contract_name: 'TenancyAttestation', function_name: 'confirmTenancy', calldata: d2, actor_user_id: tenantUser, tx_hash: other.hash,
    });

    // The same, but the submitter also stored tenant B as a "claimed sender" in signer_address: the
    // binding still decides, so this does not confirm either (it did before the review fix).
    const t3 = await proposal(s.a.tenantB);
    const d3 = confirmCalldata(t3);
    const claimed = await sendRaw(s.a.tenantB, await s.c.TenancyAttestation.getAddress(), d3);
    const claimedId = await db.insertAnchor(h.pool, {
      record_key: t3.key, signing_path: 'A', contract_name: 'TenancyAttestation', function_name: 'confirmTenancy', calldata: d3, actor_user_id: tenantUser, signer_address: s.a.tenantB.address.toLowerCase(), tx_hash: claimed.hash,
    });

    // A Path A anchor whose acting user bound no wallet cannot be attributed, even with a signer_address.
    const t4 = await proposal();
    const d4 = confirmCalldata(t4);
    const unbound = await sendRaw(s.a.tenantA, await s.c.TenancyAttestation.getAddress(), d4);
    const orphanId = await db.insertAnchor(h.pool, {
      record_key: t4.key, signing_path: 'A', contract_name: 'TenancyAttestation', function_name: 'confirmTenancy', calldata: d4, signer_address: s.a.tenantA.address.toLowerCase(), tx_hash: unbound.hash,
    });

    await settle();
    assert.equal((await db.anchor(h.pool, good)).status, 'confirmed');
    for (const [id, code] of [[wrong, 'sender_mismatch'], [claimedId, 'sender_mismatch'], [orphanId, 'sender_unbound']]) {
      // eslint-disable-next-line no-await-in-loop
      const row = await db.anchor(h.pool, id);
      assert.equal(row.status, 'failed', code);
      assert.equal(row.last_error, code);
    }
  });

  it('fails a Path A transaction whose calldata differs from what the page rendered', async () => {
    const t = await proposal();
    const rendered = s.c.TenancyAttestation.interface.encodeFunctionData('rejectTenancy', [t.key, ZERO32]);
    const sent = s.c.TenancyAttestation.interface.encodeFunctionData('rejectTenancy', [t.key, chain.commitment('other reason')]);
    const { hash } = await sendRaw(s.a.tenantA, await s.c.TenancyAttestation.getAddress(), sent);
    const id = await db.insertAnchor(h.pool, {
      record_key: t.key, signing_path: 'A', contract_name: 'TenancyAttestation', function_name: 'rejectTenancy', calldata: rendered, signer_address: s.a.tenantA.address.toLowerCase(), actor_user_id: tenantUser, tx_hash: hash,
    });
    await settle();
    const row = await db.anchor(h.pool, id);
    assert.equal(row.status, 'failed');
    assert.equal(row.last_error, 'calldata_mismatch');
  });

  it('never confirms an anchor without calldata, nor one whose commitment is not the chain\'s (review F5)', async () => {
    // The chain holds content B for both certificates.
    const blind = await issuedCertificate('content B 1');
    const differs = await issuedCertificate('content B 2');
    const contentA = chain.commitment('content A');
    // No calldata recorded (what a caller of ChainBridgeClient::issueCertificate could write): nothing
    // shows what the anchor meant, so a matching function, key and event are not enough.
    const blindId = await db.insertAnchor(h.pool, {
      record_key: blind.key, content_hash: contentA, calldata: null, tx_hash: blind.receipt.hash.toLowerCase(),
    });
    // Calldata recorded, but the anchor's own content_hash is not what it sent (an inconsistent row).
    const differsId = await db.insertAnchor(h.pool, {
      record_key: differs.key, content_hash: contentA, calldata: await chain.inputOf(s.provider, differs.receipt.hash), tx_hash: differs.receipt.hash.toLowerCase(),
    });
    await settle();
    for (const [id, code] of [[blindId, 'calldata_missing'], [differsId, 'content_mismatch']]) {
      // eslint-disable-next-line no-await-in-loop
      const row = await db.anchor(h.pool, id);
      assert.equal(row.status, 'failed', code);
      assert.equal(row.last_error, code);
      assert.equal(row.confirmed_at, null);
    }
    assert.equal((await s.c.CertificateRegistry.recordOf(blind.key)).contentHash, blind.content, 'the chain holds B, not the anchored A');
  });

  it('never confirms on an unrelated transaction hash (wrong contract, wrong function, wrong key)', async () => {
    const t = await proposal();
    // An unrelated successful transaction: a role grant on the registry.
    const grant = await chain.send(s.c.POTVMSRegistry.grantRole(`0x${randomBytes(20).toString('hex')}`, chain.Role.TENANT, ZERO32, 0));
    const contractMismatch = await db.insertAnchor(h.pool, {
      record_key: t.key, contract_name: 'TenancyAttestation', function_name: 'confirmTenancy', tx_hash: grant.hash.toLowerCase(),
    });
    // The right contract but another function (the landlord's proposal of this very tenancy is not a confirmation).
    const t2 = await proposal();
    const proposeTx = await s.provider.send('eth_getLogs', [{ address: await s.c.TenancyAttestation.getAddress(), topics: [null, t2.key], fromBlock: '0x0', toBlock: 'latest' }]);
    const functionMismatch = await db.insertAnchor(h.pool, {
      record_key: t2.key, contract_name: 'TenancyAttestation', function_name: 'confirmTenancy', tx_hash: proposeTx[0].transactionHash.toLowerCase(),
    });
    // The right function and calldata, but for another record key.
    const t3 = await proposal();
    const confirmed = await chain.send(s.c.TenancyAttestation.connect(s.a.tenantA).confirmTenancy(t3.key, t3.digest));
    const keyMismatch = await db.insertAnchor(h.pool, {
      record_key: t.key, contract_name: 'TenancyAttestation', function_name: 'confirmTenancy', calldata: await chain.inputOf(s.provider, confirmed.hash), tx_hash: confirmed.hash.toLowerCase(),
    });

    await settle();
    const expectations = [[contractMismatch, 'contract_mismatch'], [functionMismatch, 'function_mismatch'], [keyMismatch, 'key_mismatch']];
    for (const [id, code] of expectations) {
      // eslint-disable-next-line no-await-in-loop
      const row = await db.anchor(h.pool, id);
      assert.equal(row.status, 'failed', code);
      assert.equal(row.last_error, code);
      assert.equal(row.confirmed_at, null);
    }
  });

  it('confirms key-less registry calls (role grants) and audit batches keyed by their root', async () => {
    const grant = await chain.send(s.c.POTVMSRegistry.grantRole(`0x${randomBytes(20).toString('hex')}`, chain.Role.TENANT, ZERO32, 0));
    const account = await db.insertAnchor(h.pool, {
      record_type: 'account', record_key: chain.utf8Key('potvms:account:any'), contract_name: 'POTVMSRegistry', function_name: 'grantRole', calldata: await chain.inputOf(s.provider, grant.hash), tx_hash: grant.hash.toLowerCase(),
    });
    const nextSeq = Number(await s.c.AuditAnchor.nextSeq());
    const root = chain.commitment(`root:${nextSeq}`);
    const batch = await chain.send(s.c.AuditAnchor.anchorBatch(root, nextSeq, nextSeq + 1, 2));
    const audit = await db.insertAnchor(h.pool, {
      record_type: 'audit_batch', record_key: root, content_hash: root, contract_name: 'AuditAnchor', function_name: 'anchorBatch', calldata: await chain.inputOf(s.provider, batch.hash), tx_hash: batch.hash.toLowerCase(),
    });
    await settle();
    assert.equal((await db.anchor(h.pool, account)).status, 'confirmed');
    const a = await db.anchor(h.pool, audit);
    assert.equal(a.status, 'confirmed');
    const [events] = await h.pool.query('SELECT event_name FROM chain_events WHERE id = ?', [a.event_id]);
    assert.equal(events[0].event_name, 'BatchAnchored');
  });

  it('waits for INDEXER_CONFIRMATIONS before settling', async () => {
    const t = await proposal();
    const receipt = await chain.send(s.c.TenancyAttestation.connect(s.a.tenantA).confirmTenancy(t.key, t.digest));
    const id = await db.insertAnchor(h.pool, {
      record_key: t.key, contract_name: 'TenancyAttestation', function_name: 'confirmTenancy', calldata: await chain.inputOf(s.provider, receipt.hash), tx_hash: receipt.hash.toLowerCase(),
    });
    const indexer = h.indexer({ INDEXER_CONFIRMATIONS: '2' });
    await indexer.runOnce();
    assert.equal((await db.anchor(h.pool, id)).status, 'submitted', 'not yet 2 blocks deep');
    await s.provider.send('evm_mine', []);
    await indexer.runOnce();
    assert.equal((await db.anchor(h.pool, id)).status, 'submitted', 'one block deep');
    await s.provider.send('evm_mine', []);
    await indexer.runOnce();
    assert.equal((await db.anchor(h.pool, id)).status, 'confirmed', 'two blocks deep');
  });

  it('returns a submitted anchor to pending when the node never saw its transaction (after the timeout)', async () => {
    const unknownTx = `0x${randomBytes(32).toString('hex')}`;
    const stale = await db.insertAnchor(h.pool, { tx_hash: unknownTx, attempts: 2, submitted_seconds_ago: 11 * 60 });
    const fresh = await db.insertAnchor(h.pool, { tx_hash: `0x${randomBytes(32).toString('hex')}`, submitted_seconds_ago: 60 });
    await settle();
    const row = await db.anchor(h.pool, stale);
    assert.equal(row.status, 'pending');
    assert.equal(row.attempts, 3);
    assert.equal(row.tx_hash, null);
    assert.equal(row.submitted_at, null);
    assert.equal(row.last_error, 'tx_dropped');
    assert.ok(row.next_attempt_at);
    const f = await db.anchor(h.pool, fresh);
    assert.equal(f.status, 'submitted', 'still within the timeout');
    assert.ok(f.last_checked_at, 'examined, so it goes to the back of the rotation');
  });

  it('never lets older unknown hashes block newer anchors: indexed ones first, then round-robin (review F7)', async () => {
    // 200 older submitted anchors with hashes the node has never seen (e.g. posted by a browser),
    // all still within the requeue timeout.
    const values = [];
    for (let i = 0; i < 200; i += 1) {
      values.push([randomUUID(), 'certificate', randomUUID(), 'issue', ZERO32, 'B', 'CertificateRegistry', 'issueCertificate', `0x${randomBytes(32).toString('hex')}`, 'submitted', 1]);
    }
    await h.pool.query(
      'INSERT INTO chain_anchors (id, record_type, record_id, action, record_key, signing_path, contract_name, function_name, tx_hash, status, attempts) VALUES ?',
      [values],
    );
    await h.pool.query("UPDATE chain_anchors SET submitted_at = NOW() - INTERVAL 60 SECOND WHERE status = 'submitted'");

    // Then a real, mined audit batch (it emits an event), and a real transaction that was mined but
    // reverted (no event, so only the rotation reaches it).
    const nextSeq = Number(await s.c.AuditAnchor.nextSeq());
    const root = chain.commitment(`hol:${nextSeq}`);
    const batch = await chain.send(s.c.AuditAnchor.anchorBatch(root, nextSeq, nextSeq, 1));
    const real = await db.insertAnchor(h.pool, {
      record_type: 'audit_batch', record_key: root, content_hash: root, contract_name: 'AuditAnchor', function_name: 'anchorBatch', calldata: await chain.inputOf(s.provider, batch.hash), tx_hash: batch.hash.toLowerCase(),
    });
    const t = await proposal();
    const bad = confirmCalldata(t, chain.commitment('not shown'));
    const reverted = await sendRaw(s.a.tenantA, await s.c.TenancyAttestation.getAddress(), bad);
    const revertedId = await db.insertAnchor(h.pool, {
      record_key: t.key, signing_path: 'A', contract_name: 'TenancyAttestation', function_name: 'confirmTenancy', calldata: bad, actor_user_id: tenantUser, tx_hash: reverted.hash,
    });

    await settle();
    assert.equal((await db.anchor(h.pool, real)).status, 'confirmed', 'settled in the first pass despite 200 older unknown hashes');
    await settle();
    const r = await db.anchor(h.pool, revertedId);
    assert.equal(r.status, 'reverted', 'reached by the rotation in the second pass');
    assert.equal(r.last_error, 'ProposalMismatch');
    const [left] = await h.pool.query("SELECT COUNT(*) AS n, SUM(last_checked_at IS NULL) AS unchecked FROM chain_anchors WHERE status = 'submitted'");
    assert.equal(Number(left[0].n), 200, 'the unknown hashes wait for their timeout');
    assert.equal(Number(left[0].unchecked), 0, 'every one of them was examined');
  });

  it('leaves pending, confirmed and already-settled anchors alone', async () => {
    const t = await proposal();
    const receipt = await chain.send(s.c.TenancyAttestation.connect(s.a.tenantA).confirmTenancy(t.key, t.digest));
    const pending = await db.insertAnchor(h.pool, { status: 'pending', tx_hash: null });
    const failed = await db.insertAnchor(h.pool, {
      status: 'failed', record_key: t.key, contract_name: 'TenancyAttestation', function_name: 'confirmTenancy', tx_hash: receipt.hash.toLowerCase(), last_error: 'set by php',
    });
    await settle();
    assert.equal((await db.anchor(h.pool, pending)).status, 'pending');
    const f = await db.anchor(h.pool, failed);
    assert.equal(f.status, 'failed');
    assert.equal(f.last_error, 'set by php');
  });
});
