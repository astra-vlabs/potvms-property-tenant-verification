/**
 * Executes the demo chain seed plan (docs/CHAIN-ARCHITECTURE.md §13 "Demo chain seeding") step by step,
 * each with the development wallet the plan names, and writes storage/chain/seed-result.json.
 *
 *   php bin/chain-seed-plan.php                        build storage/chain/seed-plan.json (+ pending anchors)
 *   node contracts/scripts/seed-demo.js                execute it against the development chain
 *   php bin/chain-seed-plan.php --apply=storage/chain/seed-result.json
 *
 * Options / environment:
 *   --rpc=<url>        or CHAIN_RPC_URL     default http://127.0.0.1:8545
 *   --plan=<file>                           default ../storage/chain/seed-plan.json
 *   --result=<file>                         default ../storage/chain/seed-result.json
 *   --deployment=<file> or DEPLOYMENT_PATH  default ../storage/chain/deployment.json (ABIs for decoding)
 *
 * Chain 1337 only: the signers are the PUBLISHED Ganache test keys (scripts/dev-accounts.js), so this
 * refuses any other chain id, and a chain whose genesis hash is not the plan's (Ganache restarted: redeploy
 * and plan again). Every step must be signed by one of the ten development wallets.
 *
 * Each step's receipt must succeed and carry the event the plan expects from the step's contract. The run
 * stops cleanly on the first unexpected revert or missing event, prints a readable report (the decoded
 * custom error, e.g. "ProposalMismatch(key=0x…, digest=0x…)") and exits 1; the result file then lists the
 * steps not run as "not_run". Re-running resumes after the last successful step of the same plan. A role
 * grant the registry already holds with exactly the planned role, access level and institution is recorded
 * as "already_done" with the transaction that granted it (its RoleGranted log); any other membership of
 * that account is a failed step ("role_mismatch").
 *
 * Result: { planId, chainId, genesisHash, complete, results: [{ step, anchorId, action, txHash, status,
 * revertReason, revertName, from, blockNumber, gasUsed }] } with status success | already_done | reverted |
 * failed | not_run. No personal data: the plan holds keys, salted commitments, codes and addresses only.
 */
const fs = require('fs');
const path = require('path');
const { ethers } = require('ethers');
const { DEV_CHAIN_ID, devWallets } = require('./dev-accounts');

const STORAGE = path.join(__dirname, '..', '..', 'storage', 'chain');

/** POTVMSRegistry.Role names (enum order), for the report. */
const ROLE_NAMES = ['NONE', 'PLATFORM_ADMIN', 'ISSUER', 'COUNCIL', 'LANDLORD', 'TENANT', 'INSTITUTION', 'ZRP_OFFICER', 'ZRP_SUPERVISOR', 'AUDITOR'];

class SeedError extends Error {}

function readJson(file, what) {
  if (!fs.existsSync(file)) {
    throw new SeedError(`No ${what} at ${file}.`);
  }
  try {
    return JSON.parse(fs.readFileSync(file, 'utf8'));
  } catch (error) {
    throw new SeedError(`The ${what} at ${file} is not valid JSON.`);
  }
}

function writeJsonAtomic(file, data) {
  fs.mkdirSync(path.dirname(file), { recursive: true });
  const tmp = `${file}.tmp`;
  fs.writeFileSync(tmp, `${JSON.stringify(data, null, 2)}\n`, { encoding: 'utf8' });
  fs.renameSync(tmp, file);
}

const REVERT_DATA_RE = /^0x([0-9a-fA-F]{8}([0-9a-fA-F]{2})*)?$/;

/**
 * The raw revert data of an ethers v6 error, wherever the provider put it: Ganache puts eth_call data in
 * error.data but eth_estimateGas data in error.data.result, and ethers wraps the node's error in info,
 * error or cause (the same walk as the bridge's findRevertData). Null when there is none.
 */
