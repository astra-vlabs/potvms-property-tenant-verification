/**
 * Deploys the six POTVMS contracts in dependency order and writes storage/chain/deployment.json
 * (docs/CHAIN-ARCHITECTURE.md §5). The PHP app, the bridge and the indexer read contract
 * addresses from that file and nowhere else.
 *
 *   npx hardhat run scripts/deploy.js --network ganache
 *
 * Order and wiring (constructor arguments, immutable references):
 *   1. POTVMSRegistry                      (the deployer becomes PLATFORM_ADMIN)
 *   2. PropertyAnchor(registry)
 *   3. TenancyAttestation(registry, propertyAnchor)
 *   4. CertificateRegistry(registry, tenancyAttestation)
 *   5. AuditAnchor(registry)
 *   6. InvestigativeAccess(registry)
 *
 * Roles: the registry holds exactly one role per address. The deployer is the PLATFORM_ADMIN, and
 * PLATFORM_ADMIN carries ISSUER rights (`isIssuer`), so the deployer can sign system anchors
 * (certificates, audit batches) as the bridge's account 0. A separate ISSUER address can be
 * granted with ISSUER_ADDRESS=0x... (e.g. a dedicated bridge key on a non-demo chain).
 *
 * Imports: the admin's import* functions (pre-chain history, §2 C10) stay open until
 * POTVMSRegistry.sealImports() closes them for good. The seed step seals them once the history is
 * loaded; a deployment that will never import anything should seal at once with SEAL_IMPORTS=1.
 *
 * Environment:
 *   ALLOW_PRODUCTION_CHAIN=1  allow a chain id other than 1337 (never with the public Ganache keys)
 *   DEPLOYMENT_OUT=<path>     write the deployment file somewhere else (default ../storage/chain/deployment.json)
 *   ISSUER_ADDRESS=0x...      additionally grant ISSUER to this address
 *   SEAL_IMPORTS=1            seal the import functions right after deployment (no pre-chain history)
 */
const fs = require('fs');
const path = require('path');

/** The development chain id (Ganache `--chain.chainId 1337`, and the in-process Hardhat network). */
const DEV_CHAIN_ID = 1337n;

/** Contract names in deployment order. */
const CONTRACT_NAMES = [
  'POTVMSRegistry',
  'PropertyAnchor',
  'TenancyAttestation',
  'CertificateRegistry',
  'AuditAnchor',
  'InvestigativeAccess',
];

/** POTVMSRegistry.Role values (enum order). */
const Role = {
  NONE: 0,
  PLATFORM_ADMIN: 1,
  ISSUER: 2,
  COUNCIL: 3,
  LANDLORD: 4,
  TENANT: 5,
  INSTITUTION: 6,
  ZRP_OFFICER: 7,
  ZRP_SUPERVISOR: 8,
  AUDITOR: 9,
};

const DEFAULT_OUT = path.join(__dirname, '..', '..', 'storage', 'chain', 'deployment.json');

/**
 * Refuses any chain but the development chain unless ALLOW_PRODUCTION_CHAIN=1.
 * @param {bigint} chainId
 * @param {NodeJS.ProcessEnv} env
 */
function assertChainAllowed(chainId, env = process.env) {
  if (BigInt(chainId) === DEV_CHAIN_ID) {
    return;
  }
  if (env.ALLOW_PRODUCTION_CHAIN === '1') {
    return;
  }
  throw new Error(
    `Refusing to deploy to chain id ${chainId}: only the development chain (${DEV_CHAIN_ID}) is allowed. `
      + 'Set ALLOW_PRODUCTION_CHAIN=1 to override, and never use the public Ganache keys outside chain 1337.',
  );
}

/**
 * Deploys and wires every contract.
 * @param {import('hardhat/types').HardhatRuntimeEnvironment} hre
 * @param {{ env?: NodeJS.ProcessEnv, log?: (msg: string) => void }} [options]
 * @returns {Promise<object>} the deployment description written to deployment.json
 */
