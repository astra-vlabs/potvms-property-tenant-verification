'use strict';

/**
 * Deploys the POTVMS contracts to the test Ganache with the REAL deploy logic
 * (contracts/scripts/deploy.js deployAll + writeDeployment, driven through a minimal Hardhat-runtime
 * shim over ethers), so the tests read exactly the deployment.json format the app uses. Also
 * drives demo flows that emit every event of the six contracts.
 *
 * Needs the compiled artifacts in contracts/artifacts (git-ignored): if they are missing, this
 * compiles them with the contracts package's own Hardhat.
 */

const { spawnSync } = require('child_process');
const fs = require('fs');
const path = require('path');
const {
  AbiCoder, Contract, ContractFactory, JsonRpcProvider, ZeroHash, getAddress, keccak256, toUtf8Bytes,
} = require('ethers');

const CONTRACTS_DIR = path.resolve(__dirname, '..', '..', '..', 'contracts');
const { CONTRACT_NAMES, deployAll, writeDeployment } = require(path.join(CONTRACTS_DIR, 'scripts', 'deploy.js'));

const Role = {
  NONE: 0, PLATFORM_ADMIN: 1, ISSUER: 2, COUNCIL: 3, LANDLORD: 4, TENANT: 5, INSTITUTION: 6, ZRP_OFFICER: 7, ZRP_SUPERVISOR: 8, AUDITOR: 9,
};
const Level = {
  NONE: 0, VALIDITY: 1, CONFIRMATION: 2, INVESTIGATIVE: 3, OVERSIGHT: 4,
};
const DAY = 86400;
const HARARE_OFFSET = 7200;

function artifactPath(name) {
  return path.join(CONTRACTS_DIR, 'artifacts', 'contracts', `${name}.sol`, `${name}.json`);
}

let compiled = false;
function ensureArtifacts() {
  if (compiled || CONTRACT_NAMES.every((n) => fs.existsSync(artifactPath(n)))) {
    compiled = true;
    return;
  }
  const hardhat = path.join(CONTRACTS_DIR, 'node_modules', 'hardhat', 'internal', 'cli', 'cli.js');
  if (!fs.existsSync(hardhat)) {
    throw new Error('contracts/artifacts is missing and contracts/node_modules is not installed: run `npm install && npm run compile` in contracts/.');
  }
  const result = spawnSync(process.execPath, [hardhat, 'compile'], { cwd: CONTRACTS_DIR, encoding: 'utf8' });
  if (result.status !== 0) {
    throw new Error(`hardhat compile failed: ${result.stderr || result.stdout}`);
  }
  compiled = true;
}

function readArtifact(name) {
  ensureArtifacts();
  return JSON.parse(fs.readFileSync(artifactPath(name), 'utf8'));
}

/** An ethers provider for the tests (no caching, fast polling, no network detection). */
function makeProvider(url) {
  const provider = new JsonRpcProvider(url, 1337, { staticNetwork: true, cacheTimeout: -1, batchMaxCount: 1 });
  provider.pollingInterval = 50;
  return provider;
}

/**
 * Deploys with contracts/scripts/deploy.js and writes the deployment file.
 * @returns {Promise<{ deployment: object, provider: JsonRpcProvider, signers: import('ethers').JsonRpcSigner[], c: Record<string, Contract> }>}
 */
async function deploySuite(url, outFile) {
  const provider = makeProvider(url);
  const accounts = await provider.send('eth_accounts', []);
  const signers = await Promise.all(accounts.map((a) => provider.getSigner(a)));
  const hre = {
    ethers: {
      provider,
      getSigners: async () => signers,
      getAddress,
      getContractFactory: async (name, signer) => {
        const artifact = readArtifact(name);
        return new ContractFactory(artifact.abi, artifact.bytecode, signer);
      },
    },
    artifacts: { readArtifact: async (name) => readArtifact(name) },
  };
  const deployment = await deployAll(hre, { env: {} });
  writeDeployment(deployment, outFile);
  const c = {};
  for (const name of CONTRACT_NAMES) {
    c[name] = new Contract(deployment.contracts[name].address, deployment.contracts[name].abi, signers[0]);
  }
  return {
    deployment, provider, signers, c,
  };
}

