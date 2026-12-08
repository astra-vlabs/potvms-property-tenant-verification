// Generates tests/fixtures/chain-verify/public-verify.json: the public on-chain certificate check (TC31) encoded
// by an implementation other than the PHP under test. ethers v6 (from bridge/node_modules) computes, for fixed
// verify tokens:
//   - the certificate key keccak256("potvms:certificate:" + token)  (docs/CHAIN-ARCHITECTURE.md §2 C2);
//   - the calldata of CertificateRegistry.verify / provenanceOf / recordOf for that key, and the exact JSON-RPC
//     eth_call body a verifier sends to the CertificateRegistry address of tests/Support/ChainTestDeployment;
//   - the return data of verify for each status (UNKNOWN, VALID, EXPIRED, REVOKED), of provenanceOf and recordOf.
// tests/Feature/Chain/integrity/PublicChainVerificationTest.php answers the page's eth_calls with these bytes
// and checks that PHP sends exactly these requests and reads these answers.
//
//   node tests/js/generate-verify-fixture.mjs           write the fixture
//   node tests/js/generate-verify-fixture.mjs --check   exit 1 if the committed fixture differs from a fresh run
//
// Deterministic: fixed tokens, times and hashes. No personal data.

import { createRequire } from 'node:module';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = join(here, '..', '..');
const require = createRequire(join(root, 'bridge', 'package.json'));
const { ethers } = require('ethers');

const CHECK = process.argv.includes('--check');
const out = join(root, 'tests', 'fixtures', 'chain-verify', 'public-verify.json');

const abis = JSON.parse(readFileSync(join(root, 'tests', 'fixtures', 'abi', 'contracts.json'), 'utf8')).contracts;
const registry = new ethers.Interface(abis.CertificateRegistry);
// ChainTestDeployment: '0x' . str_pad(dechex(0xC0DE00 + index), 40, 'a', STR_PAD_LEFT); CertificateRegistry is index 3.
const address = '0x' + (0xc0de00 + 3).toString(16).padStart(40, 'a');

const keyOf = (token) => ethers.keccak256(ethers.toUtf8Bytes('potvms:certificate:' + token));
const request = (data) => JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'eth_call', params: [{ to: address, data }, 'latest'] });

const tokens = [
  'Tc31-PublicCheck_NoSessionNoWallet-0123456789',
  'q8P0oYp2-7xZ_c3VvJm1nKsRw4tUe5iLd6hGf9aBqWE',
];
const tenancyKey = ethers.keccak256(ethers.toUtf8Bytes('potvms:tenancy:7a1c2d3e-4f50-4a6b-8c7d-9e0f1a2b3c4d'));
const contentHash = ethers.keccak256(ethers.toUtf8Bytes('fixture content commitment'));
const issuedAt = 1790000000n; // 2026-09-21 16:13:20 UTC
const expiresAt = 1797776000n;
const block = 1288n;

const cases = tokens.map((token) => {
  const key = keyOf(token);
  const call = (fn) => {
    const data = registry.encodeFunctionData(fn, [key]);
    return { data, request: request(data) };
  };
  return {
    token,
    key,
    contract: address,
    calls: { verify: call('verify'), provenanceOf: call('provenanceOf'), recordOf: call('recordOf') },
    results: {
      verify: {
        unknown: registry.encodeFunctionResult('verify', [0, 0, 0, 0]),
        valid: registry.encodeFunctionResult('verify', [1, issuedAt, expiresAt, block]),
        expired: registry.encodeFunctionResult('verify', [2, issuedAt, expiresAt, block]),
        revoked: registry.encodeFunctionResult('verify', [3, issuedAt, expiresAt, block]),
      },
      provenanceOf: {
        unknown: registry.encodeFunctionResult('provenanceOf', [0]),
        two_party: registry.encodeFunctionResult('provenanceOf', [1]),
        imported: registry.encodeFunctionResult('provenanceOf', [2]),
      },
      recordOf: {
        unknown: registry.encodeFunctionResult('recordOf', [ethers.ZeroHash, ethers.ZeroHash]),
        known: registry.encodeFunctionResult('recordOf', [contentHash, tenancyKey]),
      },
    },
  };
});

const fixture = {
  description: 'Public on-chain certificate check (TC31), encoded with ethers v6 from the compiled CertificateRegistry ABI. '
    + 'Keys: keccak256("potvms:certificate:" + token). Times are unix seconds; block is the anchoring block.',
  expected: {
    issued_at: Number(issuedAt),
    expires_at: Number(expiresAt),
    block_number: Number(block),
    content_hash: contentHash,
    tenancy_key: tenancyKey,
  },
  cases,
};
const text = JSON.stringify(fixture, null, 4) + '\n';

if (CHECK) {
  let current = '';
  try {
    current = readFileSync(out, 'utf8');
  } catch {
    current = '';
  }
  if (current !== text) {
    console.error('stale: tests/fixtures/chain-verify/public-verify.json');
    process.exit(1);
  }
  console.log('ok: tests/fixtures/chain-verify/public-verify.json');
} else {
  mkdirSync(dirname(out), { recursive: true });
  writeFileSync(out, text);
  console.log('wrote tests/fixtures/chain-verify/public-verify.json');
}
