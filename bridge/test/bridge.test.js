'use strict';

/**
 * End-to-end tests of the bridge against a real chain: in-process Ganache 7.9.2 (chain 1337,
 * shanghai, deterministic keys) on port 8546, with the six contracts deployed from the Hardhat
 * artifacts. Path A actions (a landlord's proposal, the council's endorsement, the tenant's
 * confirmation, ZRP requests and decisions) are signed here by the test's own wallets, exactly as
 * MetaMask would; only Path B goes through the bridge.
 *
 * Covers: authentication and request gate, validation (400), every endpoint's happy path, contract
 * reverts decoded to their custom error (409), GET /status for confirmed, reverted, pending and
 * unknown transactions, /recover with a real personal_sign signature, serialised concurrent
 * submissions, and logs free of secrets and payloads.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs');
const path = require('path');
const crypto = require('crypto');
const { ethers } = require('ethers');
const merkle = require('../../public/assets/js/chain/merkle.js');
const { startGanache, DEMO_ADDRESSES } = require('./helpers/ganache');
const { deploySuite, tempDir, writeDeployment, contractsFor } = require('./helpers/deploy');
const { SECRET, rawRequest, startTestBridge } = require('./helpers/bridge');
const keys = require('./helpers/keys');

const { describe, before, after, it } = test;

const ZERO = ethers.ZeroHash;
const TenancyStatus = { PROPOSED: 1, ACTIVE: 2 };
const CertStatus = { VALID: 1, REVOKED: 3 };
const Provenance = { TWO_PARTY: 1, IMPORTED: 2 };

let chain;
let dir;
let deployment;
let harness;
let w; // named wallets (§10)
let c; // read-only contract instances

/** @returns {Promise<number>} The system signer's mined transaction count. */
const signerNonce = () => chain.provider.getTransactionCount(DEMO_ADDRESSES[0], 'latest');

/** @returns {Promise<number>} Chain time of the latest block. */
const chainNow = async () => (await chain.provider.getBlock('latest')).timestamp;

/**
 * @param {string} hash
 * @returns {Promise<object>} GET /status body, after asserting 200.
 */
async function statusOf(hash) {
  const res = await harness.request('GET', `/status/${hash}`);
  assert.equal(res.status, 200, JSON.stringify(res.body));
  return res.body;
}

/**
 * Asserts a 400 with the given code (and field).
 * @param {{status: number, body: object}} res
 * @param {string} code
 * @param {string} [field]
 */
function assertBad(res, code, field) {
  assert.equal(res.status, 400, JSON.stringify(res.body));
  assert.equal(res.body.error, code, JSON.stringify(res.body));
  if (field !== undefined) {
    assert.equal(res.body.field, field);
  }
}

/**
 * Asserts a 409 carrying the decoded custom error.
 * @param {{status: number, body: object}} res
 * @param {string} name
 * @returns {object} The decoded revert.
 */
function assertRevert(res, name) {
  assert.equal(res.status, 409, JSON.stringify(res.body));
  assert.equal(res.body.error, 'CONTRACT_REVERT');
  assert.equal(res.body.revert.name, name, JSON.stringify(res.body.revert));
  assert.ok(res.body.message.includes(name));
  return res.body.revert;
}

before(async () => {
  chain = await startGanache();
  assert.deepEqual(chain.addresses.slice(0, 10), DEMO_ADDRESSES, 'Ganache -d must yield the §10 demo wallets');
  const wallets = chain.keys.map((k) => new ethers.Wallet(k, chain.provider));
  w = {
    admin: wallets[0],
    council: wallets[1],
    landlordA: wallets[2],
    landlordB: wallets[3],
    tenantA: wallets[4],
    tenantB: wallets[5],
    verifier: wallets[6],
    officer: wallets[7],
    supervisor: wallets[8],
    auditor: wallets[9],
  };
  deployment = await deploySuite(w.admin);
  dir = tempDir();
  const deploymentPath = writeDeployment(deployment, path.join(dir, 'deployment.json'));
  c = contractsFor(deployment, chain.provider);
  harness = await startTestBridge({
    CHAIN_RPC_URL: chain.url,
    DEPLOYMENT_PATH: deploymentPath,
    BRIDGE_SIGNER_KEY: chain.keys[0],
    BRIDGE_WAIT_TIMEOUT_MS: '1500',
  });
});

after(async () => {
  if (harness) await harness.close();
  if (chain) await chain.close();
  if (dir) fs.rmSync(dir, { recursive: true, force: true });
});