const utf8Key = (preimage) => keccak256(toUtf8Bytes(preimage));
const recordKey = (type, id) => utf8Key(`potvms:${type}:${id}`);
const spaceKey = (propertyId, unitId = null) => utf8Key(`potvms:space:${propertyId}:${unitId === null ? 'whole' : unitId}`);
const standHash = (stand) => utf8Key(`potvms:stand:${stand}`);
const commitment = (label) => utf8Key(`test-commitment:${label}`);
const harareMidnight = (ts) => Math.floor((Number(ts) + HARARE_OFFSET) / DAY) * DAY - HARARE_OFFSET;
const abi = AbiCoder.defaultAbiCoder();

function proposalDigest(p) {
  return keccak256(abi.encode(
    ['bytes32', 'bytes32', 'address', 'bytes32', 'uint64', 'uint64'],
    [p.propertyKey, p.spaceKey, p.tenant, p.contentHash, p.startDate, p.endDate],
  ));
}

function requestDigest(r) {
  return keccak256(abi.encode(['address', 'bytes32', 'uint8', 'uint64'], [r.officer, r.docketHash, r.scopeMask, r.expiresAt]));
}

const INST = {
  council: recordKey('institution', '5b0a7c64-2b1e-4d1f-9a83-0c2f7a1d9e01'),
  kopje: recordKey('institution', '5b0a7c64-2b1e-4d1f-9a83-0c2f7a1d9e02'),
  chipo: recordKey('institution', '5b0a7c64-2b1e-4d1f-9a83-0c2f7a1d9e03'),
  cbz: recordKey('institution', '5b0a7c64-2b1e-4d1f-9a83-0c2f7a1d9e04'),
  zrp: recordKey('institution', '5b0a7c64-2b1e-4d1f-9a83-0c2f7a1d9e05'),
  oversight: recordKey('institution', '5b0a7c64-2b1e-4d1f-9a83-0c2f7a1d9e06'),
};

/** Sends and waits; returns the receipt. */
async function send(txPromise) {
  const tx = await txPromise;
  return tx.wait();
}

/**
 * The calldata a mined transaction carried (lowercase): what PHP records in chain_anchors.calldata
 * before it asks anyone to send it.
 */
async function inputOf(provider, hash) {
  const tx = await provider.getTransaction(hash);
  return tx.data.toLowerCase();
}

async function latestTime(provider) {
  const block = await provider.getBlock('latest');
  return block.timestamp;
}

/** Names the §10 demo signers. */
function actors(signers) {
  const [admin, council, landlordA, landlordB, tenantA, tenantB, verifier, officer, supervisor, auditor, spare, nominee] = signers;
  return {
    admin, council, landlordA, landlordB, tenantA, tenantB, verifier, officer, supervisor, auditor, spare, nominee,
  };
}

/** Grants the §10 demo roles. */
async function grantDemoRoles(s) {
  const { c, a } = s;
  const reg = c.POTVMSRegistry;
  await send(reg.grantRole(a.council.address, Role.COUNCIL, INST.council, Level.NONE));
  await send(reg.grantRole(a.landlordA.address, Role.LANDLORD, INST.kopje, Level.NONE));
  await send(reg.grantRole(a.landlordB.address, Role.LANDLORD, INST.chipo, Level.NONE));
  await send(reg.grantRole(a.tenantA.address, Role.TENANT, ZeroHash, Level.NONE));
  await send(reg.grantRole(a.tenantB.address, Role.TENANT, ZeroHash, Level.NONE));
  await send(reg.grantRole(a.verifier.address, Role.INSTITUTION, INST.cbz, Level.CONFIRMATION));
  await send(reg.grantRole(a.officer.address, Role.ZRP_OFFICER, INST.zrp, Level.INVESTIGATIVE));
  await send(reg.grantRole(a.supervisor.address, Role.ZRP_SUPERVISOR, INST.zrp, Level.INVESTIGATIVE));
  await send(reg.grantRole(a.auditor.address, Role.AUDITOR, INST.oversight, Level.OVERSIGHT));
}

/** An anchored and endorsed property managed by `manager`. */
async function endorsedProperty(s, id, stand, manager) {
  const { c, a } = s;
  const key = recordKey('property', id);
  const sh = standHash(stand);
  const content = commitment(`property:${id}`);
  await send(c.PropertyAnchor.connect(manager || a.landlordA).anchorProperty(key, sh, content));
  await send(c.PropertyAnchor.connect(a.council).endorseProperty(key, sh, content));
  return {
    id, key, standHash: sh, contentHash: content,
  };
}

