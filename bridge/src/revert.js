'use strict';

/**
 * Revert decoding: turns the raw revert data of a failed call or transaction into
 * `{ name, signature, selector, args, data }`.
 *
 *  - POTVMS custom errors (all six contracts) decode to their name and named arguments, e.g.
 *    `{ name: 'TenancyNotActive', signature: 'TenancyNotActive(bytes32)', args: { tenancyKey: '0x…' } }`;
 *  - `Error(string)` decodes to `{ name: 'Error', args: { message } }`;
 *  - `Panic(uint256)` decodes to `{ name: 'Panic', args: { code: '0x11' } }`;
 *  - unknown selectors and empty data keep `name: null` and the raw `data`.
 * Values are JSON-safe: integers become decimal strings, addresses are checksummed, bytes are hex.
 */

const { ethers } = require('ethers');

const ERROR_STRING_SELECTOR = '0x08c379a0';
const PANIC_SELECTOR = '0x4e487b71';
const REVERT_DATA_RE = /^0x([0-9a-fA-F]{8}([0-9a-fA-F]{2})*)?$/;

/**
 * Converts a decoded ABI value to plain JSON.
 * @param {*} value
 * @param {import('ethers').ParamType} type
 * @returns {*}
 */
function toPlain(value, type) {
  if (type.baseType === 'tuple') {
    const out = {};
    type.components.forEach((component, i) => {
      out[component.name || String(i)] = toPlain(value[i], component);
    });
    return out;
  }
  if (type.baseType === 'array') {
    return Array.from(value, (item) => toPlain(item, type.arrayChildren));
  }
  if (typeof value === 'bigint') {
    return value.toString();
  }
  return value;
}

/**
 * Builds one Interface holding every custom error of the given ABIs, deduplicated by selector.
 * @param {Array<Array<object>>} abis
 * @returns {import('ethers').Interface}
 */
function combinedErrorInterface(abis) {
  const seen = new Map();
  for (const abi of abis) {
    for (const item of abi) {
      if (item.type !== 'error') {
        continue;
      }
      const fragment = ethers.ErrorFragment.from(item);
      if (!seen.has(fragment.selector)) {
        seen.set(fragment.selector, item);
      }
    }
  }
  return new ethers.Interface([...seen.values()]);
}

/**
 * Decodes revert data.
 * @param {string|null|undefined} data Raw revert data (0x-prefixed hex), or null when there was none.
 * @param {Array<import('ethers').Interface>} interfaces Tried in order (the target contract first).
 * @returns {{name: string|null, signature: string|null, selector: string|null, args: object|null, data: string|null}}
 */
function decodeRevert(data, interfaces = []) {
  if (typeof data !== 'string' || !REVERT_DATA_RE.test(data) || data.length < 10) {
    return { name: null, signature: null, selector: null, args: null, data: typeof data === 'string' ? data : null };
  }
  const hex = data.toLowerCase();
  const selector = hex.slice(0, 10);
  const coder = ethers.AbiCoder.defaultAbiCoder();

  try {
    if (selector === ERROR_STRING_SELECTOR) {
      const [text] = coder.decode(['string'], ethers.dataSlice(hex, 4));
      return { name: 'Error', signature: 'Error(string)', selector, args: { message: text }, data: hex };
    }
    if (selector === PANIC_SELECTOR) {
      const [code] = coder.decode(['uint256'], ethers.dataSlice(hex, 4));
      return { name: 'Panic', signature: 'Panic(uint256)', selector, args: { code: ethers.toQuantity(code) }, data: hex };
    }
  } catch {
    return { name: null, signature: null, selector, args: null, data: hex };
  }

  for (const iface of interfaces) {
    let fragment;
    try {
      fragment = iface.getError(selector);
    } catch {
      fragment = null;
    }
    if (!fragment) {
      continue;
    }
    try {
      const values = iface.decodeErrorResult(fragment, hex);
      const args = {};
      fragment.inputs.forEach((input, i) => {
        args[input.name || String(i)] = toPlain(values[i], input);
      });
      return { name: fragment.name, signature: fragment.format('sighash'), selector, args, data: hex };
    } catch {
      // Selector matched but the payload does not decode: try the next interface.
    }
  }
  return { name: null, signature: null, selector, args: null, data: hex };
}

/**
 * Finds the revert data inside an ethers / JSON-RPC error, wherever the node put it
 * (Ganache puts eth_call data in `error.data` but eth_estimateGas data in `error.data.result`).
 * @param {*} err
 * @returns {string|null} The revert data, or null when the error carries none.
 */
function findRevertData(err) {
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
    for (const key of ['data', 'error', 'info', 'cause', 'body']) {
      let child = node[key];
      if (typeof child === 'string' && key === 'body') {
        try {
          child = JSON.parse(child);
        } catch {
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
  return visit(err, 0);
}

module.exports = { combinedErrorInterface, decodeRevert, findRevertData, toPlain };
