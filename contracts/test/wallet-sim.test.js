/**
 * contracts/scripts/wallet-sim.js, the MetaMask stand-in of the end-to-end runs (docs/CHAIN-E2E.md), against a
 * REAL development chain: Ganache behind the dev-chain guard (bridge/scripts/dev-chain.js, accounts locked), with
 * POTVMSRegistry deployed on it, and a stand-in POTVMS app that answers GET /chain/anchors/{id}, the record page's
 * chain-action markup, POST /chain/anchors/{id}/tx and the wallet binding endpoints the way the real app does.
 *
 * It must: sign exactly the offered {to, data} with value 0 as the offer's linked wallet; send it through the guard
 * as a wallet extension (so evm_* stays out of its reach); decode a revert in the preflight and send nothing; with
 * --force let the chain mine the revert and decode it; post the hash with the session cookie and the CSRF token;
 * personal_sign the binding challenge exactly; and refuse any signer but the ten public development accounts and
 * any chain but 1337.
 */
const { expect } = require('chai');
const fs = require('fs');
const http = require('http');
const os = require('os');
const path = require('path');
const { ethers } = require('ethers');
const hre = require('hardhat');
const sim = require('../scripts/wallet-sim');
const { devWallets } = require('../scripts/dev-accounts');

const GANACHE = path.join(__dirname, '..', '..', 'bridge', 'node_modules', 'ganache', 'package.json');
const COOKIE = 'POTVMSSESSID=wallet-sim-test';
const CSRF = 'c'.repeat(64);

/** A stand-in POTVMS app: records what the wallet reported, and checks the session like the kernel would. */
function fakeApp() {
  const seen = { posts: [], anchors: {}, page: '', nonce: 'ab'.repeat(32), message: '' };
  const server = http.createServer((req, res) => {
    let body = '';
    req.on('data', (c) => { body += c; });
    req.on('end', () => {
      const send = (status, obj, type = 'application/json') => {
        res.writeHead(status, { 'content-type': type });
        res.end(type === 'application/json' ? JSON.stringify(obj) : obj);
      };
      if (req.headers.cookie !== COOKIE) {
        send(302, {}, 'text/plain');
        return;
      }
      const form = Object.fromEntries(new URLSearchParams(body));
      if (req.method === 'POST' && (form._token !== CSRF || req.headers['x-csrf-token'] !== CSRF)) {
        send(419, { error: 'csrf' });
        return;
      }
      let m;
      if (req.method === 'GET' && req.url === '/landlord/properties/p1') {
        send(200, seen.page, 'text/html');
      } else if (req.method === 'GET' && (m = /^\/chain\/anchors\/([\w-]+)$/.exec(req.url))) {
        const anchor = seen.anchors[m[1]];
        send(anchor ? 200 : 404, anchor || {});
      } else if (req.method === 'POST' && (m = /^\/chain\/anchors\/([\w-]+)\/tx$/.exec(req.url))) {
        seen.posts.push({ anchor: m[1], tx_hash: form.tx_hash, accept: req.headers.accept });
        send(200, { id: m[1], status: 'submitted', stage: 'pending', tx_hash: form.tx_hash, offer: null });
      } else if (req.method === 'POST' && req.url === '/account/wallet/nonce') {
        seen.message = `POTVMS wallet binding\nAddress: ${form.address}\nChain ID: 1337\nNonce: ${seen.nonce}\nIssued: now\nExpires: soon`;
        send(200, { nonce: seen.nonce, message: seen.message, address: form.address, chain_id: 1337 });
      } else if (req.method === 'POST' && req.url === '/account/wallet') {
        const signer = ethers.verifyMessage(seen.message, form.signature).toLowerCase();
        send(signer === form.address && form.nonce === seen.nonce ? 200 : 422, { ok: signer === form.address, outcome: 'bound', signer });
      } else {
        send(404, {});
      }
    });
  });
  return { server, seen };
}

function capture() {
  let out = '';
  let err = '';
  return {
    stdout: { write: (s) => { out += s; } },
    stderr: { write: (s) => { err += s; } },
    json: () => JSON.parse(out.trim().split('\n').pop()),
    log: () => err,
  };
}

