'use strict';

/**
 * Input validation for every bridge endpoint. Nothing reaches the ABI encoder or the chain without
 * passing through here. A failure is a ValidationError (HTTP 400) naming the field and a stable code.
 *
 * Accepted wire formats:
 *  - bytes32: "0x" + 64 hex digits (any case; returned lowercase);
 *  - address: "0x" + 40 hex digits; mixed case must be a valid EIP-55 checksum (returned checksummed);
 *  - uintN:   a non-negative JSON integer up to 2^53-1, or a decimal string (no sign, no leading zeros)
 *             for larger values; must fit in N bits (returned as BigInt);
 *  - bool:    JSON true or false only;
 *  - role:    a POTVMSRegistry.Role name ("TENANT") or its number 0-9.
 * Semantic rules (zero keys aside) are left to the contracts, whose reverts come back as HTTP 409.
 */

const { ethers } = require('ethers');
const { ValidationError } = require('./errors');

const BYTES32_RE = /^0x[0-9a-fA-F]{64}$/;
const ADDRESS_RE = /^0x[0-9a-fA-F]{40}$/;
const DECIMAL_RE = /^(0|[1-9][0-9]*)$/;
const SIGNATURE_RE = /^0x[0-9a-fA-F]{130}$/;
const ZERO_BYTES32 = `0x${'0'.repeat(64)}`;

/** POTVMSRegistry.Role (enum order, contracts/REASON-CODES.md). */
const ROLES = Object.freeze({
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
});

/** Maximum UTF-8 length of a /recover message. */
const MAX_MESSAGE_BYTES = 4096;

/**
 * @param {*} value
 * @returns {boolean} True for a plain JSON object (not null, not an array).
 */
function isPlainObject(value) {
  return value !== null && typeof value === 'object' && !Array.isArray(value)
    && (Object.getPrototypeOf(value) === Object.prototype || Object.getPrototypeOf(value) === null);
}

/**
 * Checks that `body` is an object with exactly the allowed fields and every required one.
 * @param {*} body
 * @param {string[]} allowed
 * @param {string[]} [required] Defaults to all allowed fields.
 * @param {string} [label] Name used in messages.
 * @returns {object} The body.
 */
function fields(body, allowed, required = allowed, label = 'body') {
  if (!isPlainObject(body)) {
    throw new ValidationError('INVALID_BODY', `The ${label} must be a JSON object.`);
  }
  for (const key of Object.keys(body)) {
    if (!allowed.includes(key)) {
      throw new ValidationError('UNKNOWN_FIELD', `Unknown field "${key}".`, key);
    }
  }
  for (const key of required) {
    if (!Object.prototype.hasOwnProperty.call(body, key) || body[key] === undefined) {
      throw new ValidationError('MISSING_FIELD', `Missing field "${key}".`, key);
    }
  }
  return body;
}

/**
 * @param {*} value
 * @param {string} field
 * @param {{nonZero?: boolean}} [options]
 * @returns {string} Lowercase 0x-prefixed 32-byte hex.
 */
function bytes32(value, field, { nonZero = false } = {}) {
  if (typeof value !== 'string' || !BYTES32_RE.test(value)) {
    throw new ValidationError('INVALID_BYTES32', `"${field}" must be 0x followed by 64 hex digits.`, field);
  }
  const normalised = value.toLowerCase();
  if (nonZero && normalised === ZERO_BYTES32) {
    throw new ValidationError('ZERO_VALUE', `"${field}" must not be zero.`, field);
  }
  return normalised;
}

/**
 * @param {*} value
 * @param {string} field
 * @param {{nonZero?: boolean}} [options]
 * @returns {string} EIP-55 checksummed address.
 */
function address(value, field, { nonZero = false } = {}) {
  if (typeof value !== 'string' || !ADDRESS_RE.test(value)) {
    throw new ValidationError('INVALID_ADDRESS', `"${field}" must be 0x followed by 40 hex digits.`, field);
  }
  let checksummed;
  try {
    checksummed = ethers.getAddress(value);
  } catch {
    throw new ValidationError('INVALID_ADDRESS', `"${field}" has an invalid EIP-55 checksum.`, field);
  }
  if (nonZero && checksummed === ethers.ZeroAddress) {
    throw new ValidationError('ZERO_VALUE', `"${field}" must not be the zero address.`, field);
  }
  return checksummed;
}

/**
 * @param {*} value
 * @param {string} field
 * @param {number} bits 8 to 256.
 * @param {{min?: bigint|number, max?: bigint|number}} [options]
 * @returns {bigint}
 */
