/**
 * Shared fixtures and helpers for the POTVMS contract tests.
 *
 * Accounts come from the public Ganache mnemonic (hardhat.config.js), so signers 0-9 are exactly
 * the demo wallets of docs/CHAIN-ARCHITECTURE.md §10. Signers 10 and 11 are extra addresses used
 * as outsiders and as a second ZRP institution.
 *
 * Keys follow §2 C1/C2/C4/C5 (keccak256 of the UTF-8 preimage); content commitments are stand-ins
 * for salted RCS-1 hashes (the contracts only ever see 32-byte values).
 */
const { ethers } = require('hardhat');
const { time } = require('@nomicfoundation/hardhat-network-helpers');

const Role = {
  NONE: 0,
  PLATFORM_ADMIN: 1,
  ISSUER: 2,
  COUNCIL: 3,
  LANDLORD: 4,
  TENANT: 5,
  INSTITUTION: 6,
  ZRP_OFFICER: 7,
  ZRP_SUPERVISOR: 8,
  AUDITOR: 9,
};

const Level = { NONE: 0, VALIDITY: 1, CONFIRMATION: 2, INVESTIGATIVE: 3, OVERSIGHT: 4 };

const TenancyStatus = { NONE: 0, PROPOSED: 1, ACTIVE: 2, REJECTED: 3, ENDED: 4 };
const CertStatus = { UNKNOWN: 0, VALID: 1, EXPIRED: 2, REVOKED: 3 };
const AccessStatus = { NONE: 0, PENDING: 1, APPROVED: 2, DENIED: 3, REVOKED: 4, EXPIRED: 5 };

/** Reason codes (contracts/REASON-CODES.md). */
const TenancyEndReason = { LEASE_COMPLETED: 1, TERMINATED_EARLY: 2, DISPUTE_ENDED: 3, OTHER: 255 };
const RevokeReason = { TENANCY_ENDED: 1, ADDRESS_CHANGED: 2, ADMIN_REVOKED: 3, OTHER: 255 };

const Scope = { IDENTITY_SUMMARY: 1, CURRENT_RESIDENCE: 2, TENANCY_HISTORY: 4, ALL: 7 };

const DAY = 86400;
const HARARE_OFFSET = 2 * 3600;
const MAX_UINT64 = (1n << 64n) - 1n;

/** The §10 demo wallet addresses (Ganache -d). */
const DEMO_ADDRESSES = [
  '0x90F8bf6A479f320ead074411a4B0e7944Ea8c9C1',
  '0xFFcf8FDEE72ac11b5c542428B35EEF5769C409f0',
  '0x22d491Bde2303f2f43325b2108D26f1eAbA1e32b',
  '0xE11BA2b4D45Eaed5996Cd0823791E0C93114882d',
  '0xd03ea8624C8C5987235048901fB614fDcA89b117',
  '0x95cED938F7991cd0dFcb48F0a06a40FA1aF46EBC',
  '0x3E5e9111Ae8eB78Fe1CC3bb8915d5D461F3Ef9A9',
  '0x28a8746e75304c0780E011BEd21C72cD78cd535E',
  '0xACa94ef8bD5ffEE41947b4585a84BdA5a3d3DA6E',
  '0x1dF62f291b2E969fB0849d99D9Ce41e2F137006e',
];

const utf8Key = (preimage) => ethers.keccak256(ethers.toUtf8Bytes(preimage));
const recordKey = (type, id) => utf8Key(`potvms:${type}:${id}`);
const propertyKey = (id) => recordKey('property', id);
const tenancyKey = (id) => recordKey('tenancy', id);
const zrpRequestKey = (id) => recordKey('zrp_request', id);
const institutionKey = (id) => recordKey('institution', id);
const certificateKey = (token) => utf8Key(`potvms:certificate:${token}`);
const spaceKey = (propertyId, unitId = null) => utf8Key(`potvms:space:${propertyId}:${unitId === null ? 'whole' : unitId}`);
const normaliseStand = (stand) => stand.trim().replace(/\s+/g, ' ').toUpperCase();
const standHash = (stand) => utf8Key(`potvms:stand:${normaliseStand(stand)}`);
/** A stand-in for a salted RCS-1 commitment. */
const commitment = (label) => utf8Key(`test-commitment:${label}`);

/** 00:00 Africa/Harare (UTC+2, no DST) of the day containing unix time `ts`. */
const harareMidnight = (ts) => Math.floor((Number(ts) + HARARE_OFFSET) / DAY) * DAY - HARARE_OFFSET;

/** Harare midnight of today's chain day, plus `days`. */
async function day(days = 0) {
  return harareMidnight(await time.latest()) + days * DAY;
}

