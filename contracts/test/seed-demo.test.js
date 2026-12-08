/**
 * scripts/seed-demo.js: executes a demo seed plan (docs/CHAIN-ARCHITECTURE.md §13) with the development
 * wallets, stops cleanly on the first unexpected revert with a decoded reason, resumes a plan, treats a
 * role already held as done, and refuses a plan for another chain instance or a non-development signer.
 * The plans here are small synthetic ones; bin/chain-seed-plan.php builds the real plan (PHPUnit covers it).
 */
const hre = require('hardhat');
const { expect } = require('chai');
const { loadFixture } = require('@nomicfoundation/hardhat-network-helpers');
const { deployAll } = require('../scripts/deploy');
const { devWallets } = require('../scripts/dev-accounts');
const {
  SeedError, describeRevert, executePlan, revertData, summarise,
} = require('../scripts/seed-demo');

const { ethers } = hre;
const Role = {
  COUNCIL: 3, LANDLORD: 4, TENANT: 5, INSTITUTION: 6,
};
const utf8Key = (s) => ethers.keccak256(ethers.toUtf8Bytes(s));
const INST = utf8Key('potvms:institution:5b0a7c64-2b1e-4d1f-9a83-0c2f7a1d9e02');
const PROPERTY = utf8Key('potvms:property:5b0a7c64-2b1e-4d1f-9a83-0c2f7a1d9e10');
const STAND = utf8Key('potvms:stand:STAND 1 SEED');
const CONTENT = utf8Key('test-commitment:seed');

async function fixture() {
  const deployment = await deployAll(hre);
  const wallets = devWallets(10, ethers.provider);
  const genesis = await ethers.provider.getBlock(0);
  const iface = Object.fromEntries(Object.entries(deployment.contracts).map(([n, c]) => [n, new ethers.Interface(c.abi)]));
  let n = 0;
  const step = (contract, fn, args, from, expectEvent) => {
    n += 1;
    return {
      step: n,
      anchorId: `anchor-${n}`,
      phase: 'test',
      action: fn,
      label: `${contract}.${fn}`,
      reference: null,
      contract,
      to: deployment.contracts[contract].address.toLowerCase(),
      function: fn,
      from: from.address.toLowerCase(),
      signer: `account ${wallets.indexOf(from)}`,
      signingPath: from === wallets[0] ? 'B' : 'A',
      data: iface[contract].encodeFunctionData(fn, args),
      expectEvent,
    };
  };
  const plan = (steps) => {
    const ordered = steps.map((s, i) => ({ ...s, step: i + 1 }));
    return {
      version: 1,
      planId: ethers.hexlify(ethers.randomBytes(16)),
      chainId: 1337,
      genesisHash: genesis.hash,
      plannedFor: genesis.timestamp,
      staleAfter: null,
      contracts: Object.fromEntries(Object.entries(deployment.contracts).map(([k, c]) => [k, c.address.toLowerCase()])),
      steps: ordered,
      skipped: [],
    };
  };
  return { deployment, wallets, genesis, step, plan, registry: await ethers.getContractAt('POTVMSRegistry', deployment.contracts.POTVMSRegistry.address) };
}

