'use strict';

/**
 * Unit tests of the pure parts: configuration and the §7 chain guard, the .env parser, event and
 * revert decoding, anchor evaluation, the JSON-RPC client and deployment.json validation. No chain
 * and no database needed.
 */

const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { describe, it } = require('node:test');
const { AbiCoder, Interface, keccak256, toUtf8Bytes } = require('ethers');

const {
  ConfigError, assertChainAllowed, buildConfig, loadEnv, parseEnvFile,
} = require('../src/config');
const {
  CONTENT_ARGUMENTS, Codes, committedContentOf, evaluateAnchor, senderProblem,
} = require('../src/anchors');
const { decodeLog, decodeRevertName } = require('../src/decode');
const { CONTRACT_NAMES, DeploymentError, DeploymentSource, parseDeployment } = require('../src/deployment');
const {
  JsonRpcClient, RpcError, RpcUnavailableError, displayUrl, hexToNumber, revertDataOf,
} = require('../src/rpc');
const { readArtifact } = require('./support/chain');

const ADDR = (n) => `0x${String(n).padStart(40, '0')}`;
const KEY = (label) => keccak256(toUtf8Bytes(label));

/** A deployment document built from the compiled artifacts, with made-up addresses. */
function fakeDeploymentText(overrides = {}) {
  const contracts = {};
  CONTRACT_NAMES.forEach((name, i) => {
    contracts[name] = { address: ADDR(`a${i + 1}`), abi: readArtifact(name).abi };
  });
  return JSON.stringify({
    chainId: 1337, genesisHash: `0x${'11'.repeat(32)}`, deployBlock: 1, deployer: ADDR(1), contracts, ...overrides,
  });
}

describe('config', () => {
  it('parses .env files: comments, export, quotes, escapes, inline comments', () => {
    const vars = parseEnvFile([
      '# comment',
      'export CHAIN_RPC_URL=http://127.0.0.1:8545',
      'DB_PASSWORD="p#ss \\"word\\"\\n"',
      "DB_USER='root # not a comment'",
      'DB_NAME=potvms   # trailing comment',
      'EMPTY=',
      'not a line',
      '',
    ].join('\r\n'));
    assert.deepEqual(vars, {
      CHAIN_RPC_URL: 'http://127.0.0.1:8545',
      DB_PASSWORD: 'p#ss "word"\n',
      DB_USER: 'root # not a comment',
      DB_NAME: 'potvms',
      EMPTY: '',
    });
  });

  it('lets the environment override the file, and applies the documented defaults', () => {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'potvms-indexer-unit-'));
    const file = path.join(dir, '.env');
    fs.writeFileSync(file, 'DB_NAME=from_file\nINDEXER_POLL_MS=500\n');
    const { vars, fileFound } = loadEnv({ envFile: file, env: { DB_NAME: 'from_env' } });
    assert.equal(fileFound, true);
    const config = buildConfig(vars, { repoRoot: dir });
    assert.equal(config.db.database, 'from_env');
    assert.equal(config.pollMs, 500);
    assert.equal(config.confirmations, 0);
    assert.equal(config.blockRange, 2000);
    assert.equal(config.chainId, 1337);
    assert.equal(config.db.timeZone, '+02:00');
    assert.equal(config.submitTimeoutMs, 10 * 60000);
    assert.equal(config.deploymentPath, path.join(dir, 'storage', 'chain', 'deployment.json'), 'relative to the repository root');
    fs.rmSync(dir, { recursive: true, force: true });
  });

  it('rejects bad values', () => {
    assert.throws(() => buildConfig({ INDEXER_POLL_MS: 'soon' }), ConfigError);
    assert.throws(() => buildConfig({ INDEXER_BLOCK_RANGE: '2001' }), /INDEXER_BLOCK_RANGE/);
    assert.throws(() => buildConfig({ CHAIN_RPC_URL: 'ws://x' }), /CHAIN_RPC_URL/);
    assert.throws(() => buildConfig({ DB_NAME: 'potvms; DROP' }), /DB_NAME/);
    assert.throws(() => buildConfig({ DB_TIME_ZONE: "'; --" }), /DB_TIME_ZONE/);
  });

  it('refuses a chain other than 1337 unless ALLOW_PRODUCTION_CHAIN=1 (§7)', () => {
    assert.throws(() => buildConfig({ CHAIN_ID: '1' }), /ALLOW_PRODUCTION_CHAIN/);
    const prod = buildConfig({ CHAIN_ID: '1', ALLOW_PRODUCTION_CHAIN: '1' });
    assert.doesNotThrow(() => assertChainAllowed(1, prod));
    const dev = buildConfig({});
    assert.doesNotThrow(() => assertChainAllowed(1337, dev));
    assert.throws(() => assertChainAllowed(1, dev), /only the development chain/);
    assert.throws(() => assertChainAllowed(1337, prod), /reports chain id 1337, but CHAIN_ID is 1/);
  });
});