/**
 * Moves the chain to 12:00 Africa/Harare of the next day, so date arithmetic in a test never
 * straddles a midnight. Returns that day's 00:00 (the test's "today").
 */
async function startAtNoon() {
  const today = harareMidnight(await time.latest()) + DAY;
  await time.increaseTo(today + 12 * 3600);
  return today;
}

/** Moves chain time forward with the raw evm_increaseTime JSON-RPC call, then mines a block. */
async function increaseTime(seconds) {
  await ethers.provider.send('evm_increaseTime', [Number(seconds)]);
  await ethers.provider.send('evm_mine', []);
}

/** Timestamp of the block that mined `tx`. */
async function txTime(tx) {
  const receipt = await tx.wait();
  const block = await ethers.provider.getBlock(receipt.blockNumber);
  return block.timestamp;
}

/** Fixed demo institution ids (UUID strings; only their keys go on chain). */
const INSTITUTION_IDS = {
  council: '5b0a7c64-2b1e-4d1f-9a83-0c2f7a1d9e01',
  kopje: '5b0a7c64-2b1e-4d1f-9a83-0c2f7a1d9e02',
  chipo: '5b0a7c64-2b1e-4d1f-9a83-0c2f7a1d9e03',
  cbz: '5b0a7c64-2b1e-4d1f-9a83-0c2f7a1d9e04',
  zrp: '5b0a7c64-2b1e-4d1f-9a83-0c2f7a1d9e05',
  oversight: '5b0a7c64-2b1e-4d1f-9a83-0c2f7a1d9e06',
  zrpBulawayo: '5b0a7c64-2b1e-4d1f-9a83-0c2f7a1d9e07',
};

const INST = Object.fromEntries(Object.entries(INSTITUTION_IDS).map(([name, id]) => [name, institutionKey(id)]));

/** Deploys the suite exactly as scripts/deploy.js does (dependency order, constructor wiring). */
async function deployContracts() {
  const registry = await (await ethers.getContractFactory('POTVMSRegistry')).deploy();
  const registryAddress = await registry.getAddress();
  const properties = await (await ethers.getContractFactory('PropertyAnchor')).deploy(registryAddress);
  const tenancies = await (await ethers.getContractFactory('TenancyAttestation')).deploy(
    registryAddress,
    await properties.getAddress(),
  );
  const certificates = await (await ethers.getContractFactory('CertificateRegistry')).deploy(
    registryAddress,
    await tenancies.getAddress(),
  );
  const audit = await (await ethers.getContractFactory('AuditAnchor')).deploy(registryAddress);
  const zrp = await (await ethers.getContractFactory('InvestigativeAccess')).deploy(registryAddress);
  return { registry, properties, tenancies, certificates, audit, zrp };
}

/** Bare deployment: only the deployer (admin) holds a role. */
async function bareFixture() {
  const signers = await ethers.getSigners();
  return { signers, ...(await deployContracts()) };
}

/** Deployment plus the §10 demo roles on signers 0-9. */
async function suiteFixture() {
  const signers = await ethers.getSigners();
  const [admin, council, landlordA, landlordB, tenantA, tenantB, verifier, officer, supervisor, auditor, outsider, spare] = signers;
  const contracts = await deployContracts();
  const { registry } = contracts;

  await registry.grantRole(council.address, Role.COUNCIL, INST.council, Level.NONE);
  await registry.grantRole(landlordA.address, Role.LANDLORD, INST.kopje, Level.NONE);
  await registry.grantRole(landlordB.address, Role.LANDLORD, INST.chipo, Level.NONE);
  await registry.grantRole(tenantA.address, Role.TENANT, ethers.ZeroHash, Level.NONE);
  await registry.grantRole(tenantB.address, Role.TENANT, ethers.ZeroHash, Level.NONE);
  await registry.grantRole(verifier.address, Role.INSTITUTION, INST.cbz, Level.CONFIRMATION);
  await registry.grantRole(officer.address, Role.ZRP_OFFICER, INST.zrp, Level.INVESTIGATIVE);
  await registry.grantRole(supervisor.address, Role.ZRP_SUPERVISOR, INST.zrp, Level.INVESTIGATIVE);
  await registry.grantRole(auditor.address, Role.AUDITOR, INST.oversight, Level.OVERSIGHT);

  return {
    signers,
    admin,
    council,
    landlordA,
    landlordB,
    tenantA,
    tenantB,
    verifier,
    officer,
    supervisor,
    auditor,
    outsider,
    spare,
    ...contracts,
  };
}

const abi = ethers.AbiCoder.defaultAbiCoder();