function uint(value, field, bits, { min = 0n, max } = {}) {
  let n;
  if (typeof value === 'number') {
    if (!Number.isSafeInteger(value) || value < 0) {
      throw new ValidationError('INVALID_UINT', `"${field}" must be a non-negative integer (use a decimal string above 2^53-1).`, field);
    }
    n = BigInt(value);
  } else if (typeof value === 'string' && DECIMAL_RE.test(value) && value.length <= 78) {
    n = BigInt(value);
  } else {
    throw new ValidationError('INVALID_UINT', `"${field}" must be a non-negative integer or a decimal string.`, field);
  }
  const upper = max === undefined ? (1n << BigInt(bits)) - 1n : BigInt(max);
  if (n < BigInt(min) || n > upper) {
    throw new ValidationError('OUT_OF_RANGE', `"${field}" must be between ${BigInt(min)} and ${upper}.`, field);
  }
  return n;
}

/**
 * @param {*} value
 * @param {string} field
 * @returns {boolean}
 */
function bool(value, field) {
  if (value !== true && value !== false) {
    throw new ValidationError('INVALID_BOOL', `"${field}" must be true or false.`, field);
  }
  return value;
}

/**
 * @param {*} value A role name or number.
 * @param {string} field
 * @returns {number}
 */
function role(value, field) {
  if (typeof value === 'string' && Object.prototype.hasOwnProperty.call(ROLES, value)) {
    return ROLES[value];
  }
  if (typeof value === 'number' && Number.isInteger(value) && value >= 0 && value <= 9) {
    return value;
  }
  throw new ValidationError('INVALID_ROLE', `"${field}" must be a role name (${Object.keys(ROLES).join(', ')}) or 0-9.`, field);
}

/**
 * @param {*} value
 * @returns {string} Lowercase transaction hash.
 */
function txHash(value) {
  if (typeof value !== 'string' || !BYTES32_RE.test(value)) {
    throw new ValidationError('INVALID_TX_HASH', 'The transaction hash must be 0x followed by 64 hex digits.', 'txHash');
  }
  return value.toLowerCase();
}

/**
 * The text a wallet signed with personal_sign (EIP-191), as UTF-8 text.
 * @param {*} value
 * @returns {string}
 */
function message(value) {
  if (typeof value !== 'string' || value.length === 0) {
    throw new ValidationError('INVALID_MESSAGE', '"message" must be a non-empty string.', 'message');
  }
  if (Buffer.byteLength(value, 'utf8') > MAX_MESSAGE_BYTES) {
    throw new ValidationError('INVALID_MESSAGE', `"message" must be at most ${MAX_MESSAGE_BYTES} bytes.`, 'message');
  }
  if (value.includes('�')) {
    throw new ValidationError('INVALID_MESSAGE', '"message" must be valid UTF-8.', 'message');
  }
  return value;
}

/**
 * A 65-byte r ‖ s ‖ v signature as returned by personal_sign.
 * @param {*} value
 * @returns {string}
 */
function signature(value) {
  if (typeof value !== 'string' || !SIGNATURE_RE.test(value)) {
    throw new ValidationError('INVALID_SIGNATURE', '"signature" must be 0x followed by 130 hex digits (65 bytes).', 'signature');
  }
  return value.toLowerCase();
}

/** First line of every wallet-binding message (docs/CHAIN-ARCHITECTURE.md §15). */
const BINDING_TITLE = 'POTVMS wallet binding';

/**
 * The signed binding that must accompany a role grant: `{message, signature}`, where `message` is the
 * exact personal_sign text of the POTVMS binding challenge, one field per line ("\n" separated):
 *
 *   POTVMS wallet binding
 *   Address: 0x<40 lowercase hex digits>   the address being enrolled
 *   Chain ID: <decimal chain id>           the chain the bridge signs for
 *   Nonce: <32 to 128 lowercase hex digits>  PHP's one-time challenge (chain_binding_nonces)
 *
 * Other lines may follow; each of these labels must appear exactly once. The bridge checks the format
 * and (in app.js) that the signature recovers to the address; the nonce's freshness is PHP's check.
 * @param {*} value
 * @param {string} account The checksummed address being enrolled.
 * @param {number} chainId The configured chain id.
 * @returns {{message: string, signature: string}}
 */
