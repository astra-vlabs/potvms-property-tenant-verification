const { expect } = require('chai');
const { ethers } = require('hardhat');
const { loadFixture } = require('@nomicfoundation/hardhat-network-helpers');
const {
  CertStatus, DAY, INST, Level, Role, Scope, activeTenancy, certificateKey, commitment, decide, endorsedProperty, propertyKey,
  propose, spaceKey, standHash, startAtNoon, suiteFixture, tenancyKey, utf8Key, zrpRequestKey,
} = require('./helpers');

/**
 * State-changing functions that stay available while paused, by design. They only ever WITHDRAW a
 * claim or a power, which is exactly what incident response needs before unpausing: revoke a
 * compromised key, rotate the admin, shut the import door, revoke a certificate or a ZRP grant, end
 * a tenancy, void a rogue audit batch. Everything that creates or extends a record is blocked.
 */
const ALLOWED_WHILE_PAUSED = {
  POTVMSRegistry: ['acceptAdmin', 'pause', 'revokeRole', 'sealImports', 'transferAdmin', 'unpause'],
  PropertyAnchor: [],
  TenancyAttestation: ['endTenancy'],
  CertificateRegistry: ['revokeCertificate'],
  AuditAnchor: ['voidBatch'],
  InvestigativeAccess: ['revoke'],
};

function stateChangingFunctions(contract) {
  return contract.interface.fragments
    .filter((f) => f.type === 'function' && !['view', 'pure'].includes(f.stateMutability))
    .map((f) => f.name)
    .sort();
}