describe('request gate', () => {
  it('rejects a missing or wrong X-Bridge-Secret with 401 on every path', async () => {
    for (const [method, p] of [['GET', '/health'], ['POST', '/anchor/certificate'], ['GET', '/no-such-path'], ['POST', '/call/POTVMSRegistry/pause']]) {
      const missing = await harness.request(method, p, method === 'POST' ? {} : undefined, { secret: null });
      assert.equal(missing.status, 401, `${method} ${p}`);
      assert.equal(missing.body.error, 'UNAUTHORIZED');
    }
    const wrongs = [
      `${SECRET.slice(0, -1)}${SECRET.endsWith('0') ? '1' : '0'}`,
      SECRET.slice(0, 32),
      `${SECRET}x`,
      SECRET.toUpperCase() === SECRET ? SECRET.toLowerCase() : SECRET.toUpperCase(),
    ];
    for (const secret of wrongs) {
      const res = await harness.request('GET', '/health', undefined, { secret });
      assert.equal(res.status, 401);
      assert.equal(res.body.error, 'UNAUTHORIZED');
    }
    assert.equal((await harness.request('GET', '/health')).status, 200);
    const rejected = harness.events('auth.rejected');
    assert.ok(rejected.length >= 8);
    assert.ok(rejected.every((e) => !JSON.stringify(e).includes(wrongs[0])), 'a presented secret is never logged');
  });

  it('refuses browser Origins and foreign Host headers (DNS rebinding)', async () => {
    const port = harness.bridge.port;
    const ok = { 'X-Bridge-Secret': SECRET, Host: `127.0.0.1:${port}` };
    assert.equal((await rawRequest(port, { path: '/health', headers: ok })).status, 200);
    assert.equal((await rawRequest(port, { path: '/health', headers: { ...ok, Host: `localhost:${port}` } })).status, 200);
    const origin = await rawRequest(port, { path: '/health', headers: { ...ok, Origin: 'http://evil.example' } });
    assert.equal(origin.status, 403);
    assert.equal(origin.body.error, 'FORBIDDEN_ORIGIN');
    for (const host of ['evil.example', `evil.example:${port}`, '127.0.0.1:1', '']) {
      const res = await rawRequest(port, { path: '/health', headers: { ...ok, Host: host } });
      assert.equal(res.status, 403, host);
      assert.equal(res.body.error, 'FORBIDDEN_HOST');
    }
  });

  it('accepts JSON bodies only, within the size limit', async () => {
    const text = await harness.request('POST', '/anchor/batch', undefined, { raw: 'root=0x1', headers: { 'Content-Type': 'text/plain' } });
    assert.equal(text.status, 415);
    assert.equal(text.body.error, 'UNSUPPORTED_MEDIA_TYPE');
    const broken = await harness.request('POST', '/anchor/batch', undefined, { raw: '{"root":', headers: { 'Content-Type': 'application/json' } });
    assertBad(broken, 'INVALID_JSON');
    const scalar = await harness.request('POST', '/anchor/batch', undefined, { raw: '"x"', headers: { 'Content-Type': 'application/json' } });
    assertBad(scalar, 'INVALID_JSON');
    const huge = await harness.request('POST', '/recover', { message: 'x'.repeat(20000), signature: '0x' });
    assert.equal(huge.status, 413);
    assert.equal(huge.body.error, 'PAYLOAD_TOO_LARGE');
    const unknown = await harness.request('GET', '/nope');
    assert.equal(unknown.status, 404);
    assert.equal(unknown.body.error, 'NOT_FOUND');
  });
});

describe('GET /health', () => {
  it('reports the chain, the signer address only, and a matching deployment', async () => {
    const res = await harness.request('GET', '/health');
    assert.equal(res.status, 200);
    assert.equal(res.body.ok, true);
    assert.equal(res.body.chainId, 1337);
    assert.equal(res.body.developmentChain, true);
    assert.equal(res.body.deploymentMatches, true);
    assert.equal(res.body.signer, DEMO_ADDRESSES[0]);
    assert.equal(res.body.signerIsIssuer, true);
    assert.equal(res.body.paused, false);
    assert.equal(res.body.importsSealed, false);
    assert.ok(Number.isInteger(res.body.blockNumber) && res.body.blockNumber >= 6);
    assert.deepEqual(res.body.problems, []);
    const text = JSON.stringify(res.body).toLowerCase();
    assert.ok(!text.includes(chain.keys[0].slice(2).toLowerCase()), 'never the key');
  });
});