describe('wallet-sim: the MetaMask stand-in (docs/CHAIN-E2E.md)', function () {
  this.timeout(120000);
  let dev;
  let app;
  let appUrl;
  let registry;
  let provider;
  let dir;
  let deployment;

  before(async function () {
    // eslint-disable-next-line no-underscore-dangle
    if (!fs.existsSync(GANACHE) || hre.__SOLIDITY_COVERAGE_RUNNING) {
      this.skip();
    }
    // eslint-disable-next-line global-require
    const { startDevChain } = require('../../bridge/scripts/dev-chain');
    dev = await startDevChain({ port: 0 });
    provider = new ethers.JsonRpcProvider(dev.url, 1337, { staticNetwork: true, cacheTimeout: -1 });
    const [admin] = devWallets(1, provider);
    const artifact = await hre.artifacts.readArtifact('POTVMSRegistry');
    registry = await new ethers.ContractFactory(artifact.abi, artifact.bytecode, admin).deploy();
    await registry.waitForDeployment();
    dir = fs.mkdtempSync(path.join(os.tmpdir(), 'wallet-sim-'));
    deployment = path.join(dir, 'deployment.json');
    fs.writeFileSync(deployment, JSON.stringify({ chainId: 1337, contracts: { POTVMSRegistry: { address: await registry.getAddress(), abi: artifact.abi } } }));
    const fake = fakeApp();
    app = fake;
    await new Promise((resolve) => { fake.server.listen(0, '127.0.0.1', resolve); });
    appUrl = `http://127.0.0.1:${fake.server.address().port}`;
  });

  after(async () => {
    if (app) await new Promise((resolve) => { app.server.close(resolve); });
    if (provider) provider.destroy();
    if (dev) await dev.close();
    if (dir) fs.rmSync(dir, { recursive: true, force: true });
  });

  const session = JSON.stringify({ cookie: 'POTVMSSESSID', session: 'wallet-sim-test', csrf: CSRF });
  const commit = (n) => registry.interface.encodeFunctionData('commitInstitution', [ethers.id(`institution-${n}`), ethers.id(`commitment-${n}`)]);
  const run = async (args) => {
    const io = capture();
    const code = await sim.main([...args, `--app=${appUrl}`, `--rpc=${dev.url}`, `--deployment=${deployment}`, `--session=${session}`], io);
    return { code, json: io.json(), log: io.log() };
  };

  it('lists the ten §10 development accounts', async () => {
    const io = capture();
    expect(await sim.main(['accounts'], io)).to.equal(0);
    const { accounts } = io.json();
    expect(accounts).to.have.length(10);
    expect(accounts[4]).to.include({ address: '0xd03ea8624c8c5987235048901fb614fdca89b117', demo_account: 'tendai@potvms.test' });
  });

  it('signs exactly the offered call (value 0) as the linked wallet and posts the hash with the session and CSRF token', async () => {
    const to = (await registry.getAddress()).toLowerCase();
    const data = commit(1);
    app.seen.anchors.a1 = { id: 'a1', action: 'commit_institution', stage: 'signing', offer: { to, data, from: devWallets(1)[0].address.toLowerCase(), chain_id: 1337 } };
    const { code, json } = await run(['sign', '--anchor=a1']);
    expect(code).to.equal(0);
    expect(json).to.include({ ok: true, sent: true, anchor: 'a1' });
    expect(json.preflight.ok).to.equal(true);
    expect(json.receipt.status).to.equal('success');
    const tx = await provider.getTransaction(json.tx_hash);
    expect(tx.from.toLowerCase()).to.equal(devWallets(1)[0].address.toLowerCase());
    expect(tx.to.toLowerCase()).to.equal(to);
    expect(tx.data).to.equal(data);
    expect(tx.value).to.equal(0n);
    expect(tx.chainId).to.equal(1337n);
    expect(app.seen.posts.pop()).to.deep.equal({ anchor: 'a1', tx_hash: json.tx_hash, accept: 'application/json' });
    expect(json.final.stage).to.equal('pending');
  });

  it('reads a page\'s [data-chain-action] markup as wallet.js does (escaped attributes, the error texts)', async () => {
    const to = (await registry.getAddress()).toLowerCase();
    const errors = JSON.stringify({ [registry.interface.getError('NotAdmin').selector]: { name: 'NotAdmin', text: 'Only the platform administrator may do this.' } });
    const esc = (s) => s.replace(/&/g, '&amp;').replace(/"/g, '&quot;');
    app.seen.page = `<main><section class="chain-action" data-chain-action data-chain-static data-chain-anchor="sample"></section>
      <section class="chain-action" aria-labelledby="x" data-chain-action
         data-chain-anchor="p1-anchor" data-chain-to="${to}" data-chain-data="${commit(2)}" data-chain-id="1337" data-chain-hex="0x539"
         data-chain-from="${devWallets(3)[2].address.toLowerCase()}" data-chain-stage="signing" data-chain-retryable="1"
         data-chain-errors="${esc(errors)}"></section></main>`;
    const actions = sim.parseChainActions(app.seen.page);
    expect(actions).to.have.length(1);
    expect(actions[0].errors).to.have.property(registry.interface.getError('NotAdmin').selector);
    // Landlord A's wallet (account 2) is not the registry admin: the preflight decodes the refusal in the page's
    // own words and nothing is sent or posted (exit 3).
    const nonce = await provider.getTransactionCount(devWallets(3)[2].address);
    const refused = await run(['sign', '--page=/landlord/properties/p1']);
    expect(refused.code).to.equal(3);
    expect(refused.json.sent).to.equal(false);
    expect(refused.json.preflight).to.include({ ok: false, reason: 'NotAdmin', text: 'Only the platform administrator may do this.' });
    expect(refused.json.preflight.revert.signature).to.match(/^NotAdmin\(caller=0x22d491bde2303f2f43325b2108d26f1eaba1e32b\)$/);
    expect(await provider.getTransactionCount(devWallets(3)[2].address)).to.equal(nonce);
    expect(app.seen.posts).to.have.length(0);
  });

  it('with --force lets the chain mine the revert, decodes it from the receipt, and reports nothing with --no-post', async () => {
    const to = (await registry.getAddress()).toLowerCase();
    app.seen.anchors.a3 = { id: 'a3', offer: { to, data: commit(3), from: devWallets(1)[0].address.toLowerCase(), chain_id: 1337 } };
    // As TC32 does it: another development account (the officer's) signs the step offered to someone else.
    const { code, json, log } = await run(['sign', '--anchor=a3', '--signer=7', '--force', '--no-post']);
    expect(code).to.equal(4);
    expect(json.signer).to.equal('0x28a8746e75304c0780e011bed21c72cd78cd535e');
    expect(json.receipt.status).to.equal('reverted');
    expect(json.receipt.revert.name).to.equal('NotAdmin');
    expect(log).to.match(/not the linked wallet/);
    expect(app.seen.posts).to.have.length(0);
  });

  it('personal_signs the binding challenge exactly as the server wrote it', async () => {
    const { code, json } = await run(['bind', '--account=4']);
    expect(code).to.equal(0);
    expect(json).to.include({ ok: true, outcome: 'bound', address: '0xd03ea8624c8c5987235048901fb614fdca89b117' });
    expect(json.body.signer).to.equal('0xd03ea8624c8c5987235048901fb614fdca89b117');
  });

  it('talks to the chain as a wallet extension: the guard keeps evm_* out of its reach', async () => {
    const rpc = sim.rpcClient(dev.url);
    expect(await rpc('eth_chainId')).to.equal('0x539');
    let refused = null;
    try {
      await rpc('evm_increaseTime', [60]);
    } catch (error) {
      refused = error;
    }
    expect(refused).to.not.equal(null);
    expect(refused.httpStatus).to.equal(403);
  });

  it('refuses a signer that is not a development account, and any chain but 1337', async () => {
    const to = (await registry.getAddress()).toLowerCase();
    app.seen.anchors.a4 = { id: 'a4', offer: { to, data: commit(4), from: ethers.Wallet.createRandom().address.toLowerCase(), chain_id: 1337 } };
    const stranger = await run(['sign', '--anchor=a4']).catch((error) => ({ error }));
    expect(stranger.error.message).to.match(/not one of the ten development accounts/);
    expect(() => sim.stepFrom({ offer: { to, data: '0x', chain_id: 5 } })).to.throw(/development chain 1337 only/);
    expect(() => sim.stepFrom({ id: 'x', offer: null })).to.throw(/offers nothing to sign/);

    // eslint-disable-next-line global-require
    const { startDevChain } = require('../../bridge/scripts/dev-chain');
    const other = await startDevChain({ port: 0, ganache: { chain: { chainId: 5 } } });
    try {
      let error = null;
      try {
        await sim.createProvider({ rpc: sim.rpcClient(other.url), wallet: devWallets(1)[0] });
      } catch (e) {
        error = e;
      }
      expect(error && error.message).to.match(/Refusing chain 5/);
    } finally {
      await other.close();
    }
  });
});
