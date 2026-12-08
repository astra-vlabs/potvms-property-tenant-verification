const { expect } = require('chai');
const { ethers } = require('hardhat');
const { loadFixture, time } = require('@nomicfoundation/hardhat-network-helpers');
const {
  AccessStatus, DAY, INST, Level, Role, Scope, commitment, increaseTime, requestDigest, suiteFixture, txTime, zrpRequestKey,
} = require('./helpers');

const REQ = zrpRequestKey('6e9dd9be-bf93-4ec5-969a-f6e357c767e8');
const REQ2 = zrpRequestKey('6e9dd9be-bf93-4ec5-969a-f6e357c767e9');
const MAX = 30 * DAY;
const DOCKET = commitment('salted docket CR 123/09/2026');

describe('InvestigativeAccess', () => {
  async function requested({ scope = Scope.ALL, days = 14 } = {}) {
    const ctx = await loadFixture(suiteFixture);
    const now = await time.latest();
    const expiresAt = now + days * DAY;
    await ctx.zrp.connect(ctx.officer).requestAccess(REQ, DOCKET, scope, expiresAt);
    // What the supervisor's review page pins, computed from the request record (not read from the chain).
    const digest = requestDigest({ officer: ctx.officer.address, docketHash: DOCKET, scopeMask: scope, expiresAt });
    return { ...ctx, expiresAt, digest };
  }

  async function approved(opts = {}) {
    const ctx = await requested(opts);
    await ctx.zrp.connect(ctx.supervisor).decide(REQ, ctx.digest, true, opts.grant || Scope.ALL, 0);
    return ctx;
  }

  it('exposes the scope bits and the 30-day cap', async () => {
    const { zrp, registry } = await loadFixture(suiteFixture);
    expect(await zrp.registry()).to.equal(await registry.getAddress());
    expect(await zrp.SCOPE_IDENTITY_SUMMARY()).to.equal(1);
    expect(await zrp.SCOPE_CURRENT_RESIDENCE()).to.equal(2);
    expect(await zrp.SCOPE_TENANCY_HISTORY()).to.equal(4);
    expect(await zrp.SCOPE_ALL()).to.equal(7);
    expect(await zrp.MAX_GRANT_DURATION()).to.equal(MAX);
  });

  describe('requestAccess', () => {
    it('lets a ZRP_OFFICER request access, recording the officer\'s institution', async () => {
      const { zrp, officer } = await loadFixture(suiteFixture);
      const now = await time.latest();
      const expiresAt = now + 7 * DAY;
      const tx = zrp.connect(officer).requestAccess(REQ, DOCKET, Scope.CURRENT_RESIDENCE | Scope.TENANCY_HISTORY, expiresAt);
      await expect(tx)
        .to.emit(zrp, 'AccessRequested')
        .withArgs(REQ, officer.address, INST.zrp, DOCKET, 6, expiresAt);
      const g = await zrp.grantOf(REQ);
      expect(g.officer).to.equal(officer.address);
      expect(g.institutionKey).to.equal(INST.zrp);
      expect(g.requestedScope).to.equal(6);
      expect(g.requestedExpiresAt).to.equal(expiresAt);
      expect(g.requestedAt).to.equal(await txTime(await tx));
      expect(await zrp.statusOf(REQ)).to.equal(AccessStatus.PENDING);
      expect(await zrp.isAccessActive(REQ, Scope.CURRENT_RESIDENCE)).to.equal(false);
    });

    it('is officer-only', async () => {
      const { zrp, supervisor, verifier, admin, outsider } = await loadFixture(suiteFixture);
      const expiresAt = (await time.latest()) + DAY;
      for (const caller of [supervisor, verifier, admin, outsider]) {
        await expect(zrp.connect(caller).requestAccess(REQ, DOCKET, Scope.ALL, expiresAt))
          .to.be.revertedWithCustomError(zrp, 'MissingRole')
          .withArgs(caller.address, Role.ZRP_OFFICER);
      }
    });

    it('caps the expiry at 30 days out and requires it to be in the future (exact boundaries)', async () => {
      const { zrp, officer } = await loadFixture(suiteFixture);
      const z = zrp.connect(officer);
      const now = await time.latest();
      // A fixed gas limit skips estimation, so each transaction is mined at the timestamp set for it.
      const fixed = { gasLimit: 500000 };
      await time.setNextBlockTimestamp(now + 10);
      await expect(z.requestAccess(REQ, DOCKET, Scope.ALL, now + 10 + MAX + 1, fixed))
        .to.be.revertedWithCustomError(zrp, 'InvalidExpiry')
        .withArgs(now + 10 + MAX + 1);
      await time.setNextBlockTimestamp(now + 20);
      await expect(z.requestAccess(REQ, DOCKET, Scope.ALL, now + 20, fixed))
        .to.be.revertedWithCustomError(zrp, 'InvalidExpiry')
        .withArgs(now + 20);
      await expect(z.requestAccess(REQ, DOCKET, Scope.ALL, now - 1))
        .to.be.revertedWithCustomError(zrp, 'InvalidExpiry')
        .withArgs(now - 1);
      const at = (await time.latest()) + 10;
      await time.setNextBlockTimestamp(at);
      await expect(z.requestAccess(REQ, DOCKET, Scope.ALL, at + MAX, fixed)).to.emit(zrp, 'AccessRequested');
    });

    it('validates the scope, the key, the docket hash and key reuse', async () => {
      const { zrp, officer } = await loadFixture(suiteFixture);
      const expiresAt = (await time.latest()) + DAY;
      await expect(zrp.connect(officer).requestAccess(REQ, DOCKET, 0, expiresAt))
        .to.be.revertedWithCustomError(zrp, 'InvalidScope')
        .withArgs(0);
      await expect(zrp.connect(officer).requestAccess(REQ, DOCKET, 8, expiresAt))
        .to.be.revertedWithCustomError(zrp, 'InvalidScope')
        .withArgs(8);
      await expect(zrp.connect(officer).requestAccess(ethers.ZeroHash, DOCKET, 1, expiresAt))
        .to.be.revertedWithCustomError(zrp, 'ZeroValue');
      await expect(zrp.connect(officer).requestAccess(REQ, ethers.ZeroHash, 1, expiresAt))
        .to.be.revertedWithCustomError(zrp, 'ZeroValue');
      await zrp.connect(officer).requestAccess(REQ, DOCKET, 1, expiresAt);
      await expect(zrp.connect(officer).requestAccess(REQ, DOCKET, 1, expiresAt))
        .to.be.revertedWithCustomError(zrp, 'RequestExists')
        .withArgs(REQ);
    });
  });

  describe('decide', () => {
    it('lets a supervisor of the same institution approve the full request', async () => {
      const ctx = await requested();
      const tx = ctx.zrp.connect(ctx.supervisor).decide(REQ, ctx.digest, true, Scope.ALL, 0);
      await expect(tx).to.emit(ctx.zrp, 'AccessDecided').withArgs(REQ, ctx.supervisor.address, true, Scope.ALL, ctx.expiresAt);
      const g = await ctx.zrp.grantOf(REQ);
      expect(g.decidedBy).to.equal(ctx.supervisor.address);
      expect(g.decidedAt).to.equal(await txTime(await tx));
      expect(g.expiresAt).to.equal(ctx.expiresAt);
      expect(await ctx.zrp.statusOf(REQ)).to.equal(AccessStatus.APPROVED);
      expect(await ctx.zrp.isAccessActive(REQ, Scope.ALL)).to.equal(true);
    });

    it('narrows the scope (a non-empty subset) and shortens the expiry', async () => {
      const ctx = await requested({ scope: Scope.IDENTITY_SUMMARY | Scope.CURRENT_RESIDENCE });
      const shorter = ctx.expiresAt - 7 * DAY;
      await expect(ctx.zrp.connect(ctx.supervisor).decide(REQ, ctx.digest, true, Scope.CURRENT_RESIDENCE, shorter))
        .to.emit(ctx.zrp, 'AccessDecided')
        .withArgs(REQ, ctx.supervisor.address, true, Scope.CURRENT_RESIDENCE, shorter);
      expect(await ctx.zrp.isAccessActive(REQ, Scope.CURRENT_RESIDENCE)).to.equal(true);
      expect(await ctx.zrp.isAccessActive(REQ, Scope.IDENTITY_SUMMARY)).to.equal(false);
      expect(await ctx.zrp.isAccessActive(REQ, Scope.IDENTITY_SUMMARY | Scope.CURRENT_RESIDENCE)).to.equal(false);
      expect(await ctx.zrp.isAccessActive(REQ, 0)).to.equal(false);
    });

    it('rejects an empty or wider scope and an expiry that is longer than requested or already past', async () => {
      const ctx = await requested({ scope: Scope.CURRENT_RESIDENCE });
      const z = ctx.zrp.connect(ctx.supervisor);
      await expect(z.decide(REQ, ctx.digest, true, 0, 0)).to.be.revertedWithCustomError(ctx.zrp, 'InvalidScope').withArgs(0);
      await expect(z.decide(REQ, ctx.digest, true, Scope.CURRENT_RESIDENCE | Scope.TENANCY_HISTORY, 0))
        .to.be.revertedWithCustomError(ctx.zrp, 'InvalidScope')
        .withArgs(6);
      await expect(z.decide(REQ, ctx.digest, true, Scope.CURRENT_RESIDENCE, ctx.expiresAt + 1))
        .to.be.revertedWithCustomError(ctx.zrp, 'InvalidExpiry')
        .withArgs(ctx.expiresAt + 1);
      await time.increaseTo(ctx.expiresAt);
      await expect(z.decide(REQ, ctx.digest, true, Scope.CURRENT_RESIDENCE, 0))
        .to.be.revertedWithCustomError(ctx.zrp, 'InvalidExpiry')
        .withArgs(ctx.expiresAt);
      // The only way out of a request whose expiry has passed is a denial.
      await expect(z.decide(REQ, ctx.digest, false, 0, 0)).to.emit(ctx.zrp, 'AccessDecided').withArgs(REQ, ctx.supervisor.address, false, 0, 0);
    });

    it('denies, and a denial carries no scope or expiry', async () => {
      const ctx = await requested();
      const z = ctx.zrp.connect(ctx.supervisor);
      await expect(z.decide(REQ, ctx.digest, false, Scope.ALL, 0)).to.be.revertedWithCustomError(ctx.zrp, 'InvalidDenial');
      await expect(z.decide(REQ, ctx.digest, false, 0, ctx.expiresAt)).to.be.revertedWithCustomError(ctx.zrp, 'InvalidDenial');
      await z.decide(REQ, ctx.digest, false, 0, 0);
      expect(await ctx.zrp.statusOf(REQ)).to.equal(AccessStatus.DENIED);
      expect(await ctx.zrp.isAccessActive(REQ, Scope.IDENTITY_SUMMARY)).to.equal(false);
      await expect(z.decide(REQ, ctx.digest, true, Scope.ALL, 0))
        .to.be.revertedWithCustomError(ctx.zrp, 'NotPending')
        .withArgs(REQ, AccessStatus.DENIED);
    });

    it('TC32: the requesting officer cannot decide its own request', async () => {
      const ctx = await requested();
      await expect(ctx.zrp.connect(ctx.officer).decide(REQ, ctx.digest, true, Scope.ALL, 0))
        .to.be.revertedWithCustomError(ctx.zrp, 'SelfDecision')
        .withArgs(REQ);
    });

    it('TC32: nor after the officer\'s address is re-granted the supervisor role', async () => {
      const ctx = await requested();
      await ctx.registry.revokeRole(ctx.officer.address);
      await ctx.registry.grantRole(ctx.officer.address, Role.ZRP_SUPERVISOR, INST.zrp, Level.INVESTIGATIVE);
      expect(await ctx.registry.roleOf(ctx.officer.address)).to.equal(Role.ZRP_SUPERVISOR);
      await expect(ctx.zrp.connect(ctx.officer).decide(REQ, ctx.digest, true, Scope.ALL, 0))
        .to.be.revertedWithCustomError(ctx.zrp, 'SelfDecision')
        .withArgs(REQ);
    });

    it('reverts for a supervisor of another institution', async () => {
      const ctx = await requested();
      await ctx.registry.grantRole(ctx.spare.address, Role.ZRP_SUPERVISOR, INST.zrpBulawayo, Level.INVESTIGATIVE);
      await expect(ctx.zrp.connect(ctx.spare).decide(REQ, ctx.digest, true, Scope.ALL, 0))
        .to.be.revertedWithCustomError(ctx.zrp, 'WrongInstitution')
        .withArgs(REQ, ctx.spare.address);
    });

    it('reverts for anyone without the ZRP_SUPERVISOR role, including the admin', async () => {
      const ctx = await requested();
      for (const caller of [ctx.admin, ctx.verifier, ctx.auditor, ctx.outsider]) {
        await expect(ctx.zrp.connect(caller).decide(REQ, ctx.digest, true, Scope.ALL, 0))
          .to.be.revertedWithCustomError(ctx.zrp, 'MissingRole')
          .withArgs(caller.address, Role.ZRP_SUPERVISOR);
      }
      // Another officer of the same institution is not a supervisor either.
      await ctx.registry.grantRole(ctx.spare.address, Role.ZRP_OFFICER, INST.zrp, Level.INVESTIGATIVE);
      await expect(ctx.zrp.connect(ctx.spare).decide(REQ, ctx.digest, true, Scope.ALL, 0))
        .to.be.revertedWithCustomError(ctx.zrp, 'MissingRole')
        .withArgs(ctx.spare.address, Role.ZRP_SUPERVISOR);
    });

    it('reverts for an unknown request', async () => {
      const ctx = await requested();
      await expect(ctx.zrp.connect(ctx.supervisor).decide(REQ2, ethers.ZeroHash, true, Scope.ALL, 0))
        .to.be.revertedWithCustomError(ctx.zrp, 'NotPending')
        .withArgs(REQ2, AccessStatus.NONE);
    });
  });

  describe('expiry and isAccessActive', () => {
    it('stops answering true at expiresAt with no transaction; statusOf derives EXPIRED', async () => {
      const ctx = await approved();
      await time.increaseTo(ctx.expiresAt - 1);
      expect(await ctx.zrp.isAccessActive(REQ, Scope.ALL)).to.equal(true);
      await time.increaseTo(ctx.expiresAt);
      expect(await ctx.zrp.isAccessActive(REQ, Scope.ALL)).to.equal(false);
      expect(await ctx.zrp.statusOf(REQ)).to.equal(AccessStatus.EXPIRED);
      expect((await ctx.zrp.grantOf(REQ)).status).to.equal(AccessStatus.APPROVED);
      await expect(ctx.zrp.connect(ctx.supervisor).decide(REQ, ctx.digest, true, Scope.ALL, 0))
        .to.be.revertedWithCustomError(ctx.zrp, 'NotPending')
        .withArgs(REQ, AccessStatus.EXPIRED);
    });

    it('expire() is permissionless after expiry and announces AccessExpired exactly once', async () => {
      const ctx = await approved();
      await expect(ctx.zrp.connect(ctx.outsider).expire(REQ))
        .to.be.revertedWithCustomError(ctx.zrp, 'NotExpirable')
        .withArgs(REQ);
      await increaseTime(15 * DAY);
      await expect(ctx.zrp.connect(ctx.outsider).expire(REQ)).to.emit(ctx.zrp, 'AccessExpired').withArgs(REQ, ctx.expiresAt);
      expect((await ctx.zrp.grantOf(REQ)).expiryAnnounced).to.equal(true);
      await expect(ctx.zrp.connect(ctx.outsider).expire(REQ))
        .to.be.revertedWithCustomError(ctx.zrp, 'NotExpirable')
        .withArgs(REQ);
    });

    it('expire() refuses pending, denied and revoked requests', async () => {
      const ctx = await requested();
      await expect(ctx.zrp.expire(REQ)).to.be.revertedWithCustomError(ctx.zrp, 'NotExpirable');
      await ctx.zrp.connect(ctx.supervisor).decide(REQ, ctx.digest, true, Scope.ALL, 0);
      await ctx.zrp.connect(ctx.supervisor).revoke(REQ);
      await increaseTime(20 * DAY);
      await expect(ctx.zrp.expire(REQ)).to.be.revertedWithCustomError(ctx.zrp, 'NotExpirable');
    });
  });

  describe('extend', () => {
    it('lets a same-institution supervisor extend an active grant, capped at 30 days from now', async () => {
      const ctx = await approved({ days: 5 });
      const now = await time.latest();
      await time.setNextBlockTimestamp(now + 10);
      const tooFar = now + 10 + MAX + 1;
      await expect(ctx.zrp.connect(ctx.supervisor).extend(REQ, tooFar, { gasLimit: 500000 }))
        .to.be.revertedWithCustomError(ctx.zrp, 'InvalidExpiry')
        .withArgs(tooFar);
      await expect(ctx.zrp.connect(ctx.supervisor).extend(REQ, ctx.expiresAt))
        .to.be.revertedWithCustomError(ctx.zrp, 'InvalidExpiry')
        .withArgs(ctx.expiresAt);
      const later = now + 25 * DAY;
      await expect(ctx.zrp.connect(ctx.supervisor).extend(REQ, later))
        .to.emit(ctx.zrp, 'AccessExtended')
        .withArgs(REQ, ctx.supervisor.address, ctx.expiresAt, later);
      await time.increaseTo(ctx.expiresAt + DAY);
      expect(await ctx.zrp.isAccessActive(REQ, Scope.ALL)).to.equal(true);
    });

    it('refuses the requesting officer, another institution, and a grant that is not active', async () => {
      const ctx = await approved();
      const later = ctx.expiresAt + DAY;
      await expect(ctx.zrp.connect(ctx.officer).extend(REQ, later))
        .to.be.revertedWithCustomError(ctx.zrp, 'SelfDecision')
        .withArgs(REQ);
      await ctx.registry.grantRole(ctx.spare.address, Role.ZRP_SUPERVISOR, INST.zrpBulawayo, Level.INVESTIGATIVE);
      await expect(ctx.zrp.connect(ctx.spare).extend(REQ, later))
        .to.be.revertedWithCustomError(ctx.zrp, 'WrongInstitution')
        .withArgs(REQ, ctx.spare.address);
      await expect(ctx.zrp.connect(ctx.supervisor).extend(REQ2, later))
        .to.be.revertedWithCustomError(ctx.zrp, 'AccessNotActive')
        .withArgs(REQ2);
      await time.increaseTo(ctx.expiresAt);
      await expect(ctx.zrp.connect(ctx.supervisor).extend(REQ, ctx.expiresAt + DAY))
        .to.be.revertedWithCustomError(ctx.zrp, 'AccessNotActive')
        .withArgs(REQ);
    });
  });

  describe('revoke', () => {
    it('lets a same-institution supervisor revoke an active grant', async () => {
      const ctx = await approved();
      const tx = ctx.zrp.connect(ctx.supervisor).revoke(REQ);
      await expect(tx).to.emit(ctx.zrp, 'AccessRevoked').withArgs(REQ, ctx.supervisor.address);
      expect((await ctx.zrp.grantOf(REQ)).revokedAt).to.equal(await txTime(await tx));
      expect(await ctx.zrp.statusOf(REQ)).to.equal(AccessStatus.REVOKED);
      expect(await ctx.zrp.isAccessActive(REQ, Scope.IDENTITY_SUMMARY)).to.equal(false);
      await expect(ctx.zrp.connect(ctx.supervisor).revoke(REQ))
        .to.be.revertedWithCustomError(ctx.zrp, 'AccessNotActive')
        .withArgs(REQ);
    });

    it('refuses the requesting officer, a non-supervisor and another institution', async () => {
      const ctx = await approved();
      await expect(ctx.zrp.connect(ctx.officer).revoke(REQ))
        .to.be.revertedWithCustomError(ctx.zrp, 'SelfDecision')
        .withArgs(REQ);
      await expect(ctx.zrp.connect(ctx.verifier).revoke(REQ))
        .to.be.revertedWithCustomError(ctx.zrp, 'MissingRole')
        .withArgs(ctx.verifier.address, Role.ZRP_SUPERVISOR);
      await ctx.registry.grantRole(ctx.spare.address, Role.ZRP_SUPERVISOR, INST.zrpBulawayo, Level.INVESTIGATIVE);
      await expect(ctx.zrp.connect(ctx.spare).revoke(REQ))
        .to.be.revertedWithCustomError(ctx.zrp, 'WrongInstitution')
        .withArgs(REQ, ctx.spare.address);
    });

    it('cannot revoke a pending request (deny it instead)', async () => {
      const ctx = await requested();
      await expect(ctx.zrp.connect(ctx.supervisor).revoke(REQ))
        .to.be.revertedWithCustomError(ctx.zrp, 'AccessNotActive')
        .withArgs(REQ);
    });

    it('the platform admin can revoke any active grant (emergency), though it can never request, decide or extend', async () => {
      const ctx = await approved();
      await expect(ctx.zrp.connect(ctx.admin).requestAccess(REQ2, DOCKET, Scope.ALL, ctx.expiresAt))
        .to.be.revertedWithCustomError(ctx.zrp, 'MissingRole')
        .withArgs(ctx.admin.address, Role.ZRP_OFFICER);
      await ctx.zrp.connect(ctx.officer).requestAccess(REQ2, DOCKET, Scope.ALL, ctx.expiresAt);
      await expect(ctx.zrp.connect(ctx.admin).decide(REQ2, await ctx.zrp.requestDigestOf(REQ2), true, Scope.ALL, 0))
        .to.be.revertedWithCustomError(ctx.zrp, 'MissingRole')
        .withArgs(ctx.admin.address, Role.ZRP_SUPERVISOR);
      await expect(ctx.zrp.connect(ctx.admin).extend(REQ, ctx.expiresAt + DAY))
        .to.be.revertedWithCustomError(ctx.zrp, 'MissingRole')
        .withArgs(ctx.admin.address, Role.ZRP_SUPERVISOR);
      await expect(ctx.zrp.connect(ctx.admin).revoke(REQ))
        .to.emit(ctx.zrp, 'AccessRevoked')
        .withArgs(REQ, ctx.admin.address);
      expect(await ctx.zrp.statusOf(REQ)).to.equal(AccessStatus.REVOKED);
      expect(await ctx.zrp.isAccessActive(REQ, Scope.IDENTITY_SUMMARY)).to.equal(false);
    });

    it('cannot revoke an expired grant', async () => {
      const ctx = await approved();
      await time.increaseTo(ctx.expiresAt);
      await expect(ctx.zrp.connect(ctx.admin).revoke(REQ))
        .to.be.revertedWithCustomError(ctx.zrp, 'AccessNotActive')
        .withArgs(REQ);
    });
  });

  describe('the supervisor decides exactly the request it reviewed', () => {
    it('requestDigest is the ABI encoding POTVMS computes off chain; requestDigestOf reads a stored request', async () => {
      const ctx = await requested({ scope: Scope.CURRENT_RESIDENCE });
      expect(await ctx.zrp.requestDigest(ctx.officer.address, DOCKET, Scope.CURRENT_RESIDENCE, ctx.expiresAt)).to.equal(ctx.digest);
      expect(await ctx.zrp.requestDigestOf(REQ)).to.equal(ctx.digest);
      expect(await ctx.zrp.requestDigestOf(REQ2)).to.equal(ethers.ZeroHash);
    });

    it('reverts when the request on chain differs from the one reviewed (officer, docket, scope or expiry)', async () => {
      const ctx = await requested({ scope: Scope.CURRENT_RESIDENCE });
      const variants = [
        { officer: ctx.spare.address, docketHash: DOCKET, scopeMask: Scope.CURRENT_RESIDENCE, expiresAt: ctx.expiresAt },
        { officer: ctx.officer.address, docketHash: commitment('other docket'), scopeMask: Scope.CURRENT_RESIDENCE, expiresAt: ctx.expiresAt },
        { officer: ctx.officer.address, docketHash: DOCKET, scopeMask: Scope.ALL, expiresAt: ctx.expiresAt },
        { officer: ctx.officer.address, docketHash: DOCKET, scopeMask: Scope.CURRENT_RESIDENCE, expiresAt: ctx.expiresAt + 1 },
      ];
      for (const v of variants) {
        await expect(ctx.zrp.connect(ctx.supervisor).decide(REQ, requestDigest(v), true, Scope.CURRENT_RESIDENCE, 0))
          .to.be.revertedWithCustomError(ctx.zrp, 'RequestMismatch')
          .withArgs(REQ, ctx.digest);
      }
      // Denials are pinned too.
      await expect(ctx.zrp.connect(ctx.supervisor).decide(REQ, requestDigest(variants[0]), false, 0, 0))
        .to.be.revertedWithCustomError(ctx.zrp, 'RequestMismatch');
      expect(await ctx.zrp.statusOf(REQ)).to.equal(AccessStatus.PENDING);
    });
  });

  describe('a grant lives only while its officer holds the role', () => {
    it("a revoked officer's request can be denied but not approved", async () => {
      const ctx = await requested();
      await ctx.registry.revokeRole(ctx.officer.address);
      await expect(ctx.zrp.connect(ctx.supervisor).decide(REQ, ctx.digest, true, Scope.ALL, 0))
        .to.be.revertedWithCustomError(ctx.zrp, 'OfficerNotActive')
        .withArgs(REQ, ctx.officer.address);
      await expect(ctx.zrp.connect(ctx.supervisor).decide(REQ, ctx.digest, false, 0, 0))
        .to.emit(ctx.zrp, 'AccessDecided');
    });

    it('an officer moved to another institution is not active for its old request', async () => {
      const ctx = await requested();
      await ctx.registry.revokeRole(ctx.officer.address);
      await ctx.registry.grantRole(ctx.officer.address, Role.ZRP_OFFICER, INST.zrpBulawayo, Level.INVESTIGATIVE);
      await expect(ctx.zrp.connect(ctx.supervisor).decide(REQ, ctx.digest, true, Scope.ALL, 0))
        .to.be.revertedWithCustomError(ctx.zrp, 'OfficerNotActive');
    });

    it('revoking the officer suspends an approved grant; a supervisor or the admin can still revoke it for good', async () => {
      const ctx = await approved();
      await ctx.registry.revokeRole(ctx.officer.address);
      expect(await ctx.zrp.isAccessActive(REQ, Scope.ALL)).to.equal(false);
      await expect(ctx.zrp.connect(ctx.supervisor).extend(REQ, ctx.expiresAt + DAY))
        .to.be.revertedWithCustomError(ctx.zrp, 'AccessNotActive')
        .withArgs(REQ);
      await expect(ctx.zrp.connect(ctx.supervisor).revoke(REQ)).to.emit(ctx.zrp, 'AccessRevoked');
      // Re-instating the officer does not bring a revoked grant back.
      await ctx.registry.grantRole(ctx.officer.address, Role.ZRP_OFFICER, INST.zrp, Level.INVESTIGATIVE);
      expect(await ctx.zrp.isAccessActive(REQ, Scope.ALL)).to.equal(false);
    });
  });

  describe('emergency pause', () => {
    it('isAccessActive fails closed while paused, and answers again after unpause', async () => {
      const ctx = await approved();
      expect(await ctx.zrp.isAccessActive(REQ, Scope.ALL)).to.equal(true);
      await ctx.registry.pause();
      expect(await ctx.zrp.isAccessActive(REQ, Scope.ALL)).to.equal(false);
      expect(await ctx.zrp.statusOf(REQ)).to.equal(AccessStatus.APPROVED);
      await ctx.registry.unpause();
      expect(await ctx.zrp.isAccessActive(REQ, Scope.ALL)).to.equal(true);
    });

    it('revoke works while paused, by a supervisor or by the admin', async () => {
      const ctx = await approved();
      await ctx.zrp.connect(ctx.officer).requestAccess(REQ2, DOCKET, Scope.ALL, ctx.expiresAt);
      await ctx.zrp.connect(ctx.supervisor).decide(REQ2, await ctx.zrp.requestDigestOf(REQ2), true, Scope.ALL, 0);
      await ctx.registry.pause();
      await expect(ctx.zrp.connect(ctx.supervisor).revoke(REQ)).to.emit(ctx.zrp, 'AccessRevoked').withArgs(REQ, ctx.supervisor.address);
      await expect(ctx.zrp.revoke(REQ2)).to.emit(ctx.zrp, 'AccessRevoked').withArgs(REQ2, ctx.admin.address);
      await ctx.registry.unpause();
      expect(await ctx.zrp.isAccessActive(REQ, Scope.ALL)).to.equal(false);
      expect(await ctx.zrp.isAccessActive(REQ2, Scope.ALL)).to.equal(false);
    });
  });

  it('returns NONE and zeros for an unknown request', async () => {
    const { zrp } = await loadFixture(suiteFixture);
    expect(await zrp.statusOf(REQ2)).to.equal(AccessStatus.NONE);
    expect(await zrp.isAccessActive(REQ2, Scope.ALL)).to.equal(false);
    expect((await zrp.grantOf(REQ2)).officer).to.equal(ethers.ZeroAddress);
  });
});