async function deployAll(hre, options = {}) {
  const env = options.env || process.env;
  const log = options.log || (() => {});
  const { ethers, artifacts } = hre;

  const network = await ethers.provider.getNetwork();
  assertChainAllowed(network.chainId, env);
  if (network.chainId === DEV_CHAIN_ID) {
    log('=== DEVELOPMENT CHAIN 1337: public Ganache test keys, no real value. Never use in production. ===');
  }

  const [deployer] = await ethers.getSigners();
  const genesis = await ethers.provider.getBlock(0);

  const deployed = {};
  let deployBlock = null;
  const deploy = async (name, args) => {
    const factory = await ethers.getContractFactory(name, deployer);
    const contract = await factory.deploy(...args);
    await contract.waitForDeployment();
    const receipt = await contract.deploymentTransaction().wait();
    if (deployBlock === null) {
      deployBlock = receipt.blockNumber;
    }
    deployed[name] = contract;
    log(`${name.padEnd(20)} ${await contract.getAddress()}  (block ${receipt.blockNumber}, gas ${receipt.gasUsed})`);
    return contract;
  };

  const registry = await deploy('POTVMSRegistry', []);
  const registryAddress = await registry.getAddress();
  const properties = await deploy('PropertyAnchor', [registryAddress]);
  const tenancies = await deploy('TenancyAttestation', [registryAddress, await properties.getAddress()]);
  await deploy('CertificateRegistry', [registryAddress, await tenancies.getAddress()]);
  await deploy('AuditAnchor', [registryAddress]);
  await deploy('InvestigativeAccess', [registryAddress]);

  // Wiring check: every dependent contract must point at this registry.
  for (const name of CONTRACT_NAMES.slice(1)) {
    const wired = await deployed[name].registry();
    if (wired !== registryAddress) {
      throw new Error(`${name} is wired to registry ${wired}, expected ${registryAddress}`);
    }
  }

  // The deployer is PLATFORM_ADMIN from the registry constructor, which carries ISSUER rights.
  if (Number(await registry.roleOf(deployer.address)) !== Role.PLATFORM_ADMIN || !(await registry.isIssuer(deployer.address))) {
    throw new Error('Deployer is not PLATFORM_ADMIN with issuer rights');
  }
  if (env.ISSUER_ADDRESS) {
    const issuer = ethers.getAddress(env.ISSUER_ADDRESS);
    if (issuer !== deployer.address) {
      await (await registry.grantRole(issuer, Role.ISSUER, ethers.ZeroHash, 0)).wait();
      log(`Granted ISSUER to ${issuer}`);
    }
  }
  if (env.SEAL_IMPORTS === '1') {
    await (await registry.sealImports()).wait();
    log('Sealed the import functions (no pre-chain history will be imported)');
  }

  const contracts = {};
  for (const name of CONTRACT_NAMES) {
    const artifact = await artifacts.readArtifact(name);
    contracts[name] = { address: await deployed[name].getAddress(), abi: artifact.abi };
  }

  return {
    chainId: Number(network.chainId),
    genesisHash: genesis.hash,
    deployBlock,
    deployedAt: new Date().toISOString(),
    deployer: deployer.address,
    contracts,
  };
}

/**
 * Writes the deployment description as pretty JSON with LF line endings.
 * @param {object} deployment
 * @param {string} [outFile]
 * @returns {string} the path written
 */
function writeDeployment(deployment, outFile = DEFAULT_OUT) {
  fs.mkdirSync(path.dirname(outFile), { recursive: true });
  fs.writeFileSync(outFile, `${JSON.stringify(deployment, null, 2)}\n`, { encoding: 'utf8' });
  return outFile;
}

async function main() {
  // Required lazily so that tests can require this module inside their own Hardhat runtime.
  // eslint-disable-next-line global-require
  const hre = require('hardhat');
  const deployment = await deployAll(hre, { log: (msg) => console.log(msg) });
  const out = writeDeployment(deployment, process.env.DEPLOYMENT_OUT || DEFAULT_OUT);
  console.log(`Deployer ${deployment.deployer} (PLATFORM_ADMIN, issuer rights)`);
  console.log(`Chain ${deployment.chainId}, genesis ${deployment.genesisHash}, deploy block ${deployment.deployBlock}`);
  console.log(`Wrote ${out}`);
}

if (require.main === module) {
  main().catch((error) => {
    console.error(error.message || error);
    process.exitCode = 1;
  });
}

module.exports = {
  CONTRACT_NAMES, DEFAULT_OUT, DEV_CHAIN_ID, Role, assertChainAllowed, deployAll, writeDeployment,
};
