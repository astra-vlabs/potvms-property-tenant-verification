'use strict';

/**
 * Deploys the six POTVMS contracts from the Hardhat artifacts (contracts/artifacts, produced by
 * `npx hardhat compile` in contracts/) exactly as contracts/scripts/deploy.js does, and writes a
 * deployment.json of the same shape: chainId, genesisHash, deployBlock, deployedAt, deployer, and
 * contracts.<Name>.{address, abi}.
 */

const fs = require('fs');
const os = require('os');
const path = require('path');
const { ethers } = require('ethers');

const ARTIFACTS_DIR = path.resolve(__dirname, '..', '..', '..', 'contracts', 'artifacts', 'contracts');

const CONTRACT_NAMES = [
  'POTVMSRegistry',
  'PropertyAnchor',
  'TenancyAttestation',
  'CertificateRegistry',
  'AuditAnchor',
  'InvestigativeAccess',
];

/**
 * @param {string} name
 * @returns {{abi: Array<object>, bytecode: string}}
 */
function artifact(name) {
  const file = path.join(ARTIFACTS_DIR, `${name}.sol`, `${name}.json`);
  if (!fs.existsSync(file)) {
    throw new Error(`Missing ${file}: run "npx hardhat compile" in contracts/ first.`);
  }
  const json = JSON.parse(fs.readFileSync(file, 'utf8'));
  return { abi: json.abi, bytecode: json.bytecode };
}

/**
 * Deploys the suite with `deployer` (it becomes PLATFORM_ADMIN with issuer rights).
 * @param {import('ethers').Wallet} deployer Connected to the chain.
 * @returns {Promise<object>} The deployment description.
 */
async function deploySuite(deployer) {
  const { provider } = deployer;
  const network = await provider.getNetwork();
  const genesis = await provider.getBlock(0);
  const addresses = {};
  let deployBlock = null;
  const deploy = async (name, args) => {
    const { abi, bytecode } = artifact(name);
    const contract = await new ethers.ContractFactory(abi, bytecode, deployer).deploy(...args);
    const receipt = await contract.deploymentTransaction().wait();
    if (deployBlock === null) {
      deployBlock = receipt.blockNumber;
    }
    addresses[name] = await contract.getAddress();
  };
  await deploy('POTVMSRegistry', []);
  await deploy('PropertyAnchor', [addresses.POTVMSRegistry]);
  await deploy('TenancyAttestation', [addresses.POTVMSRegistry, addresses.PropertyAnchor]);
  await deploy('CertificateRegistry', [addresses.POTVMSRegistry, addresses.TenancyAttestation]);
  await deploy('AuditAnchor', [addresses.POTVMSRegistry]);
  await deploy('InvestigativeAccess', [addresses.POTVMSRegistry]);

  const contracts = {};
  for (const name of CONTRACT_NAMES) {
    contracts[name] = { address: addresses[name], abi: artifact(name).abi };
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
 * @returns {string} A fresh temporary directory for this test file.
 */
function tempDir() {
  return fs.mkdtempSync(path.join(os.tmpdir(), 'potvms-bridge-test-'));
}

/**
 * Writes the deployment description as deploy.js does (pretty JSON, LF).
 * @param {object} deployment
 * @param {string} file
 * @returns {string}
 */
function writeDeployment(deployment, file) {
  fs.mkdirSync(path.dirname(file), { recursive: true });
  const tmp = `${file}.tmp`;
  fs.writeFileSync(tmp, `${JSON.stringify(deployment, null, 2)}\n`, 'utf8');
  fs.renameSync(tmp, file);
  return file;
}

/**
 * Contract instances for test-side (Path A) calls.
 * @param {object} deployment
 * @param {import('ethers').ContractRunner} runner
 * @returns {Record<string, import('ethers').Contract>}
 */
function contractsFor(deployment, runner) {
  const out = {};
  for (const name of CONTRACT_NAMES) {
    out[name] = new ethers.Contract(deployment.contracts[name].address, deployment.contracts[name].abi, runner);
  }
  return out;
}

module.exports = { ARTIFACTS_DIR, CONTRACT_NAMES, artifact, contractsFor, deploySuite, tempDir, writeDeployment };
