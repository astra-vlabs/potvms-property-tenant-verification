/**
 * REGRESSION TESTS FOR THE STAGE 2 SECURITY REVIEW (findings F1-F14).
 *
 * The reviewer's probes (formerly probe-adversarial.test.js) asserted the WEAK behaviour of each
 * finding. Every block below replays the same attack against the fixed contracts and asserts the
 * fixed behaviour, so a regression makes it fail. Where a residual risk is inherent or belongs off
 * chain, the test pins down exactly what the contracts still guarantee and says what the rest of the
 * system must do. The last block keeps the attacks the review tried and the contracts withstood.
 */
const fs = require('fs');
const path = require('path');
const { expect } = require('chai');
const { artifacts, ethers } = require('hardhat');
const { loadFixture, time } = require('@nomicfoundation/hardhat-network-helpers');
const {
  AccessStatus, CertStatus, DAY, INST, Level, Role, Scope, TenancyStatus,
  activeTenancy, certificateKey, commitment, confirm, decide, endorsedProperty, normaliseStand, propertyKey,
  proposalDigest, propose, requestDigest, spaceKey, standHash, startAtNoon, suiteFixture, tenancyKey, utf8Key,
  zrpRequestKey,
} = require('./helpers');

const P_A = 'f0000000-0000-4000-8000-00000000000a';
const P_A2 = 'f0000000-0000-4000-8000-0000000000a2';
const P_B = 'f0000000-0000-4000-8000-00000000000b';

const Provenance = { UNKNOWN: 0, TWO_PARTY: 1, IMPORTED: 2 };

async function world() {
  const ctx = await loadFixture(suiteFixture);
  const today = await startAtNoon();
  const now = await time.latest();
  const propA = await endorsedProperty(ctx, { id: P_A, stand: 'STAND 4521 AVONDALE', manager: ctx.landlordA });
  const propB = await endorsedProperty(ctx, { id: P_B, stand: 'STAND 77 HATFIELD', manager: ctx.landlordB });
  return { ...ctx, today, now, propA, propB };
}

async function certStatus(ctx, key) {
  const [status] = await ctx.certificates.verify(key);
  return Number(status);
}

function importArgs(overrides) {
  return {
    key: tenancyKey('f2000000-0000-4000-8000-0000000000ff'),
    propertyKey: propertyKey(P_A),
    spaceKey: spaceKey(P_A, 'imported-unit'),
    tenant: ethers.ZeroAddress,
    contentHash: commitment('imported'),
    startDate: 0,
    endDate: 0,
    endedAt: 0,
    endReason: 0,
    ...overrides,
  };
}