describe('deployment.json', () => {
  it('parses addresses (lowercased), ABIs and a combined error interface', () => {
    const d = parseDeployment(fakeDeploymentText());
    assert.equal(d.contracts.length, 6);
    assert.equal(d.byName.get('AuditAnchor').address, ADDR('a5'));
    assert.ok(d.byAddress.get(ADDR('a3')));
    assert.ok(d.errorIface.getError('ProposalMismatch'));
    assert.ok(d.errorIface.getError('SelfDecision'));
    assert.equal(d.genesisHash, `0x${'11'.repeat(32)}`);
  });

  it('refuses incomplete or broken files', () => {
    assert.throws(() => parseDeployment('{'), DeploymentError);
    const doc = JSON.parse(fakeDeploymentText());
    delete doc.contracts.AuditAnchor;
    assert.throws(() => parseDeployment(JSON.stringify(doc)), /AuditAnchor/);
    assert.throws(() => parseDeployment(fakeDeploymentText({ deployBlock: -1 })), /deployBlock/);
    assert.throws(() => parseDeployment(fakeDeploymentText({ genesisHash: '0x12' })), /genesisHash/);
  });

  it('reloads only when the file changes and keeps the last good one while it is rewritten', () => {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'potvms-indexer-unit-'));
    const file = path.join(dir, 'deployment.json');
    const source = new DeploymentSource(file);
    assert.equal(source.get(), null);
    assert.match(source.lastError.message, /does not exist/);
    fs.writeFileSync(file, fakeDeploymentText());
    const first = source.get();
    assert.equal(source.get(), first, 'cached');
    fs.writeFileSync(file, '{"half":');
    assert.equal(source.get(), first, 'a half-written file keeps the last good deployment');
    assert.ok(source.lastError);
    fs.writeFileSync(file, fakeDeploymentText({ deployBlock: 9 }));
    assert.equal(source.get().deployBlock, 9);
    fs.rmSync(dir, { recursive: true, force: true });
  });
});