/** Proposes a tenancy (landlord) and returns what the tenant must confirm. */
async function proposeTenancy(s, { id, property, unitId = null, tenant, landlord, start, end }) {
  const key = recordKey('tenancy', id);
  const space = spaceKey(property.id, unitId);
  const content = commitment(`tenancy:${id}`);
  await send(s.c.TenancyAttestation.connect(landlord).proposeTenancy(key, property.key, space, tenant.address, content, start, end));
  const digest = proposalDigest({
    propertyKey: property.key, spaceKey: space, tenant: tenant.address, contentHash: content, startDate: start, endDate: end,
  });
  return {
    id, key, space, content, digest, start, end, tenant, landlord,
  };
}

/**
 * Emits every event of the six contracts at least once (29 event types), the way the demo flows
 * would. Returns the receipts in order.
 */
async function emitEveryEvent(s) {
  const { c, a, provider } = s;
  const receipts = [];
  const r = async (p) => {
    const receipt = await send(p);
    receipts.push(receipt);
    return receipt;
  };
  const now = await latestTime(provider);
  const today = harareMidnight(now);

  // Registry: institution commitment, pause / unpause, an extra issuer (revoked later).
  await r(c.POTVMSRegistry.commitInstitution(INST.council, commitment('institution:council')));
  await r(c.POTVMSRegistry.pause());
  await r(c.POTVMSRegistry.unpause());
  await r(c.POTVMSRegistry.grantRole(a.spare.address, Role.ISSUER, ZeroHash, Level.NONE));

  // Properties: anchor, recommit (before endorsement), endorse, import, transfer.
  const p1 = { id: '11111111-1111-4111-8111-111111111111' };
  p1.key = recordKey('property', p1.id);
  p1.standHash = standHash('STAND 4521 AVONDALE');
  await r(c.PropertyAnchor.connect(a.landlordA).anchorProperty(p1.key, p1.standHash, commitment('p1:v1')));
  await r(c.PropertyAnchor.connect(a.landlordA).recommit(p1.key, p1.standHash, commitment('p1:v2'), false));
  await r(c.PropertyAnchor.connect(a.council).endorseProperty(p1.key, p1.standHash, commitment('p1:v2')));
  const p2 = { id: '22222222-2222-4222-8222-222222222222' };
  p2.key = recordKey('property', p2.id);
  await r(c.PropertyAnchor.importProperty(p2.key, standHash('STAND 77 BELVEDERE'), commitment('p2'), a.landlordB.address, true));

  // Tenancies: propose + confirm (two-party), renew, reject, end, import (ended).
  const t1 = await proposeTenancy(s, {
    id: '33333333-3333-4333-8333-000000000001', property: p1, tenant: a.tenantA, landlord: a.landlordA, start: today, end: today + 365 * DAY,
  });
  await r(c.TenancyAttestation.connect(a.tenantA).confirmTenancy(t1.key, t1.digest));
  await r(c.TenancyAttestation.connect(a.landlordA).recommit(t1.key, commitment('t1:v2'), today + 400 * DAY));
  const t2 = await proposeTenancy(s, {
    id: '33333333-3333-4333-8333-000000000002', property: p1, unitId: '44444444-4444-4444-8444-444444444444', tenant: a.tenantB, landlord: a.landlordA, start: today, end: 0,
  });
  await r(c.TenancyAttestation.connect(a.tenantB).rejectTenancy(t2.key, commitment('t2:reason')));
  const t3 = await proposeTenancy(s, {
    id: '33333333-3333-4333-8333-000000000003', property: p2, tenant: a.tenantB, landlord: a.landlordB, start: today, end: today + 30 * DAY,
  });
  await r(c.TenancyAttestation.connect(a.tenantB).confirmTenancy(t3.key, t3.digest));
  await r(c.TenancyAttestation.connect(a.tenantB).endTenancy(t3.key, 2));
  const t4Key = recordKey('tenancy', '33333333-3333-4333-8333-000000000004');
  await r(c.TenancyAttestation.importTenancy({
    key: t4Key,
    propertyKey: p2.key,
    spaceKey: spaceKey(p2.id, '55555555-5555-4555-8555-555555555555'),
    tenant: '0x0000000000000000000000000000000000000000',
    contentHash: commitment('t4'),
    startDate: today - 200 * DAY,
    endDate: today - 10 * DAY,
    endedAt: now - DAY,
    endReason: 1,
  }));
  await r(c.PropertyAnchor.connect(a.landlordA).transferManagement(p1.key, a.landlordB.address));

  // Certificates: issue, issue + revoke, import (on the ended import).
  const issuedAt = await latestTime(provider);
  await r(c.CertificateRegistry.issueCertificate(utf8Key('potvms:certificate:tokenA'), t1.key, commitment('c1'), issuedAt, issuedAt + 90 * DAY));
  await r(c.CertificateRegistry.issueCertificate(utf8Key('potvms:certificate:tokenB'), t1.key, commitment('c2'), issuedAt, issuedAt + 90 * DAY));
  await r(c.CertificateRegistry.revokeCertificate(utf8Key('potvms:certificate:tokenB'), 3));
  await r(c.CertificateRegistry.importCertificate(utf8Key('potvms:certificate:tokenC'), t4Key, commitment('c3'), today - 190 * DAY, today - 10 * DAY, 0, 0));

  // Audit batches: anchor; a batch by the spare issuer, which is then revoked and its batch voided.
  await r(c.AuditAnchor.anchorBatch(commitment('root1'), 1, 3, 3));
  await r(c.AuditAnchor.connect(a.spare).anchorBatch(commitment('root2'), 4, 5, 2));
  await r(c.POTVMSRegistry.revokeRole(a.spare.address));
  await r(c.AuditAnchor.voidBatch(commitment('root2')));

  // ZRP: request, decide, extend; request, decide, revoke; request, decide, lapse, expire.
  const zrp = c.InvestigativeAccess;
  const t0 = await latestTime(provider);
  const request = async (id, expiresAt) => {
    const key = recordKey('zrp_request', id);
    const docketHash = commitment(`docket:${id}`);
    await r(zrp.connect(a.officer).requestAccess(key, docketHash, 7, expiresAt));
    const digest = requestDigest({
      officer: a.officer.address, docketHash, scopeMask: 7, expiresAt,
    });
    await r(zrp.connect(a.supervisor).decide(key, digest, true, 3, 0));
    return key;
  };
  const z1 = await request('66666666-6666-4666-8666-000000000001', t0 + 10 * DAY);
  await r(zrp.connect(a.supervisor).extend(z1, t0 + 20 * DAY));
  const z2 = await request('66666666-6666-4666-8666-000000000002', t0 + 10 * DAY);
  await r(zrp.connect(a.supervisor).revoke(z2));
  const z3 = await request('66666666-6666-4666-8666-000000000003', t0 + 3600);
  await provider.send('evm_increaseTime', [7200]);
  await provider.send('evm_mine', []);
  await r(zrp.expire(z3));

  // Seal the imports, and nominate a new admin (not accepted).
  await r(c.POTVMSRegistry.sealImports());
  await r(c.POTVMSRegistry.transferAdmin(a.nominee.address));

  return {
    receipts, t1, p1, p2, today,
  };
}

/**
 * Every log of the six contracts between two blocks, straight from the node (the ground truth the
 * indexer is compared with), keyed "txHash:logIndex".
 */
async function logsFromNode(provider, deployment, fromBlock, toBlock) {
  const addresses = Object.values(deployment.contracts).map((x) => x.address);
  const logs = await provider.send('eth_getLogs', [{
    fromBlock: `0x${fromBlock.toString(16)}`, toBlock: `0x${toBlock.toString(16)}`, address: addresses,
  }]);
  return logs;
}

module.exports = {
  CONTRACTS_DIR,
  DAY,
  INST,
  Level,
  Role,
  actors,
  commitment,
  deploySuite,
  emitEveryEvent,
  endorsedProperty,
  grantDemoRoles,
  harareMidnight,
  inputOf,
  latestTime,
  logsFromNode,
  makeProvider,
  proposalDigest,
  proposeTenancy,
  readArtifact,
  recordKey,
  requestDigest,
  send,
  spaceKey,
  standHash,
  utf8Key,
};
