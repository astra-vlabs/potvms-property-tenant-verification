'use strict';

/**
 * Startup guard, configuration part (docs/CHAIN-ARCHITECTURE.md §7): localhost-only bind, a strong
 * shared secret, a signer key that is present and never echoed, chain 1337 unless
 * ALLOW_PRODUCTION_CHAIN=1, and Ganache's public keys only on chain 1337.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs');
const os = require('os');
const path = require('path');
const { ethers } = require('ethers');
const { parseConfig, readEnv, assertLocalHost, ROOT_DIR, PUBLIC_DEV_ADDRESSES } = require('../src/config');
const { ConfigError } = require('../src/errors');

const RANDOM_KEY = ethers.Wallet.createRandom().privateKey;
const SECRET = 'x'.repeat(16) + 'Y'.repeat(16) + '-longer-than-32';

/** Ganache `-d` key 0, derived at run time from the published mnemonic (§10): chain 1337 only. */
const PUBLIC_KEY_0 = ethers.HDNodeWallet.fromPhrase(
  'myth like bonus scare over problem client lizard pioneer submit female collect',
  undefined,
  "m/44'/60'/0'/0/0",
).privateKey;

const base = (overrides = {}) => ({
  CHAIN_RPC_URL: 'http://127.0.0.1:8545',
  CHAIN_ID: '1337',
  BRIDGE_SECRET: SECRET,
  BRIDGE_SIGNER_KEY: RANDOM_KEY,
  ...overrides,
});

/**
 * @param {object} vars
 * @param {string} code
 */
function refuses(vars, code) {
  assert.throws(() => parseConfig(vars), (err) => err instanceof ConfigError && err.code === code, `expected ${code}`);
}

test('a valid configuration has safe defaults and hides its secrets', () => {
  const config = parseConfig(base());
  assert.equal(config.host, '127.0.0.1');
  assert.equal(config.port, 3001);
  assert.equal(config.chainId, 1337);
  assert.equal(config.developmentChain, true);
  assert.equal(config.allowProductionChain, false);
  assert.equal(config.deploymentPath, path.join(ROOT_DIR, 'storage', 'chain', 'deployment.json'));
  assert.equal(config.signerAddress, new ethers.Wallet(RANDOM_KEY).address);
  assert.equal(config.secret, SECRET);
  assert.equal(config.signerKey, RANDOM_KEY);
  const serialised = JSON.stringify(config);
  assert.ok(!serialised.includes(SECRET), 'secret must not serialise');
  assert.ok(!serialised.toLowerCase().includes(RANDOM_KEY.slice(2).toLowerCase()), 'signer key must not serialise');
  assert.ok(!Object.keys(config).includes('secret'));
  assert.ok(!Object.keys(config).includes('signerKey'));
  assert.ok(Object.isFrozen(config));
});

test('refuses to bind anywhere but 127.0.0.1', () => {
  for (const host of ['0.0.0.0', 'localhost', '::', '::1', '192.168.0.10', '127.0.0.2']) {
    refuses(base({ BRIDGE_HOST: host }), 'NON_LOCAL_BIND');
    assert.throws(() => assertLocalHost(host), (err) => err.code === 'NON_LOCAL_BIND');
  }
  assert.equal(parseConfig(base({ BRIDGE_HOST: '127.0.0.1' })).host, '127.0.0.1');
});

test('refuses a missing, short or unprintable shared secret', () => {
  refuses(base({ BRIDGE_SECRET: undefined }), 'MISSING_SECRET');
  refuses(base({ BRIDGE_SECRET: '' }), 'MISSING_SECRET');
  refuses(base({ BRIDGE_SECRET: 'a'.repeat(31) }), 'WEAK_SECRET');
  refuses(base({ BRIDGE_SECRET: `${'a'.repeat(20)} ${'b'.repeat(20)}` }), 'INVALID_SECRET');
  assert.equal(parseConfig(base({ BRIDGE_SECRET: 'a'.repeat(32) })).secret, 'a'.repeat(32));
});

test('refuses a missing or invalid signer key without echoing it', () => {
  refuses(base({ BRIDGE_SIGNER_KEY: undefined }), 'MISSING_SIGNER_KEY');
  refuses(base({ BRIDGE_SIGNER_KEY: '   ' }), 'MISSING_SIGNER_KEY');
  const bad = '0x1234abcd';
  refuses(base({ BRIDGE_SIGNER_KEY: bad }), 'INVALID_SIGNER_KEY');
  refuses(base({ BRIDGE_SIGNER_KEY: `0x${'0'.repeat(64)}` }), 'INVALID_SIGNER_KEY');
  refuses(base({ BRIDGE_SIGNER_KEY: `0x${'g'.repeat(64)}` }), 'INVALID_SIGNER_KEY');
  try {
    parseConfig(base({ BRIDGE_SIGNER_KEY: `${RANDOM_KEY}ff` }));
    assert.fail('expected a refusal');
  } catch (err) {
    assert.ok(!err.message.includes(RANDOM_KEY.slice(2)), 'the message must not contain the key');
  }
  assert.equal(parseConfig(base({ BRIDGE_SIGNER_KEY: RANDOM_KEY.slice(2) })).signerKey, RANDOM_KEY);
});