describe('decoding', () => {
  const d = parseDeployment(fakeDeploymentText());

  it('decodes an event into lowercase hex, decimal strings and booleans, record_key = first bytes32', () => {
    const iface = d.byName.get('TenancyAttestation').iface;
    const args = [KEY('k'), KEY('p'), KEY('s'), '0x22d491Bde2303f2f43325b2108D26f1eAbA1e32b', '0x95cED938F7991cd0dFcb48F0a06a40FA1aF46EBC', KEY('c'), 1790000000n, 0n];
    const log = iface.encodeEventLog('TenancyProposed', args);
    const out = decodeLog({ address: ADDR('a3'), ...log }, d);
    assert.equal(out.contractName, 'TenancyAttestation');
    assert.equal(out.eventName, 'TenancyProposed');
    assert.equal(out.recordKey, KEY('k'));
    assert.deepEqual(out.args, {
      key: KEY('k'),
      propertyKey: KEY('p'),
      spaceKey: KEY('s'),
      landlord: '0x22d491bde2303f2f43325b2108d26f1eaba1e32b',
      tenant: '0x95ced938f7991cd0dfcb48f0a06a40fa1af46ebc',
      contentHash: KEY('c'),
      startDate: '1790000000',
      endDate: '0',
    });

    const reg = d.byName.get('POTVMSRegistry').iface;
    const paused = decodeLog({ address: ADDR('A1').toLowerCase(), ...reg.encodeEventLog('RegistryPaused', [ADDR(7)]) }, d);
    assert.equal(paused.recordKey, null);
    const big = decodeLog({ address: ADDR('a5'), ...d.byName.get('AuditAnchor').iface.encodeEventLog('BatchAnchored', [KEY('r'), 2n ** 200n, 1n, 2n, 2n]) }, d);
    assert.equal(big.args.index, (2n ** 200n).toString(), 'uint256 beyond 2^53 as an exact decimal string');
  });

  it('ignores logs of other contracts and keeps undecodable ones as Unknown', () => {
    assert.equal(decodeLog({ address: ADDR('ff'), topics: [KEY('x')], data: '0x' }, d), null);
    const unknown = decodeLog({ address: ADDR('a1'), topics: [KEY('NotAnEvent()')], data: '0xAB' }, d);
    assert.equal(unknown.eventName, 'Unknown');
    assert.equal(unknown.decoded, false);
    assert.deepEqual(unknown.args, { topics: [KEY('NotAnEvent()')], data: '0xab' });
  });

  it('names reverts: custom errors, Panic, Error(string), unknown selectors', () => {
    const iface = d.byName.get('TenancyAttestation').iface;
    assert.equal(decodeRevertName(iface.encodeErrorResult('NotTenancyTenant', [KEY('k'), ADDR(5)]), d.errorIface), 'NotTenancyTenant');
    const inv = d.byName.get('InvestigativeAccess').iface;
    assert.equal(decodeRevertName(inv.encodeErrorResult('SelfDecision', [KEY('k')]), d.errorIface), 'SelfDecision');
    const panic = `0x4e487b71${AbiCoder.defaultAbiCoder().encode(['uint256'], [0x11]).slice(2)}`;
    assert.equal(decodeRevertName(panic, d.errorIface), 'Panic(0x11)');
    const error = new Interface(['error Error(string)']).encodeErrorResult('Error', ['a message that is not kept']);
    assert.equal(decodeRevertName(error, d.errorIface), 'Error');
    assert.equal(decodeRevertName('0xdeadbeef', d.errorIface), 'UnknownError(0xdeadbeef)');
    assert.equal(decodeRevertName('0x', d.errorIface), null);
    assert.equal(decodeRevertName(null, d.errorIface), null);
  });
});

