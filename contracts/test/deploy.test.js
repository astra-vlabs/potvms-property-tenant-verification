const fs = require('fs');
const os = require('os');
const path = require('path');
const { expect } = require('chai');
const hre = require('hardhat');
const {
  CONTRACT_NAMES, DEFAULT_OUT, DEV_CHAIN_ID, Role, assertChainAllowed, deployAll, writeDeployment,
} = require('../scripts/deploy');

const { ethers } = hre;

describe('scripts/deploy.js', () => {
  it('refuses any chain id but 1337 unless ALLOW_PRODUCTION_CHAIN=1', () => {
    expect(() => assertChainAllowed(1337n, {})).to.not.throw();
    expect(() => assertChainAllowed(1n, {})).to.throw(/Refusing to deploy to chain id 1/);
    expect(() => assertChainAllowed(31337n, { ALLOW_PRODUCTION_CHAIN: 'yes' })).to.throw(/ALLOW_PRODUCTION_CHAIN=1/);
    expect(() => assertChainAllowed(11155111n, { ALLOW_PRODUCTION_CHAIN: '1' })).to.not.throw();
    expect(DEV_CHAIN_ID).to.equal(1337n);
  });

  it('writes to storage/chain/deployment.json by default', () => {
    expect(path.relative(path.join(__dirname, '..', '..'), DEFAULT_OUT).split(path.sep)).to.deep.equal(['storage', 'chain', 'deployment.json']);
  });

  it('deploys the six contracts in dependency order, wired, and describes them for deployment.json', async () => {
    const log = [];
    const [deployer, issuer] = await ethers.getSigners();
    const deployment = await deployAll(hre, { env: { ISSUER_ADDRESS: issuer.address }, log: (m) => log.push(m) });

    expect(Object.keys(deployment)).to.deep.equal(['chainId', 'genesisHash', 'deployBlock', 'deployedAt', 'deployer', 'contracts']);
    expect(deployment.chainId).to.equal(1337);
    expect(deployment.genesisHash).to.equal((await ethers.provider.getBlock(0)).hash);
    expect(deployment.deployBlock).to.be.a('number').and.to.be.greaterThan(0);
    expect(new Date(deployment.deployedAt).toISOString()).to.equal(deployment.deployedAt);
    expect(deployment.deployer).to.equal(deployer.address);
    expect(deployment.deployer).to.equal('0x90F8bf6A479f320ead074411a4B0e7944Ea8c9C1');
    expect(Object.keys(deployment.contracts)).to.deep.equal(CONTRACT_NAMES);
    for (const name of CONTRACT_NAMES) {
      expect(ethers.isAddress(deployment.contracts[name].address), name).to.equal(true);
      expect(deployment.contracts[name].abi, name).to.be.an('array').that.is.not.empty;
    }
    expect(log[0]).to.match(/DEVELOPMENT CHAIN 1337/);

    const at = (name) => ethers.getContractAt(name, deployment.contracts[name].address);
    const registry = await at('POTVMSRegistry');
    const registryAddress = deployment.contracts.POTVMSRegistry.address;
    for (const name of CONTRACT_NAMES.slice(1)) {
      expect(await (await at(name)).registry(), name).to.equal(registryAddress);
    }
    expect(await (await at('TenancyAttestation')).properties()).to.equal(deployment.contracts.PropertyAnchor.address);
    expect(await (await at('CertificateRegistry')).tenancies()).to.equal(deployment.contracts.TenancyAttestation.address);
    expect(await registry.roleOf(deployer.address)).to.equal(Role.PLATFORM_ADMIN);
    expect(await registry.isIssuer(deployer.address)).to.equal(true);
    expect(await registry.roleOf(issuer.address)).to.equal(Role.ISSUER);
    expect(await registry.importsSealed()).to.equal(false);
  });

  it('SEAL_IMPORTS=1 seals the import functions right after deployment', async () => {
    const log = [];
    const deployment = await deployAll(hre, { env: { SEAL_IMPORTS: '1' }, log: (m) => log.push(m) });
    const registry = await ethers.getContractAt('POTVMSRegistry', deployment.contracts.POTVMSRegistry.address);
    expect(await registry.importsSealed()).to.equal(true);
    expect(log.some((m) => /Sealed the import functions/.test(m))).to.equal(true);
  });

  it('writes pretty JSON with LF line endings', async () => {
    const out = path.join(fs.mkdtempSync(path.join(os.tmpdir(), 'potvms-deploy-')), 'nested', 'deployment.json');
    const written = writeDeployment({ chainId: 1337, contracts: {} }, out);
    const text = fs.readFileSync(written, 'utf8');
    expect(text).to.equal('{\n  "chainId": 1337,\n  "contracts": {}\n}\n');
    expect(text).to.not.include('\r');
  });
});