describe('validation (400, nothing signed)', () => {
  const K = keys.commitment('validation');
  const good = { key: K, tenancyKey: K, contentHash: K, issuedAt: 1, expiresAt: 2 };

  it('rejects malformed certificate, batch and role requests', async () => {
    const before = await signerNonce();
    const cases = [
      ['/anchor/certificate', { ...good, key: undefined }, 'MISSING_FIELD', 'key'],
      ['/anchor/certificate', { ...good, extra: 1 }, 'UNKNOWN_FIELD', 'extra'],
      ['/anchor/certificate', { ...good, key: '0x1234' }, 'INVALID_BYTES32', 'key'],
      ['/anchor/certificate', { ...good, tenancyKey: K.slice(2) }, 'INVALID_BYTES32', 'tenancyKey'],
      ['/anchor/certificate', { ...good, contentHash: ZERO }, 'ZERO_VALUE', 'contentHash'],
      ['/anchor/certificate', { ...good, issuedAt: -1 }, 'INVALID_UINT', 'issuedAt'],
      ['/anchor/certificate', { ...good, issuedAt: 1.5 }, 'INVALID_UINT', 'issuedAt'],
      ['/anchor/certificate', { ...good, expiresAt: '18446744073709551616' }, 'OUT_OF_RANGE', 'expiresAt'],
      ['/anchor/certificate', [good], 'INVALID_BODY', undefined],
      ['/revoke/certificate', { key: K, reasonCode: 0 }, 'OUT_OF_RANGE', 'reasonCode'],
      ['/revoke/certificate', { key: K, reasonCode: 256 }, 'OUT_OF_RANGE', 'reasonCode'],
      ['/revoke/certificate', { key: K, reasonCode: 'three' }, 'INVALID_UINT', 'reasonCode'],
      ['/anchor/batch', { root: K, fromSeq: 1, toSeq: 1, count: 0 }, 'OUT_OF_RANGE', 'count'],
      ['/anchor/batch', { root: K, fromSeq: '1.0', toSeq: 1, count: 1 }, 'INVALID_UINT', 'fromSeq'],
      ['/anchor/batch', { root: K, fromSeq: 1, toSeq: 1, count: 4294967296 }, 'OUT_OF_RANGE', 'count'],
      ['/grant-role', { address: '0xnothex', role: 'TENANT', institutionKey: ZERO, accessLevel: 0 }, 'INVALID_ADDRESS', 'address'],
      ['/grant-role', { address: ethers.ZeroAddress, role: 'TENANT', institutionKey: ZERO, accessLevel: 0 }, 'ZERO_VALUE', 'address'],
      ['/grant-role', { address: DEMO_ADDRESSES[4], role: 'KING', institutionKey: ZERO, accessLevel: 0 }, 'INVALID_ROLE', 'role'],
      ['/grant-role', { address: DEMO_ADDRESSES[4], role: 12, institutionKey: ZERO, accessLevel: 0 }, 'INVALID_ROLE', 'role'],
      ['/grant-role', { address: DEMO_ADDRESSES[4], role: 'TENANT', institutionKey: ZERO, accessLevel: 300 }, 'OUT_OF_RANGE', 'accessLevel'],
      ['/grant-role', { account: DEMO_ADDRESSES[4], role: 'TENANT', institutionKey: ZERO, accessLevel: 0 }, 'UNKNOWN_FIELD', 'account'],
      ['/recover', { message: 'hello' }, 'MISSING_FIELD', 'signature'],
      ['/recover', { message: 'hello', signature: '0x1234' }, 'INVALID_SIGNATURE', 'signature'],
      ['/recover', { message: 7, signature: `0x${'11'.repeat(65)}` }, 'INVALID_MESSAGE', 'message'],
    ];
    for (const [p, body, code, field] of cases) {
      assertBad(await harness.request('POST', p, body), code, field);
    }
    assertBad(await harness.request('POST', '/anchor/certificate?wait=maybe', good), 'INVALID_QUERY', 'wait');
    assertBad(await harness.request('GET', '/status/0x1234'), 'INVALID_TX_HASH');
    assert.equal(await signerNonce(), before, 'no transaction was sent');
  });

  it("refuses a role grant without the enrolled address's own signed binding (review F1)", async () => {
    const before = await signerNonce();
    const target = ethers.Wallet.createRandom();
    const grant = (binding) => harness.request('POST', '/grant-role', {
      address: target.address, role: 'TENANT', institutionKey: ZERO, accessLevel: 0, ...(binding === undefined ? {} : { binding }),
    });
    assertBad(await grant(undefined), 'MISSING_FIELD', 'binding');
    assertBad(await grant('0x12'), 'INVALID_BODY');
    assertBad(await grant({ message: 'x' }), 'MISSING_FIELD', 'signature');
    // Signed by another key: the secret holder cannot enrol a wallet whose key it does not hold.
    const other = ethers.Wallet.createRandom();
    assertBad(await grant(await keys.bindingFor(target, { signer: other })), 'BINDING_SIGNER_MISMATCH', 'binding');
    // A signature of the enrolled key, but over another address, chain or no challenge.
    assertBad(await grant(await keys.bindingFor(target, { address: other.address })), 'INVALID_BINDING', 'binding');
    assertBad(await grant(await keys.bindingFor(target, { chainId: 1 })), 'INVALID_BINDING', 'binding');
    assertBad(await grant(await keys.bindingFor(target, { nonce: 'not-hex' })), 'INVALID_BINDING', 'binding');
    const unrelated = 'Sign in to example.dapp';
    assertBad(await grant({ message: unrelated, signature: await target.signMessage(unrelated) }), 'INVALID_BINDING', 'binding');
    assertBad(await grant({ ...(await keys.bindingFor(target)), signature: `0x${'11'.repeat(65)}` }), 'INVALID_SIGNATURE', 'binding');
    assert.equal(await signerNonce(), before, 'nothing was signed');
    assert.equal(harness.events('grant.binding_refused').length, 1);
    assert.ok(harness.logs.every((l) => !l.includes('POTVMS wallet binding')), 'the signed text is never logged');
  });

  it('refuses compressed bodies with 415 instead of inflating them (review F12)', async () => {
    const zlib = require('zlib');
    const headers = { 'Content-Type': 'application/json', 'Content-Encoding': 'gzip' };
    const garbage = await harness.request('POST', '/anchor/batch', undefined, { raw: 'x', headers });
    assert.equal(garbage.status, 415, JSON.stringify(garbage.body));
    assert.equal(garbage.body.error, 'UNSUPPORTED_MEDIA_TYPE');
    const real = await harness.request('POST', '/anchor/batch', undefined, {
      raw: zlib.gzipSync(JSON.stringify({ root: K, fromSeq: 1, toSeq: 1, count: 1 })), headers,
    });
    assert.equal(real.status, 415);
    const deflate = await harness.request('POST', '/anchor/batch', undefined, { raw: 'x', headers: { ...headers, 'Content-Encoding': 'deflate' } });
    assert.equal(deflate.status, 415);
    assert.equal(harness.events('http.internal_error').length, 0, 'no 500, no internal error logged');
  });

  it('refuses every function that is not on the /call allow-list with 403', async () => {
    const refused = [
      '/call/POTVMSRegistry/grantRole',
      '/call/POTVMSRegistry/revokeRole',
      '/call/POTVMSRegistry/transferAdmin',
      '/call/TenancyAttestation/confirmTenancy',
      '/call/TenancyAttestation/proposeTenancy',
      '/call/PropertyAnchor/endorseProperty',
      '/call/InvestigativeAccess/decide',
      '/call/CertificateRegistry/issueCertificate',
      '/call/POTVMSRegistry/__proto__',
      '/call/POTVMSRegistry/constructor',
      '/call/Unknown/pause',
      '/call/potvmsregistry/pause',
    ];
    for (const p of refused) {
      const res = await harness.request('POST', p, { args: [] });
      assert.equal(res.status, 403, p);
      assert.equal(res.body.error, 'FUNCTION_NOT_ALLOWED', p);
    }
  });

  it('validates /call arguments against the allow-listed signature', async () => {
    assertBad(await harness.request('POST', '/call/InvestigativeAccess/expire', { args: [] }), 'INVALID_ARGS', 'args');
    assertBad(await harness.request('POST', '/call/InvestigativeAccess/expire', { args: K }), 'INVALID_ARGS', 'args');
    assertBad(await harness.request('POST', '/call/InvestigativeAccess/expire', {}), 'MISSING_FIELD', 'args');
    assertBad(await harness.request('POST', '/call/InvestigativeAccess/expire', { args: [K], wait: 1 }), 'UNKNOWN_FIELD', 'wait');
    assertBad(await harness.request('POST', '/call/InvestigativeAccess/expire', { args: [ZERO] }), 'ZERO_VALUE');
    assertBad(await harness.request('POST', '/call/POTVMSRegistry/pause', { args: [K] }), 'INVALID_ARGS', 'args');
    assertBad(await harness.request('POST', '/call/PropertyAnchor/importProperty', { args: [K, K, K, '0x12', true] }), 'INVALID_ADDRESS');
    assertBad(await harness.request('POST', '/call/PropertyAnchor/importProperty', { args: [K, K, K, ethers.ZeroAddress, 'yes'] }), 'INVALID_BOOL');
    const tuple = { key: K, propertyKey: K, spaceKey: K, tenant: ethers.ZeroAddress, contentHash: K, startDate: 1, endDate: 0, endedAt: 0 };
    assertBad(await harness.request('POST', '/call/TenancyAttestation/importTenancy', { args: [tuple] }), 'MISSING_FIELD', 'endReason');
    assertBad(await harness.request('POST', '/call/TenancyAttestation/importTenancy', { args: [{ ...tuple, endReason: 0, owner: 'x' }] }), 'UNKNOWN_FIELD', 'owner');
  });
});