function revertData(error) {
  const seen = new Set();
  const visit = (node, depth) => {
    if (node === null || typeof node !== 'object' || depth > 6 || seen.has(node)) {
      return null;
    }
    seen.add(node);
    for (const key of ['data', 'result']) {
      const value = node[key];
      if (typeof value === 'string' && REVERT_DATA_RE.test(value) && value.length >= 10) {
        return value;
      }
    }
    for (const key of ['data', 'error', 'info', 'cause', 'revert', 'body']) {
      let child = node[key];
      if (typeof child === 'string' && key === 'body') {
        try {
          child = JSON.parse(child);
        } catch (e) {
          child = null;
        }
      }
      const found = visit(child, depth + 1);
      if (found !== null) {
        return found;
      }
    }
    return null;
  };
  return visit(error, 0);
}

/**
 * The transaction that granted `account` its current role: the latest RoleGranted log for it.
 * @returns {Promise<{hash: string, blockNumber: number}|null>}
 */
async function roleGrantOf(provider, registry, account, fromBlock) {
  const topic = registry.iface.getEvent('RoleGranted').topicHash;
  const logs = await provider.getLogs({
    address: registry.address, topics: [topic, ethers.zeroPadValue(account, 32)], fromBlock, toBlock: 'latest',
  });
  const last = logs[logs.length - 1];
  return last ? { hash: last.transactionHash.toLowerCase(), blockNumber: Number(last.blockNumber) } : null;
}

/**
 * Decodes revert data against every contract of the suite: { name, text } (text is readable, e.g.
 * "MissingRole(caller=0x…, required=3)").
 */
function describeRevert(data, interfaces) {
  if (!data || data === '0x') {
    return { name: null, text: 'reverted without data' };
  }
  for (const iface of interfaces) {
    try {
      const parsed = iface.parseError(data);
      if (parsed) {
        const args = parsed.fragment.inputs.map((input, i) => {
          const value = parsed.args[i];
          const shown = typeof value === 'bigint' ? value.toString() : String(value).toLowerCase();
          return input.name ? `${input.name}=${shown}` : shown;
        });
        return { name: parsed.name, text: `${parsed.name}(${args.join(', ')})` };
      }
    } catch (error) {
      // try the next contract
    }
  }
  return { name: null, text: `unknown error ${data.slice(0, 10)}` };
}

/**
 * Checks the plan against the chain and the wallets, then runs it.
 *
 * @param {object} p
 * @param {object} p.plan               the parsed seed-plan.json
 * @param {object} p.deployment         the parsed deployment.json (addresses + ABIs)
 * @param {import('ethers').Provider} p.provider
 * @param {import('ethers').Signer[]} p.wallets   development wallets connected to the provider
 * @param {object|null} [p.previous]    an earlier result of the same plan (resume)
 * @param {(result: object) => void} [p.save]     called after every step with the result so far
 * @param {(msg: string) => void} [p.log]
 * @returns {Promise<object>} the result
 */