describe('anchor evaluation', () => {
  const d = parseDeployment(fakeDeploymentText());
  const tenancy = d.byName.get('TenancyAttestation');
  const key = KEY('tenancy');
  const digest = KEY('digest');
  const tenant = ADDR('b4');
  const input = tenancy.iface.encodeFunctionData('confirmTenancy', [key, digest]);
  const anchor = {
    id: 'a', recordKey: key, signingPath: 'A', contractName: 'TenancyAttestation', functionName: 'confirmTenancy', calldata: input, expectedDigest: digest, signerAddress: tenant,
  };
  const event = {
    id: 42, contractAddress: tenancy.address, eventName: 'TenancyConfirmed', recordKey: key, blockTimestamp: 1790000000,
  };
  const params = (over = {}) => ({
    deployment: d,
    chainId: 1337,
    genesisHash: `0x${'11'.repeat(32)}`,
    receipt: {
      status: 1, from: tenant, to: tenancy.address, blockNumber: 10, gasUsed: 50000,
    },
    tx: {
      from: tenant, to: tenancy.address, input, gas: 500000,
    },
    blockTimestamp: 1790000000,
    events: [event],
    boundAddress: tenant,
    revertName: null,
    ...over,
  });

  it('confirms when everything matches, pointing at the event', () => {
    const out = evaluateAnchor(anchor, params());
    assert.deepEqual(out, {
      status: 'confirmed', lastError: null, eventId: 42, blockNumber: 10, blockTimestamp: 1790000000, gasUsed: 50000, chainId: 1337, genesisHash: `0x${'11'.repeat(32)}`,
    });
  });

  it('reports each mismatch with its fixed code', () => {
    const cases = [
      [{ ...anchor, contractName: 'Nope' }, params(), 'failed', Codes.UNKNOWN_CONTRACT],
      [anchor, params({ receipt: { ...params().receipt, status: 0 }, revertName: 'ProposalMismatch' }), 'reverted', 'ProposalMismatch'],
      [anchor, params({ receipt: { ...params().receipt, status: 0 } }), 'reverted', Codes.REVERTED],
      [anchor, params({ receipt: { ...params().receipt, from: ADDR('b5') } }), 'failed', Codes.SENDER_MISMATCH],
      [{ ...anchor, signerAddress: null }, params({ boundAddress: null }), 'failed', Codes.SENDER_UNBOUND],
      // signer_address never stands in for the acting user's binding (review F6).
      [anchor, params({ boundAddress: null }), 'failed', Codes.SENDER_UNBOUND],
      [{ ...anchor, signerAddress: ADDR('b5') }, params({ receipt: { ...params().receipt, from: ADDR('b5') } }), 'failed', Codes.SENDER_MISMATCH],
      [{ ...anchor, signerAddress: ADDR('b5') }, params(), 'failed', Codes.SENDER_MISMATCH],
      [anchor, params({ tx: { ...params().tx, to: ADDR('a4') } }), 'failed', Codes.CONTRACT_MISMATCH],
      [{ ...anchor, functionName: 'rejectTenancy' }, params(), 'failed', Codes.FUNCTION_MISMATCH],
      [anchor, params({ tx: { ...params().tx, input: '0x1234' } }), 'failed', Codes.FUNCTION_MISMATCH],
      [{ ...anchor, calldata: null }, params(), 'failed', Codes.CALLDATA_MISSING],
      [{ ...anchor, calldata: tenancy.iface.encodeFunctionData('confirmTenancy', [key, KEY('other')]) }, params(), 'failed', Codes.CALLDATA_MISMATCH],
      [{ ...anchor, expectedDigest: KEY('other') }, params(), 'failed', Codes.DIGEST_MISMATCH],
      [anchor, params({ events: [] }), 'failed', Codes.EVENT_MISSING],
      [anchor, params({ events: [{ ...event, eventName: 'TenancyRejected' }] }), 'failed', Codes.EVENT_MISSING],
      [anchor, params({ events: [{ ...event, contractAddress: ADDR('a4') }] }), 'failed', Codes.EVENT_MISSING],
      [anchor, params({ events: [{ ...event, recordKey: KEY('another tenancy') }] }), 'failed', Codes.KEY_MISMATCH],
    ];
    for (const [a, p, status, code] of cases) {
      const out = evaluateAnchor(a, p);
      assert.equal(out.status, status, code);
      assert.equal(out.lastError, code);
      assert.equal(out.eventId, null);
    }
  });

  it('accepts any sender for a system (Path B) anchor without signer_address, and matches key-less calls', () => {
    const reg = d.byName.get('POTVMSRegistry');
    const grantInput = reg.iface.encodeFunctionData('grantRole', [ADDR(9), 5, `0x${'00'.repeat(32)}`, 0]);
    const out = evaluateAnchor({
      id: 'g', recordKey: KEY('potvms:account:x'), signingPath: 'B', contractName: 'POTVMSRegistry', functionName: 'grantRole', calldata: grantInput, expectedDigest: null, signerAddress: null,
    }, params({
      receipt: {
        status: 1, from: ADDR('b0'), to: reg.address, blockNumber: 3, gasUsed: 1,
      },
      tx: {
        from: ADDR('b0'), to: reg.address, input: grantInput, gas: 1,
      },
      events: [{
        id: 7, contractAddress: reg.address, eventName: 'RoleGranted', recordKey: `0x${'00'.repeat(32)}`, blockTimestamp: 5,
      }],
      boundAddress: null,
    }));
    assert.equal(out.status, 'confirmed');
    assert.equal(out.eventId, 7);
  });

  it('holds a system (Path B) anchor to the calldata PHP recorded, and never confirms one without calldata', () => {
    const audit = d.byName.get('AuditAnchor');
    const root = KEY('root');
    const sent = audit.iface.encodeFunctionData('anchorBatch', [root, 1, 4, 4]);
    const batch = {
      id: 'b', recordKey: root, contentHash: root, signingPath: 'B', contractName: 'AuditAnchor', functionName: 'anchorBatch', calldata: sent, expectedDigest: null, signerAddress: null,
    };
    const p = (input) => params({
      receipt: {
        status: 1, from: ADDR('b0'), to: audit.address, blockNumber: 3, gasUsed: 1,
      },
      tx: {
        from: ADDR('b0'), to: audit.address, input, gas: 1,
      },
      events: [{
        id: 8, contractAddress: audit.address, eventName: 'BatchAnchored', recordKey: root, blockTimestamp: 5,
      }],
      boundAddress: null,
    });
    assert.equal(evaluateAnchor(batch, p(sent)).status, 'confirmed');
    // Same root and event, but another range than PHP built: the system did not send what was recorded.
    const other = evaluateAnchor(batch, p(audit.iface.encodeFunctionData('anchorBatch', [root, 1, 5, 5])));
    assert.equal(other.status, 'failed');
    assert.equal(other.lastError, Codes.CALLDATA_MISMATCH);
    // No recorded calldata: nothing shows what the anchor meant, so it never confirms (review F5).
    const blind = evaluateAnchor({ ...batch, calldata: null }, p(audit.iface.encodeFunctionData('anchorBatch', [root, 1, 5, 5])));
    assert.deepEqual([blind.status, blind.lastError], ['failed', Codes.CALLDATA_MISSING]);
  });

  it('compares the commitment on chain with the anchor\'s own content_hash (review F5)', () => {
    const certs = d.byName.get('CertificateRegistry');
    const certKey = KEY('cert');
    const onChain = KEY('content B');
    const input = certs.iface.encodeFunctionData('issueCertificate', [certKey, KEY('tenancy'), onChain, 1, 2]);
    const cert = {
      id: 'c', recordKey: certKey, contentHash: onChain, signingPath: 'B', contractName: 'CertificateRegistry', functionName: 'issueCertificate', calldata: input, expectedDigest: null, signerAddress: null,
    };
    const p = params({
      receipt: {
        status: 1, from: ADDR('b0'), to: certs.address, blockNumber: 3, gasUsed: 1,
      },
      tx: {
        from: ADDR('b0'), to: certs.address, input, gas: 1,
      },
      events: [{
        id: 9, contractAddress: certs.address, eventName: 'CertificateIssued', recordKey: certKey, blockTimestamp: 5,
      }],
      boundAddress: null,
    });
    assert.equal(evaluateAnchor(cert, p).status, 'confirmed');
    const differs = evaluateAnchor({ ...cert, contentHash: KEY('content A') }, p);
    assert.deepEqual([differs.status, differs.lastError], ['failed', Codes.CONTENT_MISMATCH]);
    const missing = evaluateAnchor({ ...cert, contentHash: null }, p);
    assert.deepEqual([missing.status, missing.lastError], ['failed', Codes.CONTENT_MISSING]);
    // A function that commits no content of its own (a confirmation) is not held to content_hash.
    assert.equal(evaluateAnchor({ ...anchor, contentHash: KEY('anything') }, params()).status, 'confirmed');
  });

  it('finds the committed content of every content-committing function, including the import tuple', () => {
    const zero = `0x${'00'.repeat(32)}`;
    const content = KEY('content');
    const parse = (contract, fn, args) => {
      const c = d.byName.get(contract);
      return committedContentOf(contract, c.iface.parseTransaction({ data: c.iface.encodeFunctionData(fn, args) }));
    };
    assert.equal(parse('TenancyAttestation', 'importTenancy', [{
      key: KEY('k'), propertyKey: KEY('p'), spaceKey: KEY('s'), tenant: ADDR(0), contentHash: content, startDate: 1, endDate: 0, endedAt: 0, endReason: 0,
    }]), content);
    assert.equal(parse('InvestigativeAccess', 'requestAccess', [KEY('k'), content, 7, 5]), content);
    assert.equal(parse('PropertyAnchor', 'endorseProperty', [KEY('k'), KEY('stand'), content]), content);
    assert.equal(parse('POTVMSRegistry', 'commitInstitution', [KEY('k'), content]), content);
    assert.equal(parse('AuditAnchor', 'anchorBatch', [content, 1, 1, 1]), content);
    assert.equal(parse('TenancyAttestation', 'confirmTenancy', [KEY('k'), content]), undefined);
    assert.equal(parse('POTVMSRegistry', 'grantRole', [ADDR(9), 5, zero, 0]), undefined);
    // Every listed function exists in the ABI with the named argument.
    for (const [name, arg] of Object.entries(CONTENT_ARGUMENTS)) {
      const [contract, fn] = name.split('.');
      const fragment = d.byName.get(contract).iface.getFunction(fn);
      const [top, member] = arg.split('.');
      const input = fragment.inputs.find((i) => i.name === top);
      assert.ok(input, name);
      assert.ok(member === undefined || input.components.some((c) => c.name === member), name);
    }
  });

  it('for Path A requires the acting user\'s bound wallet, whatever signer_address claims (review F6)', () => {
    const a = (signerAddress) => ({ signingPath: 'A', signerAddress });
    assert.equal(senderProblem(a(null), '0xAB', '0xab'), null);
    assert.equal(senderProblem(a('0xab'), '0xab', '0xAB'), null);
    assert.equal(senderProblem(a(null), '0xab', null), Codes.SENDER_UNBOUND);
    assert.equal(senderProblem(a('0xab'), '0xab', null), Codes.SENDER_UNBOUND, 'a stored signer is no binding');
    assert.equal(senderProblem(a('0xcd'), '0xcd', '0xab'), Codes.SENDER_MISMATCH, 'a claimed sender that is not the binding');
    assert.equal(senderProblem(a('0xcd'), '0xab', '0xab'), Codes.SENDER_MISMATCH, 'the row disagrees with the binding');
    assert.equal(senderProblem(a(null), '0xcd', '0xab'), Codes.SENDER_MISMATCH);
    const b = (signerAddress) => ({ signingPath: 'B', signerAddress });
    assert.equal(senderProblem(b(null), '0xcd', null), null, 'Path B without signer_address: the contract decides');
    assert.equal(senderProblem(b('0xab'), '0xAB', null), null);
    assert.equal(senderProblem(b('0xab'), '0xcd', null), Codes.SENDER_MISMATCH);
  });
});