describe('Path B happy paths and decoded reverts', () => {
  const P1 = '0b9d1c0e-0000-4000-8000-000000000001';
  const P2 = '0b9d1c0e-0000-4000-8000-000000000002';
  const T1 = '1c8e2d1f-0000-4000-8000-000000000001';
  const T2 = '1c8e2d1f-0000-4000-8000-000000000002';
  const tokenC1 = crypto.randomBytes(32).toString('hex');
  const tokenC2 = crypto.randomBytes(32).toString('hex');
  const tokenC3 = crypto.randomBytes(32).toString('hex');
  let tenancy1;
  let startDate;

  it('POST /grant-role grants the demo roles (?wait=1 -> confirmed)', async () => {
    const grants = [
      [w.council, 'COUNCIL', keys.INSTITUTIONS.council, 0, 3],
      [w.landlordA, 'LANDLORD', keys.INSTITUTIONS.kopje, 0, 4],
      [w.tenantA, 'TENANT', ZERO, 0, 5],
      [w.tenantB, 5, ZERO, 0, 5],
      [w.officer, 'ZRP_OFFICER', keys.INSTITUTIONS.zrp, 3, 7],
      [w.supervisor, 'ZRP_SUPERVISOR', keys.INSTITUTIONS.zrp, 3, 8],
    ];
    for (const [wallet, role, institutionKey, accessLevel, expected] of grants) {
      const binding = await keys.bindingFor(wallet);
      const res = await harness.request('POST', '/grant-role?wait=1', {
        address: wallet.address.toLowerCase(), role, institutionKey, accessLevel, binding,
      });
      assert.equal(res.status, 200, JSON.stringify(res.body));
      assert.equal(res.body.bindingDigest, ethers.keccak256(ethers.toUtf8Bytes(binding.message)));
      assert.equal(res.body.status, 'confirmed');
      assert.match(res.body.txHash, /^0x[0-9a-f]{64}$/);
      assert.equal(res.body.from, DEMO_ADDRESSES[0]);
      assert.equal(res.body.contract, 'POTVMSRegistry');
      assert.equal(res.body.fn, 'grantRole');
      assert.ok(res.body.blockNumber > 0 && res.body.gasUsed > 21000);
      assert.equal(Number(await c.POTVMSRegistry.roleOf(wallet.address)), expected);
    }
  });

  it('answers 202 {txHash} at once without ?wait, and GET /status confirms it', async () => {
    const res = await harness.request('POST', '/grant-role', {
      address: w.verifier.address, role: 'INSTITUTION', institutionKey: keys.INSTITUTIONS.cbz, accessLevel: 2, binding: await keys.bindingFor(w.verifier),
    });
    assert.equal(res.status, 202, JSON.stringify(res.body));
    assert.equal(res.body.status, 'submitted');
    assert.equal(typeof res.body.nonce, 'number');
    const status = await statusOf(res.body.txHash);
    assert.equal(status.status, 'confirmed');
    assert.equal(status.contract, 'POTVMSRegistry');
    assert.equal(status.from, DEMO_ADDRESSES[0]);
    assert.equal(status.revertReason, null);
    assert.ok(status.confirmations >= 1);
  });

  it('maps a contract revert to 409 with the decoded custom error and its arguments', async () => {
    const before = await signerNonce();
    const revert = assertRevert(
      await harness.request('POST', '/grant-role', {
        address: w.council.address, role: 'LANDLORD', institutionKey: keys.INSTITUTIONS.kopje, accessLevel: 0, binding: await keys.bindingFor(w.council),
      }),
      'RoleAlreadyAssigned',
    );
    assert.deepEqual(revert.args, { account: w.council.address, current: '3' });
    assert.equal(revert.signature, 'RoleAlreadyAssigned(address,uint8)');
    assert.equal(await signerNonce(), before, 'a preflight revert signs nothing');
  });

  it('Path A setup: landlord anchors, council endorses, landlord proposes (signed by their own wallets)', async () => {
    const now = await chainNow();
    startDate = keys.harareMidnight(now) - 30 * keys.DAY;
    const pk = keys.propertyKey(P1);
    const sh = keys.standHash('Stand 4521 Avondale');
    const content = keys.commitment(`property:${P1}`);
    await (await c.PropertyAnchor.connect(w.landlordA).anchorProperty(pk, sh, content)).wait();
    await (await c.PropertyAnchor.connect(w.council).endorseProperty(pk, sh, content)).wait();
    tenancy1 = {
      key: keys.tenancyKey(T1),
      propertyKey: pk,
      spaceKey: keys.spaceKey(P1),
      tenant: w.tenantA.address,
      contentHash: keys.commitment(`tenancy:${T1}`),
      startDate,
      endDate: 0,
    };
    await (await c.TenancyAttestation.connect(w.landlordA).proposeTenancy(
      tenancy1.key, tenancy1.propertyKey, tenancy1.spaceKey, tenancy1.tenant, tenancy1.contentHash, tenancy1.startDate, tenancy1.endDate,
    )).wait();
    assert.equal(Number(await c.TenancyAttestation.statusOf(tenancy1.key)), TenancyStatus.PROPOSED);
  });

  it('refuses to issue on a tenancy the tenant has not confirmed: 409 TenancyNotActive (TC29)', async () => {
    const now = await chainNow();
    const revert = assertRevert(await harness.request('POST', '/anchor/certificate', {
      key: keys.certificateKey(tokenC1),
      tenancyKey: tenancy1.key,
      contentHash: keys.commitment('certificate:1'),
      issuedAt: now - 60,
      expiresAt: now + 90 * keys.DAY,
    }), 'TenancyNotActive');
    assert.deepEqual(revert.args, { tenancyKey: tenancy1.key });
    assert.equal(revert.signature, 'TenancyNotActive(bytes32)');
  });

  it('POST /anchor/certificate issues on the confirmed tenancy; verify() reads VALID, TWO_PARTY', async () => {
    await (await c.TenancyAttestation.connect(w.tenantA).confirmTenancy(tenancy1.key, keys.proposalDigest(tenancy1))).wait();
    assert.equal(Number(await c.TenancyAttestation.statusOf(tenancy1.key)), TenancyStatus.ACTIVE);

    const now = await chainNow();
    const key = keys.certificateKey(tokenC1);
    const res = await harness.request('POST', '/anchor/certificate', {
      key: key.toUpperCase().replace('0X', '0x'),
      tenancyKey: tenancy1.key,
      contentHash: keys.commitment('certificate:1'),
      issuedAt: now - 60,
      expiresAt: String(now + 90 * keys.DAY),
    });
    assert.equal(res.status, 202, JSON.stringify(res.body));
    assert.equal(res.body.contract, 'CertificateRegistry');
    assert.equal(res.body.fn, 'issueCertificate');
    const status = await statusOf(res.body.txHash);
    assert.equal(status.status, 'confirmed');
    assert.equal(status.contract, 'CertificateRegistry');
    assert.ok(status.gasUsed > 50000);
    const [certStatus, issuedAt, expiresAt, blockNumber] = await c.CertificateRegistry.verify(key);
    assert.equal(Number(certStatus), CertStatus.VALID);
    assert.equal(Number(issuedAt), now - 60);
    assert.equal(Number(expiresAt), now + 90 * keys.DAY);
    assert.equal(Number(blockNumber), status.blockNumber);
    assert.equal(Number(await c.CertificateRegistry.provenanceOf(key)), Provenance.TWO_PARTY);

    assertRevert(await harness.request('POST', '/anchor/certificate', {
      key, tenancyKey: tenancy1.key, contentHash: keys.commitment('certificate:1'), issuedAt: now - 60, expiresAt: now + 90 * keys.DAY,
    }), 'CertificateExists');
  });

  it('POST /revoke/certificate revokes; verify() reads REVOKED (TC34); a second revoke is 409', async () => {
    const key = keys.certificateKey(tokenC1);
    assertRevert(await harness.request('POST', '/revoke/certificate', { key, reasonCode: 7 }), 'InvalidReasonCode');
    const res = await harness.request('POST', '/revoke/certificate?wait=1', { key, reasonCode: 3 });
    assert.equal(res.status, 200, JSON.stringify(res.body));
    assert.equal(res.body.status, 'confirmed');
    const [certStatus] = await c.CertificateRegistry.verify(key);
    assert.equal(Number(certStatus), CertStatus.REVOKED);
    const revert = assertRevert(await harness.request('POST', '/revoke/certificate', { key, reasonCode: 3 }), 'CertificateNotValid');
    assert.deepEqual(revert.args, { key, status: String(CertStatus.REVOKED) });
  });

  it('POST /anchor/batch anchors a real Merkle root; its proofs verify on chain (TC33)', async () => {
    const leaves = [1, 2, 3].map((i) => keys.commitment(`audit-entry:${i}`));
    const tree = merkle.MerkleTree.fromLeaves(leaves, ethers.keccak256);
    const root = tree.root();
    const res = await harness.request('POST', '/anchor/batch?wait=true', { root, fromSeq: 1, toSeq: 3, count: 3 });
    assert.equal(res.status, 200, JSON.stringify(res.body));
    assert.equal(res.body.contract, 'AuditAnchor');
    assert.equal(await c.AuditAnchor.isAnchored(root), true);
    assert.equal(await c.AuditAnchor.nextSeq(), 4n);
    for (let i = 0; i < leaves.length; i += 1) {
      assert.equal(await c.AuditAnchor.verifyEntry(leaves[i], tree.proof(i), root), true);
    }
    assert.equal(await c.AuditAnchor.verifyEntry(keys.commitment('tampered'), tree.proof(0), root), false);

    const revert = assertRevert(await harness.request('POST', '/anchor/batch', { root: keys.commitment('batch-2'), fromSeq: 1, toSeq: 1, count: 1 }), 'NonContiguousBatch');
    assert.deepEqual(revert.args, { expectedFromSeq: '4', fromSeq: '1' });
    assertRevert(await harness.request('POST', '/anchor/batch', { root, fromSeq: 4, toSeq: 4, count: 1 }), 'RootAlreadyAnchored');
  });

  it('/call commitInstitution and the three imports (pre-chain history, flagged IMPORTED)', async () => {
    const commitment = keys.commitment('institution:kopje:v1');
    const commit = await harness.request('POST', '/call/POTVMSRegistry/commitInstitution?wait=1', { args: [keys.INSTITUTIONS.kopje, commitment] });
    assert.equal(commit.status, 200, JSON.stringify(commit.body));
    assert.equal(commit.body.fn, 'commitInstitution');
    assert.equal(await c.POTVMSRegistry.institutionCommitment(keys.INSTITUTIONS.kopje), commitment);

    const pk = keys.propertyKey(P2);
    const property = await harness.request('POST', '/call/PropertyAnchor/importProperty?wait=1', {
      args: [pk, keys.standHash('Stand 77 Borrowdale'), keys.commitment(`property:${P2}`), w.landlordA.address, true],
    });
    assert.equal(property.status, 200, JSON.stringify(property.body));
    assert.equal(await c.PropertyAnchor.isEndorsed(pk), true);
    assert.equal((await c.PropertyAnchor.propertyOf(pk)).imported, true);

    const tk = keys.tenancyKey(T2);
    const tenancy = await harness.request('POST', '/call/TenancyAttestation/importTenancy?wait=1', {
      args: [{
        key: tk,
        propertyKey: pk,
        spaceKey: keys.spaceKey(P2),
        tenant: w.tenantB.address,
        contentHash: keys.commitment(`tenancy:${T2}`),
        startDate: String(startDate),
        endDate: 0,
        endedAt: 0,
        endReason: 0,
      }],
    });
    assert.equal(tenancy.status, 200, JSON.stringify(tenancy.body));
    assert.equal(Number(await c.TenancyAttestation.statusOf(tk)), TenancyStatus.ACTIVE);
    assert.equal(await c.TenancyAttestation.isTwoPartyAttested(tk), false);

    const now = await chainNow();
    const ck = keys.certificateKey(tokenC2);
    const cert = await harness.request('POST', '/call/CertificateRegistry/importCertificate?wait=1', {
      args: [ck, tk, keys.commitment('certificate:2'), now - 3600, now + 30 * keys.DAY, 0, 0],
    });
    assert.equal(cert.status, 200, JSON.stringify(cert.body));
    assert.equal(Number(await c.CertificateRegistry.provenanceOf(ck)), Provenance.IMPORTED);
    assert.equal(Number((await c.CertificateRegistry.verify(ck))[0]), CertStatus.VALID);
  });

  it('/call pause blocks new claims but not revocations; unpause restores; double calls are 409', async () => {
    const paused = await harness.request('POST', '/call/POTVMSRegistry/pause?wait=1');
    assert.equal(paused.status, 200, JSON.stringify(paused.body));
    assert.equal((await harness.request('GET', '/health')).body.paused, true);
    assertRevert(await harness.request('POST', '/call/POTVMSRegistry/pause', { args: [] }), 'Paused');

    const now = await chainNow();
    assertRevert(await harness.request('POST', '/anchor/certificate', {
      key: keys.certificateKey(tokenC3), tenancyKey: tenancy1.key, contentHash: keys.commitment('certificate:3'), issuedAt: now - 60, expiresAt: now + keys.DAY,
    }), 'Paused');
    const revoke = await harness.request('POST', '/revoke/certificate?wait=1', { key: keys.certificateKey(tokenC2), reasonCode: 2 });
    assert.equal(revoke.status, 200, 'revocation is a protective write, allowed while paused');

    const unpaused = await harness.request('POST', '/call/POTVMSRegistry/unpause?wait=1', {});
    assert.equal(unpaused.status, 200);
    assertRevert(await harness.request('POST', '/call/POTVMSRegistry/unpause'), 'NotPaused');
    assert.equal((await harness.request('GET', '/health')).body.paused, false);
  });

  it('/call expire announces an expired ZRP grant (after evm_increaseTime)', async () => {
    const zk = keys.zrpRequestKey('2d7f3e20-0000-4000-8000-000000000001');
    const docketHash = keys.commitment('docket:CR-1/2026');
    const now = await chainNow();
    const expiresAt = now + keys.DAY;
    await (await c.InvestigativeAccess.connect(w.officer).requestAccess(zk, docketHash, 7, expiresAt)).wait();
    const digest = keys.requestDigest({ officer: w.officer.address, docketHash, scopeMask: 7, expiresAt });
    await (await c.InvestigativeAccess.connect(w.supervisor).decide(zk, digest, true, 7, 0)).wait();
    assert.equal(await c.InvestigativeAccess.isAccessActive(zk, 2), true);

    assertRevert(await harness.request('POST', '/call/InvestigativeAccess/expire', { args: [zk] }), 'NotExpirable');
    await chain.rpc('evm_increaseTime', [2 * keys.DAY]);
    await chain.rpc('evm_mine', []);
    assert.equal(await c.InvestigativeAccess.isAccessActive(zk, 2), false, 'enforcement never waits for expire()');
    const res = await harness.request('POST', '/call/InvestigativeAccess/expire?wait=1', { args: [zk] });
    assert.equal(res.status, 200, JSON.stringify(res.body));
    const receipt = await chain.provider.getTransactionReceipt(res.body.txHash);
    const events = receipt.logs.map((log) => c.InvestigativeAccess.interface.parseLog(log)).filter(Boolean).map((e) => e.name);
    assert.deepEqual(events, ['AccessExpired']);
    assertRevert(await harness.request('POST', '/call/InvestigativeAccess/expire', { args: [zk] }), 'NotExpirable');
  });

  it('/call voidBatch voids a batch anchored by a since-revoked issuer (after an external tx from the signer key)', async () => {
    const rogue = ethers.Wallet.createRandom().connect(chain.provider);
    await (await w.auditor.sendTransaction({ to: rogue.address, value: ethers.parseEther('1') })).wait();
    const grant = await harness.request('POST', '/grant-role?wait=1', {
      address: rogue.address, role: 'ISSUER', institutionKey: ZERO, accessLevel: 0, binding: await keys.bindingFor(rogue),
    });
    assert.equal(grant.status, 200, JSON.stringify(grant.body));

    const root = keys.commitment('rogue-batch');
    await (await c.AuditAnchor.connect(rogue).anchorBatch(root, 4, 5, 2)).wait();
    const still = assertRevert(await harness.request('POST', '/call/AuditAnchor/voidBatch', { args: [root] }), 'AnchorerStillIssuer');
    assert.equal(still.args.anchoredBy, rogue.address);

    // The admin revokes the rogue key directly with the signer's own key (outside the bridge),
    // so the bridge must take the node's nonce, not a stale local one.
    await (await c.POTVMSRegistry.connect(w.admin).revokeRole(rogue.address)).wait();
    const res = await harness.request('POST', '/call/AuditAnchor/voidBatch?wait=1', { args: [root] });
    assert.equal(res.status, 200, JSON.stringify(res.body));
    assert.equal((await c.AuditAnchor.batchOf(root)).voided, true);
    assert.equal(await c.AuditAnchor.verifyEntry(root, [], root), false);
  });

  it('POST /revoke-role revokes a role (stage 5, §16); a second revocation and the admin are refused', async () => {
    const holder = ethers.Wallet.createRandom();
    const granted = await harness.request('POST', '/grant-role?wait=1', {
      address: holder.address, role: 'TENANT', institutionKey: ZERO, accessLevel: 0, binding: await keys.bindingFor(holder),
    });
    assert.equal(granted.status, 200, JSON.stringify(granted.body));
    assert.equal(Number(await c.POTVMSRegistry.roleOf(holder.address)), 5);

    const res = await harness.request('POST', '/revoke-role?wait=1', { address: holder.address.toLowerCase() });
    assert.equal(res.status, 200, JSON.stringify(res.body));
    assert.equal(res.body.contract, 'POTVMSRegistry');
    assert.equal(res.body.fn, 'revokeRole');
    assert.equal(res.body.from, DEMO_ADDRESSES[0]);
    assert.equal(Number(await c.POTVMSRegistry.roleOf(holder.address)), 0);

    assertRevert(await harness.request('POST', '/revoke-role', { address: holder.address }), 'NoRoleAssigned');
    assertRevert(await harness.request('POST', '/revoke-role', { address: DEMO_ADDRESSES[0] }), 'CannotRevokeAdmin');
    assertBad(await harness.request('POST', '/revoke-role', { address: ethers.ZeroAddress }), 'ZERO_VALUE', 'address');
    assertBad(await harness.request('POST', '/revoke-role', { account: holder.address }), 'UNKNOWN_FIELD', 'account');
  });

  it('/call sealImports closes the import door for good: later imports are 409 ImportsSealed', async () => {
    const res = await harness.request('POST', '/call/POTVMSRegistry/sealImports?wait=1');
    assert.equal(res.status, 200, JSON.stringify(res.body));
    assert.equal((await harness.request('GET', '/health')).body.importsSealed, true);
    assertRevert(await harness.request('POST', '/call/PropertyAnchor/importProperty', {
      args: [keys.propertyKey('late'), keys.standHash('Stand 1 Late'), keys.commitment('late'), ethers.ZeroAddress, false],
    }), 'ImportsSealed');
    assertRevert(await harness.request('POST', '/call/POTVMSRegistry/sealImports'), 'AlreadySealed');
  });
});

