'use strict';

/**
 * Record keys and digests as docs/CHAIN-ARCHITECTURE.md §2 (C1, C2, C4, C5) and §12 define them.
 * Commitments here are stand-ins for salted RCS-1 hashes: the contracts only ever see 32-byte values.
 */

const { ethers } = require('ethers');

const DAY = 86400;
const HARARE_OFFSET = 2 * 3600;

const utf8Key = (preimage) => ethers.keccak256(ethers.toUtf8Bytes(preimage));
const recordKey = (type, id) => utf8Key(`potvms:${type}:${id}`);
const propertyKey = (id) => recordKey('property', id);
const tenancyKey = (id) => recordKey('tenancy', id);
const institutionKey = (id) => recordKey('institution', id);
const zrpRequestKey = (id) => recordKey('zrp_request', id);
const certificateKey = (token) => utf8Key(`potvms:certificate:${token}`);
const spaceKey = (propertyId, unitId = null) => utf8Key(`potvms:space:${propertyId}:${unitId === null ? 'whole' : unitId}`);
const standHash = (stand) => utf8Key(`potvms:stand:${stand.trim().replace(/\s+/g, ' ').toUpperCase()}`);
const commitment = (label) => utf8Key(`test-commitment:${label}`);

/** 00:00 Africa/Harare (UTC+2, no DST) of the day containing unix time `ts`. */
const harareMidnight = (ts) => Math.floor((Number(ts) + HARARE_OFFSET) / DAY) * DAY - HARARE_OFFSET;

const abi = ethers.AbiCoder.defaultAbiCoder();

/** TenancyAttestation.proposalDigest, computed off chain (what PHP puts in the tenant's calldata). */
function proposalDigest({ propertyKey: pk, spaceKey: sk, tenant, contentHash, startDate, endDate }) {
  return ethers.keccak256(abi.encode(
    ['bytes32', 'bytes32', 'address', 'bytes32', 'uint64', 'uint64'],
    [pk, sk, tenant, contentHash, startDate, endDate],
  ));
}

/** InvestigativeAccess.requestDigest, computed off chain. */
function requestDigest({ officer, docketHash, scopeMask, expiresAt }) {
  return ethers.keccak256(abi.encode(['address', 'bytes32', 'uint8', 'uint64'], [officer, docketHash, scopeMask, expiresAt]));
}

/**
 * The wallet-binding challenge text (docs/CHAIN-ARCHITECTURE.md §15) for `wallet`'s address, and its
 * personal_sign signature by that wallet: the proof POST /grant-role requires.
 * @param {import('ethers').Signer & {address: string}} wallet
 * @param {{chainId?: number, address?: string, nonce?: string, signer?: import('ethers').Signer}} [options]
 *   `address` names another address in the text; `signer` signs with another key (negative tests).
 * @returns {Promise<{message: string, signature: string}>}
 */
async function bindingFor(wallet, { chainId = 1337, address, nonce, signer } = {}) {
  const message = [
    'POTVMS wallet binding',
    `Address: ${(address || wallet.address).toLowerCase()}`,
    `Chain ID: ${chainId}`,
    `Nonce: ${nonce || ethers.hexlify(ethers.randomBytes(32)).slice(2)}`,
  ].join('\n');
  return { message, signature: await (signer || wallet).signMessage(message) };
}

/** Fixed demo institution ids (only their keys go on chain). */
const INSTITUTIONS = {
  council: institutionKey('5b0a7c64-2b1e-4d1f-9a83-0c2f7a1d9e01'),
  kopje: institutionKey('5b0a7c64-2b1e-4d1f-9a83-0c2f7a1d9e02'),
  chipo: institutionKey('5b0a7c64-2b1e-4d1f-9a83-0c2f7a1d9e03'),
  cbz: institutionKey('5b0a7c64-2b1e-4d1f-9a83-0c2f7a1d9e04'),
  zrp: institutionKey('5b0a7c64-2b1e-4d1f-9a83-0c2f7a1d9e05'),
  oversight: institutionKey('5b0a7c64-2b1e-4d1f-9a83-0c2f7a1d9e06'),
};

module.exports = {
  DAY,
  INSTITUTIONS,
  bindingFor,
  certificateKey,
  commitment,
  harareMidnight,
  institutionKey,
  propertyKey,
  proposalDigest,
  requestDigest,
  spaceKey,
  standHash,
  tenancyKey,
  zrpRequestKey,
};
