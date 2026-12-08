const fs = require('fs');
const path = require('path');
const { expect } = require('chai');
const { ethers } = require('hardhat');
const { loadFixture } = require('@nomicfoundation/hardhat-network-helpers');
const { Role, suiteFixture, utf8Key } = require('./helpers');

const REPO = path.join(__dirname, '..', '..');
const MERKLE_FIXTURES = path.join(REPO, 'tests', 'fixtures', 'merkle');
const CHAIN_JS = path.join(REPO, 'public', 'assets', 'js', 'chain');

/** Sorted-pair parent, exactly OpenZeppelin's Hashes.commutativeKeccak256. */
function hashPair(a, b) {
  const [low, high] = BigInt(a) <= BigInt(b) ? [a, b] : [b, a];
  return ethers.keccak256(ethers.concat([low, high]));
}

/** An independent §8 tree: sorted pairs, odd node promoted unchanged, one-leaf root = leaf. */
function buildTree(leaves) {
  const levels = [leaves.map((l) => l.toLowerCase())];
  while (levels[levels.length - 1].length > 1) {
    const level = levels[levels.length - 1];
    const next = [];
    for (let i = 0; i < level.length; i += 2) {
      next.push(i + 1 < level.length ? hashPair(level[i], level[i + 1]) : level[i]);
    }
    levels.push(next);
  }
  const proof = (index) => {
    const out = [];
    let i = index;
    for (let d = 0; d < levels.length - 1; d += 1) {
      const sibling = i % 2 === 0 ? i + 1 : i - 1;
      if (sibling < levels[d].length) out.push(levels[d][sibling]);
      i = Math.floor(i / 2);
    }
    return out;
  };
  return { root: levels[levels.length - 1][0], levels, proof };
}

function loadTreeFixtures() {
  if (!fs.existsSync(MERKLE_FIXTURES)) return [];
  return fs.readdirSync(MERKLE_FIXTURES)
    .filter((f) => /^tree-.*\.json$/.test(f))
    .sort()
    .map((f) => ({ file: f, ...JSON.parse(fs.readFileSync(path.join(MERKLE_FIXTURES, f), 'utf8')) }));
}

function loadInvalidFixture() {
  const file = path.join(MERKLE_FIXTURES, 'invalid.json');
  return fs.existsSync(file) ? JSON.parse(fs.readFileSync(file, 'utf8')) : { cases: [] };
}

const leavesOf = (n, tag = 'entry') => Array.from({ length: n }, (_, i) => utf8Key(`${tag}:${i}`));