describe('F1 - every attestation pins what its signer was shown', () => {
  it('the ABIs carry the pinned values: confirmTenancy(key, digest), endorseProperty(key, stand, content), decide(key, requestDigest, ...)', async () => {
    const { tenancies, properties, zrp } = await loadFixture(suiteFixture);
    expect(tenancies.interface.getFunction('confirmTenancy').inputs.map((i) => i.type)).to.deep.equal(['bytes32', 'bytes32']);
    expect(properties.interface.getFunction('endorseProperty').inputs.map((i) => i.type)).to.deep.equal(['bytes32', 'bytes32', 'bytes32']);
    expect(zrp.interface.getFunction('decide').inputs.map((i) => i.name)).to.include('expectedRequestDigest');
  });

  it('a landlord proposing under the DB key with other property, space, content or dates cannot get it confirmed', async () => {
    const ctx = await world();
    const propA2 = await endorsedProperty(ctx, { id: P_A2, stand: 'STAND 9 MT PLEASANT', manager: ctx.landlordA });
    // What PHP holds and renders for the tenant: P_A / unit-1, a 30-day lease, commitment C_DB.
    const row = {
      propertyKey: ctx.propA.key,
      spaceKey: spaceKey(P_A, 'unit-1'),
      tenant: ctx.tenantA.address,
      contentHash: commitment('db-row'),
      startDate: ctx.today,
      endDate: ctx.today + 30 * DAY,
    };
    const shown = proposalDigest(row);
    const variants = [
      { ...row, propertyKey: propA2.key, spaceKey: spaceKey(P_A2, null) }, // the probe: another property ...
      { ...row, contentHash: commitment('never-shown-to-tenant') }, // ... other content ...
      { ...row, startDate: ctx.today - 365 * DAY }, // ... a year of back-dated "residence" ...
      { ...row, endDate: 0 }, // ... and an open end
      { ...row, spaceKey: spaceKey(P_A, 'unit-2') },
    ];
    for (const [i, v] of variants.entries()) {
      const K = tenancyKey(`f1000000-0000-4000-8000-00000000010${i}`);
      await ctx.tenancies.connect(ctx.landlordA).proposeTenancy(K, v.propertyKey, v.spaceKey, v.tenant, v.contentHash, v.startDate, v.endDate);
      // The tenant's MetaMask sends confirmTenancy(K, digest of what it was shown).
      await expect(ctx.tenancies.connect(ctx.tenantA).confirmTenancy(K, shown), `variant ${i}`)
        .to.be.revertedWithCustomError(ctx.tenancies, 'ProposalMismatch')
        .withArgs(K, proposalDigest(v));
      expect(await ctx.tenancies.isActive(K)).to.equal(false);
    }
    // The honest proposal of the same row confirms.
    const honest = tenancyKey('f1000000-0000-4000-8000-000000000001');
    await ctx.tenancies.connect(ctx.landlordA).proposeTenancy(honest, row.propertyKey, row.spaceKey, row.tenant, row.contentHash, row.startDate, row.endDate);
    await expect(ctx.tenancies.connect(ctx.tenantA).confirmTenancy(honest, shown))
      .to.emit(ctx.tenancies, 'TenancyConfirmed')
      .withArgs(honest, ctx.tenantA.address, row.contentHash);
  });

  it("front-run: landlord B squats landlord A's key on its own property; the tenant's confirmation fails instead of landing on B's property", async () => {
    const ctx = await world();
    const K = tenancyKey('f1000000-0000-4000-8000-000000000002');
    const rowA = {
      propertyKey: ctx.propA.key, spaceKey: spaceKey(P_A, null), tenant: ctx.tenantA.address, contentHash: commitment('a-content'), startDate: ctx.today, endDate: 0,
    };
    await ctx.tenancies.connect(ctx.landlordB).proposeTenancy(
      K, ctx.propB.key, spaceKey(P_B, null), ctx.tenantA.address, commitment('b-content'), ctx.today, 0,
    );
    await expect(ctx.tenancies.connect(ctx.landlordA).proposeTenancy(
      K, rowA.propertyKey, rowA.spaceKey, rowA.tenant, rowA.contentHash, rowA.startDate, rowA.endDate,
    )).to.be.revertedWithCustomError(ctx.tenancies, 'TenancyExists');
    await expect(ctx.tenancies.connect(ctx.tenantA).confirmTenancy(K, proposalDigest(rowA)))
      .to.be.revertedWithCustomError(ctx.tenancies, 'ProposalMismatch');
    expect(Number(await ctx.tenancies.statusOf(K))).to.equal(TenancyStatus.PROPOSED);
    // What remains is griefing (the key is taken, by an attributable LANDLORD key): the admin
    // cancels the squat, and the indexer refuses a TenancyProposed whose proposer is not the wallet
    // bound to the DB record's landlord.
    await expect(ctx.tenancies.rejectTenancy(K, ethers.ZeroHash))
      .to.emit(ctx.tenancies, 'TenancyRejected')
      .withArgs(K, ctx.admin.address, ethers.ZeroHash);
  });

  it('the council endorses only what it reviewed: a re-commit between review and endorsement makes it revert', async () => {
    const ctx = await loadFixture(suiteFixture);
    const key = propertyKey('f1000000-0000-4000-8000-000000000003');
    const sh = standHash('STAND 1 BORROWDALE');
    await ctx.properties.connect(ctx.landlordA).anchorProperty(key, sh, commitment('reviewed-by-council'));
    // The council opens the review page (content C1). Before its tx is mined, the manager re-commits.
    await ctx.properties.connect(ctx.landlordA).recommit(key, sh, commitment('swapped'), false);
    await expect(ctx.properties.connect(ctx.council).endorseProperty(key, sh, commitment('reviewed-by-council')))
      .to.be.revertedWithCustomError(ctx.properties, 'EndorsementMismatch')
      .withArgs(key, sh, commitment('swapped'));
    expect(await ctx.properties.isEndorsed(key)).to.equal(false);
  });

  it("ZRP key squat: a colleague front-runs the request key, even copying the docket hash; the supervisor's decision reverts", async () => {
    const ctx = await world();
    await ctx.registry.grantRole(ctx.spare.address, Role.ZRP_OFFICER, INST.zrp, Level.INVESTIGATIVE);
    const K = zrpRequestKey('f1000000-0000-4000-8000-000000000004');
    const exp = ctx.now + 10 * DAY;
    const docket = commitment('real-docket');
    // The squatter copies the docket hash from the real officer's pending transaction.
    await ctx.zrp.connect(ctx.spare).requestAccess(K, docket, Scope.ALL, exp);
    await expect(ctx.zrp.connect(ctx.officer).requestAccess(K, docket, Scope.CURRENT_RESIDENCE, exp))
      .to.be.revertedWithCustomError(ctx.zrp, 'RequestExists');
    // The supervisor approves "the" request K from the PHP review page, which pins the request it shows.
    const reviewed = requestDigest({ officer: ctx.officer.address, docketHash: docket, scopeMask: Scope.CURRENT_RESIDENCE, expiresAt: exp });
    await expect(ctx.zrp.connect(ctx.supervisor).decide(K, reviewed, true, Scope.CURRENT_RESIDENCE, 0))
      .to.be.revertedWithCustomError(ctx.zrp, 'RequestMismatch');
    expect(await ctx.zrp.isAccessActive(K, Scope.CURRENT_RESIDENCE)).to.equal(false);
    expect(Number(await ctx.zrp.statusOf(K))).to.equal(AccessStatus.PENDING);
  });
});

