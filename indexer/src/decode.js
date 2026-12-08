'use strict';

/**
 * Turns raw logs into chain_events rows and revert data into error names.
 *
 * args_json holds the event arguments by name, in ABI order: bytes32 and address values as
 * lowercase 0x hex, unsigned integers as decimal strings (uint256 does not fit a JSON number), bools
 * as JSON booleans. record_key is the event's first bytes32 argument (a record key, an audit root,
 * or an institution key), or null when the event has none.
 */

/** Stored when a log from a POTVMS contract does not match its ABI (a stale deployment.json). */
const UNKNOWN_EVENT = 'Unknown';

const ERROR_SELECTOR = '0x08c379a0'; // Error(string)
const PANIC_SELECTOR = '0x4e487b71'; // Panic(uint256)

/**
 * @param {import('ethers').ParamType} param
 * @param {unknown} value
 */
function formatValue(param, value) {
  if (value && typeof value === 'object' && value._isIndexed) {
    // An indexed dynamic value (string, bytes, array) is only its keccak hash in the topic.
    return value.hash === null ? null : String(value.hash).toLowerCase();
  }
  if (param.baseType === 'tuple') {
    const out = {};
    param.components.forEach((component, i) => {
      out[component.name || String(i)] = formatValue(component, value[i]);
    });
    return out;
  }
  if (param.baseType === 'array') {
    return Array.from(value, (item) => formatValue(param.arrayChildren, item));
  }
  if (param.type === 'address') {
    return String(value).toLowerCase();
  }
  if (param.type === 'bool') {
    return Boolean(value);
  }
  if (param.type.startsWith('uint') || param.type.startsWith('int')) {
    return BigInt(value).toString(10);
  }
  if (param.type.startsWith('bytes')) {
    return String(value).toLowerCase();
  }
  return value;
}

/**
 * Decodes one log of a POTVMS contract.
 * @param {{ address: string, topics: string[], data: string }} log
 * @param {{ byAddress: Map<string, { name: string, address: string, iface: import('ethers').Interface }> }} deployment
 * @returns {{ contractName: string, contractAddress: string, eventName: string, recordKey: string|null, args: object, decoded: boolean } | null}
 *   null when the log is not from a POTVMS contract
 */
function decodeLog(log, deployment) {
  const address = String(log.address).toLowerCase();
  const contract = deployment.byAddress.get(address);
  if (!contract) {
    return null;
  }
  let parsed = null;
  try {
    parsed = contract.iface.parseLog({ topics: log.topics, data: log.data });
  } catch (error) {
    parsed = null;
  }
  if (!parsed) {
    return {
      contractName: contract.name,
      contractAddress: address,
      eventName: UNKNOWN_EVENT,
      recordKey: null,
      args: { topics: log.topics.map((t) => t.toLowerCase()), data: String(log.data).toLowerCase() },
      decoded: false,
    };
  }
  const args = {};
  let recordKey = null;
  parsed.fragment.inputs.forEach((input, i) => {
    const value = formatValue(input, parsed.args[i]);
    args[input.name || String(i)] = value;
    if (recordKey === null && input.type === 'bytes32') {
      recordKey = value;
    }
  });
  return {
    contractName: contract.name,
    contractAddress: address,
    eventName: parsed.name,
    recordKey,
    args,
    decoded: true,
  };
}

/**
 * The name of the error in revert data: a POTVMS custom error ("NotTenancyTenant"), "Panic(0x11)",
 * "Error" for a require message (its text is not kept: it is not a fixed code), or
 * "UnknownError(0x12345678)". Only names go to chain_anchors.last_error, never arguments.
 * @param {string|null} data
 * @param {import('ethers').Interface} errorIface
 * @returns {string|null} null when there is no revert data
 */
function decodeRevertName(data, errorIface) {
  if (typeof data !== 'string' || data.length < 10) {
    return null;
  }
  const selector = data.slice(0, 10).toLowerCase();
  if (selector === ERROR_SELECTOR) {
    return 'Error';
  }
  if (selector === PANIC_SELECTOR) {
    try {
      const code = BigInt(`0x${data.slice(10, 74) || '0'}`);
      return `Panic(0x${code.toString(16)})`;
    } catch (error) {
      return 'Panic';
    }
  }
  try {
    const parsed = errorIface.parseError(data);
    if (parsed) {
      return parsed.name;
    }
  } catch (error) {
    // fall through
  }
  return `UnknownError(${selector})`;
}

module.exports = { UNKNOWN_EVENT, decodeLog, decodeRevertName, formatValue };
