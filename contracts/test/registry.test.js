const { expect } = require('chai');
const { ethers } = require('hardhat');
const { loadFixture } = require('@nomicfoundation/hardhat-network-helpers');
const {
  DEMO_ADDRESSES, INST, Level, Role, bareFixture, commitment, suiteFixture,
} = require('./helpers');

describe('POTVMSRegistry', () => {
  describe('deployment', () => {
    it('uses the public Ganache demo wallets for signers 0-9 (§10)', async () => {
      const { signers } = await loadFixture(bareFixture);
      expect(signers.slice(0, 10).map((s) => s.address)).to.deep.equal(DEMO_ADDRESSES);
    });

    it('makes the deployer the admin, PLATFORM_ADMIN with issuer rights', async () => {
      const { registry, signers } = await loadFixture(bareFixture);
      const [admin, other] = signers;
      expect(await registry.admin()).to.equal(admin.address);
      expect(await registry.roleOf(admin.address)).to.equal(Role.PLATFORM_ADMIN);
      expect(await registry.isAdmin(admin.address)).to.equal(true);
      expect(await registry.isIssuer(admin.address)).to.equal(true);
      expect(await registry.isAdmin(other.address)).to.equal(false);
      expect(await registry.pendingAdmin()).to.equal(ethers.ZeroAddress);
      expect(await registry.paused()).to.equal(false);
    });

    it('announces the first admin with events', async () => {
      const factory = await ethers.getContractFactory('POTVMSRegistry');
      const registry = await factory.deploy();
      const [admin] = await ethers.getSigners();
      const tx = registry.deploymentTransaction();
      await expect(tx).to.emit(registry, 'AdminTransferred').withArgs(ethers.ZeroAddress, admin.address);
      await expect(tx).to.emit(registry, 'RoleGranted').withArgs(admin.address, Role.PLATFORM_ADMIN, ethers.ZeroHash, 0);
    });

    it('exposes the access-level constants of POTVMS.md §4.3', async () => {
      const { registry } = await loadFixture(bareFixture);
      expect(await registry.LEVEL_NONE()).to.equal(0);
      expect(await registry.LEVEL_VALIDITY()).to.equal(1);
      expect(await registry.LEVEL_CONFIRMATION()).to.equal(2);
      expect(await registry.LEVEL_INVESTIGATIVE()).to.equal(3);
      expect(await registry.LEVEL_OVERSIGHT()).to.equal(4);
    });
  });

  describe('grantRole', () => {
    it('grants a role with its institution and access level, and emits RoleGranted', async () => {
      const { registry, signers } = await loadFixture(bareFixture);
      const verifier = signers[6];
      await expect(registry.grantRole(verifier.address, Role.INSTITUTION, INST.cbz, Level.CONFIRMATION))
        .to.emit(registry, 'RoleGranted')
        .withArgs(verifier.address, Role.INSTITUTION, INST.cbz, Level.CONFIRMATION);
      expect(await registry.roleOf(verifier.address)).to.equal(Role.INSTITUTION);
      expect(await registry.accessLevelOf(verifier.address)).to.equal(Level.CONFIRMATION);
      expect(await registry.institutionOf(verifier.address)).to.equal(INST.cbz);
      const member = await registry.memberOf(verifier.address);
      expect(member.role).to.equal(Role.INSTITUTION);
      expect(member.accessLevel).to.equal(Level.CONFIRMATION);
      expect(member.institutionKey).to.equal(INST.cbz);
      expect(await registry.hasRole(verifier.address, Role.INSTITUTION)).to.equal(true);
      expect(await registry.hasRole(verifier.address, Role.AUDITOR)).to.equal(false);
      expect(await registry.isIssuer(verifier.address)).to.equal(false);
    });

    it('reverts for a non-admin caller (NotAdmin)', async () => {
      const { registry, signers } = await loadFixture(bareFixture);
      const [, council, landlord] = signers;
      await expect(registry.connect(council).grantRole(landlord.address, Role.LANDLORD, INST.kopje, 0))
        .to.be.revertedWithCustomError(registry, 'NotAdmin')
        .withArgs(council.address);
    });

    it('a role holder cannot grant roles either (only the admin)', async () => {
      const { registry, landlordA, outsider } = await loadFixture(suiteFixture);
      await expect(registry.connect(landlordA).grantRole(outsider.address, Role.TENANT, ethers.ZeroHash, 0))
        .to.be.revertedWithCustomError(registry, 'NotAdmin')
        .withArgs(landlordA.address);
    });

    it('rejects the zero address', async () => {
      const { registry } = await loadFixture(bareFixture);
      await expect(registry.grantRole(ethers.ZeroAddress, Role.TENANT, ethers.ZeroHash, 0))
        .to.be.revertedWithCustomError(registry, 'ZeroAddress');
    });

    it('rejects NONE and PLATFORM_ADMIN (the admin moves only by hand-over)', async () => {
      const { registry, signers } = await loadFixture(bareFixture);
      await expect(registry.grantRole(signers[1].address, Role.NONE, ethers.ZeroHash, 0))
        .to.be.revertedWithCustomError(registry, 'InvalidRole')
        .withArgs(Role.NONE);
      await expect(registry.grantRole(signers[1].address, Role.PLATFORM_ADMIN, ethers.ZeroHash, 0))
        .to.be.revertedWithCustomError(registry, 'InvalidRole')
        .withArgs(Role.PLATFORM_ADMIN);
    });

    it('holds one role per address', async () => {
      const { registry, tenantA, admin } = await loadFixture(suiteFixture);
      await expect(registry.grantRole(tenantA.address, Role.LANDLORD, INST.kopje, 0))
        .to.be.revertedWithCustomError(registry, 'RoleAlreadyAssigned')
        .withArgs(tenantA.address, Role.TENANT);
      await expect(registry.grantRole(admin.address, Role.ISSUER, ethers.ZeroHash, 0))
        .to.be.revertedWithCustomError(registry, 'RoleAlreadyAssigned')
        .withArgs(admin.address, Role.PLATFORM_ADMIN);
    });

    it('enforces the access level of each role (mirrors PHP roleFits)', async () => {
      const { registry, signers } = await loadFixture(bareFixture);
      const a = signers[10].address;
      const cases = [
        [Role.INSTITUTION, INST.cbz, Level.NONE],
        [Role.INSTITUTION, INST.cbz, Level.INVESTIGATIVE],
        [Role.INSTITUTION, INST.cbz, Level.OVERSIGHT],
        [Role.ZRP_OFFICER, INST.zrp, Level.CONFIRMATION],
        [Role.ZRP_SUPERVISOR, INST.zrp, Level.OVERSIGHT],
        [Role.AUDITOR, INST.oversight, Level.INVESTIGATIVE],
        [Role.LANDLORD, INST.kopje, Level.VALIDITY],
        [Role.COUNCIL, INST.council, Level.VALIDITY],
        [Role.TENANT, ethers.ZeroHash, Level.VALIDITY],
        [Role.ISSUER, ethers.ZeroHash, 5],
      ];
      for (const [role, inst, level] of cases) {
        await expect(registry.grantRole(a, role, inst, level))
          .to.be.revertedWithCustomError(registry, 'InvalidAccessLevel')
          .withArgs(role, level);
      }
    });

    it('accepts every valid role shape', async () => {
      const { registry, signers } = await loadFixture(bareFixture);
      const ok = [
        [Role.ISSUER, ethers.ZeroHash, Level.NONE],
        [Role.COUNCIL, INST.council, Level.NONE],
        [Role.LANDLORD, INST.kopje, Level.NONE],
        [Role.TENANT, ethers.ZeroHash, Level.NONE],
        [Role.INSTITUTION, INST.cbz, Level.VALIDITY],
        [Role.INSTITUTION, INST.cbz, Level.CONFIRMATION],
        [Role.ZRP_OFFICER, INST.zrp, Level.INVESTIGATIVE],
        [Role.ZRP_SUPERVISOR, INST.zrp, Level.INVESTIGATIVE],
        [Role.AUDITOR, INST.oversight, Level.OVERSIGHT],
      ];
      for (let i = 0; i < ok.length; i += 1) {
        const [role, inst, level] = ok[i];
        const account = signers[i + 1].address;
        await registry.grantRole(account, role, inst, level);
        expect(await registry.roleOf(account)).to.equal(role);
      }
      expect(await registry.isIssuer(signers[1].address)).to.equal(true);
    });

    it('requires an institution for institution-bound roles and forbids one for TENANT and ISSUER', async () => {
      const { registry, signers } = await loadFixture(bareFixture);
      const a = signers[10].address;
      await expect(registry.grantRole(a, Role.LANDLORD, ethers.ZeroHash, 0))
        .to.be.revertedWithCustomError(registry, 'InvalidInstitution')
        .withArgs(Role.LANDLORD, ethers.ZeroHash);
      await expect(registry.grantRole(a, Role.ZRP_OFFICER, ethers.ZeroHash, Level.INVESTIGATIVE))
        .to.be.revertedWithCustomError(registry, 'InvalidInstitution')
        .withArgs(Role.ZRP_OFFICER, ethers.ZeroHash);
      await expect(registry.grantRole(a, Role.TENANT, INST.kopje, 0))
        .to.be.revertedWithCustomError(registry, 'InvalidInstitution')
        .withArgs(Role.TENANT, INST.kopje);
      await expect(registry.grantRole(a, Role.ISSUER, INST.kopje, 0))
        .to.be.revertedWithCustomError(registry, 'InvalidInstitution')
        .withArgs(Role.ISSUER, INST.kopje);
    });

    it('hasRole(NONE) is never true, even for an address without a role', async () => {
      const { registry, outsider } = await loadFixture(suiteFixture);
      expect(await registry.hasRole(outsider.address, Role.NONE)).to.equal(false);
      expect(await registry.roleOf(outsider.address)).to.equal(Role.NONE);
    });
  });

  describe('revokeRole', () => {
    it('revokes a role and emits RoleRevoked', async () => {
      const { registry, officer } = await loadFixture(suiteFixture);
      await expect(registry.revokeRole(officer.address))
        .to.emit(registry, 'RoleRevoked')
        .withArgs(officer.address, Role.ZRP_OFFICER, INST.zrp);
      expect(await registry.roleOf(officer.address)).to.equal(Role.NONE);
      expect(await registry.institutionOf(officer.address)).to.equal(ethers.ZeroHash);
      expect(await registry.accessLevelOf(officer.address)).to.equal(0);
    });

    it('reverts for a non-admin, for an address without a role, and for the admin itself', async () => {
      const { registry, admin, officer, supervisor, outsider } = await loadFixture(suiteFixture);
      await expect(registry.connect(supervisor).revokeRole(officer.address))
        .to.be.revertedWithCustomError(registry, 'NotAdmin')
        .withArgs(supervisor.address);
      await expect(registry.revokeRole(outsider.address))
        .to.be.revertedWithCustomError(registry, 'NoRoleAssigned')
        .withArgs(outsider.address);
      await expect(registry.revokeRole(admin.address))
        .to.be.revertedWithCustomError(registry, 'CannotRevokeAdmin')
        .withArgs(admin.address);
    });

    it('lets the address be granted a different role afterwards', async () => {
      const { registry, officer } = await loadFixture(suiteFixture);
      await registry.revokeRole(officer.address);
      await registry.grantRole(officer.address, Role.ZRP_SUPERVISOR, INST.zrp, Level.INVESTIGATIVE);
      expect(await registry.roleOf(officer.address)).to.equal(Role.ZRP_SUPERVISOR);
    });
  });

  describe('two-step admin hand-over', () => {
    it('moves PLATFORM_ADMIN only when the nominee accepts', async () => {
      const { registry, admin, outsider } = await loadFixture(suiteFixture);
      await expect(registry.transferAdmin(outsider.address))
        .to.emit(registry, 'AdminTransferStarted')
        .withArgs(admin.address, outsider.address);
      expect(await registry.pendingAdmin()).to.equal(outsider.address);
      expect(await registry.admin()).to.equal(admin.address);

      const tx = registry.connect(outsider).acceptAdmin();
      await expect(tx).to.emit(registry, 'AdminTransferred').withArgs(admin.address, outsider.address);
      await expect(tx).to.emit(registry, 'RoleRevoked').withArgs(admin.address, Role.PLATFORM_ADMIN, ethers.ZeroHash);
      await expect(tx).to.emit(registry, 'RoleGranted').withArgs(outsider.address, Role.PLATFORM_ADMIN, ethers.ZeroHash, 0);

      expect(await registry.admin()).to.equal(outsider.address);
      expect(await registry.pendingAdmin()).to.equal(ethers.ZeroAddress);
      expect(await registry.roleOf(admin.address)).to.equal(Role.NONE);
      expect(await registry.roleOf(outsider.address)).to.equal(Role.PLATFORM_ADMIN);
      expect(await registry.isIssuer(admin.address)).to.equal(false);
      await expect(registry.connect(admin).pause()).to.be.revertedWithCustomError(registry, 'NotAdmin');
      await registry.connect(outsider).pause();
    });

    it('rejects a non-admin nominator, the admin as nominee, and a nominee that holds a role', async () => {
      const { registry, admin, tenantA, outsider } = await loadFixture(suiteFixture);
      await expect(registry.connect(tenantA).transferAdmin(outsider.address))
        .to.be.revertedWithCustomError(registry, 'NotAdmin')
        .withArgs(tenantA.address);
      await expect(registry.transferAdmin(admin.address))
        .to.be.revertedWithCustomError(registry, 'InvalidNominee')
        .withArgs(admin.address);
      await expect(registry.transferAdmin(tenantA.address))
        .to.be.revertedWithCustomError(registry, 'RoleAlreadyAssigned')
        .withArgs(tenantA.address, Role.TENANT);
    });

    it('only the nominee can accept, and a cancelled nomination cannot be accepted', async () => {
      const { registry, admin, outsider, spare } = await loadFixture(suiteFixture);
      await expect(registry.connect(outsider).acceptAdmin())
        .to.be.revertedWithCustomError(registry, 'NotPendingAdmin')
        .withArgs(outsider.address);
      await registry.transferAdmin(outsider.address);
      await expect(registry.connect(spare).acceptAdmin())
        .to.be.revertedWithCustomError(registry, 'NotPendingAdmin')
        .withArgs(spare.address);
      await expect(registry.transferAdmin(ethers.ZeroAddress))
        .to.emit(registry, 'AdminTransferStarted')
        .withArgs(admin.address, ethers.ZeroAddress);
      await expect(registry.connect(outsider).acceptAdmin())
        .to.be.revertedWithCustomError(registry, 'NotPendingAdmin')
        .withArgs(outsider.address);
    });

    it('refuses acceptance by a nominee that was granted a role in the meantime', async () => {
      const { registry, outsider } = await loadFixture(suiteFixture);
      await registry.transferAdmin(outsider.address);
      await registry.grantRole(outsider.address, Role.TENANT, ethers.ZeroHash, 0);
      await expect(registry.connect(outsider).acceptAdmin())
        .to.be.revertedWithCustomError(registry, 'RoleAlreadyAssigned')
        .withArgs(outsider.address, Role.TENANT);
    });
  });

  describe('pause', () => {
    it('pauses and unpauses (admin only) with events', async () => {
      const { registry, admin, council } = await loadFixture(suiteFixture);
      await expect(registry.connect(council).pause())
        .to.be.revertedWithCustomError(registry, 'NotAdmin')
        .withArgs(council.address);
      await expect(registry.pause()).to.emit(registry, 'RegistryPaused').withArgs(admin.address);
      expect(await registry.paused()).to.equal(true);
      await expect(registry.pause()).to.be.revertedWithCustomError(registry, 'Paused');
      await expect(registry.connect(council).unpause())
        .to.be.revertedWithCustomError(registry, 'NotAdmin')
        .withArgs(council.address);
      await expect(registry.unpause()).to.emit(registry, 'RegistryUnpaused').withArgs(admin.address);
      expect(await registry.paused()).to.equal(false);
      await expect(registry.unpause()).to.be.revertedWithCustomError(registry, 'NotPaused');
    });
  });

  describe('sealImports (§2 C10: the import door closes for good)', () => {
    it('starts open; the admin seals it once, with an event; it never reopens', async () => {
      const { registry, signers } = await loadFixture(bareFixture);
      const [admin] = signers;
      expect(await registry.importsSealed()).to.equal(false);
      await expect(registry.sealImports()).to.emit(registry, 'ImportsSealed').withArgs(admin.address);
      expect(await registry.importsSealed()).to.equal(true);
      await expect(registry.sealImports()).to.be.revertedWithCustomError(registry, 'AlreadySealed');
      // No function can reopen it: the only write touching the flag is sealImports.
      const writers = registry.interface.fragments
        .filter((f) => f.type === 'function' && !['view', 'pure'].includes(f.stateMutability))
        .map((f) => f.name);
      expect(writers.filter((n) => /import/i.test(n))).to.deep.equal(['sealImports']);
    });

    it('is admin only, and allowed while paused (incident response)', async () => {
      const { registry, signers } = await loadFixture(bareFixture);
      const other = signers[1];
      await expect(registry.connect(other).sealImports())
        .to.be.revertedWithCustomError(registry, 'NotAdmin')
        .withArgs(other.address);
      await registry.pause();
      await expect(registry.sealImports()).to.emit(registry, 'ImportsSealed');
    });
  });

  describe('institution commitments', () => {
    it('anchors and re-commits an institution commitment (admin only)', async () => {
      const { registry, council } = await loadFixture(suiteFixture);
      const first = commitment('institution:zrp:v1');
      const second = commitment('institution:zrp:v2');
      await expect(registry.commitInstitution(INST.zrp, first))
        .to.emit(registry, 'InstitutionCommitted')
        .withArgs(INST.zrp, ethers.ZeroHash, first);
      await expect(registry.commitInstitution(INST.zrp, second))
        .to.emit(registry, 'InstitutionCommitted')
        .withArgs(INST.zrp, first, second);
      expect(await registry.institutionCommitment(INST.zrp)).to.equal(second);
      await expect(registry.connect(council).commitInstitution(INST.zrp, first))
        .to.be.revertedWithCustomError(registry, 'NotAdmin')
        .withArgs(council.address);
    });

    it('rejects a zero key or commitment', async () => {
      const { registry } = await loadFixture(suiteFixture);
      await expect(registry.commitInstitution(ethers.ZeroHash, commitment('x')))
        .to.be.revertedWithCustomError(registry, 'ZeroValue');
      await expect(registry.commitInstitution(INST.zrp, ethers.ZeroHash))
        .to.be.revertedWithCustomError(registry, 'ZeroValue');
    });
  });
});