describe('seed-demo.js (plan executor)', () => {
  it('runs every step with the named wallet and checks the expected event', async () => {
    const ctx = await loadFixture(fixture);
    const [admin, , landlord] = ctx.wallets;
    const plan = ctx.plan([
      ctx.step('POTVMSRegistry', 'grantRole', [landlord.address, Role.LANDLORD, INST, 0], admin, 'RoleGranted'),
      ctx.step('PropertyAnchor', 'anchorProperty', [PROPERTY, STAND, CONTENT], landlord, 'PropertyAnchored'),
    ]);
    const saved = [];
    const result = await executePlan({ plan, deployment: ctx.deployment, provider: ethers.provider, wallets: ctx.wallets, save: (r) => saved.push(r) });

    expect(result.complete).to.equal(true);
    expect(result.results.map((r) => r.status)).to.deep.equal(['success', 'success']);
    expect(result.results.map((r) => r.anchorId)).to.deep.equal(['anchor-1', 'anchor-2']);
    const tx = await ethers.provider.getTransaction(result.results[1].txHash);
    expect(tx.from.toLowerCase()).to.equal(landlord.address.toLowerCase());
    expect(result.genesisHash).to.equal(ctx.genesis.hash.toLowerCase());
    expect(saved.length).to.be.greaterThan(0);
    expect(summarise(result).byAction).to.deep.equal({ grantRole: 1, anchorProperty: 1 });
  });

  it('stops on the first unexpected revert, decodes it, and sends nothing after it', async () => {
    const ctx = await loadFixture(fixture);
    const [admin, , landlord, , tenant] = ctx.wallets;
    const plan = ctx.plan([
      ctx.step('POTVMSRegistry', 'grantRole', [landlord.address, Role.LANDLORD, INST, 0], admin, 'RoleGranted'),
      ctx.step('PropertyAnchor', 'anchorProperty', [PROPERTY, STAND, CONTENT], landlord, 'PropertyAnchored'),
      // Only a COUNCIL may endorse: the landlord's attempt reverts with MissingRole.
      ctx.step('PropertyAnchor', 'endorseProperty', [PROPERTY, STAND, CONTENT], landlord, 'PropertyEndorsed'),
      ctx.step('POTVMSRegistry', 'grantRole', [tenant.address, Role.TENANT, ethers.ZeroHash, 0], admin, 'RoleGranted'),
    ]);
    const log = [];
    const result = await executePlan({ plan, deployment: ctx.deployment, provider: ethers.provider, wallets: ctx.wallets, log: (m) => log.push(m) });

    expect(result.complete).to.equal(false);
    expect(result.stoppedAt).to.equal(3);
    expect(result.results.map((r) => r.status)).to.deep.equal(['success', 'success', 'failed', 'not_run']);
    expect(result.results[2].revertName).to.equal('MissingRole');
    expect(result.results[2].revertReason).to.match(/^MissingRole\(caller=0x[0-9a-f]{40}, required=3\)$/);
    expect(result.results[2].txHash).to.equal(null);
    expect(log.join('\n')).to.contain('STOPPED at step 3 of 4');
    expect(Number(await ctx.registry.roleOf(tenant.address))).to.equal(0);
  });

  it('resumes a plan after the last successful step, and a role already held needs no transaction', async () => {
    const ctx = await loadFixture(fixture);
    const [admin, , landlord, , tenant] = ctx.wallets;
    const plan = ctx.plan([
      ctx.step('POTVMSRegistry', 'grantRole', [landlord.address, Role.LANDLORD, INST, 0], admin, 'RoleGranted'),
      ctx.step('PropertyAnchor', 'anchorProperty', [PROPERTY, STAND, CONTENT], landlord, 'PropertyAnchored'),
      ctx.step('POTVMSRegistry', 'grantRole', [tenant.address, Role.TENANT, ethers.ZeroHash, 0], admin, 'RoleGranted'),
    ]);
    await ctx.registry.connect(admin).pause();
    const first = await executePlan({ plan, deployment: ctx.deployment, provider: ethers.provider, wallets: ctx.wallets });
    expect(first.results.map((r) => r.status)).to.deep.equal(['failed', 'not_run', 'not_run']);
    expect(first.results[0].revertName).to.equal('Paused');

    await ctx.registry.connect(admin).unpause();
    // The tenant's role is granted by hand meanwhile: the plan records it as already done, with the
    // transaction that granted it (so --apply records it and the indexer checks it, review F10).
    const byHand = await (await ctx.registry.connect(admin).grantRole(tenant.address, Role.TENANT, ethers.ZeroHash, 0)).wait();
    const second = await executePlan({ plan, deployment: ctx.deployment, provider: ethers.provider, wallets: ctx.wallets, previous: first });
    expect(second.results.map((r) => r.status)).to.deep.equal(['success', 'success', 'already_done']);
    expect(second.results[2].txHash).to.equal(byHand.hash.toLowerCase());
    expect(second.results[2].blockNumber).to.equal(byHand.blockNumber);

    const third = await executePlan({ plan, deployment: ctx.deployment, provider: ethers.provider, wallets: ctx.wallets, previous: second });
    expect(third.results.map((r) => r.txHash)).to.deep.equal(second.results.map((r) => r.txHash));
    expect(third.complete).to.equal(true);
  });

  it('treats a role held with another access level or institution as a failed step, never as done (review F10)', async () => {
    const ctx = await loadFixture(fixture);
    const [admin, , , , , , verifier] = ctx.wallets;
    const CBZ = utf8Key('potvms:institution:5b0a7c64-2b1e-4d1f-9a83-0c2f7a1d9e04');
    const OTHER = utf8Key('potvms:institution:5b0a7c64-2b1e-4d1f-9a83-0c2f7a1d9e99');
    // The chain holds INSTITUTION at level 2 for CBZ; the plan wants INSTITUTION at level 1 for another institution.
    await (await ctx.registry.connect(admin).grantRole(verifier.address, Role.INSTITUTION, CBZ, 2)).wait();
    const plan = ctx.plan([ctx.step('POTVMSRegistry', 'grantRole', [verifier.address, Role.INSTITUTION, OTHER, 1], admin, 'RoleGranted')]);
    const log = [];
    const result = await executePlan({ plan, deployment: ctx.deployment, provider: ethers.provider, wallets: ctx.wallets, log: (m) => log.push(m) });

    expect(result.complete).to.equal(false);
    expect(result.results[0].status).to.equal('failed');
    expect(result.results[0].revertName).to.equal('role_mismatch');
    expect(result.results[0].txHash).to.equal(null);
    expect(result.results[0].revertReason).to.contain('access level 2').and.to.contain('access level 1');
    expect(log.join('\n')).to.contain('STOPPED at step 1 of 1');
    const member = await ctx.registry.memberOf(verifier.address);
    expect([Number(member.role), Number(member.accessLevel), member.institutionKey]).to.deep.equal([Role.INSTITUTION, 2, CBZ]);
  });

  it('finds revert data wherever ethers and Ganache put it, so Paused decodes (review F9)', async () => {
    const ctx = await loadFixture(fixture);
    const interfaces = Object.values(ctx.deployment.contracts).map((c) => new ethers.Interface(c.abi));
    const paused = new ethers.Interface(['error Paused()']).encodeErrorResult('Paused', []);
    // eth_estimateGas on Ganache: the data sits in error.data.result, wrapped by ethers in info.error.
    const estimate = { code: 'UNKNOWN_ERROR', info: { error: { code: -32000, message: 'VM Exception while processing transaction: revert', data: { hash: null, programCounter: 16, result: paused, reason: null, message: 'revert' } } } };
    const call = { code: 'CALL_EXCEPTION', data: paused };
    const nested = { error: { error: { body: JSON.stringify({ error: { data: paused } }) } } };
    for (const error of [estimate, call, nested]) {
      expect(revertData(error)).to.equal(paused);
      expect(describeRevert(revertData(error), interfaces).name).to.equal('Paused');
    }
    expect(revertData({ info: { error: { message: 'no data' } } })).to.equal(null);
    expect(describeRevert(revertData({}), interfaces).text).to.equal('reverted without data');
  });

  it('refuses another chain instance, a foreign signer or a contract that is not the deployed one', async () => {
    const ctx = await loadFixture(fixture);
    const [admin, , landlord] = ctx.wallets;
    const good = ctx.plan([ctx.step('POTVMSRegistry', 'grantRole', [landlord.address, Role.LANDLORD, INST, 0], admin, 'RoleGranted')]);
    const run = (plan) => executePlan({ plan, deployment: ctx.deployment, provider: ethers.provider, wallets: ctx.wallets });

    await expect(run({ ...good, genesisHash: ethers.ZeroHash })).to.be.rejectedWith(SeedError, /Ganache was restarted/);
    await expect(run({ ...good, chainId: 1 })).to.be.rejectedWith(SeedError, /plan is for chain 1/);
    const outsider = ethers.Wallet.createRandom();
    await expect(run({ ...good, steps: [{ ...good.steps[0], from: outsider.address.toLowerCase() }] }))
      .to.be.rejectedWith(SeedError, /not a development wallet/);
    await expect(run({ ...good, steps: [{ ...good.steps[0], to: outsider.address.toLowerCase() }] }))
      .to.be.rejectedWith(SeedError, /not the deployed contract/);
    expect(Number(await ctx.registry.roleOf(landlord.address))).to.equal(0);
  });
});