describe('JSON-RPC client', () => {
  const reply = (body, status = 200) => async () => ({ status, text: async () => JSON.stringify(body) });

  it('returns results and raises RpcError for node errors, with revert data', async () => {
    const ok = new JsonRpcClient('http://x', { fetchImpl: reply({ jsonrpc: '2.0', id: 1, result: '0x10' }) });
    assert.equal(await ok.call('eth_blockNumber'), '0x10');
    const bad = new JsonRpcClient('http://x', { fetchImpl: reply({ jsonrpc: '2.0', id: 1, error: { code: 3, message: 'execution reverted', data: '0xabcdef01' } }) });
    const error = await bad.call('eth_call').catch((e) => e);
    assert.ok(error instanceof RpcError);
    assert.equal(revertDataOf(error), '0xabcdef01');
    assert.equal(revertDataOf({ data: { data: '0x01' } }), '0x01');
    assert.equal(revertDataOf({ data: { message: 'x' } }), null);
  });

  it('classifies transport failures, timeouts, HTTP 5xx and garbage as RpcUnavailableError', async () => {
    const refused = new JsonRpcClient('http://x', { fetchImpl: async () => { throw Object.assign(new TypeError('fetch failed'), { cause: { code: 'ECONNREFUSED' } }); } });
    await assert.rejects(refused.call('eth_chainId'), RpcUnavailableError);
    const slow = new JsonRpcClient('http://x', { timeoutMs: 50, fetchImpl: (url, { signal }) => new Promise((_, reject) => signal.addEventListener('abort', () => reject(signal.reason))) });
    await assert.rejects(slow.call('eth_chainId'), RpcUnavailableError);
    const busy = new JsonRpcClient('http://x', { fetchImpl: reply({}, 503) });
    await assert.rejects(busy.call('eth_chainId'), RpcUnavailableError);
    const garbage = new JsonRpcClient('http://x', { fetchImpl: async () => ({ status: 200, text: async () => '<html>' }) });
    await assert.rejects(garbage.call('eth_chainId'), RpcUnavailableError);
  });

  it('batches in order, and falls back to single calls when the node refuses batches', async () => {
    const batching = new JsonRpcClient('http://x', {
      fetchImpl: async (url, { body }) => {
        const calls = JSON.parse(body);
        return { status: 200, text: async () => JSON.stringify(calls.reverse().map((c) => ({ jsonrpc: '2.0', id: c.id, result: c.method }))) };
      },
    });
    assert.deepEqual(await batching.batch([{ method: 'a' }, { method: 'b' }, { method: 'c' }]), ['a', 'b', 'c']);

    let posts = 0;
    const noBatch = new JsonRpcClient('http://x', {
      fetchImpl: async (url, { body }) => {
        posts += 1;
        const parsed = JSON.parse(body);
        if (Array.isArray(parsed)) {
          return { status: 200, text: async () => JSON.stringify({ jsonrpc: '2.0', id: null, error: { code: -32600, message: 'batch not supported' } }) };
        }
        return { status: 200, text: async () => JSON.stringify({ jsonrpc: '2.0', id: parsed.id, result: parsed.method }) };
      },
    });
    assert.deepEqual(await noBatch.batch([{ method: 'a' }, { method: 'b' }]), ['a', 'b']);
    assert.deepEqual(await noBatch.batch([{ method: 'c' }, { method: 'd' }]), ['c', 'd']);
    assert.equal(posts, 5, 'one refused batch, then single calls only');
  });

  it('never puts credentials or API keys of the RPC URL in messages', async () => {
    assert.equal(displayUrl('https://user:secret@rpc.example/v3/APIKEY'), 'https://rpc.example/…');
    assert.equal(displayUrl('http://127.0.0.1:8545'), 'http://127.0.0.1:8545');
    const client = new JsonRpcClient('https://user:secret@rpc.example/v3/APIKEY', { fetchImpl: async () => { throw new TypeError('fetch failed'); } });
    const error = await client.call('eth_chainId').catch((e) => e);
    assert.ok(!/secret|APIKEY/.test(error.message), error.message);
  });

  it('converts hex quantities safely', () => {
    assert.equal(hexToNumber('0x1a'), 26);
    assert.throws(() => hexToNumber('26'), TypeError);
    assert.throws(() => hexToNumber('0xffffffffffffffffff'), RangeError);
  });
});