async function executePlan({ plan, deployment, provider, wallets, previous = null, save = () => {}, log = () => {} }) {
  const network = await provider.getNetwork();
  if (network.chainId !== DEV_CHAIN_ID) {
    throw new SeedError(`Refusing chain id ${network.chainId}: the demo seed signs with the public Ganache keys, development chain ${DEV_CHAIN_ID} only.`);
  }
  if (BigInt(plan.chainId) !== network.chainId) {
    throw new SeedError(`The plan is for chain ${plan.chainId}, the node is chain ${network.chainId}.`);
  }
  const genesis = await provider.getBlock(0);
  if (!genesis || genesis.hash.toLowerCase() !== String(plan.genesisHash).toLowerCase()) {
    throw new SeedError(
      `The chain's genesis ${genesis ? genesis.hash : '(none)'} is not the plan's ${plan.genesisHash}: Ganache was restarted. `
        + 'Redeploy (npx hardhat run scripts/deploy.js --network ganache) and run php bin/chain-seed-plan.php again.',
    );
  }

  const contracts = {};
  const interfaces = [];
  for (const [name, entry] of Object.entries(deployment.contracts || {})) {
    const address = String(entry.address).toLowerCase();
    if (plan.contracts && plan.contracts[name] && plan.contracts[name].toLowerCase() !== address) {
      throw new SeedError(`The plan's ${name} (${plan.contracts[name]}) is not the deployed one (${address}).`);
    }
    const iface = new ethers.Interface(entry.abi);
    contracts[name] = { address, iface };
    interfaces.push(iface);
    // eslint-disable-next-line no-await-in-loop
    const code = await provider.getCode(address);
    if (!code || code === '0x') {
      throw new SeedError(`No contract code at ${name} ${address}: deploy first.`);
    }
  }
  const byAddress = new Map(wallets.map((w) => [w.address.toLowerCase(), w]));
  for (const step of plan.steps) {
    if (!byAddress.has(String(step.from).toLowerCase())) {
      throw new SeedError(`Step ${step.step} must be signed by ${step.from}, which is not a development wallet.`);
    }
    if (!contracts[step.contract] || contracts[step.contract].address !== String(step.to).toLowerCase()) {
      throw new SeedError(`Step ${step.step} targets ${step.contract} at ${step.to}, which is not the deployed contract.`);
    }
  }

  const latest = await provider.getBlock('latest');
  if (plan.staleAfter && latest && latest.timestamp > plan.staleAfter) {
    log(`WARNING: the plan was built for time ${plan.plannedFor}; the chain is now at ${latest.timestamp}. `
      + 'Time-bound steps (ZRP expiries, certificate windows) may revert: redeploy and plan again if they do.');
  }

  const done = new Map();
  if (previous && previous.planId === plan.planId) {
    for (const r of previous.results || []) {
      if (r.status === 'success' || r.status === 'already_done') {
        done.set(r.step, r);
      }
    }
    if (done.size > 0) {
      log(`Resuming: ${done.size} step(s) already done in an earlier run of this plan.`);
    }
  }

  // Explicit nonces per wallet: ethers' provider caches identical requests briefly (cacheTimeout), and
  // against an instamining Ganache a cached eth_getTransactionCount hands out a nonce already used.
  const nonces = new Map();
  const nextNonce = async (address) => {
    if (!nonces.has(address)) {
      nonces.set(address, await provider.getTransactionCount(address, 'latest'));
    }
    return nonces.get(address);
  };

  /** Sends one step with its wallet and fills in `entry` (status, txHash, receipt, decoded revert). */
  const sendStep = async (step, entry, wallet, target) => {
    try {
      const nonce = await nextNonce(entry.from);
      const tx = await wallet.sendTransaction({ to: target.address, data: step.data, nonce });
      // Broadcast: the nonce is used, whatever the receipt says.
      nonces.set(entry.from, nonce + 1);
      entry.txHash = tx.hash.toLowerCase();
      const receipt = await tx.wait();
      entry.blockNumber = receipt.blockNumber;
      entry.gasUsed = receipt.gasUsed.toString();
      const events = receipt.logs
        .filter((l) => l.address.toLowerCase() === target.address)
        .map((l) => { try { return target.iface.parseLog(l); } catch (e) { return null; } })
        .filter((e) => e !== null)
        .map((e) => e.name);
      if (step.expectEvent && !events.includes(step.expectEvent)) {
        entry.status = 'failed';
        entry.revertReason = `the transaction emitted no ${step.expectEvent} event`;
        entry.revertName = 'event_missing';
      } else {
        entry.status = 'success';
      }
    } catch (error) {
      const decoded = describeRevert(revertData(error), interfaces);
      const receipt = error && error.receipt;
      entry.status = receipt || entry.txHash ? 'reverted' : 'failed';
      if (receipt) {
        entry.txHash = receipt.hash ? receipt.hash.toLowerCase() : entry.txHash;
        entry.blockNumber = receipt.blockNumber;
      }
      entry.revertName = decoded.name;
      const nodeMessage = (error && error.info && error.info.error && error.info.error.message) || (error && error.shortMessage) || '';
      entry.revertReason = decoded.name ? decoded.text : `${decoded.text}${nodeMessage ? ` (${nodeMessage})` : ''}`;
    }
  };

  const result = {
    version: 1,
    planId: plan.planId,
    chainId: Number(network.chainId),
    genesisHash: genesis.hash.toLowerCase(),
    startedAt: new Date().toISOString(),
    finishedAt: null,
    complete: false,
    stoppedAt: null,
    results: [],
  };
  const registry = contracts.POTVMSRegistry;

  for (const step of plan.steps) {
    const entry = {
      step: step.step,
      anchorId: step.anchorId || null,
      action: step.action,
      txHash: null,
      status: 'not_run',
      revertReason: null,
      revertName: null,
      from: String(step.from).toLowerCase(),
      blockNumber: null,
      gasUsed: null,
    };
    if (result.stoppedAt !== null) {
      result.results.push(entry);
      continue;
    }
    if (done.has(step.step)) {
      result.results.push({ ...done.get(step.step) });
      continue;
    }
    const wallet = byAddress.get(entry.from);
    const target = contracts[step.contract];

    // A role the registry already holds needs no transaction (e.g. granted by hand before seeding), but only
    // when it is exactly the planned membership: role, access level AND institution. The step then carries
    // the transaction that granted it, so --apply records it and the indexer checks it like any other.
    // Any other role on that account is a failed step (role_mismatch): the plan's commitment is not on chain.
    let mismatch = null;
    if (step.function === 'grantRole') {
      const call = target.iface.parseTransaction({ data: step.data });
      const [account, role, institutionKey, accessLevel] = call.args;
      // eslint-disable-next-line no-await-in-loop
      const current = await provider.call({ to: registry.address, data: registry.iface.encodeFunctionData('memberOf', [account]) });
      const member = registry.iface.decodeFunctionResult('memberOf', current)[0];
      const held = Number(member.role);
      if (held !== 0) {
        const same = held === Number(role) && Number(member.accessLevel) === Number(accessLevel)
          && String(member.institutionKey).toLowerCase() === String(institutionKey).toLowerCase();
        if (same) {
          // eslint-disable-next-line no-await-in-loop
          const grant = await roleGrantOf(provider, registry, account, plan.deployBlock || 0);
          entry.status = 'already_done';
          entry.txHash = grant ? grant.hash : null;
          entry.blockNumber = grant ? grant.blockNumber : null;
          result.results.push(entry);
          log(`  ${String(step.step).padStart(4)}  already  ${step.label} (${ROLE_NAMES[held]} is already held${grant ? `, granted in block ${grant.blockNumber}` : ''})`);
          save(result);
          continue;
        }
        mismatch = `role_mismatch: the account already holds ${ROLE_NAMES[held] || held} (access level ${Number(member.accessLevel)}, `
          + `institution ${String(member.institutionKey).toLowerCase()}), not the planned ${ROLE_NAMES[Number(role)] || role} `
          + `(access level ${Number(accessLevel)}, institution ${String(institutionKey).toLowerCase()})`;
      }
    }

    if (mismatch !== null) {
      entry.status = 'failed';
      entry.revertName = 'role_mismatch';
      entry.revertReason = mismatch;
    } else {
      // eslint-disable-next-line no-await-in-loop
      await sendStep(step, entry, wallet, target);
    }
    result.results.push(entry);
    if (entry.status === 'success') {
      log(`  ${String(step.step).padStart(4)}  ok       ${step.label}  block ${entry.blockNumber}, gas ${entry.gasUsed}`);
    } else {
      result.stoppedAt = step.step;
      log('');
      log(`STOPPED at step ${step.step} of ${plan.steps.length}: ${step.label}`);
      log(`  action    ${step.action} (${step.contract}.${step.function}, path ${step.signingPath})`);
      log(`  signer    ${step.signer} ${entry.from}`);
      log(`  reference ${step.reference || '-'}`);
      log(`  outcome   ${entry.status}: ${entry.revertReason}`);
      log('  Nothing after this step was sent. Fix the cause, then redeploy and plan again (or re-run to retry this step).');
    }
    save(result);
  }

  result.finishedAt = new Date().toISOString();
  result.complete = result.stoppedAt === null;
  save(result);
  return result;
}