describe('F2 - the platform admin cannot create or extend a residence record alone once live, and imports are visible', () => {
  it('after sealImports every import function reverts, so no unsigned residence record can appear after go-live', async () => {
    const ctx = await world();
    const live = await activeTenancy(ctx, { property: ctx.propA, unitId: 'u-live', start: ctx.today - 5 * DAY });
    await ctx.registry.sealImports();
    // The probe: an "imported" tenancy naming tenant B, who never signed anything, back-dated 400 days ...
    await expect(ctx.tenancies.importTenancy(importArgs({
      key: tenancyKey('f2000000-0000-4000-8000-000000000001'), propertyKey: ctx.propB.key, spaceKey: spaceKey(P_B, 'u-9'),
      tenant: ctx.tenantB.address, contentHash: commitment('fabricated'), startDate: ctx.today - 400 * DAY,
    }))).to.be.revertedWithCustomError(ctx.tenancies, 'ImportsSealed');
    // ... or naming nobody ...
    await expect(ctx.tenancies.importTenancy(importArgs({ startDate: ctx.today })))
      .to.be.revertedWithCustomError(ctx.tenancies, 'ImportsSealed');
    // ... an "endorsed" property with no council signature (F2b) ...
    await expect(ctx.properties.importProperty(
      propertyKey('f2b00000-0000-4000-8000-000000000001'), standHash('STAND 999 NOWHERE'), commitment('p'), ctx.landlordA.address, true,
    )).to.be.revertedWithCustomError(ctx.properties, 'ImportsSealed');
    // ... or a certificate that was never issued.
    await expect(ctx.certificates.importCertificate(certificateKey('imp'), live.key, commitment('c'), ctx.now, ctx.now + DAY, 0, 0))
      .to.be.revertedWithCustomError(ctx.certificates, 'ImportsSealed');
  });

  it('before the seal, certificates resting on imports read IMPORTED from provenanceOf, never TWO_PARTY', async () => {
    const ctx = await world();
    const two = await activeTenancy(ctx, { property: ctx.propA, unitId: 'u-live', start: ctx.today - 5 * DAY });
    const K = tenancyKey('f2000000-0000-4000-8000-000000000002');
    await ctx.tenancies.importTenancy(importArgs({
      key: K, propertyKey: ctx.propB.key, spaceKey: spaceKey(P_B, 'u-9'), tenant: ctx.tenantB.address, startDate: ctx.today - 400 * DAY,
    }));
    const W = tenancyKey('f2000000-0000-4000-8000-000000000003');
    await ctx.tenancies.importTenancy(importArgs({ key: W, spaceKey: spaceKey(P_A, 'u-8'), startDate: ctx.today }));
    const onImport = certificateKey('fabricated-token');
    const walletless = certificateKey('walletless');
    const genuine = certificateKey('genuine');
    await ctx.certificates.issueCertificate(onImport, K, commitment('c'), ctx.now, ctx.now + 365 * DAY);
    await ctx.certificates.issueCertificate(walletless, W, commitment('c'), ctx.now, ctx.now + 90 * DAY);
    await ctx.certificates.issueCertificate(genuine, two.key, commitment('c'), ctx.now, ctx.now + 90 * DAY);
    for (const c of [onImport, walletless, genuine]) expect(await certStatus(ctx, c)).to.equal(CertStatus.VALID);
    expect(await ctx.certificates.provenanceOf(onImport)).to.equal(Provenance.IMPORTED);
    expect(await ctx.certificates.provenanceOf(walletless)).to.equal(Provenance.IMPORTED);
    expect(await ctx.certificates.provenanceOf(genuine)).to.equal(Provenance.TWO_PARTY);
    expect(await ctx.tenancies.isTwoPartyAttested(K)).to.equal(false);
  });

  it('the admin cannot renew or re-word a two-party tenancy: the 30-day lease the tenant signed stays 30 days', async () => {
    const ctx = await world();
    const t = await activeTenancy(ctx, { property: ctx.propA, start: ctx.today, end: ctx.today + 30 * DAY });
    const cert = certificateKey('long');
    await expect(ctx.tenancies.recommit(t.key, commitment('rewritten'), 0))
      .to.be.revertedWithCustomError(ctx.tenancies, 'NotPropertyManager')
      .withArgs(ctx.propA.key, ctx.admin.address);
    await expect(ctx.certificates.issueCertificate(cert, t.key, commitment('c'), ctx.now, ctx.now + 5 * 365 * DAY))
      .to.be.revertedWithCustomError(ctx.certificates, 'CertificateOutlivesTenancy');
    const rec = await ctx.tenancies.tenancyOf(t.key);
    expect(rec.contentHash).to.equal(t.contentHash);
    expect(rec.endDate).to.equal(BigInt(ctx.today + 30 * DAY));
  });

  it('F2b: before the seal an imported endorsement is visible as such (imported, endorsedBy == 0)', async () => {
    const ctx = await world();
    const key = propertyKey('f2b00000-0000-4000-8000-000000000001');
    await ctx.properties.importProperty(key, standHash('STAND 999 NOWHERE'), commitment('p'), ctx.landlordA.address, true);
    const p = await ctx.properties.propertyOf(key);
    expect(p.imported).to.equal(true);
    expect(p.endorsedBy).to.equal(ethers.ZeroAddress);
    // A council-endorsed property names its council.
    expect((await ctx.properties.propertyOf(ctx.propA.key)).endorsedBy).to.equal(ctx.council.address);
  });
});

describe('F3 - a space is always taken within its own property', () => {
  it('overlap evasion with an invented space key: the honest tenant cannot confirm it; collusion stays visible off chain', async () => {
    const ctx = await world();
    await activeTenancy(ctx, { property: ctx.propA, start: ctx.today, tenant: ctx.tenantA });
    // PHP's row for the second tenancy: P_A whole, tenant B. The landlord supplies another space key.
    const fakeSpace = utf8Key(`potvms:space:${P_A}:whole `);
    const K2 = tenancyKey('f3000000-0000-4000-8000-000000000001');
    const row = {
      propertyKey: ctx.propA.key, spaceKey: spaceKey(P_A, null), tenant: ctx.tenantB.address, contentHash: commitment('t2'), startDate: ctx.today, endDate: 0,
    };
    await ctx.tenancies.connect(ctx.landlordA).proposeTenancy(K2, row.propertyKey, fakeSpace, row.tenant, row.contentHash, row.startDate, 0);
    await expect(ctx.tenancies.connect(ctx.tenantB).confirmTenancy(K2, proposalDigest(row)))
      .to.be.revertedWithCustomError(ctx.tenancies, 'ProposalMismatch');
    // Known limit: a colluding tenant who confirms the on-chain digest instead is not stopped (the
    // contract cannot know a property's units), but its event carries a space key that is not the C5
    // key of any unit of the property in the DB, which the indexer and integrity checker flag.
    const [event] = await ctx.tenancies.queryFilter(ctx.tenancies.filters.TenancyProposed(K2));
    expect(event.args.spaceKey).to.not.equal(spaceKey(P_A, null));
  });

  it("cross-property DoS: landlord B and a colluding tenant fill A's space key from B's property; A's space is untouched", async () => {
    const ctx = await world();
    const victimSpace = spaceKey(P_A, null);
    for (let i = 0; i < 16; i += 1) {
      const d = ctx.today + (1000 + 2 * i) * DAY;
      await activeTenancy(ctx, {
        property: ctx.propB, landlord: ctx.landlordB, tenant: ctx.tenantB, space: victimSpace, start: d, end: d,
      });
    }
    expect((await ctx.tenancies.occupancyOf(ctx.propB.key, victimSpace)).length).to.equal(16);
    expect(await ctx.tenancies.occupancyOf(ctx.propA.key, victimSpace)).to.deep.equal([]);
    const legit = await propose(ctx, { property: ctx.propA, tenant: ctx.tenantA, start: ctx.today, end: ctx.today + 30 * DAY });
    await expect(confirm(ctx, legit)).to.emit(ctx.tenancies, 'TenancyConfirmed');
    expect(await ctx.tenancies.occupancyOf(ctx.propA.key, victimSpace)).to.deep.equal([legit.key]);
  });

  it('a single open-ended griefing tenancy on another property blocks nothing', async () => {
    const ctx = await world();
    await activeTenancy(ctx, {
      property: ctx.propB, landlord: ctx.landlordB, tenant: ctx.tenantB, space: spaceKey(P_A, null), start: ctx.today, end: 0,
    });
    const legit = await propose(ctx, { property: ctx.propA, tenant: ctx.tenantA, start: ctx.today + 10 * DAY });
    await expect(confirm(ctx, legit)).to.emit(ctx.tenancies, 'TenancyConfirmed');
  });

  it("a bad occupancy on a property can always be cleared by its current manager; the admin installs one if the old key is gone", async () => {
    const ctx = await world();
    const bogus = await activeTenancy(ctx, { property: ctx.propA, tenant: ctx.tenantB, start: ctx.today + 5 * DAY, end: 0 });
    await ctx.registry.revokeRole(ctx.landlordA.address); // the colluding (or compromised) manager key is cut off
    // The admin never ends a two-party tenancy itself ...
    await expect(ctx.tenancies.endTenancy(bogus.key, 255))
      .to.be.revertedWithCustomError(ctx.tenancies, 'NotTenancyParty');
    // ... it hands the property to a manager, who can.
    await ctx.properties.transferManagement(ctx.propA.key, ctx.landlordB.address);
    await expect(ctx.tenancies.connect(ctx.landlordB).endTenancy(bogus.key, 255)).to.emit(ctx.tenancies, 'TenancyEnded');
    expect(await ctx.tenancies.occupancyOf(ctx.propA.key, spaceKey(P_A, null))).to.deep.equal([]);
  });
});

