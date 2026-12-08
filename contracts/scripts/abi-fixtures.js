/**
 * Generates the ABI codec fixtures under tests/fixtures/abi/ from the COMPILED contract ABIs
 * (contracts/artifacts), with ethers v6 as the reference encoder. The PHP codec
 * (app/Services/Chain/Abi.php) is held to them by tests/Unit/Chain/AbiTest.php, so the calldata PHP
 * renders for MetaMask and the bridge is byte-identical to what ethers would produce.
 *
 *   npx hardhat compile                          (once, so contracts/artifacts exists)
 *   node contracts/scripts/abi-fixtures.js         write tests/fixtures/abi/*.json
 *   node contracts/scripts/abi-fixtures.js --check exit 1 if a committed fixture differs from a fresh run
 *
 * Files:
 *   contracts.json  the six contract ABIs (PHP tests read them instead of the git-ignored deployment.json)
 *   selectors.json  every function / error selector and event topic, with its canonical signature
 *   calls.json      calldata of every function of every contract for generated arguments (+ edge values)
 *   encode.json     abi.encode of generic type lists (every type the contracts use, edges, nesting)
 *   results.json    return data of every view/pure function, with positional and named decodings
 *   errors.json     revert data of every custom error, Error(string) and Panic(uint256), decoded
 *   logs.json       topics + data of every event, decoded by name
 *   digests.json    the §12 attestation digests (proposal and request), keccak256(abi.encode(...))
 *
 * Values in JSON: unsigned integers are decimal strings, addresses / bytes lowercase 0x hex, tuples
 * positional arrays (named decodings are objects keyed by name, or by index when unnamed).
 * Deterministic: every generated value comes from a keccak counter stream, never Math.random.
 * No personal data: every value is synthetic.
 */
const fs = require('fs');
const path = require('path');
const { ethers } = require('ethers');

const ROOT = path.join(__dirname, '..', '..');
const ARTIFACTS = path.join(__dirname, '..', 'artifacts', 'contracts');
const OUT = path.join(ROOT, 'tests', 'fixtures', 'abi');
const CONTRACTS = ['POTVMSRegistry', 'PropertyAnchor', 'TenancyAttestation', 'CertificateRegistry', 'AuditAnchor', 'InvestigativeAccess'];

// ---------------------------------------------------------------- deterministic values

let counter = 0;
/** 32 pseudo-random bytes (hex, no 0x) for a label, from a keccak counter stream. */
function stream(label) {
  counter += 1;
  return ethers.keccak256(ethers.toUtf8Bytes(`potvms-abi-fixture:${counter}:${label}`)).slice(2);
}
const pick = (label, list) => list[parseInt(stream(label).slice(0, 8), 16) % list.length];

const STRINGS = ['', 'a', 'Tenancy ended', 'Hararé ✓ Mbare 𝄞', 'x'.repeat(31), 'y'.repeat(32), 'z'.repeat(33), 'line\nbreak "quoted" \\ /'];

function uintValue(bits, label) {
  const max = (1n << BigInt(bits)) - 1n;
  const choice = pick(`${label}:choice`, ['zero', 'one', 'max', 'random', 'random', 'random']);
  if (choice === 'zero') return '0';
  if (choice === 'one') return '1';
  if (choice === 'max') return max.toString();
  return (BigInt(`0x${stream(label)}`) & max).toString();
}

/** A generated value for an ethers ParamType, in the fixture JSON form. */
function generate(param, label) {
  const base = param.baseType;
  if (base === 'tuple') {
    return param.components.map((c, i) => generate(c, `${label}.${i}`));
  }
  if (base === 'array') {
    const length = param.arrayLength >= 0 ? param.arrayLength : parseInt(stream(`${label}:len`).slice(0, 2), 16) % 4;
    return Array.from({ length }, (_, i) => generate(param.arrayChildren, `${label}[${i}]`));
  }
  if (base === 'address') {
    const hex = `0x${stream(label).slice(0, 40)}`;
    // Mixed forms on input: PHP must accept checksummed and lowercase addresses alike.
    return pick(`${label}:case`, [true, false]) ? ethers.getAddress(hex) : hex;
  }
  if (base === 'bool') return pick(label, [true, false]);
  if (base === 'string') return pick(label, STRINGS);
  if (base === 'bytes') {
    const length = pick(`${label}:len`, [0, 1, 31, 32, 33, 64, 65]);
    let hex = '';
    while (hex.length < length * 2) hex += stream(label);
    return `0x${hex.slice(0, length * 2)}`;
  }
  let m = /^bytes(\d+)$/.exec(base);
  if (m) return `0x${stream(label).slice(0, Number(m[1]) * 2)}`;
  m = /^uint(\d+)$/.exec(base);
  if (m) return uintValue(Number(m[1]), label);
  throw new Error(`No generator for ${param.type}`);
}