function binding(value, account, chainId) {
  if (value === undefined) {
    throw new ValidationError('MISSING_FIELD', 'Missing field "binding": a role grant needs the address\'s signed binding.', 'binding');
  }
  const proof = fields(value, ['message', 'signature'], ['message', 'signature'], '"binding" object');
  const text = message(proof.message);
  const sig = signature(proof.signature);
  const lines = text.split('\n').map((line) => line.replace(/\r$/, ''));
  const valueOf = (label) => {
    const found = lines.filter((line) => line.startsWith(`${label}: `));
    return found.length === 1 ? found[0].slice(label.length + 2) : null;
  };
  const refuse = (why) => {
    throw new ValidationError('INVALID_BINDING', `The binding message ${why}.`, 'binding');
  };
  if (lines[0] !== BINDING_TITLE) {
    refuse(`must start with "${BINDING_TITLE}"`);
  }
  if (valueOf('Address') !== account.toLowerCase()) {
    refuse('must name the enrolled address once, in lowercase ("Address: 0x…")');
  }
  if (valueOf('Chain ID') !== String(chainId)) {
    refuse(`must name chain ${chainId} once ("Chain ID: ${chainId}")`);
  }
  if (!/^[0-9a-f]{32,128}$/.test(valueOf('Nonce') || '')) {
    refuse('must carry one challenge nonce ("Nonce: " and 32 to 128 lowercase hex digits)');
  }
  return { message: text, signature: sig };
}

/**
 * Parses the `wait` query flag.
 * @param {*} raw
 * @returns {boolean}
 */
function waitFlag(raw) {
  if (raw === undefined || raw === '0' || raw === 'false') {
    return false;
  }
  if (raw === '1' || raw === 'true') {
    return true;
  }
  throw new ValidationError('INVALID_QUERY', 'The "wait" query parameter must be 0, 1, true or false.', 'wait');
}

/**
 * @typedef {object} Param
 * @property {string} name ABI parameter name.
 * @property {string} type bytes32 | address | bool | uint8 | uint32 | uint64 | role | tuple.
 * @property {boolean} [nonZero] Reject zero (bytes32, address).
 * @property {number} [min] Minimum (uint).
 * @property {string} [field] Request field name when it differs from the ABI name.
 * @property {Param[]} [components] Tuple members.
 */

/**
 * Validates one value against a parameter description.
 * @param {Param} param
 * @param {*} value
 * @param {string} label Field label for messages.
 * @returns {*} The ABI-ready value.
 */
function parseParam(param, value, label) {
  switch (param.type) {
    case 'bytes32':
      return bytes32(value, label, { nonZero: param.nonZero === true });
    case 'address':
      return address(value, label, { nonZero: param.nonZero === true });
    case 'bool':
      return bool(value, label);
    case 'role':
      return role(value, label);
    case 'tuple': {
      const names = param.components.map((c) => c.name);
      fields(value, names, names, `"${label}" object`);
      return param.components.map((c) => parseParam(c, value[c.name], `${label}.${c.name}`));
    }
    default: {
      const match = /^uint(\d+)$/.exec(param.type);
      if (match) {
        return uint(value, label, Number(match[1]), { min: param.min ?? 0 });
      }
      throw new Error(`Unsupported parameter type ${param.type}`);
    }
  }
}

/**
 * Validates a request object whose fields are the named parameters (dedicated endpoints).
 * @param {Param[]} params
 * @param {*} body
 * @returns {Array<*>} ABI arguments in order.
 */
function parseNamed(params, body) {
  const names = params.map((p) => p.field || p.name);
  fields(body, names);
  return params.map((p) => parseParam(p, body[p.field || p.name], p.field || p.name));
}

/**
 * Validates a positional argument list (the allow-listed /call endpoint).
 * @param {Param[]} params
 * @param {*} args
 * @returns {Array<*>} ABI arguments in order.
 */
function parsePositional(params, args) {
  if (!Array.isArray(args)) {
    throw new ValidationError('INVALID_ARGS', '"args" must be an array.', 'args');
  }
  if (args.length !== params.length) {
    throw new ValidationError('INVALID_ARGS', `Expected ${params.length} argument(s), got ${args.length}.`, 'args');
  }
  return params.map((p, i) => parseParam(p, args[i], `args[${i}] (${p.name})`));
}

module.exports = {
  BINDING_TITLE,
  MAX_MESSAGE_BYTES,
  ROLES,
  ZERO_BYTES32,
  address,
  binding,
  bool,
  bytes32,
  fields,
  isPlainObject,
  message,
  parseNamed,
  parseParam,
  parsePositional,
  role,
  signature,
  txHash,
  uint,
  waitFlag,
};