describe('F4 - a derived REVOKED or EXPIRED certificate never becomes VALID again', () => {
  it("the probe's path is closed: nobody can shorten a term, and an open-ended tenancy has nothing to renew", async () => {
    const ctx = await world();
    const t = await activeTenancy(ctx, { property: ctx.propA, start: ctx.today - 30 * DAY, end: 0 });
    const cert = certificateKey('zombie');
    await ctx.certificates.issueCertificate(cert, t.key, commitment('c'), ctx.now, ctx.now + 90 * DAY);
    await expect(ctx.tenancies.recommit(t.key, commitment('short'), ctx.today - 2 * DAY))
      .to.be.revertedWithCustomError(ctx.tenancies, 'NotPropertyManager');
    await expect(ctx.tenancies.connect(ctx.landlordA).recommit(t.key, commitment('short'), ctx.today - 2 * DAY))
      .to.be.revertedWithCustomError(ctx.tenancies, 'InvalidRenewal')
      .withArgs(t.key, 0, ctx.today - 2 * DAY);
    expect(await certStatus(ctx, cert)).to.equal(CertStatus.VALID);
  });

  it("an ended tenancy's certificate stays REVOKED: the tenancy can never be renewed or revived", async () => {
    const ctx = await world();
    const t = await activeTenancy(ctx, { property: ctx.propA, start: ctx.today - 30 * DAY, end: ctx.today + 60 * DAY });
    const cert = certificateKey('ended');
    await ctx.certificates.issueCertificate(cert, t.key, commitment('c'), ctx.now, ctx.now + 30 * DAY);
    await ctx.tenancies.connect(ctx.tenantA).endTenancy(t.key, 2);
    expect(await certStatus(ctx, cert)).to.equal(CertStatus.REVOKED);
    await expect(ctx.certificates.revokeCertificate(cert, 1))
      .to.be.revertedWithCustomError(ctx.certificates, 'CertificateNotValid')
      .withArgs(cert, CertStatus.REVOKED);
    await time.increase(7 * DAY);
    await expect(ctx.tenancies.connect(ctx.landlordA).recommit(t.key, commitment('revived'), 0))
      .to.be.revertedWithCustomError(ctx.tenancies, 'TenancyNotActive');
    expect(await certStatus(ctx, cert)).to.equal(CertStatus.REVOKED);
  });

  it('a lapsed fixed term cannot be revived: its certificate stays EXPIRED', async () => {
    const ctx = await world();
    const t = await activeTenancy(ctx, { property: ctx.propA, start: ctx.today - 30 * DAY, end: ctx.today + 10 * DAY });
    const cert = certificateKey('lapsed');
    await ctx.certificates.issueCertificate(cert, t.key, commitment('c'), ctx.now, ctx.today + 11 * DAY);
    await time.increaseTo(ctx.today + 12 * DAY);
    expect(await certStatus(ctx, cert)).to.equal(CertStatus.EXPIRED);
    for (const end of [0, ctx.today + 90 * DAY]) {
      await expect(ctx.tenancies.connect(ctx.landlordA).recommit(t.key, commitment('revived'), end))
        .to.be.revertedWithCustomError(ctx.tenancies, 'TenancyLapsed')
        .withArgs(t.key);
    }
    expect(await certStatus(ctx, cert)).to.equal(CertStatus.EXPIRED);
  });
});

describe('F5 - a pause never freezes the defensive actions', () => {
  it('while paused: grants and certificates can be revoked and tenancies ended, and ZRP access fails closed', async () => {
    const ctx = await world();
    const t = await activeTenancy(ctx, { property: ctx.propA, start: ctx.today - DAY });
    const cert = certificateKey('incident');
    await ctx.certificates.issueCertificate(cert, t.key, commitment('c'), ctx.now, ctx.now + 90 * DAY);
    const K = zrpRequestKey('f5000000-0000-4000-8000-000000000001');
    await ctx.zrp.connect(ctx.officer).requestAccess(K, commitment('d'), Scope.ALL, ctx.now + 20 * DAY);
    await decide(ctx, K, true, Scope.ALL);

    await ctx.registry.pause(); // incident: e.g. the supervisor key leaked
    await ctx.registry.revokeRole(ctx.supervisor.address);
    expect(await ctx.zrp.isAccessActive(K, Scope.ALL)).to.equal(false); // PHP stops releasing data at once

    // With the only supervisor revoked, the admin revokes the grant itself, while paused.
    await expect(ctx.zrp.revoke(K)).to.emit(ctx.zrp, 'AccessRevoked').withArgs(K, ctx.admin.address);
    await expect(ctx.certificates.revokeCertificate(cert, 3)).to.emit(ctx.certificates, 'CertificateRevoked');
    await expect(ctx.tenancies.connect(ctx.tenantA).endTenancy(t.key, 2)).to.emit(ctx.tenancies, 'TenancyEnded');
    // Granting a replacement still waits for the unpause (it creates a power).
    await expect(ctx.registry.grantRole(ctx.spare.address, Role.ZRP_SUPERVISOR, INST.zrp, Level.INVESTIGATIVE))
      .to.be.revertedWithCustomError(ctx.registry, 'Paused');

    await ctx.registry.unpause();
    expect(await ctx.zrp.isAccessActive(K, Scope.ALL)).to.equal(false);
    expect(await certStatus(ctx, cert)).to.equal(CertStatus.REVOKED);
  });

  it('unpaused, the admin can revoke a grant when its institution has no supervisor left', async () => {
    const ctx = await world();
    const K = zrpRequestKey('f5000000-0000-4000-8000-000000000002');
    await ctx.zrp.connect(ctx.officer).requestAccess(K, commitment('d'), Scope.ALL, ctx.now + 20 * DAY);
    await decide(ctx, K, true, Scope.ALL);
    await ctx.registry.revokeRole(ctx.supervisor.address);
    await expect(ctx.zrp.connect(ctx.supervisor).revoke(K)).to.be.revertedWithCustomError(ctx.zrp, 'MissingRole');
    await expect(ctx.zrp.connect(ctx.admin).revoke(K)).to.emit(ctx.zrp, 'AccessRevoked');
    expect(await ctx.zrp.isAccessActive(K, Scope.ALL)).to.equal(false);
  });
});

