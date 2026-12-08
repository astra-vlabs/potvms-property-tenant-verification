const { expect } = require('chai');
const { ethers } = require('hardhat');
const { loadFixture } = require('@nomicfoundation/hardhat-network-helpers');
const {
  INST, Role, commitment, endorsedProperty, propertyKey, standHash, suiteFixture, txTime,
} = require('./helpers');

const PID = 'b1b2c3d4-0000-4000-8000-000000000001';
const PID2 = 'b1b2c3d4-0000-4000-8000-000000000002';

describe('PropertyAnchor', () => {
  async function anchored() {
    const ctx = await loadFixture(suiteFixture);
    const key = propertyKey(PID);
    const sh = standHash('Stand 4521 Avondale');
    await ctx.properties.connect(ctx.landlordA).anchorProperty(key, sh, commitment('p1'));
    return { ...ctx, key, sh };
  }

  describe('anchorProperty', () => {
    it('lets a LANDLORD anchor a property and become its manager', async () => {
      const { properties, landlordA } = await loadFixture(suiteFixture);
      const key = propertyKey(PID);
      const sh = standHash('STAND 4521 AVONDALE');
      const tx = properties.connect(landlordA).anchorProperty(key, sh, commitment('p1'));
      await expect(tx).to.emit(properties, 'PropertyAnchored').withArgs(key, sh, commitment('p1'), landlordA.address);
      const p = await properties.propertyOf(key);
      expect(p.standHash).to.equal(sh);
      expect(p.contentHash).to.equal(commitment('p1'));
      expect(p.manager).to.equal(landlordA.address);
      expect(p.anchoredAt).to.equal(await txTime(await tx));
      expect(p.imported).to.equal(false);
      expect(p.endorsedAt).to.equal(0);
      expect(await properties.exists(key)).to.equal(true);
      expect(await properties.isEndorsed(key)).to.equal(false);
      expect(await properties.managerOf(key)).to.equal(landlordA.address);
      expect(await properties.isManager(key, landlordA.address)).to.equal(true);
      expect(await properties.propertyOfStand(sh)).to.equal(key);
    });

    it('reverts for any caller without the LANDLORD role (non-manager anchor)', async () => {
      const { properties, council, tenantA, admin, outsider } = await loadFixture(suiteFixture);
      for (const caller of [council, tenantA, admin, outsider]) {
        await expect(properties.connect(caller).anchorProperty(propertyKey(PID), standHash('S1'), commitment('p1')))
          .to.be.revertedWithCustomError(properties, 'MissingRole')
          .withArgs(caller.address, Role.LANDLORD);
      }
    });

    it('rejects zero keys and hashes', async () => {
      const { properties, landlordA } = await loadFixture(suiteFixture);
      const z = ethers.ZeroHash;
      await expect(properties.connect(landlordA).anchorProperty(z, standHash('S1'), commitment('p1')))
        .to.be.revertedWithCustomError(properties, 'ZeroValue');
      await expect(properties.connect(landlordA).anchorProperty(propertyKey(PID), z, commitment('p1')))
        .to.be.revertedWithCustomError(properties, 'ZeroValue');
      await expect(properties.connect(landlordA).anchorProperty(propertyKey(PID), standHash('S1'), z))
        .to.be.revertedWithCustomError(properties, 'ZeroValue');
    });

    it('rejects a key that is already anchored and a stand that is already registered (duplicate detection)', async () => {
      const { properties, landlordA, landlordB, key, sh } = await anchored();
      await expect(properties.connect(landlordB).anchorProperty(key, standHash('Other'), commitment('p2')))
        .to.be.revertedWithCustomError(properties, 'PropertyExists')
        .withArgs(key);
      // The same stand typed differently normalises to the same unsalted stand hash (C4).
      const again = standHash('  stand   4521 avondale ');
      expect(again).to.equal(sh);
      await expect(properties.connect(landlordA).anchorProperty(propertyKey(PID2), again, commitment('p2')))
        .to.be.revertedWithCustomError(properties, 'StandAlreadyRegistered')
        .withArgs(sh, key);
    });
  });

  describe('endorseProperty', () => {
    it('lets a COUNCIL endorse a property', async () => {
      const { properties, council, key } = await anchored();
      const tx = properties.connect(council).endorseProperty(key, standHash('STAND 4521 AVONDALE'), commitment('p1'));
      await expect(tx).to.emit(properties, 'PropertyEndorsed').withArgs(key, council.address, commitment('p1'));
      const p = await properties.propertyOf(key);
      expect(p.endorsedBy).to.equal(council.address);
      expect(p.endorsedAt).to.equal(await txTime(await tx));
      expect(await properties.isEndorsed(key)).to.equal(true);
    });

    it('reverts for every non-council caller (non-council endorse)', async () => {
      const { properties, admin, landlordA, tenantA, verifier, key, sh } = await anchored();
      for (const caller of [admin, landlordA, tenantA, verifier]) {
        await expect(properties.connect(caller).endorseProperty(key, sh, commitment('p1')))
          .to.be.revertedWithCustomError(properties, 'MissingRole')
          .withArgs(caller.address, Role.COUNCIL);
      }
    });

    it('reverts for an unknown property and for a second endorsement', async () => {
      const { properties, council, key, sh } = await anchored();
      await expect(properties.connect(council).endorseProperty(propertyKey(PID2), sh, commitment('p1')))
        .to.be.revertedWithCustomError(properties, 'PropertyNotFound')
        .withArgs(propertyKey(PID2));
      await properties.connect(council).endorseProperty(key, sh, commitment('p1'));
      await expect(properties.connect(council).endorseProperty(key, sh, commitment('p1')))
        .to.be.revertedWithCustomError(properties, 'AlreadyEndorsed')
        .withArgs(key);
    });

    it('endorses only the stand and content the council reviewed (a re-commit in between reverts)', async () => {
      const { properties, council, landlordA, key, sh } = await anchored();
      await expect(properties.connect(council).endorseProperty(key, sh, commitment('other')))
        .to.be.revertedWithCustomError(properties, 'EndorsementMismatch')
        .withArgs(key, sh, commitment('p1'));
      await expect(properties.connect(council).endorseProperty(key, standHash('STAND 1 ELSEWHERE'), commitment('p1')))
        .to.be.revertedWithCustomError(properties, 'EndorsementMismatch')
        .withArgs(key, sh, commitment('p1'));
      expect(await properties.isEndorsed(key)).to.equal(false);
    });
  });

  describe('transferManagement', () => {
    it('lets the current manager hand over to another LANDLORD; the endorsement survives', async () => {
      const { properties, council, landlordA, landlordB, key, sh } = await anchored();
      await properties.connect(council).endorseProperty(key, sh, commitment('p1'));
      await expect(properties.connect(landlordA).transferManagement(key, landlordB.address))
        .to.emit(properties, 'ManagementTransferred')
        .withArgs(key, landlordA.address, landlordB.address);
      expect(await properties.managerOf(key)).to.equal(landlordB.address);
      expect(await properties.isManager(key, landlordA.address)).to.equal(false);
      expect(await properties.isEndorsed(key)).to.equal(true);
    });

    it('lets the admin transfer management', async () => {
      const { properties, landlordA, landlordB, key } = await anchored();
      await expect(properties.transferManagement(key, landlordB.address))
        .to.emit(properties, 'ManagementTransferred')
        .withArgs(key, landlordA.address, landlordB.address);
    });

    it('reverts for a caller that is neither the manager nor the admin', async () => {
      const { properties, landlordB, council, key } = await anchored();
      for (const caller of [landlordB, council]) {
        await expect(properties.connect(caller).transferManagement(key, landlordB.address))
          .to.be.revertedWithCustomError(properties, 'NotManager')
          .withArgs(key, caller.address);
      }
    });

    it('reverts for an unknown property, a non-landlord target and the same manager', async () => {
      const { properties, landlordA, tenantA, key } = await anchored();
      await expect(properties.connect(landlordA).transferManagement(propertyKey(PID2), landlordA.address))
        .to.be.revertedWithCustomError(properties, 'PropertyNotFound');
      await expect(properties.connect(landlordA).transferManagement(key, tenantA.address))
        .to.be.revertedWithCustomError(properties, 'InvalidManager')
        .withArgs(tenantA.address);
      await expect(properties.connect(landlordA).transferManagement(key, landlordA.address))
        .to.be.revertedWithCustomError(properties, 'InvalidManager')
        .withArgs(landlordA.address);
    });

    it('a manager whose LANDLORD role was revoked can no longer act', async () => {
      const { properties, registry, landlordA, landlordB, key } = await anchored();
      await registry.revokeRole(landlordA.address);
      expect(await properties.isManager(key, landlordA.address)).to.equal(false);
      await expect(properties.connect(landlordA).transferManagement(key, landlordB.address))
        .to.be.revertedWithCustomError(properties, 'NotManager');
    });
  });

  describe('recommit', () => {
    it('lets the manager re-commit an unendorsed property, including a stand correction', async () => {
      const { properties, landlordA, key, sh } = await anchored();
      const corrected = standHash('STAND 4512 AVONDALE');
      await expect(properties.connect(landlordA).recommit(key, corrected, commitment('p1v2'), false))
        .to.emit(properties, 'PropertyRecommitted')
        .withArgs(key, commitment('p1'), commitment('p1v2'), sh, corrected, false);
      expect(await properties.propertyOfStand(sh)).to.equal(ethers.ZeroHash);
      expect(await properties.propertyOfStand(corrected)).to.equal(key);
      const p = await properties.propertyOf(key);
      expect(p.contentHash).to.equal(commitment('p1v2'));
      expect(p.standHash).to.equal(corrected);
    });

    it('keeps the stand when the same stand hash is passed, and ignores a reset on an unendorsed property', async () => {
      const { properties, landlordA, key, sh } = await anchored();
      await expect(properties.connect(landlordA).recommit(key, sh, commitment('p1v2'), true))
        .to.emit(properties, 'PropertyRecommitted')
        .withArgs(key, commitment('p1'), commitment('p1v2'), sh, sh, false);
    });

    it('locks an endorsed property against its manager', async () => {
      const { properties, council, landlordA, key, sh } = await anchored();
      await properties.connect(council).endorseProperty(key, sh, commitment('p1'));
      await expect(properties.connect(landlordA).recommit(key, sh, commitment('p1v2'), true))
        .to.be.revertedWithCustomError(properties, 'EndorsedPropertyLocked')
        .withArgs(key);
    });

    it('lets the admin re-commit an endorsed property, keeping or resetting the endorsement', async () => {
      const { properties, council, key, sh } = await anchored();
      await properties.connect(council).endorseProperty(key, sh, commitment('p1'));
      // Locality / property type edit: the endorsement stays.
      await expect(properties.recommit(key, sh, commitment('p1v2'), false))
        .to.emit(properties, 'PropertyRecommitted')
        .withArgs(key, commitment('p1'), commitment('p1v2'), sh, sh, false);
      expect(await properties.isEndorsed(key)).to.equal(true);
      // Address / city edit: the endorsement resets and the council must endorse again.
      await expect(properties.recommit(key, sh, commitment('p1v3'), true))
        .to.emit(properties, 'PropertyRecommitted')
        .withArgs(key, commitment('p1v2'), commitment('p1v3'), sh, sh, true);
      expect(await properties.isEndorsed(key)).to.equal(false);
      const p = await properties.propertyOf(key);
      expect(p.endorsedBy).to.equal(ethers.ZeroAddress);
      await expect(properties.connect(council).endorseProperty(key, sh, commitment('p1v3')))
        .to.emit(properties, 'PropertyEndorsed')
        .withArgs(key, council.address, commitment('p1v3'));
    });

    it('locks the stand of an endorsed property, even for the admin', async () => {
      const { properties, council, key, sh } = await anchored();
      await properties.connect(council).endorseProperty(key, sh, commitment('p1'));
      await expect(properties.recommit(key, standHash('ELSEWHERE'), commitment('p1v2'), true))
        .to.be.revertedWithCustomError(properties, 'StandLocked')
        .withArgs(key);
    });

    it('rejects a stand that another property holds', async () => {
      const { properties, landlordA, key } = await anchored();
      const other = standHash('STAND 9 BELVEDERE');
      await properties.connect(landlordA).anchorProperty(propertyKey(PID2), other, commitment('p2'));
      await expect(properties.connect(landlordA).recommit(key, other, commitment('p1v2'), false))
        .to.be.revertedWithCustomError(properties, 'StandAlreadyRegistered')
        .withArgs(other, propertyKey(PID2));
    });

    it('reverts for a non-manager, an unknown property and zero hashes', async () => {
      const { properties, landlordB, landlordA, key, sh } = await anchored();
      await expect(properties.connect(landlordB).recommit(key, sh, commitment('x'), false))
        .to.be.revertedWithCustomError(properties, 'NotManager')
        .withArgs(key, landlordB.address);
      await expect(properties.connect(landlordA).recommit(propertyKey(PID2), sh, commitment('x'), false))
        .to.be.revertedWithCustomError(properties, 'PropertyNotFound');
      await expect(properties.connect(landlordA).recommit(key, ethers.ZeroHash, commitment('x'), false))
        .to.be.revertedWithCustomError(properties, 'ZeroValue');
      await expect(properties.connect(landlordA).recommit(key, sh, ethers.ZeroHash, false))
        .to.be.revertedWithCustomError(properties, 'ZeroValue');
    });
  });

  describe('importProperty (§2 C10)', () => {
    it('imports an endorsed property with a wallet-holding manager, flagged imported', async () => {
      const { properties, landlordA } = await loadFixture(suiteFixture);
      const key = propertyKey(PID);
      const sh = standHash('STAND 1 MILTON PARK');
      const tx = properties.importProperty(key, sh, commitment('imp'), landlordA.address, true);
      await expect(tx).to.emit(properties, 'PropertyImported').withArgs(key, sh, commitment('imp'), landlordA.address, true);
      await expect(tx).not.to.emit(properties, 'PropertyEndorsed');
      const p = await properties.propertyOf(key);
      expect(p.imported).to.equal(true);
      expect(p.endorsedAt).to.equal(await txTime(await tx));
      expect(p.endorsedBy).to.equal(ethers.ZeroAddress);
      expect(await properties.isManager(key, landlordA.address)).to.equal(true);
    });

    it('imports an unendorsed property whose landlord holds no wallet', async () => {
      const { properties } = await loadFixture(suiteFixture);
      const key = propertyKey(PID);
      await expect(properties.importProperty(key, standHash('S2'), commitment('imp'), ethers.ZeroAddress, false))
        .to.emit(properties, 'PropertyImported')
        .withArgs(key, standHash('S2'), commitment('imp'), ethers.ZeroAddress, false);
      expect(await properties.isEndorsed(key)).to.equal(false);
      expect(await properties.isManager(key, ethers.ZeroAddress)).to.equal(false);
    });

    it('does not bypass invariants: admin only, stand uniqueness, a LANDLORD manager, no zero values', async () => {
      const { properties, landlordA, tenantA, key, sh } = await anchored();
      await expect(properties.connect(landlordA).importProperty(propertyKey(PID2), standHash('S3'), commitment('i'), landlordA.address, true))
        .to.be.revertedWithCustomError(properties, 'NotAdmin')
        .withArgs(landlordA.address);
      await expect(properties.importProperty(propertyKey(PID2), sh, commitment('i'), landlordA.address, true))
        .to.be.revertedWithCustomError(properties, 'StandAlreadyRegistered')
        .withArgs(sh, key);
      await expect(properties.importProperty(key, standHash('S3'), commitment('i'), landlordA.address, true))
        .to.be.revertedWithCustomError(properties, 'PropertyExists')
        .withArgs(key);
      await expect(properties.importProperty(propertyKey(PID2), standHash('S3'), commitment('i'), tenantA.address, true))
        .to.be.revertedWithCustomError(properties, 'InvalidManager')
        .withArgs(tenantA.address);
      await expect(properties.importProperty(ethers.ZeroHash, standHash('S3'), commitment('i'), landlordA.address, true))
        .to.be.revertedWithCustomError(properties, 'ZeroValue');
      await expect(properties.importProperty(propertyKey(PID2), ethers.ZeroHash, commitment('i'), landlordA.address, true))
        .to.be.revertedWithCustomError(properties, 'ZeroValue');
      await expect(properties.importProperty(propertyKey(PID2), standHash('S3'), ethers.ZeroHash, landlordA.address, true))
        .to.be.revertedWithCustomError(properties, 'ZeroValue');
    });

    it('is closed for good once the registry seals imports', async () => {
      const { properties, registry, landlordA } = await loadFixture(suiteFixture);
      await registry.sealImports();
      await expect(properties.importProperty(propertyKey(PID), standHash('S5'), commitment('imp'), landlordA.address, true))
        .to.be.revertedWithCustomError(properties, 'ImportsSealed');
    });

    it('an imported property with no manager can be handed to a landlord by the admin', async () => {
      const { properties, landlordB } = await loadFixture(suiteFixture);
      const key = propertyKey(PID);
      await properties.importProperty(key, standHash('S4'), commitment('imp'), ethers.ZeroAddress, true);
      await expect(properties.transferManagement(key, landlordB.address))
        .to.emit(properties, 'ManagementTransferred')
        .withArgs(key, ethers.ZeroAddress, landlordB.address);
    });
  });

  describe('views', () => {
    it('return empty values for an unknown property', async () => {
      const { properties, landlordA } = await loadFixture(suiteFixture);
      const key = propertyKey(PID2);
      expect(await properties.exists(key)).to.equal(false);
      expect(await properties.isEndorsed(key)).to.equal(false);
      expect(await properties.managerOf(key)).to.equal(ethers.ZeroAddress);
      expect(await properties.isManager(key, landlordA.address)).to.equal(false);
      const p = await properties.propertyOf(key);
      expect(p.anchoredAt).to.equal(0);
    });

    it('endorsedProperty helper produces an endorsed property managed by landlord A', async () => {
      const ctx = await loadFixture(suiteFixture);
      const p = await endorsedProperty(ctx, { id: PID, stand: 'STAND 77 KOPJE' });
      expect(await ctx.properties.isEndorsed(p.key)).to.equal(true);
      expect(await ctx.properties.managerOf(p.key)).to.equal(ctx.landlordA.address);
      expect(await ctx.registry.institutionOf(ctx.landlordA.address)).to.equal(INST.kopje);
    });
  });
});