// ---------------------------------------------------------------- normalisation

/** A decoded ethers value in the fixture JSON form (positional tuples). */
function norm(param, value) {
  const base = param.baseType;
  if (base === 'tuple') return param.components.map((c, i) => norm(c, value[i]));
  if (base === 'array') return Array.from(value, (v) => norm(param.arrayChildren, v));
  if (base === 'address') return value.toLowerCase();
  if (base === 'bool' || base === 'string') return value;
  if (base.startsWith('uint') || base.startsWith('int')) return value.toString();
  return value.toLowerCase();
}

/** The same value named: tuples become objects keyed by component name (index when unnamed). */
function named(param, value) {
  const base = param.baseType;
  if (base === 'tuple') {
    const out = {};
    param.components.forEach((c, i) => { out[c.name !== '' ? c.name : String(i)] = named(c, value[i]); });
    return out;
  }
  if (base === 'array') return Array.from(value, (v) => named(param.arrayChildren, v));
  return norm(param, value);
}

function namedList(params, values) {
  const out = {};
  params.forEach((p, i) => { out[p.name !== '' ? p.name : String(i)] = named(p, values[i]); });
  return out;
}

const coder = ethers.AbiCoder.defaultAbiCoder();

// ---------------------------------------------------------------- builders

function loadAbis() {
  const abis = {};
  for (const name of CONTRACTS) {
    const file = path.join(ARTIFACTS, `${name}.sol`, `${name}.json`);
    if (!fs.existsSync(file)) {
      throw new Error(`Missing ${file}: run "npx hardhat compile" in contracts/ first.`);
    }
    abis[name] = JSON.parse(fs.readFileSync(file, 'utf8')).abi;
  }
  return abis;
}