describe('F6 / F11 - stand hashes are opaque to the contract; a keyed hash defeats dictionaries and squatting', () => {
  // A POTVMS server key (in production: a secret in config/env.php, never on chain).
  const SERVER_KEY = ethers.keccak256(ethers.toUtf8Bytes('test-only stand key'));
  const keyedStandHash = (stand) => utf8Key(`potvms:stand:${ethers.computeHmac('sha256', SERVER_KEY, ethers.toUtf8Bytes(normaliseStand(stand)))}`);

  it('a keyed stand hash keeps on-chain duplicate detection, and a stand-number dictionary no longer finds it', async () => {
    const ctx = await loadFixture(suiteFixture);
    const key = propertyKey('f6000000-0000-4000-8000-000000000001');
    const keyed = keyedStandHash('STAND 77 HATFIELD');
    await ctx.properties.connect(ctx.landlordA).anchorProperty(key, keyed, commitment('p'));
    // The same stand typed differently is still a duplicate for POTVMS, which holds the key.
    await expect(ctx.properties.connect(ctx.landlordB).anchorProperty(
      propertyKey('f6000000-0000-4000-8000-000000000002'), keyedStandHash('  stand 77   hatfield '), commitment('q'),
    )).to.be.revertedWithCustomError(ctx.properties, 'StandAlreadyRegistered').withArgs(keyed, key);
    // The probe's dictionary attack over plain stand hashes finds nothing.
    const onChain = (await ctx.properties.propertyOf(key)).standHash;
    let found = null;
    for (const suburb of ['AVONDALE', 'HATFIELD', 'BORROWDALE', 'MT PLEASANT']) {
      for (let n = 1; n <= 200 && !found; n += 1) {
        if (standHash(`STAND ${n} ${suburb}`) === onChain) found = `STAND ${n} ${suburb}`;
      }
    }
    expect(found).to.equal(null);
  });

  it('F11: a stand squatted under a junk key is never endorsed, and the admin frees it while it is unendorsed', async () => {
    const ctx = await loadFixture(suiteFixture);
    const victimStand = standHash('STAND 12 GREENDALE'); // a plain hash: the squat the keyed hash prevents
    const junk = utf8Key('junk');
    await ctx.properties.connect(ctx.landlordB).anchorProperty(junk, victimStand, commitment('junk'));
    const real = propertyKey('fb000000-0000-4000-8000-000000000001');
    await expect(ctx.properties.connect(ctx.landlordA).anchorProperty(real, victimStand, commitment('real')))
      .to.be.revertedWithCustomError(ctx.properties, 'StandAlreadyRegistered').withArgs(victimStand, junk);
    // The council endorses what it reviewed (A's real record), which is not what the junk key holds.
    await expect(ctx.properties.connect(ctx.council).endorseProperty(junk, victimStand, commitment('real')))
      .to.be.revertedWithCustomError(ctx.properties, 'EndorsementMismatch');
    // Remedy: the admin re-commits the unendorsed junk property to a released stand hash.
    await ctx.properties.recommit(junk, utf8Key(`potvms:stand-released:${junk}`), commitment('junk'), false);
    await expect(ctx.properties.connect(ctx.landlordA).anchorProperty(real, victimStand, commitment('real')))
      .to.emit(ctx.properties, 'PropertyAnchored');
  });
});

describe("F7 - a ZRP grant lives only while its officer holds the role", () => {
  it("a revoked officer's pending request cannot be approved", async () => {
    const ctx = await world();
    const K = zrpRequestKey('f7000000-0000-4000-8000-000000000001');
    await ctx.zrp.connect(ctx.officer).requestAccess(K, commitment('d'), Scope.ALL, ctx.now + 20 * DAY);
    await ctx.registry.revokeRole(ctx.officer.address); // officer dismissed / key compromised
    await expect(decide(ctx, K, true, Scope.ALL))
      .to.be.revertedWithCustomError(ctx.zrp, 'OfficerNotActive')
      .withArgs(K, ctx.officer.address);
    expect(await ctx.zrp.isAccessActive(K, Scope.ALL)).to.equal(false);
  });

  it("an approved grant stops answering true once the officer's role is revoked", async () => {
    const ctx = await world();
    const K = zrpRequestKey('f7000000-0000-4000-8000-000000000002');
    await ctx.zrp.connect(ctx.officer).requestAccess(K, commitment('d'), Scope.ALL, ctx.now + 20 * DAY);
    await decide(ctx, K, true, Scope.ALL);
    expect(await ctx.zrp.isAccessActive(K, Scope.ALL)).to.equal(true);
    await ctx.registry.revokeRole(ctx.officer.address);
    expect(await ctx.zrp.isAccessActive(K, Scope.ALL)).to.equal(false);
  });
});