/** Counts of a result by action and status, and the total gas. */
function summarise(result) {
  const byAction = {};
  const byStatus = {};
  let gas = 0n;
  for (const r of result.results) {
    byStatus[r.status] = (byStatus[r.status] || 0) + 1;
    if (r.status === 'success' || r.status === 'already_done') {
      byAction[r.action] = (byAction[r.action] || 0) + 1;
    }
    if (r.gasUsed) gas += BigInt(r.gasUsed);
  }
  return { byAction, byStatus, gas: gas.toString() };
}

function option(name, fallback) {
  const arg = process.argv.find((a) => a.startsWith(`--${name}=`));
  return arg ? arg.slice(name.length + 3) : fallback;
}

async function main() {
  const rpc = option('rpc', process.env.CHAIN_RPC_URL || 'http://127.0.0.1:8545');
  const planFile = path.resolve(option('plan', path.join(STORAGE, 'seed-plan.json')));
  const resultFile = path.resolve(option('result', path.join(STORAGE, 'seed-result.json')));
  const deploymentFile = path.resolve(option('deployment', process.env.DEPLOYMENT_PATH || path.join(STORAGE, 'deployment.json')));

  const plan = readJson(planFile, 'seed plan (run php bin/chain-seed-plan.php)');
  const deployment = readJson(deploymentFile, 'deployment (run scripts/deploy.js)');
  const previous = fs.existsSync(resultFile) ? readJson(resultFile, 'previous seed result') : null;
  // cacheTimeout -1: never answer a request from ethers' short-lived request cache (stale nonces and
  // receipts against an instamining node); batchMaxCount 1: one JSON-RPC call per HTTP request.
  const provider = new ethers.JsonRpcProvider(rpc, undefined, { batchMaxCount: 1, cacheTimeout: -1 });

  console.log(`=== DEVELOPMENT CHAIN ${DEV_CHAIN_ID}: public Ganache test keys, no real value ===`);
  console.log(`Plan ${plan.planId}: ${plan.steps.length} steps, ${plan.skipped ? plan.skipped.length : 0} record(s) skipped by the planner`);
  const result = await executePlan({
    plan,
    deployment,
    provider,
    wallets: devWallets(10, provider),
    previous,
    save: (r) => writeJsonAtomic(resultFile, r),
    log: (msg) => console.log(msg),
  });
  const summary = summarise(result);
  console.log('');
  console.log(`Result ${result.complete ? 'COMPLETE' : 'INCOMPLETE'}: ${JSON.stringify(summary.byStatus)}; total gas ${summary.gas}`);
  for (const [action, n] of Object.entries(summary.byAction)) {
    console.log(`  ${action.padEnd(22)} ${String(n).padStart(4)}`);
  }
  console.log(`Wrote ${resultFile}`);
  if (result.complete) {
    console.log('Next: php bin/chain-seed-plan.php --apply=storage/chain/seed-result.json');
  } else {
    console.log('INCOMPLETE: fix the cause above, then run this script again: it resumes after the last successful step.');
    console.log('Recording this partial result with --apply is safe: a step that succeeds on a later run supersedes its recorded failure.');
  }
  provider.destroy();
  if (!result.complete) {
    process.exitCode = 1;
  }
}

if (require.main === module) {
  main().catch((error) => {
    console.error(error instanceof SeedError ? error.message : (error && error.stack) || error);
    process.exitCode = 1;
  });
}

module.exports = { SeedError, describeRevert, executePlan, revertData, summarise };
