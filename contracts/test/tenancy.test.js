const { expect } = require('chai');
const hre = require('hardhat');
const { loadFixture, time } = require('@nomicfoundation/hardhat-network-helpers');
const {
  DAY, MAX_UINT64, Role, TenancyEndReason, TenancyStatus,
  activeTenancy, commitment, confirm, endorsedProperty, propertyKey, propose, spaceKey, standHash, startAtNoon,
  suiteFixture, tenancyKey, txTime,
} = require('./helpers');

const { ethers } = hre;

/** Coverage instrumentation adds gas and disables the optimizer, so gas figures are only asserted outside it. */
const UNDER_COVERAGE = Boolean(hre.__SOLIDITY_COVERAGE_RUNNING);

const PROP = 'c1000000-0000-4000-8000-000000000001';
const PROP2 = 'c1000000-0000-4000-8000-000000000002';
const UNIT_A = 'u1000000-0000-4000-8000-00000000000a';
const UNIT_B = 'u1000000-0000-4000-8000-00000000000b';

describe('TenancyAttestation', () => {
  async function withProperty() {
    const ctx = await loadFixture(suiteFixture);
    const today = await startAtNoon();
    const property = await endorsedProperty(ctx, { id: PROP, stand: 'STAND 10 ARCADIA' });
    return { ...ctx, today, property };
  }

  function importArgs(overrides) {
    return {
      key: tenancyKey('i0000000-0000-4000-8000-000000000001'),
      propertyKey: propertyKey(PROP),
      spaceKey: spaceKey(PROP),
      tenant: ethers.ZeroAddress,
      contentHash: commitment('imported'),
      startDate: 0,
      endDate: 0,
      endedAt: 0,
      endReason: 0,
      ...overrides,
    };
  }

  describe('deployment', () => {
    it('is wired to the registry and the property contract', async () => {
      const { tenancies, registry, properties } = await loadFixture(suiteFixture);
      expect(await tenancies.registry()).to.equal(await registry.getAddress());
      expect(await tenancies.properties()).to.equal(await properties.getAddress());
      expect(await tenancies.DAY()).to.equal(DAY);
      expect(await tenancies.MAX_OCCUPANCY_PER_SPACE()).to.equal(16);
      expect(await tenancies.MAX_DATE()).to.equal(MAX_UINT64 - BigInt(DAY));
    });

    it('refuses a zero or mismatched dependency', async () => {
      const { registry, properties } = await loadFixture(suiteFixture);
      const factory = await ethers.getContractFactory('TenancyAttestation');
      await expect(factory.deploy(ethers.ZeroAddress, await properties.getAddress()))
        .to.be.revertedWithCustomError(factory, 'ZeroAddress');
      await expect(factory.deploy(await registry.getAddress(), ethers.ZeroAddress))
        .to.be.revertedWithCustomError(factory, 'ZeroAddress');
      const otherRegistry = await (await ethers.getContractFactory('POTVMSRegistry')).deploy();
      await expect(factory.deploy(await otherRegistry.getAddress(), await properties.getAddress()))
        .to.be.revertedWithCustomError(factory, 'RegistryMismatch')
        .withArgs(await properties.getAddress());
    });
  });

  describe('proposeTenancy', () => {
    it('lets the manager of an endorsed property propose, with exact event args', async () => {
      const { tenancies, landlordA, tenantA, today, property } = await withProperty();
      const key = tenancyKey('t0000000-0000-4000-8000-000000000001');
      const space = spaceKey(PROP);
      const start = today;
      const end = today + 364 * DAY;
      const tx = tenancies.connect(landlordA).proposeTenancy(key, property.key, space, tenantA.address, commitment('t1'), start, end);
      await expect(tx)
        .to.emit(tenancies, 'TenancyProposed')
        .withArgs(key, property.key, space, landlordA.address, tenantA.address, commitment('t1'), start, end);
      const t = await tenancies.tenancyOf(key);
      expect(t.status).to.equal(TenancyStatus.PROPOSED);
      expect(t.landlord).to.equal(landlordA.address);
      expect(t.tenant).to.equal(tenantA.address);
      expect(t.proposedAt).to.equal(await txTime(await tx));
      expect(t.confirmedAt).to.equal(0);
      expect(t.imported).to.equal(false);
      expect(await tenancies.statusOf(key)).to.equal(TenancyStatus.PROPOSED);
      expect(await tenancies.isActive(key)).to.equal(false);
    });

    it('a landlord acting alone creates no residence record (the proposal occupies nothing)', async () => {
      const ctx = await withProperty();
      const t = await propose(ctx, { property: ctx.property, start: ctx.today });
      expect(await ctx.tenancies.isActive(t.key)).to.equal(false);
      expect(await ctx.tenancies.occupancyOf(t.propertyKey, t.space)).to.deep.equal([]);
    });

    it('reverts for every caller that is not the property manager (non-manager propose)', async () => {
      const { tenancies, landlordB, tenantA, admin, council, outsider, today, property } = await withProperty();
      const key = tenancyKey('t0000000-0000-4000-8000-000000000002');
      for (const caller of [landlordB, tenantA, admin, council, outsider]) {
        await expect(
          tenancies.connect(caller).proposeTenancy(key, property.key, spaceKey(PROP), tenantA.address, commitment('t'), today, 0),
        )
          .to.be.revertedWithCustomError(tenancies, 'NotPropertyManager')
          .withArgs(property.key, caller.address);
      }
    });

    it('reverts for an unknown property and for an unendorsed property', async () => {
      const ctx = await withProperty();
      const { tenancies, properties, landlordA, tenantA, today } = ctx;
      const key = tenancyKey('t0000000-0000-4000-8000-000000000003');
      await expect(
        tenancies.connect(landlordA).proposeTenancy(key, propertyKey(PROP2), spaceKey(PROP2), tenantA.address, commitment('t'), today, 0),
      )
        .to.be.revertedWithCustomError(tenancies, 'NotPropertyManager')
        .withArgs(propertyKey(PROP2), landlordA.address);
      await properties.connect(landlordA).anchorProperty(propertyKey(PROP2), standHash('STAND 11 ARCADIA'), commitment('p2'));
      await expect(
        tenancies.connect(landlordA).proposeTenancy(key, propertyKey(PROP2), spaceKey(PROP2), tenantA.address, commitment('t'), today, 0),
      )
        .to.be.revertedWithCustomError(tenancies, 'PropertyNotEndorsed')
        .withArgs(propertyKey(PROP2));
    });

    it('requires the named tenant to hold the TENANT role', async () => {
      const { tenancies, landlordA, landlordB, verifier, outsider, today, property } = await withProperty();
      const key = tenancyKey('t0000000-0000-4000-8000-000000000004');
      for (const who of [landlordB.address, verifier.address, outsider.address, ethers.ZeroAddress]) {
        await expect(tenancies.connect(landlordA).proposeTenancy(key, property.key, spaceKey(PROP), who, commitment('t'), today, 0))
          .to.be.revertedWithCustomError(tenancies, 'InvalidTenant')
          .withArgs(who);
      }
    });

    it('validates dates: start required, end never before start, end within 64 bits (one-day tenancies allowed)', async () => {
      const { tenancies, landlordA, tenantA, today, property } = await withProperty();
      const key = tenancyKey('t0000000-0000-4000-8000-000000000005');
      const call = (s, e) => tenancies.connect(landlordA).proposeTenancy(key, property.key, spaceKey(PROP), tenantA.address, commitment('t'), s, e);
      await expect(call(0, 0)).to.be.revertedWithCustomError(tenancies, 'InvalidDateRange').withArgs(0, 0);
      await expect(call(today, today - DAY)).to.be.revertedWithCustomError(tenancies, 'InvalidDateRange').withArgs(today, today - DAY);
      const tooLate = MAX_UINT64 - BigInt(DAY) + 1n;
      await expect(call(today, tooLate)).to.be.revertedWithCustomError(tenancies, 'InvalidDateRange').withArgs(today, tooLate);
      await expect(call(today, today)).to.emit(tenancies, 'TenancyProposed');
    });

    it('rejects a reused key and zero values', async () => {
      const ctx = await withProperty();
      const { tenancies, landlordA, tenantA, today, property } = ctx;
      const t = await propose(ctx, { property, start: today });
      await expect(tenancies.connect(landlordA).proposeTenancy(t.key, property.key, t.space, tenantA.address, commitment('x'), today, 0))
        .to.be.revertedWithCustomError(tenancies, 'TenancyExists')
        .withArgs(t.key);
      const z = ethers.ZeroHash;
      const k = tenancyKey('t0000000-0000-4000-8000-000000000006');
      await expect(tenancies.connect(landlordA).proposeTenancy(z, property.key, t.space, tenantA.address, commitment('x'), today, 0))
        .to.be.revertedWithCustomError(tenancies, 'ZeroValue');
      await expect(tenancies.connect(landlordA).proposeTenancy(k, property.key, z, tenantA.address, commitment('x'), today, 0))
        .to.be.revertedWithCustomError(tenancies, 'ZeroValue');
      await expect(tenancies.connect(landlordA).proposeTenancy(k, property.key, t.space, tenantA.address, z, today, 0))
        .to.be.revertedWithCustomError(tenancies, 'ZeroValue');
    });
  });

  describe('confirmTenancy: the second signature (TC29)', () => {
    it('TC29: a tenancy stays inactive until the tenant\'s own address confirms it on chain', async () => {
      const ctx = await withProperty();
      const { tenancies, landlordA, tenantA, tenantB, admin, council } = ctx;
      const t = await propose(ctx, { property: ctx.property, tenant: tenantA, start: ctx.today, end: ctx.today + 180 * DAY });

      for (const impostor of [landlordA, tenantB, admin, council]) {
        await expect(tenancies.connect(impostor).confirmTenancy(t.key, t.digest))
          .to.be.revertedWithCustomError(tenancies, 'NotTenancyTenant')
          .withArgs(t.key, impostor.address);
      }
      expect(await tenancies.isActive(t.key)).to.equal(false);
      expect(await tenancies.statusOf(t.key)).to.equal(TenancyStatus.PROPOSED);

      const tx = tenancies.connect(tenantA).confirmTenancy(t.key, t.digest);
      await expect(tx).to.emit(tenancies, 'TenancyConfirmed').withArgs(t.key, tenantA.address, t.contentHash);
      expect(await tenancies.isActive(t.key)).to.equal(true);
      expect(await tenancies.statusOf(t.key)).to.equal(TenancyStatus.ACTIVE);
      expect((await tenancies.tenancyOf(t.key)).confirmedAt).to.equal(await txTime(await tx));
      expect(await tenancies.occupancyOf(t.propertyKey, t.space)).to.deep.equal([t.key]);
    });

    it('a tenant whose TENANT role was revoked cannot confirm', async () => {
      const ctx = await withProperty();
      const t = await propose(ctx, { property: ctx.property, start: ctx.today });
      await ctx.registry.revokeRole(ctx.tenantA.address);
      await expect(ctx.tenancies.connect(ctx.tenantA).confirmTenancy(t.key, t.digest))
        .to.be.revertedWithCustomError(ctx.tenancies, 'MissingRole')
        .withArgs(ctx.tenantA.address, Role.TENANT);
    });

    it('only a proposal can be confirmed', async () => {
      const ctx = await withProperty();
      const t = await activeTenancy(ctx, { property: ctx.property, start: ctx.today });
      await expect(ctx.tenancies.connect(ctx.tenantA).confirmTenancy(t.key, t.digest))
        .to.be.revertedWithCustomError(ctx.tenancies, 'TenancyNotProposed')
        .withArgs(t.key);
      const unknown = tenancyKey('t9999999-0000-4000-8000-000000000000');
      await expect(ctx.tenancies.connect(ctx.tenantA).confirmTenancy(unknown, ethers.ZeroHash))
        .to.be.revertedWithCustomError(ctx.tenancies, 'TenancyNotProposed')
        .withArgs(unknown);
    });

    it('a proposal whose fixed term has already lapsed cannot be confirmed', async () => {
      const ctx = await withProperty();
      const t = await propose(ctx, { property: ctx.property, start: ctx.today - 10 * DAY, end: ctx.today - DAY });
      await expect(ctx.tenancies.connect(ctx.tenantA).confirmTenancy(t.key, t.digest))
        .to.be.revertedWithCustomError(ctx.tenancies, 'TenancyLapsed')
        .withArgs(t.key);
    });

    it('a confirmed tenancy with a future start is upcoming, not current', async () => {
      const ctx = await withProperty();
      const t = await activeTenancy(ctx, { property: ctx.property, start: ctx.today + 5 * DAY });
      expect(await ctx.tenancies.statusOf(t.key)).to.equal(TenancyStatus.ACTIVE);
      expect(await ctx.tenancies.isActive(t.key)).to.equal(false);
      await time.increaseTo(ctx.today + 5 * DAY);
      expect(await ctx.tenancies.isActive(t.key)).to.equal(true);
    });

    it('the end date is inclusive: active all through its last day, lapsed from the next midnight', async () => {
      const ctx = await withProperty();
      const end = ctx.today + 2 * DAY;
      const t = await activeTenancy(ctx, { property: ctx.property, start: ctx.today, end });
      await time.increaseTo(end + DAY - 1);
      expect(await ctx.tenancies.isActive(t.key)).to.equal(true);
      await time.increaseTo(end + DAY);
      expect(await ctx.tenancies.isActive(t.key)).to.equal(false);
      expect(await ctx.tenancies.statusOf(t.key)).to.equal(TenancyStatus.ACTIVE);
      expect(await ctx.tenancies.occupancyOf(t.propertyKey, t.space)).to.deep.equal([]);
    });
  });

  describe('overlap rule per space (TC14, enforced by the contract)', () => {
    it('rejects an overlapping tenancy on the same space at confirmation', async () => {
      const ctx = await withProperty();
      const first = await activeTenancy(ctx, { property: ctx.property, tenant: ctx.tenantA, start: ctx.today, end: ctx.today + 30 * DAY });
      // Proposing does not occupy, so the proposal itself is accepted...
      const second = await propose(ctx, { property: ctx.property, tenant: ctx.tenantB, start: ctx.today + 10 * DAY, end: ctx.today + 40 * DAY });
      // ...but the tenant's confirmation is refused.
      await expect(ctx.tenancies.connect(ctx.tenantB).confirmTenancy(second.key, second.digest))
        .to.be.revertedWithCustomError(ctx.tenancies, 'TenancyOverlap')
        .withArgs(second.key, first.key);
    });

    it('treats a shared boundary day as an overlap (inclusive ranges, as the PHP rule)', async () => {
      const ctx = await withProperty();
      const first = await activeTenancy(ctx, { property: ctx.property, start: ctx.today, end: ctx.today + 30 * DAY });
      const second = await propose(ctx, { property: ctx.property, tenant: ctx.tenantB, start: ctx.today + 30 * DAY, end: 0 });
      await expect(ctx.tenancies.connect(ctx.tenantB).confirmTenancy(second.key, second.digest))
        .to.be.revertedWithCustomError(ctx.tenancies, 'TenancyOverlap')
        .withArgs(second.key, first.key);
    });

    it('allows adjacent-but-not-overlapping tenancies on the same space', async () => {
      const ctx = await withProperty();
      // An upcoming open-ended tenancy first, then a fixed term ending the day before it starts.
      const second = await activeTenancy(ctx, { property: ctx.property, tenant: ctx.tenantB, start: ctx.today + 31 * DAY, end: 0 });
      const first = await activeTenancy(ctx, { property: ctx.property, start: ctx.today, end: ctx.today + 30 * DAY });
      expect(await ctx.tenancies.occupancyOf(first.propertyKey, first.space)).to.deep.equal([second.key, first.key]);
      expect(await ctx.tenancies.isActive(first.key)).to.equal(true);
      expect(await ctx.tenancies.isActive(second.key)).to.equal(false);
    });

    it('an open-ended tenancy blocks every later start on its space', async () => {
      const ctx = await withProperty();
      const open = await activeTenancy(ctx, { property: ctx.property, start: ctx.today, end: 0 });
      const later = await propose(ctx, { property: ctx.property, tenant: ctx.tenantB, start: ctx.today + 400 * DAY, end: ctx.today + 500 * DAY });
      await expect(ctx.tenancies.connect(ctx.tenantB).confirmTenancy(later.key, later.digest))
        .to.be.revertedWithCustomError(ctx.tenancies, 'TenancyOverlap')
        .withArgs(later.key, open.key);
    });

    it('allows overlapping dates on different units of one property, and on different properties', async () => {
      const ctx = await withProperty();
      const a = await activeTenancy(ctx, { property: ctx.property, unitId: UNIT_A, tenant: ctx.tenantA, start: ctx.today, end: 0 });
      const b = await activeTenancy(ctx, { property: ctx.property, unitId: UNIT_B, tenant: ctx.tenantB, start: ctx.today, end: 0 });
      expect(a.space).to.not.equal(b.space);
      const other = await endorsedProperty(ctx, { id: PROP2, stand: 'STAND 12 ARCADIA', manager: ctx.landlordB });
      const c = await activeTenancy(ctx, { property: other, landlord: ctx.landlordB, tenant: ctx.tenantA, start: ctx.today, end: 0 });
      expect(await ctx.tenancies.isActive(a.key)).to.equal(true);
      expect(await ctx.tenancies.isActive(b.key)).to.equal(true);
      expect(await ctx.tenancies.isActive(c.key)).to.equal(true);
    });

    it('frees the space when a tenancy is ended', async () => {
      const ctx = await withProperty();
      const first = await activeTenancy(ctx, { property: ctx.property, start: ctx.today - 30 * DAY, end: 0 });
      await ctx.tenancies.connect(ctx.tenantA).endTenancy(first.key, TenancyEndReason.TERMINATED_EARLY);
      expect(await ctx.tenancies.occupancyOf(first.propertyKey, first.space)).to.deep.equal([]);
      const next = await activeTenancy(ctx, { property: ctx.property, tenant: ctx.tenantB, start: ctx.today + DAY, end: 0 });
      expect(await ctx.tenancies.occupancyOf(first.propertyKey, first.space)).to.deep.equal([next.key]);
    });

    it('never compares a lapsed tenancy, and prunes it lazily (swap-and-pop at the front and the back)', async () => {
      const ctx = await withProperty();
      // Space list becomes [short1, long, short2]; both shorts lapse.
      const short1 = await activeTenancy(ctx, { property: ctx.property, start: ctx.today, end: ctx.today + DAY });
      const long = await activeTenancy(ctx, { property: ctx.property, tenant: ctx.tenantB, start: ctx.today + 2 * DAY, end: ctx.today + 60 * DAY });
      const short2 = await activeTenancy(ctx, { property: ctx.property, start: ctx.today + 61 * DAY, end: ctx.today + 62 * DAY });
      expect(await ctx.tenancies.occupancyOf(long.propertyKey, long.space)).to.deep.equal([short1.key, long.key, short2.key]);

      await time.increaseTo(ctx.today + 63 * DAY + 3600);
      expect(await ctx.tenancies.occupancyOf(long.propertyKey, long.space)).to.deep.equal([]);
      // A backdated open-ended tenancy overlapping only lapsed tenancies is accepted: lapsed ones never occupy.
      const next = await activeTenancy(ctx, { property: ctx.property, start: ctx.today + 50 * DAY, end: 0 });
      expect(await ctx.tenancies.occupancyOf(long.propertyKey, long.space)).to.deep.equal([next.key]);
    });

    it('an imported ACTIVE tenancy takes part in the overlap check (imports do not bypass it)', async () => {
      const ctx = await withProperty();
      const args = importArgs({ startDate: ctx.today - 100 * DAY, endDate: 0 });
      await ctx.tenancies.importTenancy(args);
      const t = await propose(ctx, { property: ctx.property, start: ctx.today + DAY, end: 0 });
      await expect(ctx.tenancies.connect(ctx.tenantA).confirmTenancy(t.key, t.digest))
        .to.be.revertedWithCustomError(ctx.tenancies, 'TenancyOverlap')
        .withArgs(t.key, args.key);
    });

    it(`bounds the per-space scan: a 17th current or upcoming tenancy is refused (SpaceFull), and the scan stays cheap`, async () => {
      const ctx = await withProperty();
      const gas = [];
      for (let i = 0; i < 16; i += 1) {
        const start = ctx.today + i * 2 * DAY;
        const t = await propose(ctx, { property: ctx.property, tenant: i % 2 ? ctx.tenantB : ctx.tenantA, start, end: start });
        const receipt = await (await ctx.tenancies.connect(t.tenant).confirmTenancy(t.key, t.digest)).wait();
        gas.push(receipt.gasUsed);
      }
      // The 16th confirmation compared against 15 entries (documented: ~5.4k gas per entry, 193,666 total).
      if (!UNDER_COVERAGE) {
        expect((gas[15] - gas[1]) / 14n).to.be.lessThan(6000n);
        expect(gas[15]).to.be.lessThan(210000n);
      }
      const extra = await propose(ctx, { property: ctx.property, start: ctx.today + 40 * DAY, end: ctx.today + 40 * DAY });
      await expect(ctx.tenancies.connect(ctx.tenantA).confirmTenancy(extra.key, extra.digest))
        .to.be.revertedWithCustomError(ctx.tenancies, 'SpaceFull')
        .withArgs(ctx.property.key, extra.space);
      // Once one lapses, it is pruned and there is room again.
      await time.increaseTo(ctx.today + DAY + 60);
      await expect(ctx.tenancies.connect(ctx.tenantA).confirmTenancy(extra.key, extra.digest)).to.emit(ctx.tenancies, 'TenancyConfirmed');
      // Worst case: every entry has lapsed and one confirmation prunes all 16 (documented: 258,881 gas).
      await time.increaseTo(ctx.today + 45 * DAY);
      const last = await propose(ctx, { property: ctx.property, start: ctx.today + 45 * DAY, end: 0 });
      const receipt = await (await ctx.tenancies.connect(ctx.tenantA).confirmTenancy(last.key, last.digest)).wait();
      if (!UNDER_COVERAGE) expect(receipt.gasUsed).to.be.lessThan(300000n);
      expect(await ctx.tenancies.occupancyOf(last.propertyKey, last.space)).to.deep.equal([last.key]);
    });
  });

  describe('rejectTenancy', () => {
    it('lets the named tenant decline, with only a reason commitment on chain', async () => {
      const ctx = await withProperty();
      const t = await propose(ctx, { property: ctx.property, start: ctx.today });
      const reason = commitment('salted reason');
      await expect(ctx.tenancies.connect(ctx.tenantA).rejectTenancy(t.key, reason))
        .to.emit(ctx.tenancies, 'TenancyRejected')
        .withArgs(t.key, ctx.tenantA.address, reason);
      expect(await ctx.tenancies.statusOf(t.key)).to.equal(TenancyStatus.REJECTED);
      await expect(ctx.tenancies.connect(ctx.tenantA).confirmTenancy(t.key, t.digest))
        .to.be.revertedWithCustomError(ctx.tenancies, 'TenancyNotProposed');
    });

    it('lets the manager withdraw an unanswered proposal', async () => {
      const ctx = await withProperty();
      const t = await propose(ctx, { property: ctx.property, start: ctx.today });
      await expect(ctx.tenancies.connect(ctx.landlordA).rejectTenancy(t.key, ethers.ZeroHash))
        .to.emit(ctx.tenancies, 'TenancyRejected')
        .withArgs(t.key, ctx.landlordA.address, ethers.ZeroHash);
    });

    it('lets the admin cancel a proposal (e.g. one made by a compromised landlord key)', async () => {
      const ctx = await withProperty();
      const t = await propose(ctx, { property: ctx.property, start: ctx.today });
      const reason = commitment('cancelled: landlord key compromised');
      await expect(ctx.tenancies.rejectTenancy(t.key, reason))
        .to.emit(ctx.tenancies, 'TenancyRejected')
        .withArgs(t.key, ctx.admin.address, reason);
      expect(await ctx.tenancies.statusOf(t.key)).to.equal(TenancyStatus.REJECTED);
    });

    it('reverts for a non-party and for a tenancy that is not a proposal', async () => {
      const ctx = await withProperty();
      const t = await propose(ctx, { property: ctx.property, start: ctx.today });
      for (const caller of [ctx.tenantB, ctx.landlordB, ctx.council, ctx.outsider]) {
        await expect(ctx.tenancies.connect(caller).rejectTenancy(t.key, ethers.ZeroHash))
          .to.be.revertedWithCustomError(ctx.tenancies, 'NotTenancyParty')
          .withArgs(t.key, caller.address);
      }
      await ctx.tenancies.connect(ctx.tenantA).confirmTenancy(t.key, t.digest);
      await expect(ctx.tenancies.connect(ctx.tenantA).rejectTenancy(t.key, ethers.ZeroHash))
        .to.be.revertedWithCustomError(ctx.tenancies, 'TenancyNotProposed')
        .withArgs(t.key);
    });
  });

  describe('endTenancy', () => {
    it('lets the tenant end an ACTIVE tenancy with a reason code', async () => {
      const ctx = await withProperty();
      const t = await activeTenancy(ctx, { property: ctx.property, start: ctx.today - 10 * DAY });
      const tx = ctx.tenancies.connect(ctx.tenantA).endTenancy(t.key, TenancyEndReason.TERMINATED_EARLY);
      const ts = await txTime(await tx);
      await expect(tx)
        .to.emit(ctx.tenancies, 'TenancyEnded')
        .withArgs(t.key, ctx.tenantA.address, TenancyEndReason.TERMINATED_EARLY, ts);
      const rec = await ctx.tenancies.tenancyOf(t.key);
      expect(rec.status).to.equal(TenancyStatus.ENDED);
      expect(rec.endedAt).to.equal(ts);
      expect(rec.endReason).to.equal(TenancyEndReason.TERMINATED_EARLY);
      expect(await ctx.tenancies.isActive(t.key)).to.equal(false);
    });

    it('lets the property manager end it', async () => {
      const ctx = await withProperty();
      const t = await activeTenancy(ctx, { property: ctx.property, start: ctx.today });
      await expect(ctx.tenancies.connect(ctx.landlordA).endTenancy(t.key, TenancyEndReason.LEASE_COMPLETED))
        .to.emit(ctx.tenancies, 'TenancyEnded');
    });

    it('reverts for a non-party, including the admin on a two-party tenancy', async () => {
      const ctx = await withProperty();
      const t = await activeTenancy(ctx, { property: ctx.property, start: ctx.today });
      for (const caller of [ctx.tenantB, ctx.landlordB, ctx.admin, ctx.council]) {
        await expect(ctx.tenancies.connect(caller).endTenancy(t.key, TenancyEndReason.OTHER))
          .to.be.revertedWithCustomError(ctx.tenancies, 'NotTenancyParty')
          .withArgs(t.key, caller.address);
      }
    });

    it('requires a defined reason code (1, 2, 3 or 255) and an ACTIVE tenancy', async () => {
      const ctx = await withProperty();
      const t = await activeTenancy(ctx, { property: ctx.property, start: ctx.today });
      for (const code of [0, 4, 7, 200, 254]) {
        await expect(ctx.tenancies.connect(ctx.tenantA).endTenancy(t.key, code))
          .to.be.revertedWithCustomError(ctx.tenancies, 'InvalidReasonCode')
          .withArgs(code);
      }
      await ctx.tenancies.connect(ctx.tenantA).endTenancy(t.key, TenancyEndReason.OTHER);
      await expect(ctx.tenancies.connect(ctx.tenantA).endTenancy(t.key, TenancyEndReason.OTHER))
        .to.be.revertedWithCustomError(ctx.tenancies, 'TenancyNotActive')
        .withArgs(t.key);
      const p = await propose(ctx, { property: ctx.property, start: ctx.today + 100 * DAY });
      await expect(ctx.tenancies.connect(ctx.tenantA).endTenancy(p.key, TenancyEndReason.OTHER))
        .to.be.revertedWithCustomError(ctx.tenancies, 'TenancyNotActive')
        .withArgs(p.key);
    });

    it('lets the admin end an imported tenancy whose parties hold no wallet', async () => {
      const ctx = await withProperty();
      const args = importArgs({ startDate: ctx.today - 50 * DAY });
      await ctx.tenancies.importTenancy(args);
      await expect(ctx.tenancies.endTenancy(args.key, TenancyEndReason.LEASE_COMPLETED))
        .to.emit(ctx.tenancies, 'TenancyEnded');
      expect(await ctx.tenancies.occupancyOf(args.propertyKey, args.spaceKey)).to.deep.equal([]);
    });

    it('can end a tenancy that has already lapsed and been pruned', async () => {
      const ctx = await withProperty();
      const t = await activeTenancy(ctx, { property: ctx.property, start: ctx.today, end: ctx.today });
      await time.increaseTo(ctx.today + 2 * DAY);
      await activeTenancy(ctx, { property: ctx.property, tenant: ctx.tenantB, start: ctx.today + 2 * DAY }); // prunes t
      await expect(ctx.tenancies.connect(ctx.tenantA).endTenancy(t.key, TenancyEndReason.LEASE_COMPLETED))
        .to.emit(ctx.tenancies, 'TenancyEnded');
    });
  });

  describe('recommit (renewal by the current manager, mirroring TenancyService::renew)', () => {
    it('the manager extends the end date and the overlap rule is re-checked', async () => {
      const ctx = await withProperty();
      const first = await activeTenancy(ctx, { property: ctx.property, start: ctx.today, end: ctx.today + 30 * DAY });
      const second = await activeTenancy(ctx, { property: ctx.property, tenant: ctx.tenantB, start: ctx.today + 60 * DAY, end: 0 });
      const renew = (hash, end) => ctx.tenancies.connect(ctx.landlordA).recommit(first.key, commitment(hash), end);

      await expect(renew('renewed', ctx.today + 59 * DAY))
        .to.emit(ctx.tenancies, 'TenancyRecommitted')
        .withArgs(first.key, first.contentHash, commitment('renewed'), ctx.today + 30 * DAY, ctx.today + 59 * DAY);
      await expect(renew('renewed2', ctx.today + 60 * DAY))
        .to.be.revertedWithCustomError(ctx.tenancies, 'TenancyOverlap')
        .withArgs(first.key, second.key);
      await expect(renew('open', 0))
        .to.be.revertedWithCustomError(ctx.tenancies, 'TenancyOverlap')
        .withArgs(first.key, second.key);
      expect(await ctx.tenancies.occupancyOf(first.propertyKey, first.space)).to.deep.equal([first.key, second.key]);
    });

    it('converts a lease to open-ended, and keeps the end date on a content-only re-commit', async () => {
      const ctx = await withProperty();
      const t = await activeTenancy(ctx, { property: ctx.property, start: ctx.today, end: ctx.today + 30 * DAY });
      await expect(ctx.tenancies.connect(ctx.landlordA).recommit(t.key, commitment('same end'), ctx.today + 30 * DAY))
        .to.emit(ctx.tenancies, 'TenancyRecommitted')
        .withArgs(t.key, t.contentHash, commitment('same end'), ctx.today + 30 * DAY, ctx.today + 30 * DAY);
      await ctx.tenancies.connect(ctx.landlordA).recommit(t.key, commitment('open'), 0);
      expect(await ctx.tenancies.termEnd(t.key)).to.equal(MAX_UINT64);
      expect((await ctx.tenancies.tenancyOf(t.key)).contentHash).to.equal(commitment('open'));
    });

    it('never shortens a term, renews an open-ended tenancy, or revives a lapsed one', async () => {
      const ctx = await withProperty();
      const t = await activeTenancy(ctx, { property: ctx.property, start: ctx.today - 10 * DAY, end: ctx.today + 5 * DAY });
      const renew = (key, end) => ctx.tenancies.connect(ctx.landlordA).recommit(key, commitment('r'), end);
      await expect(renew(t.key, ctx.today + 4 * DAY))
        .to.be.revertedWithCustomError(ctx.tenancies, 'InvalidRenewal')
        .withArgs(t.key, ctx.today + 5 * DAY, ctx.today + 4 * DAY);
      const open = await activeTenancy(ctx, { property: ctx.property, unitId: UNIT_A, start: ctx.today, end: 0 });
      await expect(renew(open.key, ctx.today + 400 * DAY))
        .to.be.revertedWithCustomError(ctx.tenancies, 'InvalidRenewal')
        .withArgs(open.key, 0, ctx.today + 400 * DAY);
      await expect(renew(open.key, 0))
        .to.be.revertedWithCustomError(ctx.tenancies, 'InvalidRenewal')
        .withArgs(open.key, 0, 0);
      // Once lapsed, the tenancy is over: an end date can no longer be moved (an early end is endTenancy).
      await time.increaseTo(ctx.today + 6 * DAY);
      expect(await ctx.tenancies.isActive(t.key)).to.equal(false);
      await expect(renew(t.key, ctx.today + 60 * DAY))
        .to.be.revertedWithCustomError(ctx.tenancies, 'TenancyLapsed')
        .withArgs(t.key);
      await expect(renew(t.key, 0)).to.be.revertedWithCustomError(ctx.tenancies, 'TenancyLapsed');
    });

    it('is signed by the current manager only: not the admin, the tenant or another landlord', async () => {
      const ctx = await withProperty();
      const t = await activeTenancy(ctx, { property: ctx.property, start: ctx.today, end: ctx.today + 30 * DAY });
      for (const caller of [ctx.admin, ctx.tenantA, ctx.landlordB, ctx.council]) {
        await expect(ctx.tenancies.connect(caller).recommit(t.key, commitment('x'), 0))
          .to.be.revertedWithCustomError(ctx.tenancies, 'NotPropertyManager')
          .withArgs(ctx.property.key, caller.address);
      }
      // After a management transfer the new manager renews, and the old one no longer can.
      await ctx.properties.transferManagement(ctx.property.key, ctx.landlordB.address);
      await expect(ctx.tenancies.connect(ctx.landlordA).recommit(t.key, commitment('x'), 0))
        .to.be.revertedWithCustomError(ctx.tenancies, 'NotPropertyManager');
      await expect(ctx.tenancies.connect(ctx.landlordB).recommit(t.key, commitment('x'), 0))
        .to.emit(ctx.tenancies, 'TenancyRecommitted');
    });

    it('reverts for a non-ACTIVE tenancy, a zero commitment and an end beyond 64 bits', async () => {
      const ctx = await withProperty();
      const t = await activeTenancy(ctx, { property: ctx.property, start: ctx.today, end: ctx.today + DAY });
      const m = ctx.tenancies.connect(ctx.landlordA);
      await expect(m.recommit(t.key, ethers.ZeroHash, 0)).to.be.revertedWithCustomError(ctx.tenancies, 'ZeroValue');
      const tooLate = MAX_UINT64 - BigInt(DAY) + 1n;
      await expect(m.recommit(t.key, commitment('x'), tooLate))
        .to.be.revertedWithCustomError(ctx.tenancies, 'InvalidDateRange')
        .withArgs(ctx.today, tooLate);
      const p = await propose(ctx, { property: ctx.property, unitId: UNIT_B, start: ctx.today + 100 * DAY });
      await expect(m.recommit(p.key, commitment('x'), 0))
        .to.be.revertedWithCustomError(ctx.tenancies, 'TenancyNotActive')
        .withArgs(p.key);
      await ctx.tenancies.connect(ctx.tenantA).endTenancy(t.key, TenancyEndReason.TERMINATED_EARLY);
      await expect(m.recommit(t.key, commitment('x'), 0))
        .to.be.revertedWithCustomError(ctx.tenancies, 'TenancyNotActive')
        .withArgs(t.key);
    });
  });

  describe('importTenancy (§2 C10)', () => {
    it('imports an ACTIVE tenancy flagged imported, with its own event, occupying its space', async () => {
      const ctx = await withProperty();
      const args = importArgs({ tenant: ctx.tenantA.address, startDate: ctx.today - 90 * DAY, endDate: ctx.today + 90 * DAY });
      const tx = ctx.tenancies.importTenancy(args);
      await expect(tx)
        .to.emit(ctx.tenancies, 'TenancyImported')
        .withArgs(args.key, args.propertyKey, args.spaceKey, args.tenant, args.contentHash, args.startDate, args.endDate, 0, 0);
      await expect(tx).not.to.emit(ctx.tenancies, 'TenancyConfirmed');
      const t = await ctx.tenancies.tenancyOf(args.key);
      expect(t.imported).to.equal(true);
      expect(t.status).to.equal(TenancyStatus.ACTIVE);
      expect(t.confirmedAt).to.equal(0);
      expect(t.landlord).to.equal(ctx.landlordA.address);
      expect(await ctx.tenancies.isActive(args.key)).to.equal(true);
      expect(await ctx.tenancies.occupancyOf(args.propertyKey, args.spaceKey)).to.deep.equal([args.key]);
    });

    it('imports an ENDED tenancy (not occupying), whose tenant holds no wallet', async () => {
      const ctx = await withProperty();
      const endedAt = ctx.today - 5 * DAY;
      const args = importArgs({ startDate: ctx.today - 400 * DAY, endDate: ctx.today, endedAt, endReason: TenancyEndReason.TERMINATED_EARLY });
      await expect(ctx.tenancies.importTenancy(args))
        .to.emit(ctx.tenancies, 'TenancyImported')
        .withArgs(args.key, args.propertyKey, args.spaceKey, ethers.ZeroAddress, args.contentHash, args.startDate, args.endDate, endedAt, TenancyEndReason.TERMINATED_EARLY);
      const t = await ctx.tenancies.tenancyOf(args.key);
      expect(t.status).to.equal(TenancyStatus.ENDED);
      expect(t.endedAt).to.equal(endedAt);
      expect(await ctx.tenancies.occupancyOf(args.propertyKey, args.spaceKey)).to.deep.equal([]);
      const [status, until] = await ctx.tenancies.coverageEnd(args.key);
      expect(status).to.equal(TenancyStatus.ENDED);
      expect(until).to.equal(endedAt);
    });

    it('may import an ENDED tenancy on a property that is not endorsed (history)', async () => {
      const ctx = await withProperty();
      await ctx.properties.importProperty(propertyKey(PROP2), standHash('STAND 13'), commitment('p2'), ethers.ZeroAddress, false);
      const args = importArgs({
        propertyKey: propertyKey(PROP2), spaceKey: spaceKey(PROP2), startDate: ctx.today - 400 * DAY, endDate: 0, endedAt: ctx.today - DAY, endReason: TenancyEndReason.OTHER,
      });
      await expect(ctx.tenancies.importTenancy(args)).to.emit(ctx.tenancies, 'TenancyImported');
    });

    it('does not bypass invariants', async () => {
      const ctx = await withProperty();
      const t = ctx.tenancies;
      const base = { startDate: ctx.today - 10 * DAY };
      await expect(t.connect(ctx.landlordA).importTenancy(importArgs(base)))
        .to.be.revertedWithCustomError(t, 'NotAdmin')
        .withArgs(ctx.landlordA.address);
      await expect(t.importTenancy(importArgs({ ...base, key: ethers.ZeroHash }))).to.be.revertedWithCustomError(t, 'ZeroValue');
      await expect(t.importTenancy(importArgs({ ...base, spaceKey: ethers.ZeroHash }))).to.be.revertedWithCustomError(t, 'ZeroValue');
      await expect(t.importTenancy(importArgs({ ...base, contentHash: ethers.ZeroHash }))).to.be.revertedWithCustomError(t, 'ZeroValue');
      await expect(t.importTenancy(importArgs({ ...base, propertyKey: propertyKey(PROP2) })))
        .to.be.revertedWithCustomError(t, 'UnknownProperty')
        .withArgs(propertyKey(PROP2));
      await expect(t.importTenancy(importArgs({ ...base, tenant: ctx.landlordB.address })))
        .to.be.revertedWithCustomError(t, 'InvalidTenant')
        .withArgs(ctx.landlordB.address);
      await expect(t.importTenancy(importArgs({ startDate: 0 })))
        .to.be.revertedWithCustomError(t, 'InvalidDateRange');
      for (const code of [0, 4, 7]) {
        await expect(t.importTenancy(importArgs({ ...base, endedAt: ctx.today - DAY, endReason: code })))
          .to.be.revertedWithCustomError(t, 'InvalidReasonCode')
          .withArgs(code);
      }
      const future = ctx.today + 10 * DAY;
      await expect(t.importTenancy(importArgs({ ...base, endedAt: future, endReason: 1 })))
        .to.be.revertedWithCustomError(t, 'InvalidEndTime')
        .withArgs(future);
      await expect(t.importTenancy(importArgs({ ...base, endReason: 1 })))
        .to.be.revertedWithCustomError(t, 'InvalidReasonCode')
        .withArgs(1);
      await expect(t.importTenancy(importArgs({ startDate: ctx.today - 10 * DAY, endDate: ctx.today - 2 * DAY })))
        .to.be.revertedWithCustomError(t, 'TenancyLapsed');
      await ctx.properties.connect(ctx.landlordA).anchorProperty(propertyKey(PROP2), standHash('STAND 14'), commitment('p2'));
      await expect(t.importTenancy(importArgs({ ...base, propertyKey: propertyKey(PROP2), spaceKey: spaceKey(PROP2) })))
        .to.be.revertedWithCustomError(t, 'PropertyNotEndorsed')
        .withArgs(propertyKey(PROP2));

      const existing = await activeTenancy(ctx, { property: ctx.property, start: ctx.today });
      await expect(t.importTenancy(importArgs({ ...base, key: existing.key })))
        .to.be.revertedWithCustomError(t, 'TenancyExists')
        .withArgs(existing.key);
      await expect(t.importTenancy(importArgs(base)))
        .to.be.revertedWithCustomError(t, 'TenancyOverlap')
        .withArgs(importArgs(base).key, existing.key);
    });

    it('is closed for good once the registry seals imports', async () => {
      const ctx = await withProperty();
      await ctx.registry.sealImports();
      await expect(ctx.tenancies.importTenancy(importArgs({ startDate: ctx.today - 10 * DAY })))
        .to.be.revertedWithCustomError(ctx.tenancies, 'ImportsSealed');
      const ended = importArgs({ startDate: ctx.today - 10 * DAY, endedAt: ctx.today - DAY, endReason: TenancyEndReason.OTHER });
      await expect(ctx.tenancies.importTenancy(ended)).to.be.revertedWithCustomError(ctx.tenancies, 'ImportsSealed');
    });
  });

  describe('views', () => {
    it('proposalDigest is the ABI encoding POTVMS computes off chain, and proposalDigestOf reads a stored proposal', async () => {
      const ctx = await withProperty();
      const t = await propose(ctx, { property: ctx.property, start: ctx.today, end: ctx.today + 9 * DAY });
      expect(await ctx.tenancies.proposalDigest(t.propertyKey, t.space, t.tenant.address, t.contentHash, t.start, t.end))
        .to.equal(t.digest);
      expect(await ctx.tenancies.proposalDigestOf(t.key)).to.equal(t.digest);
      expect(await ctx.tenancies.proposalDigestOf(tenancyKey('t9999999-0000-4000-8000-000000000002'))).to.equal(ethers.ZeroHash);
      expect(await ctx.tenancies.startDateOf(t.key)).to.equal(ctx.today);
    });

    it('isTwoPartyAttested: only a tenancy its named tenant confirmed on chain, never an import', async () => {
      const ctx = await withProperty();
      const p = await propose(ctx, { property: ctx.property, unitId: UNIT_A, start: ctx.today });
      expect(await ctx.tenancies.isTwoPartyAttested(p.key)).to.equal(false);
      await confirm(ctx, p);
      expect(await ctx.tenancies.isTwoPartyAttested(p.key)).to.equal(true);
      await ctx.tenancies.connect(ctx.tenantA).endTenancy(p.key, TenancyEndReason.TERMINATED_EARLY);
      expect(await ctx.tenancies.isTwoPartyAttested(p.key)).to.equal(true); // provenance, not status
      const args = importArgs({ tenant: ctx.tenantB.address, startDate: ctx.today - DAY });
      await ctx.tenancies.importTenancy(args);
      expect(await ctx.tenancies.isTwoPartyAttested(args.key)).to.equal(false);
    });

    it('coverageEnd and termEnd follow the inclusive end date, an early end and an open end', async () => {
      const ctx = await withProperty();
      const fixed = await activeTenancy(ctx, { property: ctx.property, start: ctx.today, end: ctx.today + 10 * DAY });
      expect(await ctx.tenancies.termEnd(fixed.key)).to.equal(ctx.today + 11 * DAY);
      let [status, until] = await ctx.tenancies.coverageEnd(fixed.key);
      expect(status).to.equal(TenancyStatus.ACTIVE);
      expect(until).to.equal(ctx.today + 11 * DAY);

      const tx = await ctx.tenancies.connect(ctx.tenantA).endTenancy(fixed.key, TenancyEndReason.TERMINATED_EARLY);
      const endedAt = await txTime(tx);
      [status, until] = await ctx.tenancies.coverageEnd(fixed.key);
      expect(status).to.equal(TenancyStatus.ENDED);
      expect(until).to.equal(endedAt);

      // Ended after it had lapsed: coverage stops at the lapse, not at the (later) end transaction.
      const lapsed = await activeTenancy(ctx, { property: ctx.property, tenant: ctx.tenantB, start: ctx.today + 20 * DAY, end: ctx.today + 21 * DAY });
      await time.increaseTo(ctx.today + 30 * DAY);
      await ctx.tenancies.connect(ctx.tenantB).endTenancy(lapsed.key, TenancyEndReason.LEASE_COMPLETED);
      [, until] = await ctx.tenancies.coverageEnd(lapsed.key);
      expect(until).to.equal(ctx.today + 22 * DAY);

      const unknown = tenancyKey('t9999999-0000-4000-8000-000000000001');
      [status, until] = await ctx.tenancies.coverageEnd(unknown);
      expect(status).to.equal(TenancyStatus.NONE);
      expect(until).to.equal(MAX_UINT64);
      expect(await ctx.tenancies.isActive(unknown)).to.equal(false);
      expect((await ctx.tenancies.tenancyOf(unknown)).status).to.equal(TenancyStatus.NONE);
    });
  });
});