describe("F8 - confirmation re-checks the proposal's preconditions, and the admin can cancel a proposal", () => {
  it('a proposal by a since-revoked landlord key cannot be confirmed; the admin cancels it', async () => {
    const ctx = await world();
    const p = await propose(ctx, { property: ctx.propA, start: ctx.today });
    await ctx.registry.revokeRole(ctx.landlordA.address); // compromised landlord key cut off
    await expect(confirm(ctx, p))
      .to.be.revertedWithCustomError(ctx.tenancies, 'ProposerNotManager')
      .withArgs(p.key, ctx.landlordA.address);
    await expect(ctx.tenancies.rejectTenancy(p.key, ethers.ZeroHash))
      .to.emit(ctx.tenancies, 'TenancyRejected')
      .withArgs(p.key, ctx.admin.address, ethers.ZeroHash);
  });

  it('a proposal on a property whose endorsement was reset cannot be confirmed, so no certificate can rest on it', async () => {
    const ctx = await world();
    const p = await propose(ctx, { property: ctx.propA, start: ctx.today });
    await ctx.properties.recommit(ctx.propA.key, ctx.propA.standHash, commitment('address-changed'), true);
    await expect(confirm(ctx, p))
      .to.be.revertedWithCustomError(ctx.tenancies, 'PropertyNotEndorsed')
      .withArgs(ctx.propA.key);
    await expect(ctx.certificates.issueCertificate(certificateKey('unendorsed'), p.key, commitment('c'), ctx.now, ctx.now + 30 * DAY))
      .to.be.revertedWithCustomError(ctx.certificates, 'TenancyNotActive');
  });

  it('a proposal made before a management transfer cannot be confirmed', async () => {
    const ctx = await world();
    const p = await propose(ctx, { property: ctx.propA, start: ctx.today });
    await ctx.properties.transferManagement(ctx.propA.key, ctx.landlordB.address);
    await expect(confirm(ctx, p))
      .to.be.revertedWithCustomError(ctx.tenancies, 'ProposerNotManager')
      .withArgs(p.key, ctx.landlordA.address);
  });
});