describe('Emergency pause blocks every state-changing function that creates or extends a record', () => {
  async function pausedSuite() {
    const ctx = await loadFixture(suiteFixture);
    const today = await startAtNoon();
    const property = await endorsedProperty(ctx, { id: 'e1000000-0000-4000-8000-000000000001', stand: 'STAND 30 HATFIELD' });
    const proposal = await propose(ctx, { property, unitId: 'unit-1', start: today });
    const tenancy = await activeTenancy(ctx, { property, unitId: 'unit-2', start: today - 10 * DAY });
    const now = today + 12 * 3600;
    const cert = certificateKey('paused-token');
    await ctx.certificates.issueCertificate(cert, tenancy.key, commitment('c'), now, now + 30 * DAY);
    const req = zrpRequestKey('e1000000-0000-4000-8000-000000000002');
    await ctx.zrp.connect(ctx.officer).requestAccess(req, commitment('docket'), Scope.ALL, now + 10 * DAY);
    const grant = zrpRequestKey('e1000000-0000-4000-8000-000000000006');
    await ctx.zrp.connect(ctx.officer).requestAccess(grant, commitment('docket 2'), Scope.ALL, now + 10 * DAY);
    await decide(ctx, grant, true, Scope.ALL);
    // A rogue batch anchored by an ISSUER key that is then revoked (voidable).
    await ctx.registry.grantRole(ctx.spare.address, Role.ISSUER, ethers.ZeroHash, Level.NONE);
    const rogueRoot = utf8Key('rogue root');
    await ctx.audit.connect(ctx.spare).anchorBatch(rogueRoot, 1, 1, 1);
    await ctx.registry.revokeRole(ctx.spare.address);
    await ctx.registry.pause();
    return {
      ...ctx, today, now, property, proposal, tenancy, cert, req, grant, rogueRoot,
    };
  }

  /** Every blocked state-changing call of the suite, made by a caller that would otherwise be allowed. */
  function blockedCalls(ctx) {
    const {
      registry, properties, tenancies, certificates, audit, zrp, today, now, property, proposal, tenancy, req,
    } = ctx;
    const newProp = propertyKey('e1000000-0000-4000-8000-000000000009');
    return {
      POTVMSRegistry: {
        contract: registry,
        calls: {
          grantRole: () => registry.grantRole(ctx.outsider.address, Role.TENANT, ethers.ZeroHash, Level.NONE),
          commitInstitution: () => registry.commitInstitution(INST.zrp, commitment('inst')),
        },
      },
      PropertyAnchor: {
        contract: properties,
        calls: {
          anchorProperty: () => properties.connect(ctx.landlordA).anchorProperty(newProp, standHash('NEW'), commitment('p')),
          endorseProperty: () => properties.connect(ctx.council).endorseProperty(newProp, standHash('NEW'), commitment('p')),
          transferManagement: () => properties.connect(ctx.landlordA).transferManagement(property.key, ctx.landlordB.address),
          recommit: () => properties.connect(ctx.landlordA).recommit(property.key, property.standHash, commitment('p2'), false),
          importProperty: () => properties.importProperty(newProp, standHash('IMP'), commitment('p'), ethers.ZeroAddress, true),
        },
      },
      TenancyAttestation: {
        contract: tenancies,
        calls: {
          proposeTenancy: () => tenancies.connect(ctx.landlordA).proposeTenancy(
            tenancyKey('e1000000-0000-4000-8000-000000000003'), property.key, spaceKey(property.id, 'unit-3'),
            ctx.tenantA.address, commitment('t'), today, 0,
          ),
          confirmTenancy: () => tenancies.connect(ctx.tenantA).confirmTenancy(proposal.key, proposal.digest),
          rejectTenancy: () => tenancies.connect(ctx.tenantA).rejectTenancy(proposal.key, ethers.ZeroHash),
          recommit: () => tenancies.connect(ctx.landlordA).recommit(tenancy.key, commitment('t2'), 0),
          importTenancy: () => tenancies.importTenancy({
            key: tenancyKey('e1000000-0000-4000-8000-000000000004'),
            propertyKey: property.key,
            spaceKey: spaceKey(property.id, 'unit-4'),
            tenant: ethers.ZeroAddress,
            contentHash: commitment('t'),
            startDate: today,
            endDate: 0,
            endedAt: 0,
            endReason: 0,
          }),
        },
      },
      CertificateRegistry: {
        contract: certificates,
        calls: {
          issueCertificate: () => certificates.issueCertificate(certificateKey('another'), tenancy.key, commitment('c'), now, now + DAY),
          importCertificate: () => certificates.importCertificate(certificateKey('imp'), tenancy.key, commitment('c'), now, now + DAY, 0, 0),
        },
      },
      AuditAnchor: {
        contract: audit,
        calls: {
          anchorBatch: () => audit.anchorBatch(utf8Key('root'), 2, 2, 1),
        },
      },
      InvestigativeAccess: {
        contract: zrp,
        calls: {
          requestAccess: () => zrp.connect(ctx.officer).requestAccess(zrpRequestKey('e1000000-0000-4000-8000-000000000005'), commitment('d'), Scope.ALL, now + DAY),
          decide: () => decide(ctx, req, true, Scope.ALL),
          extend: () => zrp.connect(ctx.supervisor).extend(ctx.grant, now + 20 * DAY),
          expire: () => zrp.expire(req),
        },
      },
    };
  }

  it('every state-changing function of every contract is either blocked or on the documented allow-list', async () => {
    const ctx = await pausedSuite();
    for (const [name, { contract, calls }] of Object.entries(blockedCalls(ctx))) {
      const covered = [...Object.keys(calls), ...ALLOWED_WHILE_PAUSED[name]].sort();
      expect(covered, name).to.deep.equal(stateChangingFunctions(contract));
    }
  });

  it('each blocked one reverts with Paused while the registry is paused', async () => {
    const ctx = await pausedSuite();
    for (const [name, { contract, calls }] of Object.entries(blockedCalls(ctx))) {
      for (const [fn, call] of Object.entries(calls)) {
        await expect(call(), `${name}.${fn}`).to.be.revertedWithCustomError(contract, 'Paused');
      }
    }
  });

  it('the protective writes work while paused: end a tenancy, revoke a certificate and a grant, void a rogue batch, seal imports', async () => {
    const ctx = await pausedSuite();
    await expect(ctx.certificates.revokeCertificate(ctx.cert, 3)).to.emit(ctx.certificates, 'CertificateRevoked');
    await expect(ctx.zrp.connect(ctx.supervisor).revoke(ctx.grant)).to.emit(ctx.zrp, 'AccessRevoked');
    await expect(ctx.tenancies.connect(ctx.tenantA).endTenancy(ctx.tenancy.key, 2)).to.emit(ctx.tenancies, 'TenancyEnded');
    await expect(ctx.audit.voidBatch(ctx.rogueRoot)).to.emit(ctx.audit, 'BatchVoided');
    await expect(ctx.registry.sealImports()).to.emit(ctx.registry, 'ImportsSealed');
    const [status] = await ctx.certificates.verify(ctx.cert);
    expect(status).to.equal(CertStatus.REVOKED);
    expect(await ctx.tenancies.isActive(ctx.tenancy.key)).to.equal(false);
  });

  it('views keep answering while paused (public verification never stops); ZRP access fails closed', async () => {
    const ctx = await pausedSuite();
    const [status] = await ctx.certificates.verify(ctx.cert);
    expect(status).to.equal(CertStatus.VALID);
    expect(await ctx.tenancies.isActive(ctx.tenancy.key)).to.equal(true);
    expect(await ctx.properties.isEndorsed(ctx.property.key)).to.equal(true);
    expect(await ctx.zrp.isAccessActive(ctx.grant, Scope.ALL)).to.equal(false);
    expect(await ctx.audit.verifyEntry(utf8Key('x'), [], utf8Key('x'))).to.equal(false);
    await ctx.registry.unpause();
    expect(await ctx.zrp.isAccessActive(ctx.grant, Scope.ALL)).to.equal(true);
  });

  it('incident response still works while paused: revoke a key, hand over the admin', async () => {
    const ctx = await pausedSuite();
    await expect(ctx.registry.revokeRole(ctx.council.address)).to.emit(ctx.registry, 'RoleRevoked');
    await ctx.registry.transferAdmin(ctx.outsider.address);
    await ctx.registry.connect(ctx.outsider).acceptAdmin();
    await ctx.registry.connect(ctx.outsider).unpause();
    // After unpausing, the revoked council key can no longer endorse.
    await expect(ctx.properties.connect(ctx.council).endorseProperty(ctx.property.key, ctx.property.standHash, ctx.property.contentHash))
      .to.be.revertedWithCustomError(ctx.properties, 'MissingRole');
  });

  it('writes work again after unpause', async () => {
    const ctx = await pausedSuite();
    await ctx.registry.unpause();
    await expect(ctx.tenancies.connect(ctx.tenantA).confirmTenancy(ctx.proposal.key, ctx.proposal.digest))
      .to.emit(ctx.tenancies, 'TenancyConfirmed');
    await expect(decide(ctx, ctx.req, true, Scope.CURRENT_RESIDENCE)).to.emit(ctx.zrp, 'AccessDecided');
  });
});