describe('GET /status/:txHash', () => {
  it('unknown for a hash the node has never seen', async () => {
    const status = await statusOf(keys.commitment('never-sent'));
    assert.equal(status.status, 'unknown');
    assert.equal(status.blockNumber, null);
    assert.equal(status.gasUsed, null);
    assert.equal(status.revertReason, null);
  });

  it('reverted, with the decoded custom error, for a mined transaction that failed', async () => {
    // A non-issuer sends issueCertificate with a fixed gas limit (no estimate), so it is mined and reverts.
    const now = await chainNow();
    const tx = await c.CertificateRegistry.connect(w.tenantA).issueCertificate(
      keys.certificateKey('mined-revert'), keys.commitment('t'), keys.commitment('c'), now - 60, now + keys.DAY, { gasLimit: 300000 },
    );
    const receipt = await chain.provider.getTransactionReceipt(tx.hash);
    assert.equal(receipt.status, 0);
    const status = await statusOf(tx.hash.toUpperCase().replace('0X', '0x'));
    assert.equal(status.status, 'reverted');
    assert.equal(status.contract, 'CertificateRegistry');
    assert.equal(status.blockNumber, receipt.blockNumber);
    assert.ok(status.gasUsed > 21000);
    assert.equal(status.revertReason.name, 'NotIssuer');
    assert.equal(status.revertReason.signature, 'NotIssuer(address)');
    assert.deepEqual(status.revertReason.args, { caller: w.tenantA.address });
  });

  it('pending while the node has not mined it; the nonce tracker keeps counting past pooled transactions', async () => {
    await chain.rpc('miner_stop', []);
    try {
      const first = await harness.request('POST', '/call/POTVMSRegistry/commitInstitution', { args: [keys.INSTITUTIONS.council, keys.commitment('council:v1')] });
      assert.equal(first.status, 202, JSON.stringify(first.body));
      const pending = await statusOf(first.body.txHash);
      assert.equal(pending.status, 'pending');
      assert.equal(pending.blockNumber, null);
      assert.equal(pending.from, DEMO_ADDRESSES[0]);
      assert.equal(pending.contract, 'POTVMSRegistry');

      const second = await harness.request('POST', '/call/POTVMSRegistry/commitInstitution', { args: [keys.INSTITUTIONS.cbz, keys.commitment('cbz:v1')] });
      assert.equal(second.status, 202, JSON.stringify(second.body));
      assert.equal(second.body.nonce, first.body.nonce + 1, 'the second transaction queues behind the first');

      const waited = await harness.request('POST', '/call/POTVMSRegistry/commitInstitution?wait=1', { args: [keys.INSTITUTIONS.zrp, keys.commitment('zrp:v1')] });
      assert.equal(waited.status, 202, 'a wait that times out reports pending');
      assert.equal(waited.body.status, 'pending');
      assert.equal(waited.body.nonce, first.body.nonce + 2);
    } finally {
      await chain.rpc('miner_start', []);
    }
    const deadline = Date.now() + 5000;
    let status;
    do {
      status = await statusOf((await harness.events('tx.submitted')).at(-1).txHash);
      if (status.status === 'confirmed') break;
      await new Promise((r) => { setTimeout(r, 100); });
    } while (Date.now() < deadline);
    assert.equal(status.status, 'confirmed');
    assert.equal(await c.POTVMSRegistry.institutionCommitment(keys.INSTITUTIONS.zrp), keys.commitment('zrp:v1'));
  });

  it('serialises concurrent submissions: distinct, consecutive nonces, all mined', async () => {
    const ids = Array.from({ length: 8 }, (_, i) => keys.institutionKey(`concurrent-${i}`));
    const responses = await Promise.all(ids.map((id, i) => harness.request('POST', '/call/POTVMSRegistry/commitInstitution', { args: [id, keys.commitment(`concurrent:${i}`)] })));
    for (const res of responses) {
      assert.equal(res.status, 202, JSON.stringify(res.body));
    }
    const nonces = responses.map((r) => r.body.nonce).sort((a, b) => a - b);
    for (let i = 1; i < nonces.length; i += 1) {
      assert.equal(nonces[i], nonces[0] + i);
    }
    for (const res of responses) {
      assert.equal((await statusOf(res.body.txHash)).status, 'confirmed');
    }
    for (let i = 0; i < ids.length; i += 1) {
      assert.equal(await c.POTVMSRegistry.institutionCommitment(ids[i]), keys.commitment(`concurrent:${i}`));
    }
  });
});