describe('F9 - two keys, two people: one role per address on chain, identity binding off chain', () => {
  it('a landlord address can never be the tenant of a proposal, nor hold the TENANT role too', async () => {
    const ctx = await world();
    await expect(ctx.tenancies.connect(ctx.landlordA).proposeTenancy(
      tenancyKey('f9000000-0000-4000-8000-000000000001'), ctx.propA.key, spaceKey(P_A, null), ctx.landlordA.address, commitment('t'), ctx.today, 0,
    )).to.be.revertedWithCustomError(ctx.tenancies, 'InvalidTenant').withArgs(ctx.landlordA.address);
    await expect(ctx.registry.grantRole(ctx.landlordA.address, Role.TENANT, ethers.ZeroHash, Level.NONE))
      .to.be.revertedWithCustomError(ctx.registry, 'RoleAlreadyAssigned');
  });

  it('the contract documents the off-chain control its two-party argument relies on', async () => {
    const fqn = 'contracts/TenancyAttestation.sol:TenancyAttestation';
    const buildInfo = await artifacts.getBuildInfo(fqn);
    const { metadata } = buildInfo.output.contracts['contracts/TenancyAttestation.sol'].TenancyAttestation;
    const { notice } = JSON.parse(metadata).output.userdoc;
    expect(notice).to.match(/identity-checked account/);
    expect(notice).to.match(/never binds one person's\s+wallets to both a landlord and a tenant/);
  });
});

describe('F10 - certificate and import windows are anchored to now and to the tenancy start', () => {
  it('issueCertificate refuses an issue time in the future (it would read VALID before it exists)', async () => {
    const ctx = await world();
    const t = await activeTenancy(ctx, { property: ctx.propA, start: ctx.today - DAY });
    await expect(ctx.certificates.issueCertificate(certificateKey('future-issued'), t.key, commitment('c'), ctx.now + 60 * DAY, ctx.now + 90 * DAY))
      .to.be.revertedWithCustomError(ctx.certificates, 'InvalidValidity');
  });

  it('importCertificate refuses a certificate on a tenancy that has not started (issue would refuse it too)', async () => {
    const ctx = await world();
    const t = await activeTenancy(ctx, { property: ctx.propA, start: ctx.today + 60 * DAY });
    await expect(ctx.certificates.issueCertificate(certificateKey('x'), t.key, commitment('c'), ctx.now, ctx.now + 90 * DAY))
      .to.be.revertedWithCustomError(ctx.certificates, 'TenancyNotActive');
    await expect(ctx.certificates.importCertificate(certificateKey('imported-upcoming'), t.key, commitment('c'), ctx.now, ctx.now + 90 * DAY, 0, 0))
      .to.be.revertedWithCustomError(ctx.certificates, 'IssuedBeforeTenancy')
      .withArgs(ctx.now, ctx.today + 60 * DAY);
  });

  it('an ENDED import may end before its start (as a confirmed upcoming tenancy terminated early), which only ever shortens coverage', async () => {
    const ctx = await world();
    const K = tenancyKey('fa000000-0000-4000-8000-000000000001');
    await ctx.tenancies.importTenancy(importArgs({
      key: K, spaceKey: spaceKey(P_A, 'h'), contentHash: commitment('h'), startDate: ctx.today - 10 * DAY, endedAt: ctx.today - 12 * DAY, endReason: 2,
    }));
    const [, until] = await ctx.tenancies.coverageEnd(K);
    expect(until).to.equal(BigInt(ctx.today - 12 * DAY));
    // No certificate on it can ever read VALID.
    const cert = certificateKey('on-ended-before-start');
    await ctx.certificates.importCertificate(cert, K, commitment('c'), ctx.today - 9 * DAY, ctx.today + 30 * DAY, 0, 0);
    expect(await certStatus(ctx, cert)).to.equal(CertStatus.REVOKED);
  });
});

describe('F12 - Merkle leaves come from parsed audit entries, never from caller-supplied bytes', () => {
  const REPO = path.join(__dirname, '..', '..');

  it('on chain an inner node still passes as a leaf (single-hash leaves, §8); the verifier path refuses anything but an audit_entry', async function merkleLeaves() {
    let merkle;
    try {
      // eslint-disable-next-line global-require, import/no-dynamic-require
      merkle = require(path.join(REPO, 'public', 'assets', 'js', 'chain', 'merkle.js'));
    } catch (e) {
      merkle = null;
    }
    const fixture = path.join(REPO, 'tests', 'fixtures', 'merkle', 'tree-05-audit.json');
    if (!merkle || typeof merkle.leafOf !== 'function' || typeof merkle.verifyRecord !== 'function' || !fs.existsSync(fixture)) {
      this.skip();
    }
    const keccak = (bytes) => ethers.keccak256(bytes);
    const { entries } = JSON.parse(fs.readFileSync(fixture, 'utf8'));
    const leaves = entries.map((e) => merkle.leafOf(e, keccak));
    const tree = merkle.MerkleTree.fromLeaves(leaves, keccak);
    const { audit } = await loadFixture(suiteFixture);
    await audit.anchorBatch(tree.root(), 1, leaves.length, leaves.length);

    // Documented and unchanged on chain: the inner node n01, with its shorter proof, verifies.
    const levels = tree.levels();
    const n01 = levels[1][0];
    expect(await audit.verifyEntry(n01, [levels[1][1], levels[2][1]], tree.root())).to.equal(true);
    // So a verifier never hashes raw bytes: the 64-byte preimage of n01 is not an audit entry.
    const pair = (a, b) => (BigInt(a) < BigInt(b) ? ethers.concat([a, b]) : ethers.concat([b, a]));
    const fakeEntryBytes = pair(leaves[0], leaves[1]);
    expect(ethers.keccak256(fakeEntryBytes)).to.equal(n01);
    expect(() => merkle.leafOf(fakeEntryBytes, keccak)).to.throw();
    expect(() => merkle.leafOf(ethers.hexlify(fakeEntryBytes), keccak)).to.throw();
    expect(() => merkle.leafOf({ t: 'audit_entry', v: 1 }, keccak)).to.throw();
    expect(() => merkle.leafOf({ ...entries[0], t: 'tenancy' }, keccak)).to.throw();
    // The documented verifier path hashes the parsed entry itself.
    expect(merkle.verifyRecord(entries[1], tree.proof(1), tree.root(), keccak)).to.equal(true);
    expect(await audit.verifyEntry(merkle.leafOf(entries[1], keccak), tree.proof(1), tree.root())).to.equal(true);
  });
});

describe('F13 - reason codes must be defined in contracts/REASON-CODES.md', () => {
  it('endTenancy, revokeCertificate and the imports refuse undefined codes such as 7 and 200', async () => {
    const ctx = await world();
    const t = await activeTenancy(ctx, { property: ctx.propA, start: ctx.today - DAY });
    const cert = certificateKey('rc');
    await ctx.certificates.issueCertificate(cert, t.key, commitment('c'), ctx.now, ctx.now + 30 * DAY);
    await expect(ctx.certificates.revokeCertificate(cert, 200))
      .to.be.revertedWithCustomError(ctx.certificates, 'InvalidReasonCode').withArgs(200);
    await expect(ctx.tenancies.connect(ctx.tenantA).endTenancy(t.key, 7))
      .to.be.revertedWithCustomError(ctx.tenancies, 'InvalidReasonCode').withArgs(7);
    await expect(ctx.tenancies.importTenancy(importArgs({ startDate: ctx.today - 9 * DAY, endedAt: ctx.today - DAY, endReason: 7 })))
      .to.be.revertedWithCustomError(ctx.tenancies, 'InvalidReasonCode').withArgs(7);
    await expect(ctx.certificates.importCertificate(certificateKey('rc2'), t.key, commitment('c'), ctx.now - 60, ctx.now + DAY, ctx.now - 30, 200))
      .to.be.revertedWithCustomError(ctx.certificates, 'InvalidReasonCode').withArgs(200);
    // Every defined code is accepted.
    await expect(ctx.certificates.revokeCertificate(cert, 255)).to.emit(ctx.certificates, 'CertificateRevoked').withArgs(cert, 255, ctx.admin.address);
    await expect(ctx.tenancies.connect(ctx.tenantA).endTenancy(t.key, 3)).to.emit(ctx.tenancies, 'TenancyEnded');
  });
});

describe('F14 - a compromised ISSUER key cannot wreck the audit sequence', () => {
  it('a batch jumping 2^32-1 sequence numbers is refused; a rogue batch within the cap is voided once the key is revoked, and the sequence continues', async () => {
    const ctx = await loadFixture(suiteFixture);
    await ctx.registry.grantRole(ctx.spare.address, Role.ISSUER, ethers.ZeroHash, Level.NONE);
    const max = 0xffffffffn;
    await expect(ctx.audit.connect(ctx.spare).anchorBatch(utf8Key('bogus'), 1, max, Number(max)))
      .to.be.revertedWithCustomError(ctx.audit, 'InvalidBatchRange');
    // The most a rogue key can do in one transaction: MAX_BATCH_SIZE entries.
    await ctx.audit.connect(ctx.spare).anchorBatch(utf8Key('bogus'), 1, 10000, 10000);
    await ctx.registry.revokeRole(ctx.spare.address);
    await expect(ctx.audit.voidBatch(utf8Key('bogus'))).to.emit(ctx.audit, 'BatchVoided');
    expect(await ctx.audit.verifyEntry(utf8Key('bogus'), [], utf8Key('bogus'))).to.equal(false);
    // The real batch continues from nextSeq (the batching job numbers new leaves from it).
    expect(await ctx.audit.nextSeq()).to.equal(10001n);
    const realRoot = utf8Key('real batch');
    await ctx.audit.anchorBatch(realRoot, 10001, 10050, 50);
    expect(await ctx.audit.verifyEntry(realRoot, [], realRoot)).to.equal(true);
  });
});

describe('sanity - attacks that the contracts withstood (unchanged by the fixes)', () => {
  it('overlap: A and B proposed on one space, both cannot be confirmed; shared boundary day rejected; adjacent allowed', async () => {
    const ctx = await world();
    const a = await propose(ctx, { property: ctx.propA, tenant: ctx.tenantA, start: ctx.today, end: ctx.today + 10 * DAY });
    const b = await propose(ctx, { property: ctx.propA, tenant: ctx.tenantB, start: ctx.today + 10 * DAY, end: 0 });
    const c = await propose(ctx, { property: ctx.propA, tenant: ctx.tenantB, start: ctx.today + 11 * DAY, end: 0 });
    await confirm(ctx, a);
    await expect(confirm(ctx, b)).to.be.revertedWithCustomError(ctx.tenancies, 'TenancyOverlap');
    await confirm(ctx, c);
  });

  it('overlap: an imported ACTIVE open-ended tenancy blocks a later confirmation; a renewal cannot extend into it', async () => {
    const ctx = await world();
    const K = tenancyKey('fc000000-0000-4000-8000-000000000001');
    await ctx.tenancies.importTenancy(importArgs({ key: K, spaceKey: spaceKey(P_A, null), contentHash: commitment('i'), startDate: ctx.today + 20 * DAY }));
    const p = await propose(ctx, { property: ctx.propA, start: ctx.today + 30 * DAY, end: ctx.today + 40 * DAY });
    await expect(confirm(ctx, p)).to.be.revertedWithCustomError(ctx.tenancies, 'TenancyOverlap');
    const q = await activeTenancy(ctx, { property: ctx.propA, start: ctx.today, end: ctx.today + 5 * DAY });
    await expect(ctx.tenancies.connect(ctx.landlordA).recommit(q.key, commitment('r'), ctx.today + 25 * DAY))
      .to.be.revertedWithCustomError(ctx.tenancies, 'TenancyOverlap');
  });

  it('access control: a landlord cannot confirm, a non-TENANT cannot be named, a non-manager cannot propose, unendorsed is refused', async () => {
    const ctx = await world();
    const p = await propose(ctx, { property: ctx.propA, start: ctx.today });
    await expect(confirm(ctx, p, ctx.landlordA)).to.be.revertedWithCustomError(ctx.tenancies, 'NotTenancyTenant');
    await expect(ctx.tenancies.connect(ctx.landlordA).proposeTenancy(
      tenancyKey('fc000000-0000-4000-8000-000000000002'), ctx.propA.key, spaceKey(P_A, 'z'), ctx.landlordB.address, commitment('t'), ctx.today, 0,
    )).to.be.revertedWithCustomError(ctx.tenancies, 'InvalidTenant');
    await expect(ctx.tenancies.connect(ctx.landlordB).proposeTenancy(
      tenancyKey('fc000000-0000-4000-8000-000000000003'), ctx.propA.key, spaceKey(P_A, 'z'), ctx.tenantA.address, commitment('t'), ctx.today, 0,
    )).to.be.revertedWithCustomError(ctx.tenancies, 'NotPropertyManager');
    const unendorsed = propertyKey('fc000000-0000-4000-8000-000000000004');
    await ctx.properties.connect(ctx.landlordA).anchorProperty(unendorsed, standHash('STAND 3 X'), commitment('u'));
    await expect(ctx.tenancies.connect(ctx.landlordA).proposeTenancy(
      tenancyKey('fc000000-0000-4000-8000-000000000005'), unendorsed, spaceKey('u', null), ctx.tenantA.address, commitment('t'), ctx.today, 0,
    )).to.be.revertedWithCustomError(ctx.tenancies, 'PropertyNotEndorsed');
    // A revoked tenant key cannot confirm.
    const p2 = await propose(ctx, { property: ctx.propA, unitId: 'q', tenant: ctx.tenantB, start: ctx.today });
    await ctx.registry.revokeRole(ctx.tenantB.address);
    await expect(confirm(ctx, p2)).to.be.revertedWithCustomError(ctx.tenancies, 'MissingRole');
  });

  it('certificates: expiry at the exact second, expired-with-its-term reads EXPIRED, an ended tenancy cannot be issued on', async () => {
    const ctx = await world();
    const t = await activeTenancy(ctx, { property: ctx.propA, start: ctx.today - DAY, end: ctx.today + 10 * DAY });
    const exp = ctx.today + 11 * DAY; // == termEnd
    const cert = certificateKey('edge');
    await ctx.certificates.issueCertificate(cert, t.key, commitment('c'), ctx.now, exp);
    await time.setNextBlockTimestamp(exp - 1);
    await ethers.provider.send('evm_mine', []);
    expect(await certStatus(ctx, cert)).to.equal(CertStatus.VALID);
    await time.setNextBlockTimestamp(exp);
    await ethers.provider.send('evm_mine', []);
    expect(await certStatus(ctx, cert)).to.equal(CertStatus.EXPIRED);
    const t2 = await activeTenancy(ctx, { property: ctx.propB, landlord: ctx.landlordB, tenant: ctx.tenantB, start: ctx.today });
    await ctx.tenancies.connect(ctx.tenantB).endTenancy(t2.key, 2);
    const later = await time.latest();
    await expect(ctx.certificates.issueCertificate(certificateKey('late'), t2.key, commitment('c'), later, later + DAY))
      .to.be.revertedWithCustomError(ctx.certificates, 'TenancyNotActive');
  });

  it('ZRP: no scope escalation by decide/extend, extension capped at now+30d, other institution refused', async () => {
    const ctx = await world();
    const K = zrpRequestKey('fc000000-0000-4000-8000-000000000006');
    await ctx.zrp.connect(ctx.officer).requestAccess(K, commitment('d'), Scope.CURRENT_RESIDENCE, ctx.now + 5 * DAY);
    await expect(decide(ctx, K, true, Scope.ALL)).to.be.revertedWithCustomError(ctx.zrp, 'InvalidScope');
    await expect(decide(ctx, K, true, 0x0a)).to.be.revertedWithCustomError(ctx.zrp, 'InvalidScope');
    await decide(ctx, K, true, Scope.CURRENT_RESIDENCE);
    expect(await ctx.zrp.isAccessActive(K, Scope.TENANCY_HISTORY)).to.equal(false);
    const t = await time.latest();
    await expect(ctx.zrp.connect(ctx.supervisor).extend(K, t + 30 * DAY + 10)).to.be.revertedWithCustomError(ctx.zrp, 'InvalidExpiry');
    await ctx.registry.grantRole(ctx.spare.address, Role.ZRP_SUPERVISOR, INST.zrpBulawayo, Level.INVESTIGATIVE);
    await expect(ctx.zrp.connect(ctx.spare).revoke(K)).to.be.revertedWithCustomError(ctx.zrp, 'WrongInstitution');
    expect(Number(await ctx.zrp.statusOf(K))).to.equal(AccessStatus.APPROVED);
  });

  it('audit: non-contiguous and unanchored roots refused', async () => {
    const ctx = await loadFixture(suiteFixture);
    const r = utf8Key('root-1');
    await expect(ctx.audit.anchorBatch(r, 2, 2, 1)).to.be.revertedWithCustomError(ctx.audit, 'NonContiguousBatch');
    expect(await ctx.audit.verifyEntry(r, [], r)).to.equal(false);
  });
});
