'use strict';

/**
 * Structured JSON logging: one JSON object per line on stdout.
 *
 * Rules (docs/CHAIN-ARCHITECTURE.md §1, §7):
 *  - never log a request body, a header value, the shared secret or the signer key;
 *  - log events by name with small, non-personal fields (contract, function, tx hash, nonce, codes).
 * As a second line of defence every line is scrubbed of the configured secret values before it is
 * written, so a secret that slipped into a field or an error message still never reaches the log.
 */

const LEVELS = { debug: 10, info: 20, warn: 30, error: 40 };

/**
 * JSON.stringify replacer: BigInt as a decimal string, Error as {name, code, message}.
 * @param {string} _key
 * @param {*} value
 * @returns {*}
 */
function replacer(_key, value) {
  if (typeof value === 'bigint') {
    return value.toString();
  }
  if (value instanceof Error) {
    return { name: value.name, code: value.code, message: value.message };
  }
  return value;
}

/**
 * Builds the list of strings that must never appear in a log line.
 * A hex private key is scrubbed with and without its 0x prefix, in any letter case.
 * @param {Array<string|undefined|null>} secrets
 * @returns {RegExp|null}
 */
function redactionPattern(secrets) {
  const needles = new Set();
  for (const secret of secrets) {
    if (typeof secret !== 'string' || secret.length < 8) {
      continue;
    }
    needles.add(secret);
    if (/^0x[0-9a-fA-F]+$/.test(secret)) {
      needles.add(secret.slice(2));
    }
  }
  if (needles.size === 0) {
    return null;
  }
  const escaped = [...needles]
    .sort((a, b) => b.length - a.length)
    .map((s) => s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'));
  return new RegExp(escaped.join('|'), 'gi');
}

/**
 * @typedef {object} Logger
 * @property {(event: string, fields?: object) => void} debug
 * @property {(event: string, fields?: object) => void} info
 * @property {(event: string, fields?: object) => void} warn
 * @property {(event: string, fields?: object) => void} error
 */

/**
 * Creates a logger.
 * @param {object} [options]
 * @param {string} [options.level] Minimum level: debug, info, warn or error (default info).
 * @param {Array<string|undefined|null>} [options.redact] Secret values to scrub from every line.
 * @param {(line: string) => void} [options.write] Line sink (default: process.stdout).
 * @returns {Logger}
 */
function createLogger({ level = 'info', redact = [], write } = {}) {
  const min = LEVELS[level] ?? LEVELS.info;
  const pattern = redactionPattern(redact);
  const sink = write || ((line) => process.stdout.write(`${line}\n`));

  const log = (lvl, event, fields = {}) => {
    if (LEVELS[lvl] < min) {
      return;
    }
    let line;
    try {
      line = JSON.stringify({ ts: new Date().toISOString(), level: lvl, service: 'potvms-bridge', event, ...fields }, replacer);
    } catch {
      line = JSON.stringify({ ts: new Date().toISOString(), level: lvl, service: 'potvms-bridge', event, note: 'unserialisable fields' });
    }
    if (pattern !== null) {
      line = line.replace(pattern, '[REDACTED]');
    }
    sink(line);
  };

  return {
    debug: (event, fields) => log('debug', event, fields),
    info: (event, fields) => log('info', event, fields),
    warn: (event, fields) => log('warn', event, fields),
    error: (event, fields) => log('error', event, fields),
  };
}

/** A logger that discards everything. */
const silentLogger = createLogger({ level: 'error', write: () => {} });

module.exports = { createLogger, silentLogger, LEVELS };