test('refuses a missing or non-http RPC URL', () => {
  refuses(base({ CHAIN_RPC_URL: undefined }), 'MISSING_RPC_URL');
  refuses(base({ CHAIN_RPC_URL: 'not a url' }), 'INVALID_RPC_URL');
  refuses(base({ CHAIN_RPC_URL: 'ws://127.0.0.1:8545' }), 'INVALID_RPC_URL');
  assert.equal(parseConfig(base({ CHAIN_RPC_URL: 'https://user:pw@node.example.test/v3' })).rpcOrigin, 'https://node.example.test');
});

test('chain id guard: 1337 only, unless ALLOW_PRODUCTION_CHAIN=1 (and never with a public Ganache key)', () => {
  refuses(base({ CHAIN_ID: undefined }), 'MISSING_CHAIN_ID');
  refuses(base({ CHAIN_ID: 'abc' }), 'INVALID_SETTING');
  refuses(base({ CHAIN_ID: '0' }), 'INVALID_SETTING');
  refuses(base({ CHAIN_ID: '1338' }), 'PRODUCTION_CHAIN_REFUSED');
  refuses(base({ CHAIN_ID: '1', ALLOW_PRODUCTION_CHAIN: '0' }), 'PRODUCTION_CHAIN_REFUSED');
  refuses(base({ CHAIN_ID: '1338', ALLOW_PRODUCTION_CHAIN: 'yes' }), 'INVALID_SETTING');

  const allowed = parseConfig(base({ CHAIN_ID: '1338', ALLOW_PRODUCTION_CHAIN: '1' }));
  assert.equal(allowed.chainId, 1338);
  assert.equal(allowed.developmentChain, false);
  assert.equal(allowed.allowProductionChain, true);

  assert.ok(PUBLIC_DEV_ADDRESSES.has(new ethers.Wallet(PUBLIC_KEY_0).address.toLowerCase()));
  refuses(base({ CHAIN_ID: '1338', ALLOW_PRODUCTION_CHAIN: '1', BRIDGE_SIGNER_KEY: PUBLIC_KEY_0 }), 'PUBLIC_KEY_ON_PRODUCTION_CHAIN');
  assert.equal(parseConfig(base({ BRIDGE_SIGNER_KEY: PUBLIC_KEY_0 })).chainId, 1337, 'the public dev key is fine on chain 1337');
});

test('numeric settings are range-checked', () => {
  refuses(base({ BRIDGE_PORT: '70000' }), 'INVALID_SETTING');
  refuses(base({ BRIDGE_PORT: 'abc' }), 'INVALID_SETTING');
  refuses(base({ BRIDGE_RPC_TIMEOUT_MS: '5' }), 'INVALID_SETTING');
  refuses(base({ BRIDGE_LOG_LEVEL: 'verbose' }), 'INVALID_SETTING');
  assert.equal(parseConfig(base({ BRIDGE_PORT: '3999' })).port, 3999);
});

test('DEPLOYMENT_PATH: absolute kept, relative resolved against the repository root', () => {
  const abs = path.join(os.tmpdir(), 'deployment.json');
  assert.equal(parseConfig(base({ DEPLOYMENT_PATH: abs })).deploymentPath, path.normalize(abs));
  assert.equal(
    parseConfig(base({ DEPLOYMENT_PATH: 'storage/chain/other.json' })).deploymentPath,
    path.join(ROOT_DIR, 'storage', 'chain', 'other.json'),
  );
  assert.equal(
    parseConfig(base({ DEPLOYMENT_PATH: 'x/d.json' }), { rootDir: path.join(os.tmpdir(), 'root') }).deploymentPath,
    path.join(os.tmpdir(), 'root', 'x', 'd.json'),
  );
});

test('readEnv: bridge/.env values, overridden by the process environment', () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'potvms-bridge-env-'));
  const file = path.join(dir, '.env');
  fs.writeFileSync(file, [
    '# generated by php bin/chain-env.php',
    'CHAIN_RPC_URL=http://127.0.0.1:8545',
    'CHAIN_ID=1337',
    `BRIDGE_SECRET="${SECRET}"`,
    `BRIDGE_SIGNER_KEY=${RANDOM_KEY}`,
    'BRIDGE_PORT=3001',
    'UNRELATED=ignored',
    '',
  ].join('\n'));
  try {
    const vars = readEnv({ envFile: file, env: { BRIDGE_PORT: '3002', PATH: '/bin' } });
    assert.equal(vars.CHAIN_RPC_URL, 'http://127.0.0.1:8545');
    assert.equal(vars.BRIDGE_SECRET, SECRET);
    assert.equal(vars.BRIDGE_PORT, '3002', 'the process environment wins');
    assert.equal(vars.UNRELATED, undefined);
    assert.equal(vars.PATH, undefined);
    assert.equal(parseConfig(vars).port, 3002);
    assert.deepEqual(readEnv({ envFile: path.join(dir, 'missing.env'), env: {} }), {});
  } finally {
    fs.rmSync(dir, { recursive: true, force: true });
  }
});