describe('AuditAnchor', () => {
  describe('anchorBatch', () => {
    it('starts at sequence 1 with no batches', async () => {
      const { audit, registry } = await loadFixture(suiteFixture);
      expect(await audit.registry()).to.equal(await registry.getAddress());
      expect(await audit.nextSeq()).to.equal(1);
      expect(await audit.batchCount()).to.equal(0);
    });

    it('anchors a root for a contiguous range, with exact event args', async () => {
      const { audit, admin } = await loadFixture(suiteFixture);
      const tree = buildTree(leavesOf(5));
      const tx = audit.connect(admin).anchorBatch(tree.root, 1, 5, 5);
      await expect(tx).to.emit(audit, 'BatchAnchored').withArgs(tree.root, 0, 1, 5, 5);
      const receipt = await (await tx).wait();
      const block = await ethers.provider.getBlock(receipt.blockNumber);
      const batch = await audit.batchOf(tree.root);
      expect(batch.fromSeq).to.equal(1);
      expect(batch.toSeq).to.equal(5);
      expect(batch.count).to.equal(5);
      expect(batch.index).to.equal(0);
      expect(batch.anchoredAt).to.equal(block.timestamp);
      expect(batch.blockNumber).to.equal(receipt.blockNumber);
      expect(batch.anchoredBy).to.equal(admin.address);
      expect(batch.voided).to.equal(false);
      expect(await audit.isAnchored(tree.root)).to.equal(true);
      expect(await audit.rootAt(0)).to.equal(tree.root);
      expect(await audit.nextSeq()).to.equal(6);

      const second = buildTree(leavesOf(1, 'second'));
      await expect(audit.anchorBatch(second.root, 6, 6, 1)).to.emit(audit, 'BatchAnchored').withArgs(second.root, 1, 6, 6, 1);
      expect(await audit.batchCount()).to.equal(2);
    });

    it('lets a dedicated ISSUER anchor, and nobody else but the admin', async () => {
      const { audit, registry, spare, auditor, landlordA, outsider } = await loadFixture(suiteFixture);
      await registry.grantRole(spare.address, Role.ISSUER, ethers.ZeroHash, 0);
      await expect(audit.connect(spare).anchorBatch(utf8Key('r1'), 1, 1, 1)).to.emit(audit, 'BatchAnchored');
      for (const caller of [auditor, landlordA, outsider]) {
        await expect(audit.connect(caller).anchorBatch(utf8Key('r2'), 2, 2, 1))
          .to.be.revertedWithCustomError(audit, 'NotIssuer')
          .withArgs(caller.address);
      }
    });

    it('enforces contiguous sequence ranges', async () => {
      const { audit } = await loadFixture(suiteFixture);
      await expect(audit.anchorBatch(utf8Key('r'), 2, 3, 2))
        .to.be.revertedWithCustomError(audit, 'NonContiguousBatch')
        .withArgs(1, 2);
      await audit.anchorBatch(utf8Key('r'), 1, 10, 10);
      await expect(audit.anchorBatch(utf8Key('gap'), 12, 12, 1))
        .to.be.revertedWithCustomError(audit, 'NonContiguousBatch')
        .withArgs(11, 12);
      await expect(audit.anchorBatch(utf8Key('overlap'), 10, 12, 3))
        .to.be.revertedWithCustomError(audit, 'NonContiguousBatch')
        .withArgs(11, 10);
    });

    it('caps a batch at MAX_BATCH_SIZE entries, so one rogue batch cannot jump the sequence far', async () => {
      const { audit } = await loadFixture(suiteFixture);
      expect(await audit.MAX_BATCH_SIZE()).to.equal(10000);
      await expect(audit.anchorBatch(utf8Key('huge'), 1, 0xffffffff, 0xffffffff))
        .to.be.revertedWithCustomError(audit, 'InvalidBatchRange')
        .withArgs(1, 0xffffffff, 0xffffffff);
      await expect(audit.anchorBatch(utf8Key('big'), 1, 10001, 10001))
        .to.be.revertedWithCustomError(audit, 'InvalidBatchRange')
        .withArgs(1, 10001, 10001);
      await expect(audit.anchorBatch(utf8Key('max'), 1, 10000, 10000)).to.emit(audit, 'BatchAnchored');
      expect(await audit.nextSeq()).to.equal(10001);
    });

    it('rejects a reversed range, a wrong count, a zero root and a root anchored twice', async () => {
      const { audit } = await loadFixture(suiteFixture);
      await expect(audit.anchorBatch(utf8Key('r'), 1, 0, 0))
        .to.be.revertedWithCustomError(audit, 'InvalidBatchRange')
        .withArgs(1, 0, 0);
      await expect(audit.anchorBatch(utf8Key('r'), 1, 4, 5))
        .to.be.revertedWithCustomError(audit, 'InvalidBatchRange')
        .withArgs(1, 4, 5);
      await expect(audit.anchorBatch(ethers.ZeroHash, 1, 1, 1)).to.be.revertedWithCustomError(audit, 'ZeroValue');
      await audit.anchorBatch(utf8Key('r'), 1, 1, 1);
      await expect(audit.anchorBatch(utf8Key('r'), 2, 2, 1))
        .to.be.revertedWithCustomError(audit, 'RootAlreadyAnchored')
        .withArgs(utf8Key('r'));
      await expect(audit.rootAt(1)).to.be.reverted;
    });
  });

  describe('voidBatch (incident response after an ISSUER key compromise)', () => {
    async function rogueBatch() {
      const ctx = await loadFixture(suiteFixture);
      await ctx.registry.grantRole(ctx.spare.address, Role.ISSUER, ethers.ZeroHash, 0);
      const rogue = buildTree(leavesOf(4, 'rogue'));
      await ctx.audit.connect(ctx.spare).anchorBatch(rogue.root, 1, 4, 4);
      return { ...ctx, rogue };
    }

    it('flags a batch of a since-revoked key: verifyEntry refuses it, history stays, the sequence continues', async () => {
      const ctx = await rogueBatch();
      const { audit, rogue } = ctx;
      expect(await audit.verifyEntry(rogue.levels[0][0], rogue.proof(0), rogue.root)).to.equal(true);
      await ctx.registry.revokeRole(ctx.spare.address);
      await expect(audit.voidBatch(rogue.root))
        .to.emit(audit, 'BatchVoided')
        .withArgs(rogue.root, ctx.spare.address, ctx.admin.address);
      expect(await audit.verifyEntry(rogue.levels[0][0], rogue.proof(0), rogue.root)).to.equal(false);
      const batch = await audit.batchOf(rogue.root);
      expect(batch.voided).to.equal(true);
      expect(batch.fromSeq).to.equal(1);
      expect(await audit.isAnchored(rogue.root)).to.equal(true);
      expect(await audit.nextSeq()).to.equal(5);
      // The range is never anchored again, and the root can never be re-used.
      await expect(audit.anchorBatch(utf8Key('real 1..4'), 1, 4, 4))
        .to.be.revertedWithCustomError(audit, 'NonContiguousBatch')
        .withArgs(5, 1);
      await expect(audit.anchorBatch(rogue.root, 5, 8, 4))
        .to.be.revertedWithCustomError(audit, 'RootAlreadyAnchored');
      await expect(audit.voidBatch(rogue.root))
        .to.be.revertedWithCustomError(audit, 'BatchAlreadyVoided')
        .withArgs(rogue.root);
      // The batching job numbers new leaves from nextSeq.
      await expect(audit.anchorBatch(utf8Key('real 5..9'), 5, 9, 5)).to.emit(audit, 'BatchAnchored');
    });

    it("never voids a batch whose anchoring key still holds issuer rights (the admin's own batches included)", async () => {
      const ctx = await rogueBatch();
      await expect(ctx.audit.voidBatch(ctx.rogue.root))
        .to.be.revertedWithCustomError(ctx.audit, 'AnchorerStillIssuer')
        .withArgs(ctx.rogue.root, ctx.spare.address);
      const own = utf8Key('admin batch');
      await ctx.audit.anchorBatch(own, 5, 5, 1);
      await expect(ctx.audit.voidBatch(own))
        .to.be.revertedWithCustomError(ctx.audit, 'AnchorerStillIssuer')
        .withArgs(own, ctx.admin.address);
    });

    it('is admin only, refuses an unknown root, and works while paused', async () => {
      const ctx = await rogueBatch();
      await ctx.registry.revokeRole(ctx.spare.address);
      for (const caller of [ctx.spare, ctx.auditor, ctx.outsider]) {
        await expect(ctx.audit.connect(caller).voidBatch(ctx.rogue.root))
          .to.be.revertedWithCustomError(ctx.audit, 'NotAdmin')
          .withArgs(caller.address);
      }
      await expect(ctx.audit.voidBatch(utf8Key('never anchored')))
        .to.be.revertedWithCustomError(ctx.audit, 'UnknownBatch')
        .withArgs(utf8Key('never anchored'));
      await ctx.registry.pause();
      await expect(ctx.audit.voidBatch(ctx.rogue.root)).to.emit(ctx.audit, 'BatchVoided');
    });
  });

  describe('verifyEntry (TC33)', () => {
    it('TC33: every entry of an anchored batch proves membership; an unanchored root never does', async () => {
      const { audit } = await loadFixture(suiteFixture);
      let seq = 1;
      for (const n of [1, 2, 3, 5, 8, 9]) {
        const leaves = leavesOf(n, `size${n}`);
        const tree = buildTree(leaves);
        for (let i = 0; i < n; i += 1) {
          expect(await audit.verifyEntry(leaves[i], tree.proof(i), tree.root)).to.equal(false);
        }
        await audit.anchorBatch(tree.root, seq, seq + n - 1, n);
        seq += n;
        for (let i = 0; i < n; i += 1) {
          expect(await audit.verifyEntry(leaves[i], tree.proof(i), tree.root)).to.equal(true);
        }
      }
    });

    it('TC33: a tampered entry, a deliberately invalid proof and a proof against the wrong root all fail', async () => {
      const { audit } = await loadFixture(suiteFixture);
      const leaves = leavesOf(6);
      const tree = buildTree(leaves);
      const other = buildTree(leavesOf(6, 'other'));
      await audit.anchorBatch(tree.root, 1, 6, 6);
      await audit.anchorBatch(other.root, 7, 12, 6);

      const tampered = utf8Key('entry:2 (edited in SQL)');
      expect(await audit.verifyEntry(tampered, tree.proof(2), tree.root)).to.equal(false);
      const badProof = [...tree.proof(2)];
      badProof[0] = utf8Key('forged sibling');
      expect(await audit.verifyEntry(leaves[2], badProof, tree.root)).to.equal(false);
      expect(await audit.verifyEntry(leaves[2], tree.proof(3), tree.root)).to.equal(false);
      expect(await audit.verifyEntry(leaves[2], tree.proof(2), other.root)).to.equal(false);
      expect(await audit.verifyEntry(leaves[2], [], tree.root)).to.equal(false);
      expect(await audit.verifyEntry(leaves[2], tree.proof(2), tree.root)).to.equal(true);
    });
  });

  describe('shared fixtures (tests/fixtures/merkle, written by the canonical serialiser)', () => {
    const trees = loadTreeFixtures();
    const invalid = loadInvalidFixture();

    it('are present', () => {
      expect(trees.length, 'tests/fixtures/merkle/tree-*.json').to.be.greaterThan(0);
      expect(invalid.cases.length, 'tests/fixtures/merkle/invalid.json').to.be.greaterThan(0);
    });

    it('agree with an independent JS rebuild of the §8 tree (root, levels and proofs)', () => {
      for (const t of trees) {
        const rebuilt = buildTree(t.leaves);
        expect(rebuilt.root, t.file).to.equal(t.root.toLowerCase());
        if (t.levels) {
          expect(rebuilt.levels, t.file).to.deep.equal(t.levels.map((l) => l.map((h) => h.toLowerCase())));
        }
        t.leaves.forEach((_, i) => {
          expect(rebuilt.proof(i), `${t.file} proof ${i}`).to.deep.equal(t.proofs[i].map((h) => h.toLowerCase()));
        });
      }
    });

    it('OpenZeppelin MerkleProof (AuditAnchor.verifyEntry) accepts every fixture proof once its root is anchored', async () => {
      const { audit } = await loadFixture(suiteFixture);
      let seq = 1;
      const anchored = new Set();
      for (const t of trees) {
        const root = t.root.toLowerCase();
        expect(await audit.verifyEntry(t.leaves[0], t.proofs[0], root), `${t.file} before anchoring`).to.equal(false);
        if (!anchored.has(root)) {
          await audit.anchorBatch(root, seq, seq + t.leaves.length - 1, t.leaves.length);
          seq += t.leaves.length;
          anchored.add(root);
        }
        for (let i = 0; i < t.leaves.length; i += 1) {
          expect(await audit.verifyEntry(t.leaves[i], t.proofs[i], root), `${t.file} leaf ${i}`).to.equal(true);
        }
      }

      for (const c of invalid.cases) {
        expect(await audit.verifyEntry(c.leaf, c.proof, c.root), c.name).to.equal(c.valid);
      }
    });

    it('TC33 end to end: audit entries canonicalised in JS verify on chain, and an entry edited afterwards does not', async function endToEnd() {
      const audited = trees.find((t) => Array.isArray(t.entries));
      let canonical;
      let merkle;
      try {
        // eslint-disable-next-line global-require, import/no-dynamic-require
        canonical = require(path.join(CHAIN_JS, 'canonical.js'));
        // eslint-disable-next-line global-require, import/no-dynamic-require
        merkle = require(path.join(CHAIN_JS, 'merkle.js'));
      } catch (e) {
        canonical = null;
      }
      if (!audited || !canonical || typeof canonical.hashRecord !== 'function' || !merkle || !merkle.MerkleTree) {
        this.skip();
      }
      const keccak = (bytes) => ethers.keccak256(bytes);
      const leaves = audited.entries.map((entry) => canonical.hashRecord(entry, keccak));
      expect(leaves).to.deep.equal(audited.leaves.map((l) => l.toLowerCase()));
      const tree = merkle.MerkleTree.fromLeaves(leaves, keccak);
      expect(tree.root()).to.equal(audited.root.toLowerCase());

      const { audit } = await loadFixture(suiteFixture);
      await audit.anchorBatch(tree.root(), 1, leaves.length, leaves.length);
      for (let i = 0; i < leaves.length; i += 1) {
        expect(await audit.verifyEntry(leaves[i], tree.proof(i), tree.root())).to.equal(true);
      }
      // An administrator edits entry 1 directly in SQL: its recomputed leaf no longer proves membership.
      const edited = { ...audited.entries[1], outcome: audited.entries[1].outcome === 'success' ? 'denied' : 'success' };
      const editedLeaf = canonical.hashRecord(edited, keccak);
      expect(editedLeaf).to.not.equal(leaves[1]);
      expect(await audit.verifyEntry(editedLeaf, tree.proof(1), tree.root())).to.equal(false);
    });
  });
});