function build() {
  counter = 0;
  const abis = loadAbis();
  const files = {};

  files['contracts.json'] = {
    description: 'The six POTVMS contract ABIs as compiled (contracts/artifacts). PHP tests use them in place of the git-ignored storage/chain/deployment.json.',
    contracts: abis,
  };

  const selectors = { functions: [], events: [], errors: [] };
  const calls = [];
  const results = [];
  const errorSeen = new Map();
  const errors = [];
  const logs = [];

  for (const name of CONTRACTS) {
    const iface = new ethers.Interface(abis[name]);
    iface.forEachFunction((fn) => {
      selectors.functions.push({ contract: name, name: fn.name, signature: fn.format('sighash'), selector: fn.selector });
      const variants = fn.inputs.length === 0 ? 1 : 2;
      for (let v = 0; v < variants; v += 1) {
        const args = fn.inputs.map((p, i) => generate(p, `${name}.${fn.name}.in${v}.${i}`));
        calls.push({
          name: `${name}.${fn.name}#${v}`,
          contract: name,
          function: fn.name,
          signature: fn.format('sighash'),
          args,
          calldata: iface.encodeFunctionData(fn, args),
        });
      }
      if (fn.outputs.length > 0 && (fn.stateMutability === 'view' || fn.stateMutability === 'pure')) {
        const values = fn.outputs.map((p, i) => generate(p, `${name}.${fn.name}.out.${i}`));
        const data = iface.encodeFunctionResult(fn, values);
        const decoded = iface.decodeFunctionResult(fn, data);
        results.push({
          name: `${name}.${fn.name}`,
          contract: name,
          function: fn.name,
          types: fn.outputs.map((p) => p.format('sighash')),
          data,
          values: fn.outputs.map((p, i) => norm(p, decoded[i])),
          named: namedList(fn.outputs, decoded),
        });
      }
    });
    iface.forEachEvent((ev) => {
      selectors.events.push({ contract: name, name: ev.name, signature: ev.format('sighash'), topic: ev.topicHash });
      const args = ev.inputs.map((p, i) => generate(p, `${name}.${ev.name}.ev.${i}`));
      const encoded = iface.encodeEventLog(ev, args);
      const parsed = iface.parseLog(encoded);
      logs.push({
        name: `${name}.${ev.name}`,
        contract: name,
        event: ev.name,
        topics: encoded.topics,
        data: encoded.data,
        named: namedList(ev.inputs, parsed.args),
      });
    });
    iface.forEachError((err) => {
      selectors.errors.push({ contract: name, name: err.name, signature: err.format('sighash'), selector: err.selector });
      if (errorSeen.has(err.selector)) return;
      errorSeen.set(err.selector, true);
      const args = err.inputs.map((p, i) => generate(p, `${name}.${err.name}.err.${i}`));
      const data = iface.encodeErrorResult(err, args);
      const parsed = iface.parseError(data);
      errors.push({
        name: err.format('sighash'),
        data,
        decoded: { name: err.name, signature: err.format('sighash'), selector: err.selector, args: namedList(err.inputs, parsed.args) },
      });
    });
  }

  // Built-in reverts: Error(string) and Panic(uint256).
  for (const message of STRINGS) {
    const data = `0x08c379a0${coder.encode(['string'], [message]).slice(2)}`;
    errors.push({
      name: `Error(string) ${JSON.stringify(message).slice(0, 24)}`,
      data,
      decoded: { name: 'Error', signature: 'Error(string)', selector: '0x08c379a0', args: { message } },
    });
  }
  for (const code of ['1', '17', '18', '50', '81']) {
    const data = `0x4e487b71${coder.encode(['uint256'], [code]).slice(2)}`;
    errors.push({
      name: `Panic(uint256) ${code}`,
      data,
      decoded: { name: 'Panic', signature: 'Panic(uint256)', selector: '0x4e487b71', args: { code } },
    });
  }
  errors.push({
    name: 'unknown selector',
    data: '0xdeadbeef',
    decoded: { name: null, signature: null, selector: '0xdeadbeef', args: {} },
  });
  errors.push({ name: 'empty revert data', data: '0x', decoded: null });

  files['selectors.json'] = {
    description: 'Selectors (functions, errors) and topics (events) of every item of the six compiled ABIs, from ethers Interface.',
    ...selectors,
  };
  files['calls.json'] = {
    description: 'Calldata (ethers Interface.encodeFunctionData) of every function of every contract for generated arguments. args: uints as decimal strings, addresses in mixed case, tuples as positional arrays.',
    cases: calls,
  };
  files['results.json'] = {
    description: 'Return data (ethers Interface.encodeFunctionResult) of every view/pure function; values positional, named by output and component names.',
    cases: results,
  };
  files['errors.json'] = {
    description: 'Revert data of every custom error (deduplicated by selector), Error(string), Panic(uint256), an unknown selector and empty data, with the decoding expected from Abi::decodeRevert against all contract errors.',
    cases: errors,
  };
  files['logs.json'] = {
    description: 'Every event of every contract encoded as a log (ethers Interface.encodeEventLog): topics, data and the arguments by name.',
    cases: logs,
  };

  // Generic abi.encode cases: every type the contracts use, edge values, dynamic data and nesting.
  const generic = [
    ['uint8 edges', ['uint8', 'uint8', 'uint8'], ['0', '1', '255']],
    ['uint16/32', ['uint16', 'uint32'], ['65535', '4294967295']],
    ['uint64 edges', ['uint64', 'uint64', 'uint64'], ['0', '9223372036854775807', '18446744073709551615']],
    ['uint64 dates', ['uint64', 'uint64'], ['1767218400', '0']],
    ['uint256 edges', ['uint256', 'uint256', 'uint256'], ['0', '9223372036854775808', ((1n << 256n) - 1n).toString()]],
    ['uint256 large decimal', ['uint256'], ['115792089237316195423570985008687907853269984665640564039457584007913129639935']],
    ['bools', ['bool', 'bool'], [true, false]],
    ['addresses', ['address', 'address', 'address'], [
      '0x90F8bf6A479f320ead074411a4B0e7944Ea8c9C1', '0x0000000000000000000000000000000000000000', '0xffffffffffffffffffffffffffffffffffffffff']],
    ['fixed bytes', ['bytes1', 'bytes4', 'bytes31', 'bytes32'], [
      '0xab', '0x08c379a0', `0x${'cd'.repeat(31)}`, `0x${'00'.repeat(31)}01`]],
    ['bytes32 zero', ['bytes32'], [`0x${'00'.repeat(32)}`]],
    ['empty string', ['string'], ['']],
    ['strings', ['string', 'string'], ['Tenancy ended', 'Hararé ✓ Mbare 𝄞']],
    ['string 32 and 33 bytes', ['string', 'string'], ['y'.repeat(32), 'z'.repeat(33)]],
    ['bytes lengths', ['bytes', 'bytes', 'bytes', 'bytes'], ['0x', '0x01', `0x${'ee'.repeat(32)}`, `0x${'ff'.repeat(33)}`]],
    ['bytes32[] empty', ['bytes32[]'], [[]]],
    ['bytes32[] proof', ['bytes32', 'bytes32[]', 'bytes32'], [
      `0x${stream('leaf')}`, [`0x${stream('p1')}`, `0x${stream('p2')}`, `0x${stream('p3')}`], `0x${stream('root')}`]],
    ['uint64[3] fixed', ['uint64[3]'], [['1', '2', '18446744073709551615']]],
    ['static tuple', ['(bytes32,address,uint64)'], [[`0x${stream('t1')}`, '0x22d491bde2303f2f43325b2108d26f1eaba1e32b', '1767218400']]],
    ['tenancy import tuple', ['(bytes32,bytes32,bytes32,address,bytes32,uint64,uint64,uint64,uint8)'], [[
      `0x${stream('ti1')}`, `0x${stream('ti2')}`, `0x${stream('ti3')}`, '0x0000000000000000000000000000000000000000',
      `0x${stream('ti4')}`, '1685570400', '1717106400', '1717171200', '1']]],
    ['dynamic tuple', ['(bytes32,string)', 'uint8'], [[`0x${stream('dt')}`, 'reason'], '7']],
    ['string[]', ['string[]'], [['', 'a', 'Hararé']]],
    ['tuple[] with arrays', ['(uint8,bytes32[])[]'], [[['1', [`0x${stream('a1')}`]], ['2', []]]]],
    ['nested arrays', ['uint8[][]'], [[['1', '2'], [], ['3']]]],
    ['proposal digest preimage', ['bytes32', 'bytes32', 'address', 'bytes32', 'uint64', 'uint64'], [
      `0x${stream('pk')}`, `0x${stream('sk')}`, '0xd03ea8624C8C5987235048901fB614fDcA89b117', `0x${stream('ch')}`, '1748728800', '0']],
    ['request digest preimage', ['address', 'bytes32', 'uint8', 'uint64'], [
      '0x28a8746e75304c0780E011BEd21C72cD78cd535E', `0x${stream('dk')}`, '6', '1790000000']],
    ['no values', [], []],
  ];
  files['encode.json'] = {
    description: 'abi.encode (ethers AbiCoder) of generic type lists; values as given to the encoder, decoded the normalised form.',
    cases: generic.map(([name, types, values]) => {
      const encoded = coder.encode(types, values);
      const params = types.map((t) => ethers.ParamType.from(t));
      const decoded = coder.decode(types, encoded);
      return { name, types, values, encoded, decoded: params.map((p, i) => norm(p, decoded[i])) };
    }),
  };

  // §12 attestation digests, computed exactly as TenancyAttestation.proposalDigest and
  // InvestigativeAccess.requestDigest do: keccak256(abi.encode(...)), one 32-byte word per value.
  const proposal = [];
  const request = [];
  for (let i = 0; i < 6; i += 1) {
    const p = {
      propertyKey: `0x${stream(`pd${i}.pk`)}`,
      spaceKey: `0x${stream(`pd${i}.sk`)}`,
      tenant: ethers.getAddress(`0x${stream(`pd${i}.t`).slice(0, 40)}`),
      contentHash: `0x${stream(`pd${i}.ch`)}`,
      startDate: String(1685570400 + i * 86400 * 97),
      endDate: i % 2 === 0 ? '0' : String(1717106400 + i * 86400 * 31),
    };
    p.digest = ethers.keccak256(coder.encode(
      ['bytes32', 'bytes32', 'address', 'bytes32', 'uint64', 'uint64'],
      [p.propertyKey, p.spaceKey, p.tenant, p.contentHash, p.startDate, p.endDate],
    ));
    proposal.push(p);
    const r = {
      officer: ethers.getAddress(`0x${stream(`rd${i}.o`).slice(0, 40)}`),
      docketHash: `0x${stream(`rd${i}.d`)}`,
      scopeMask: String((i % 7) + 1),
      expiresAt: String(1790000000 + i * 3600),
    };
    r.digest = ethers.keccak256(coder.encode(['address', 'bytes32', 'uint8', 'uint64'], [r.officer, r.docketHash, r.scopeMask, r.expiresAt]));
    request.push(r);
  }
  files['digests.json'] = {
    description: 'The §12 attestation digests: proposal = keccak256(abi.encode(propertyKey, spaceKey, tenant, contentHash, startDate, endDate)); request = keccak256(abi.encode(officer, docketHash, scopeMask, expiresAt)).',
    proposal,
    request,
  };

  return files;
}

function main() {
  const check = process.argv.includes('--check');
  const files = build();
  let stale = 0;
  fs.mkdirSync(OUT, { recursive: true });
  for (const [name, content] of Object.entries(files)) {
    const file = path.join(OUT, name);
    const text = `${JSON.stringify(content, null, 4)}\n`;
    if (check) {
      const current = fs.existsSync(file) ? fs.readFileSync(file, 'utf8').replace(/\r\n/g, '\n') : null;
      if (current !== text) {
        console.error(`stale: tests/fixtures/abi/${name}`);
        stale += 1;
      }
    } else {
      fs.writeFileSync(file, text, { encoding: 'utf8' });
      console.log(`wrote tests/fixtures/abi/${name}`);
    }
  }
  if (check) {
    console.log(stale === 0 ? 'ABI fixtures are up to date.' : `${stale} ABI fixture file(s) differ: re-run without --check.`);
    process.exitCode = stale === 0 ? 0 : 1;
  }
}

if (require.main === module) {
  main();
}

module.exports = { build };