describe('POST /recover', () => {
  const nonce = crypto.randomBytes(16).toString('hex');
  const bindingMessage = `POTVMS wallet binding\nAccount nonce: ${nonce}\nChain: 1337`;

  /**
   * A personal_sign signature made by the node holding the key. Ganache 7 has no personal_sign
   * method (that is MetaMask's name), but its eth_sign applies the same EIP-191 prefix
   * ("\x19Ethereum Signed Message:\n" + length), so the bytes are exactly what MetaMask returns.
   * @param {string} address
   * @param {string} text
   * @returns {Promise<string>}
   */
  const personalSign = (address, text) => chain.rpc('eth_sign', [address, ethers.hexlify(ethers.toUtf8Bytes(text))]);

  it('recovers the signer of a real personal_sign signature (MetaMask-style, from the node)', async () => {
    const signature = await personalSign(w.tenantA.address, bindingMessage);
    assert.equal(signature, await w.tenantA.signMessage(bindingMessage), 'EIP-191 personal_sign bytes');
    const res = await harness.request('POST', '/recover', { message: bindingMessage, signature });
    assert.equal(res.status, 200, JSON.stringify(res.body));
    assert.deepEqual(res.body, { address: w.tenantA.address });

    const byEthers = await w.landlordB.signMessage(bindingMessage);
    assert.equal((await harness.request('POST', '/recover', { message: bindingMessage, signature: byEthers })).body.address, w.landlordB.address);
  });

  it('never trusts a claim: an edited message recovers someone else; garbage is 400', async () => {
    const signature = await personalSign(w.tenantA.address, bindingMessage);
    const edited = await harness.request('POST', '/recover', { message: `${bindingMessage} `, signature });
    assert.equal(edited.status, 200);
    assert.notEqual(edited.body.address, w.tenantA.address);
    const zeros = await harness.request('POST', '/recover', { message: bindingMessage, signature: `0x${'00'.repeat(64)}1b` });
    assertBad(zeros, 'INVALID_SIGNATURE', 'signature');
    const highS = ethers.Signature.from(signature);
    const malleable = ethers.concat([highS.r, ethers.toBeHex(ethers.N - BigInt(highS.s), 32), highS.v === 27 ? '0x1c' : '0x1b']);
    assertBad(await harness.request('POST', '/recover', { message: bindingMessage, signature: malleable }), 'INVALID_SIGNATURE', 'signature');
  });

  it('never logs the signed message', () => {
    assert.ok(harness.logs.length > 0);
    assert.ok(harness.logs.every((line) => !line.includes(nonce)));
  });
});

describe('logging', () => {
  it('writes one JSON object per line, with no secret, key or request body', () => {
    const key = chain.keys[0].toLowerCase();
    for (const line of harness.logs) {
      const lower = line.toLowerCase();
      assert.ok(!line.includes(SECRET), 'shared secret leaked into the log');
      assert.ok(!lower.includes(key.slice(2)), 'signer key leaked into the log');
      const entry = JSON.parse(line);
      assert.equal(entry.service, 'potvms-bridge');
      assert.equal(typeof entry.event, 'string');
      assert.ok(!('body' in entry) && !('args' in entry) && !('headers' in entry));
    }
    const submitted = harness.events('tx.submitted');
    assert.ok(submitted.length > 20);
    assert.ok(submitted.every((e) => /^0x[0-9a-f]{64}$/.test(e.txHash) && Number.isInteger(e.nonce) && e.contract && e.fn));
    assert.ok(harness.events('chain.development').length === 1, 'the dev-chain banner is logged at startup');
  });
});