/**
 * The digest a tenant confirms, computed OFF chain from the values POTVMS holds for the tenancy
 * (what PHP renders into the tenant's confirmTenancy calldata): keccak256 of the ABI encoding of
 * (propertyKey, spaceKey, tenant, contentHash, startDate, endDate), one 32-byte word each.
 */
function proposalDigest({ propertyKey: pk, spaceKey: sk, tenant, contentHash, startDate, endDate }) {
  return ethers.keccak256(abi.encode(
    ['bytes32', 'bytes32', 'address', 'bytes32', 'uint64', 'uint64'],
    [pk, sk, tenant, contentHash, startDate, endDate],
  ));
}

/**
 * The digest a ZRP supervisor decides on, computed OFF chain from the request record:
 * keccak256(abi.encode(officer, docketHash, scopeMask, expiresAt)).
 */
function requestDigest({ officer, docketHash, scopeMask, expiresAt }) {
  return ethers.keccak256(abi.encode(['address', 'bytes32', 'uint8', 'uint64'], [officer, docketHash, scopeMask, expiresAt]));
}

/** Anchors and endorses a property managed by `manager` (default landlord A). */
async function endorsedProperty(ctx, { id = 'a1b2c3d4-0000-4000-8000-000000000001', stand = 'STAND 4521 AVONDALE', manager } = {}) {
  const key = propertyKey(id);
  const sh = standHash(stand);
  const contentHash = commitment(`property:${id}`);
  await ctx.properties.connect(manager || ctx.landlordA).anchorProperty(key, sh, contentHash);
  await ctx.properties.connect(ctx.council).endorseProperty(key, sh, contentHash);
  return { id, key, standHash: sh, contentHash };
}

let tenancyCounter = 0;

/**
 * Proposes a tenancy. Options: property ({ id, key }), unitId, tenant (signer), landlord (signer),
 * start / end (unix, Harare midnight; end 0 = open-ended), id.
 */
async function propose(ctx, opts) {
  tenancyCounter += 1;
  const id = opts.id || `7e000000-0000-4000-8000-${String(tenancyCounter).padStart(12, '0')}`;
  const key = tenancyKey(id);
  const space = opts.space || spaceKey(opts.property.id, opts.unitId === undefined ? null : opts.unitId);
  const tenant = opts.tenant || ctx.tenantA;
  const landlord = opts.landlord || ctx.landlordA;
  const contentHash = commitment(`tenancy:${id}`);
  const end = opts.end === undefined ? 0 : opts.end;
  const tx = await ctx.tenancies.connect(landlord).proposeTenancy(
    key,
    opts.property.key,
    space,
    tenant.address,
    contentHash,
    opts.start,
    end,
  );
  await tx.wait();
  const digest = proposalDigest({
    propertyKey: opts.property.key, spaceKey: space, tenant: tenant.address, contentHash, startDate: opts.start, endDate: end,
  });
  return {
    id, key, space, tenant, landlord, contentHash, digest, propertyKey: opts.property.key, start: opts.start, end,
  };
}

/** The tenant confirms the proposal it was shown (`t` from {propose}). */
function confirm(ctx, t, signer) {
  return ctx.tenancies.connect(signer || t.tenant).confirmTenancy(t.key, t.digest);
}

/** Proposes and confirms a tenancy (two parties). */
async function activeTenancy(ctx, opts) {
  const t = await propose(ctx, opts);
  await confirm(ctx, t);
  return t;
}

/**
 * A supervisor's decision on request `key`, pinning the request as the chain holds it (for tests
 * that are not about the pin itself; the pin is tested with off-chain digests in security-review).
 */
async function decide(ctx, key, approved, scope, expiresAt = 0, signer = ctx.supervisor) {
  const digest = await ctx.zrp.requestDigestOf(key);
  return ctx.zrp.connect(signer).decide(key, digest, approved, scope, expiresAt);
}

module.exports = {
  AccessStatus,
  CertStatus,
  DAY,
  DEMO_ADDRESSES,
  HARARE_OFFSET,
  INST,
  INSTITUTION_IDS,
  Level,
  MAX_UINT64,
  RevokeReason,
  Role,
  Scope,
  TenancyEndReason,
  TenancyStatus,
  activeTenancy,
  bareFixture,
  certificateKey,
  commitment,
  confirm,
  day,
  decide,
  deployContracts,
  endorsedProperty,
  harareMidnight,
  increaseTime,
  institutionKey,
  normaliseStand,
  propertyKey,
  proposalDigest,
  propose,
  recordKey,
  requestDigest,
  spaceKey,
  standHash,
  startAtNoon,
  suiteFixture,
  tenancyKey,
  txTime,
  utf8Key,
  zrpRequestKey,
};
