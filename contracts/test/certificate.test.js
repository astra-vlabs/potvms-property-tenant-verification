const { expect } = require('chai');
const { ethers } = require('hardhat');
const { loadFixture, time } = require('@nomicfoundation/hardhat-network-helpers');
const {
  CertStatus, DAY, Role, RevokeReason, TenancyEndReason,
  activeTenancy, certificateKey, commitment, endorsedProperty, increaseTime, propose, propertyKey, spaceKey,
  startAtNoon, suiteFixture, tenancyKey, txTime,
} = require('./helpers');

const PROP = 'd1000000-0000-4000-8000-000000000001';
const TOKEN = 'XmNjI7dua-75qKw2v81vgz-HKc087ThBl8s72ovjky0';
const TOKEN2 = 'JHAlNpaR4nIdBceRinQszcMzOMzTv0CHItAYoASk__I';

describe('CertificateRegistry', () => {
  /** A current tenancy from 30 days ago; `end` is its inclusive last day (0 = open-ended). */
  async function withTenancy({ end = 0 } = {}) {
    const ctx = await loadFixture(suiteFixture);
    const today = await startAtNoon();
    const property = await endorsedProperty(ctx, { id: PROP, stand: 'STAND 20 EASTLEA' });
    const tenancy = await activeTenancy(ctx, { property, start: today - 30 * DAY, end: end === 0 ? 0 : today + end * DAY });
    const now = await time.latest();
    return { ...ctx, today, property, tenancy, now };
  }

  async function issue(ctx, { token = TOKEN, issuedAt, expiresAt, signer } = {}) {
    const key = certificateKey(token);
    const iAt = issuedAt === undefined ? ctx.now : issuedAt;
    const eAt = expiresAt === undefined ? ctx.now + 90 * DAY : expiresAt;
    const tx = await ctx.certificates.connect(signer || ctx.admin).issueCertificate(key, ctx.tenancy.key, commitment(`cert:${token}`), iAt, eAt);
    return { key, issuedAt: iAt, expiresAt: eAt, tx, blockNumber: (await tx.wait()).blockNumber };
  }

  async function statusOf(ctx, key) {
    const [status] = await ctx.certificates.verify(key);
    return Number(status);
  }

  describe('deployment', () => {
    it('is wired to the registry and the tenancy contract', async () => {
      const { certificates, registry, tenancies } = await loadFixture(suiteFixture);
      expect(await certificates.registry()).to.equal(await registry.getAddress());
      expect(await certificates.tenancies()).to.equal(await tenancies.getAddress());
    });

    it('refuses a zero or mismatched tenancy contract', async () => {
      const { registry, tenancies, properties } = await loadFixture(suiteFixture);
      const factory = await ethers.getContractFactory('CertificateRegistry');
      await expect(factory.deploy(await registry.getAddress(), ethers.ZeroAddress))
        .to.be.revertedWithCustomError(factory, 'ZeroAddress');
      const otherRegistry = await (await ethers.getContractFactory('POTVMSRegistry')).deploy();
      const otherTenancies = await (await ethers.getContractFactory('TenancyAttestation')).deploy(
        await otherRegistry.getAddress(),
        await (await (await ethers.getContractFactory('PropertyAnchor')).deploy(await otherRegistry.getAddress())).getAddress(),
      );
      await expect(factory.deploy(await registry.getAddress(), await otherTenancies.getAddress()))
        .to.be.revertedWithCustomError(factory, 'RegistryMismatch')
        .withArgs(await otherTenancies.getAddress());
      expect(await tenancies.properties()).to.equal(await properties.getAddress());
    });
  });

  describe('issueCertificate', () => {
    it('lets the PLATFORM_ADMIN issue on an ACTIVE tenancy, with exact event args', async () => {
      const ctx = await withTenancy();
      const key = certificateKey(TOKEN);
      const expiresAt = ctx.now + 90 * DAY;
      const tx = ctx.certificates.issueCertificate(key, ctx.tenancy.key, commitment('c1'), ctx.now, expiresAt);
      await expect(tx)
        .to.emit(ctx.certificates, 'CertificateIssued')
        .withArgs(key, ctx.tenancy.key, commitment('c1'), ctx.now, expiresAt);
      const { blockNumber } = await (await tx).wait();
      const [status, issuedAt, exp, block] = await ctx.certificates.verify(key);
      expect(status).to.equal(CertStatus.VALID);
      expect(issuedAt).to.equal(ctx.now);
      expect(exp).to.equal(expiresAt);
      expect(block).to.equal(blockNumber);
      expect(await ctx.certificates.statusOf(key)).to.equal(CertStatus.VALID);
      const [contentHash, tenancyKey] = await ctx.certificates.recordOf(key);
      expect(contentHash).to.equal(commitment('c1'));
      expect(tenancyKey).to.equal(ctx.tenancy.key);
      const c = await ctx.certificates.certificateOf(key);
      expect(c.imported).to.equal(false);
      expect(c.revokedAt).to.equal(0);
    });

    it('lets a dedicated ISSUER address issue', async () => {
      const ctx = await withTenancy();
      await ctx.registry.grantRole(ctx.spare.address, Role.ISSUER, ethers.ZeroHash, 0);
      const c = await issue(ctx, { signer: ctx.spare });
      expect(await statusOf(ctx, c.key)).to.equal(CertStatus.VALID);
    });

    it('reverts for every non-issuer (non-issuer issue)', async () => {
      const ctx = await withTenancy();
      for (const caller of [ctx.landlordA, ctx.tenantA, ctx.council, ctx.verifier, ctx.officer, ctx.auditor, ctx.outsider]) {
        await expect(
          ctx.certificates.connect(caller).issueCertificate(certificateKey(TOKEN), ctx.tenancy.key, commitment('c'), ctx.now, ctx.now + DAY),
        )
          .to.be.revertedWithCustomError(ctx.certificates, 'NotIssuer')
          .withArgs(caller.address);
      }
    });

    it('rejects a reused key and zero values', async () => {
      const ctx = await withTenancy();
      const c = await issue(ctx);
      await expect(ctx.certificates.issueCertificate(c.key, ctx.tenancy.key, commitment('c'), ctx.now, ctx.now + DAY))
        .to.be.revertedWithCustomError(ctx.certificates, 'CertificateExists')
        .withArgs(c.key);
      await expect(ctx.certificates.issueCertificate(ethers.ZeroHash, ctx.tenancy.key, commitment('c'), ctx.now, ctx.now + DAY))
        .to.be.revertedWithCustomError(ctx.certificates, 'ZeroValue');
      await expect(ctx.certificates.issueCertificate(certificateKey(TOKEN2), ctx.tenancy.key, ethers.ZeroHash, ctx.now, ctx.now + DAY))
        .to.be.revertedWithCustomError(ctx.certificates, 'ZeroValue');
    });

    it('reverts unless the tenancy is current: proposed, upcoming, ended or unknown', async () => {
      const ctx = await withTenancy();
      const proposed = await propose(ctx, { property: ctx.property, unitId: 'unit-p', start: ctx.today });
      const upcoming = await activeTenancy(ctx, { property: ctx.property, unitId: 'unit-u', start: ctx.today + 10 * DAY });
      const unknown = tenancyKey('f0000000-0000-4000-8000-000000000000');
      for (const tk of [proposed.key, upcoming.key, unknown]) {
        await expect(ctx.certificates.issueCertificate(certificateKey(TOKEN), tk, commitment('c'), ctx.now, ctx.now + DAY))
          .to.be.revertedWithCustomError(ctx.certificates, 'TenancyNotActive')
          .withArgs(tk);
      }
      await ctx.tenancies.connect(ctx.tenantA).endTenancy(ctx.tenancy.key, TenancyEndReason.TERMINATED_EARLY);
      await expect(ctx.certificates.issueCertificate(certificateKey(TOKEN), ctx.tenancy.key, commitment('c'), ctx.now, ctx.now + DAY))
        .to.be.revertedWithCustomError(ctx.certificates, 'TenancyNotActive')
        .withArgs(ctx.tenancy.key);
    });

    it('validates the window: set issue time, not in the future nor before the tenancy, expiry after issue and in the future', async () => {
      const ctx = await withTenancy();
      const key = certificateKey(TOKEN);
      const call = (i, e) => ctx.certificates.issueCertificate(key, ctx.tenancy.key, commitment('c'), i, e);
      await expect(call(0, ctx.now + DAY)).to.be.revertedWithCustomError(ctx.certificates, 'InvalidValidity').withArgs(0, ctx.now + DAY);
      // Issued in the future: it would read VALID before it exists.
      const future = ctx.now + 60 * DAY;
      await expect(call(future, ctx.now + 90 * DAY))
        .to.be.revertedWithCustomError(ctx.certificates, 'InvalidValidity')
        .withArgs(future, ctx.now + 90 * DAY);
      // Issued before the tenancy's first day (it started 30 days ago).
      const early = ctx.today - 31 * DAY;
      await expect(call(early, ctx.now + DAY))
        .to.be.revertedWithCustomError(ctx.certificates, 'IssuedBeforeTenancy')
        .withArgs(early, ctx.today - 30 * DAY);
      await expect(call(ctx.now + 2 * DAY, ctx.now + DAY))
        .to.be.revertedWithCustomError(ctx.certificates, 'InvalidValidity')
        .withArgs(ctx.now + 2 * DAY, ctx.now + DAY);
      await expect(call(ctx.now - 10 * DAY, ctx.now - DAY))
        .to.be.revertedWithCustomError(ctx.certificates, 'InvalidValidity')
        .withArgs(ctx.now - 10 * DAY, ctx.now - DAY);
      // The first second of the tenancy's first day is fine.
      await expect(call(ctx.today - 30 * DAY, ctx.now + DAY)).to.emit(ctx.certificates, 'CertificateIssued');
    });

    it('never lets a certificate outlive its tenancy (§5.6): at most the end of the last day', async () => {
      const ctx = await withTenancy({ end: 30 });
      const termEnd = ctx.today + 31 * DAY; // last day 23:59:59 + 1 second
      await expect(ctx.certificates.issueCertificate(certificateKey(TOKEN), ctx.tenancy.key, commitment('c'), ctx.now, termEnd + 1))
        .to.be.revertedWithCustomError(ctx.certificates, 'CertificateOutlivesTenancy')
        .withArgs(termEnd + 1, termEnd);
      await expect(ctx.certificates.issueCertificate(certificateKey(TOKEN), ctx.tenancy.key, commitment('c'), ctx.now, termEnd - 1))
        .to.emit(ctx.certificates, 'CertificateIssued');
    });
  });

  describe('derived status (TC34)', () => {
    it('TC34: a certificate becomes EXPIRED by time alone (evm_increaseTime), with no transaction', async () => {
      const ctx = await withTenancy();
      const c = await issue(ctx, { expiresAt: ctx.now + 90 * DAY });
      expect(await statusOf(ctx, c.key)).to.equal(CertStatus.VALID);
      await increaseTime(90 * DAY - 60);
      expect(await statusOf(ctx, c.key)).to.equal(CertStatus.VALID);
      await increaseTime(120);
      const [status, issuedAt, expiresAt, blockNumber] = await ctx.certificates.verify(c.key);
      expect(status).to.equal(CertStatus.EXPIRED);
      expect(issuedAt).to.equal(c.issuedAt);
      expect(expiresAt).to.equal(c.expiresAt);
      expect(blockNumber).to.equal(c.blockNumber);
    });

    it('is EXPIRED from the expiry instant exactly', async () => {
      const ctx = await withTenancy();
      const c = await issue(ctx, { expiresAt: ctx.now + DAY });
      await time.increaseTo(c.expiresAt - 1);
      expect(await statusOf(ctx, c.key)).to.equal(CertStatus.VALID);
      await time.increaseTo(c.expiresAt);
      expect(await statusOf(ctx, c.key)).to.equal(CertStatus.EXPIRED);
    });

    it('TC34: an explicitly revoked certificate reads REVOKED, and never becomes valid again', async () => {
      const ctx = await withTenancy();
      const c = await issue(ctx);
      await expect(ctx.certificates.revokeCertificate(c.key, RevokeReason.ADMIN_REVOKED))
        .to.emit(ctx.certificates, 'CertificateRevoked')
        .withArgs(c.key, RevokeReason.ADMIN_REVOKED, ctx.admin.address);
      expect(await statusOf(ctx, c.key)).to.equal(CertStatus.REVOKED);
      const rec = await ctx.certificates.certificateOf(c.key);
      expect(rec.revokeReason).to.equal(RevokeReason.ADMIN_REVOKED);
      await increaseTime(200 * DAY);
      expect(await statusOf(ctx, c.key)).to.equal(CertStatus.REVOKED);
    });

    it('TC34: ending the tenancy revokes its valid certificate with no certificate transaction', async () => {
      const ctx = await withTenancy();
      const c = await issue(ctx, { expiresAt: ctx.now + 90 * DAY });
      await ctx.tenancies.connect(ctx.landlordA).endTenancy(ctx.tenancy.key, TenancyEndReason.TERMINATED_EARLY);
      expect(await statusOf(ctx, c.key)).to.equal(CertStatus.REVOKED);
      await increaseTime(100 * DAY);
      expect(await statusOf(ctx, c.key)).to.equal(CertStatus.REVOKED);
    });

    it('TC34: a certificate that expired before the tenancy ended reads EXPIRED, not REVOKED', async () => {
      const ctx = await withTenancy();
      const expiredFirst = await issue(ctx, { token: TOKEN, expiresAt: ctx.now + 10 * DAY });
      const stillValid = await issue(ctx, { token: TOKEN2, expiresAt: ctx.now + 60 * DAY });
      await increaseTime(20 * DAY);
      await ctx.tenancies.connect(ctx.tenantA).endTenancy(ctx.tenancy.key, TenancyEndReason.TERMINATED_EARLY);
      expect(await statusOf(ctx, expiredFirst.key)).to.equal(CertStatus.EXPIRED);
      expect(await statusOf(ctx, stillValid.key)).to.equal(CertStatus.REVOKED);
    });

    it('a certificate ending exactly on its tenancy\'s last day expires (not revoked) when the term lapses', async () => {
      const ctx = await withTenancy({ end: 30 });
      const c = await issue(ctx, { expiresAt: ctx.today + 31 * DAY - 1 });
      await time.increaseTo(ctx.today + 31 * DAY);
      expect(await ctx.tenancies.isActive(ctx.tenancy.key)).to.equal(false);
      expect(await statusOf(ctx, c.key)).to.equal(CertStatus.EXPIRED);
    });

    it('a renewal extends the term: earlier certificates keep their own expiry, later ones may run longer', async () => {
      const ctx = await withTenancy({ end: 30 });
      const c = await issue(ctx, { expiresAt: ctx.today + 31 * DAY });
      await ctx.tenancies.connect(ctx.landlordA).recommit(ctx.tenancy.key, commitment('renewed'), ctx.today + 90 * DAY);
      const longer = await issue(ctx, { token: TOKEN2, expiresAt: ctx.today + 91 * DAY });
      await time.increaseTo(ctx.today + 31 * DAY);
      expect(await statusOf(ctx, c.key)).to.equal(CertStatus.EXPIRED);
      expect(await statusOf(ctx, longer.key)).to.equal(CertStatus.VALID);
    });

    it('returns UNKNOWN and zeros for a key that was never issued', async () => {
      const ctx = await withTenancy();
      const [status, issuedAt, expiresAt, blockNumber] = await ctx.certificates.verify(certificateKey('never-issued'));
      expect(status).to.equal(CertStatus.UNKNOWN);
      expect(issuedAt).to.equal(0);
      expect(expiresAt).to.equal(0);
      expect(blockNumber).to.equal(0);
      const [contentHash, tk] = await ctx.certificates.recordOf(certificateKey('never-issued'));
      expect(contentHash).to.equal(ethers.ZeroHash);
      expect(tk).to.equal(ethers.ZeroHash);
    });
  });

  describe('revokeCertificate', () => {
    it('reverts for a non-issuer, a zero reason, and any certificate that is not VALID', async () => {
      const ctx = await withTenancy();
      const c = await issue(ctx, { token: TOKEN, expiresAt: ctx.now + 5 * DAY });
      await expect(ctx.certificates.connect(ctx.landlordA).revokeCertificate(c.key, RevokeReason.OTHER))
        .to.be.revertedWithCustomError(ctx.certificates, 'NotIssuer')
        .withArgs(ctx.landlordA.address);
      for (const code of [0, 4, 200, 254]) {
        await expect(ctx.certificates.revokeCertificate(c.key, code))
          .to.be.revertedWithCustomError(ctx.certificates, 'InvalidReasonCode')
          .withArgs(code);
      }
      const unknown = certificateKey('unknown');
      await expect(ctx.certificates.revokeCertificate(unknown, RevokeReason.OTHER))
        .to.be.revertedWithCustomError(ctx.certificates, 'CertificateNotValid')
        .withArgs(unknown, CertStatus.UNKNOWN);

      const r = await issue(ctx, { token: TOKEN2 });
      await ctx.certificates.revokeCertificate(r.key, RevokeReason.ADDRESS_CHANGED);
      await expect(ctx.certificates.revokeCertificate(r.key, RevokeReason.OTHER))
        .to.be.revertedWithCustomError(ctx.certificates, 'CertificateNotValid')
        .withArgs(r.key, CertStatus.REVOKED);

      await increaseTime(6 * DAY);
      await expect(ctx.certificates.revokeCertificate(c.key, RevokeReason.OTHER))
        .to.be.revertedWithCustomError(ctx.certificates, 'CertificateNotValid')
        .withArgs(c.key, CertStatus.EXPIRED);
    });

    it('a certificate already revoked by its tenancy\'s end needs (and accepts) no revocation', async () => {
      const ctx = await withTenancy();
      const c = await issue(ctx);
      await ctx.tenancies.connect(ctx.tenantA).endTenancy(ctx.tenancy.key, TenancyEndReason.TERMINATED_EARLY);
      await expect(ctx.certificates.revokeCertificate(c.key, RevokeReason.TENANCY_ENDED))
        .to.be.revertedWithCustomError(ctx.certificates, 'CertificateNotValid')
        .withArgs(c.key, CertStatus.REVOKED);
    });
  });

  describe('importCertificate (§2 C10)', () => {
    it('imports a valid certificate flagged imported, with its own event', async () => {
      const ctx = await withTenancy();
      const key = certificateKey(TOKEN);
      const tx = ctx.certificates.importCertificate(key, ctx.tenancy.key, commitment('imp'), ctx.now - DAY, ctx.now + 30 * DAY, 0, 0);
      await expect(tx)
        .to.emit(ctx.certificates, 'CertificateImported')
        .withArgs(key, ctx.tenancy.key, commitment('imp'), ctx.now - DAY, ctx.now + 30 * DAY, 0, 0);
      await expect(tx).not.to.emit(ctx.certificates, 'CertificateIssued');
      expect((await ctx.certificates.certificateOf(key)).imported).to.equal(true);
      expect(await statusOf(ctx, key)).to.equal(CertStatus.VALID);
    });

    it('imports a revoked certificate and one cut short by an ENDED tenancy', async () => {
      const ctx = await withTenancy();
      const revokedAt = ctx.now - 5 * DAY;
      await ctx.certificates.importCertificate(certificateKey(TOKEN), ctx.tenancy.key, commitment('r'), ctx.now - 20 * DAY, ctx.now + 70 * DAY, revokedAt, RevokeReason.ADMIN_REVOKED);
      expect(await statusOf(ctx, certificateKey(TOKEN))).to.equal(CertStatus.REVOKED);

      const endedTenancy = {
        key: tenancyKey('e0000000-0000-4000-8000-000000000001'),
        propertyKey: ctx.property.key,
        spaceKey: spaceKey(PROP, 'old-unit'),
        tenant: ethers.ZeroAddress,
        contentHash: commitment('ended'),
        startDate: ctx.today - 200 * DAY,
        endDate: ctx.today + 100 * DAY,
        endedAt: ctx.today - 50 * DAY,
        endReason: TenancyEndReason.TERMINATED_EARLY,
      };
      await ctx.tenancies.importTenancy(endedTenancy);
      // Issued before the early end, expiring after it but within the agreed term: accepted, reads REVOKED.
      await ctx.certificates.importCertificate(certificateKey(TOKEN2), endedTenancy.key, commitment('cut'), ctx.today - 80 * DAY, ctx.today + 10 * DAY, 0, 0);
      expect(await statusOf(ctx, certificateKey(TOKEN2))).to.equal(CertStatus.REVOKED);
      // One that had expired before the end reads EXPIRED.
      const third = certificateKey('third-token');
      await ctx.certificates.importCertificate(third, endedTenancy.key, commitment('old'), ctx.today - 190 * DAY, ctx.today - 100 * DAY, 0, 0);
      expect(await statusOf(ctx, third)).to.equal(CertStatus.EXPIRED);
    });

    it('does not bypass invariants', async () => {
      const ctx = await withTenancy({ end: 30 });
      const c = ctx.certificates;
      const key = certificateKey(TOKEN);
      const t = ctx.tenancy.key;
      const i = ctx.now - DAY;
      const e = ctx.now + 10 * DAY;
      await ctx.registry.grantRole(ctx.spare.address, Role.ISSUER, ethers.ZeroHash, 0);
      await expect(c.connect(ctx.spare).importCertificate(key, t, commitment('x'), i, e, 0, 0))
        .to.be.revertedWithCustomError(c, 'NotAdmin')
        .withArgs(ctx.spare.address);
      await expect(c.importCertificate(ethers.ZeroHash, t, commitment('x'), i, e, 0, 0)).to.be.revertedWithCustomError(c, 'ZeroValue');
      await expect(c.importCertificate(key, t, ethers.ZeroHash, i, e, 0, 0)).to.be.revertedWithCustomError(c, 'ZeroValue');
      const proposed = await propose(ctx, { property: ctx.property, unitId: 'unit-x', start: ctx.today });
      await expect(c.importCertificate(key, proposed.key, commitment('x'), i, e, 0, 0))
        .to.be.revertedWithCustomError(c, 'TenancyNotAttested')
        .withArgs(proposed.key);
      const unknown = tenancyKey('f0000000-0000-4000-8000-000000000009');
      await expect(c.importCertificate(key, unknown, commitment('x'), i, e, 0, 0))
        .to.be.revertedWithCustomError(c, 'TenancyNotAttested')
        .withArgs(unknown);
      await expect(c.importCertificate(key, t, commitment('x'), 0, e, 0, 0)).to.be.revertedWithCustomError(c, 'InvalidValidity');
      await expect(c.importCertificate(key, t, commitment('x'), e, e, 0, 0)).to.be.revertedWithCustomError(c, 'InvalidValidity');
      await expect(c.importCertificate(key, t, commitment('x'), i, i, 0, 0))
        .to.be.revertedWithCustomError(c, 'InvalidValidity')
        .withArgs(i, i);
      await expect(c.importCertificate(key, t, commitment('x'), i, ctx.today + 32 * DAY, 0, 0))
        .to.be.revertedWithCustomError(c, 'CertificateOutlivesTenancy')
        .withArgs(ctx.today + 32 * DAY, ctx.today + 31 * DAY);
      await expect(c.importCertificate(key, t, commitment('x'), i, e, 0, RevokeReason.OTHER))
        .to.be.revertedWithCustomError(c, 'InvalidReasonCode')
        .withArgs(RevokeReason.OTHER);
      for (const code of [0, 7]) {
        await expect(c.importCertificate(key, t, commitment('x'), i, e, i + 1, code))
          .to.be.revertedWithCustomError(c, 'InvalidReasonCode')
          .withArgs(code);
      }
      // Issued in the future, or before the tenancy's first day.
      await expect(c.importCertificate(key, t, commitment('x'), ctx.now + DAY, e, 0, 0))
        .to.be.revertedWithCustomError(c, 'InvalidValidity');
      await expect(c.importCertificate(key, t, commitment('x'), ctx.today - 31 * DAY, e, 0, 0))
        .to.be.revertedWithCustomError(c, 'IssuedBeforeTenancy')
        .withArgs(ctx.today - 31 * DAY, ctx.today - 30 * DAY);
      await expect(c.importCertificate(key, t, commitment('x'), i, e, i - 1, RevokeReason.OTHER))
        .to.be.revertedWithCustomError(c, 'InvalidRevocation')
        .withArgs(i - 1);
      await expect(c.importCertificate(key, t, commitment('x'), i - 10, i, i, RevokeReason.OTHER))
        .to.be.revertedWithCustomError(c, 'InvalidRevocation')
        .withArgs(i);
      await expect(c.importCertificate(key, t, commitment('x'), i, e, ctx.now + DAY, RevokeReason.OTHER))
        .to.be.revertedWithCustomError(c, 'InvalidRevocation')
        .withArgs(ctx.now + DAY);
      await c.importCertificate(key, t, commitment('x'), i, e, 0, 0);
      await expect(c.importCertificate(key, t, commitment('x'), i, e, 0, 0))
        .to.be.revertedWithCustomError(c, 'CertificateExists')
        .withArgs(key);
    });
  });

  describe('sealed imports and provenance', () => {
    it('importCertificate is closed for good once the registry seals imports', async () => {
      const ctx = await withTenancy();
      await ctx.registry.sealImports();
      await expect(ctx.certificates.importCertificate(certificateKey(TOKEN), ctx.tenancy.key, commitment('x'), ctx.now - DAY, ctx.now + DAY, 0, 0))
        .to.be.revertedWithCustomError(ctx.certificates, 'ImportsSealed');
      // Issuing on a two-party tenancy is unaffected.
      const c = await issue(ctx);
      expect(await statusOf(ctx, c.key)).to.equal(CertStatus.VALID);
    });

    it('provenanceOf: TWO_PARTY only for an issued certificate on a tenancy its tenant confirmed; IMPORTED otherwise', async () => {
      const ctx = await withTenancy();
      const Provenance = { UNKNOWN: 0, TWO_PARTY: 1, IMPORTED: 2 };
      expect(await ctx.certificates.provenanceOf(certificateKey('never'))).to.equal(Provenance.UNKNOWN);
      const issued = await issue(ctx);
      expect(await ctx.certificates.provenanceOf(issued.key)).to.equal(Provenance.TWO_PARTY);
      const imported = certificateKey('imported-token');
      await ctx.certificates.importCertificate(imported, ctx.tenancy.key, commitment('i'), ctx.now - DAY, ctx.now + DAY, 0, 0);
      expect(await ctx.certificates.provenanceOf(imported)).to.equal(Provenance.IMPORTED);
      // An issued certificate resting on an imported tenancy is IMPORTED too.
      const importedTenancy = {
        key: tenancyKey('e0000000-0000-4000-8000-000000000002'),
        propertyKey: ctx.property.key,
        spaceKey: spaceKey(PROP, 'imported-unit'),
        tenant: ethers.ZeroAddress,
        contentHash: commitment('imported tenancy'),
        startDate: ctx.today - 100 * DAY,
        endDate: 0,
        endedAt: 0,
        endReason: 0,
      };
      await ctx.tenancies.importTenancy(importedTenancy);
      const onImport = certificateKey('on-import');
      await ctx.certificates.issueCertificate(onImport, importedTenancy.key, commitment('c'), ctx.now, ctx.now + DAY);
      expect(await statusOf(ctx, onImport)).to.equal(CertStatus.VALID);
      expect(await ctx.certificates.provenanceOf(onImport)).to.equal(Provenance.IMPORTED);
    });
  });

  describe('public verification (TC31)', () => {
    it('TC31: anyone verifies by eth_call with only the QR token: no POTVMS session, no wallet, no gas', async () => {
      const ctx = await withTenancy();
      const c = await issue(ctx);
      // The bank officer holds only the token printed in the QR code and computes the key themselves (C2).
      const key = ethers.keccak256(ethers.toUtf8Bytes(`potvms:certificate:${TOKEN}`));
      expect(key).to.equal(c.key);
      // A raw eth_call with no `from`: no signer, no account, no transaction.
      const iface = ctx.certificates.interface;
      const data = iface.encodeFunctionData('verify', [key]);
      const raw = await ethers.provider.call({ to: await ctx.certificates.getAddress(), data });
      const [status, issuedAt, expiresAt, blockNumber] = iface.decodeFunctionResult('verify', raw);
      expect(status).to.equal(CertStatus.VALID);
      expect(issuedAt).to.equal(c.issuedAt);
      expect(expiresAt).to.equal(c.expiresAt);
      expect(blockNumber).to.equal(c.blockNumber);
      // verify is a view: it cannot change state or cost the caller gas.
      expect(iface.getFunction('verify').stateMutability).to.equal('view');
    });

    it('never reveals anything about a certificate beyond status, dates and block', async () => {
      const { certificates } = await loadFixture(suiteFixture);
      const outputs = certificates.interface.getFunction('verify').outputs.map((o) => o.type);
      expect(outputs).to.deep.equal(['uint8', 'uint64', 'uint64', 'uint256']);
    });
  });

  it('uses the property key helper consistently', async () => {
    expect(propertyKey(PROP)).to.equal(ethers.keccak256(ethers.toUtf8Bytes(`potvms:property:${PROP}`)));
    expect(txTime).to.be.a('function');
  });
});
