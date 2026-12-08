'use strict';

/**
 * Starts a bridge for a test (port 0, so the OS picks a free port) and talks to it over real HTTP.
 * Every log line is captured, so tests can assert what was (and was not) logged.
 */

const crypto = require('crypto');
const http = require('http');
const { parseConfig } = require('../../src/config');
const { createLogger } = require('../../src/logger');
const { startBridge } = require('../../src/app');

/** A fresh 64-character shared secret per test process. */
const SECRET = crypto.randomBytes(32).toString('hex');

/**
 * @param {object} vars Overrides of the environment-style settings.
 * @returns {Readonly<object>}
 */
function makeConfig(vars) {
  return parseConfig({
    BRIDGE_PORT: '0',
    BRIDGE_SECRET: SECRET,
    CHAIN_ID: '1337',
    BRIDGE_RPC_TIMEOUT_MS: '5000',
    BRIDGE_WAIT_TIMEOUT_MS: '5000',
    ...vars,
  });
}

/**
 * @param {object} vars Settings (CHAIN_RPC_URL, DEPLOYMENT_PATH, BRIDGE_SIGNER_KEY, …).
 * @param {object} [options]
 * @param {Function} [options.nonceTrackerFactory]
 * @returns {Promise<object>} `{ bridge, config, logs, events(name), request(method, path, body?, opts?), close() }`
 */
async function startTestBridge(vars, { nonceTrackerFactory } = {}) {
  const config = makeConfig(vars);
  const logs = [];
  const logger = createLogger({ level: 'debug', redact: [config.secret, config.signerKey], write: (line) => logs.push(line) });
  const bridge = await startBridge(config, { logger, nonceTrackerFactory });

  /**
   * @param {string} method
   * @param {string} path
   * @param {*} [body]
   * @param {{secret?: string|null, headers?: object, raw?: string}} [opts]
   * @returns {Promise<{status: number, body: *, headers: Headers}>}
   */
  const request = async (method, path, body, opts = {}) => {
    const headers = { ...(opts.headers || {}) };
    const secret = opts.secret === undefined ? SECRET : opts.secret;
    if (secret !== null) {
      headers['X-Bridge-Secret'] = secret;
    }
    let payload;
    if (opts.raw !== undefined) {
      payload = opts.raw;
    } else if (body !== undefined) {
      payload = JSON.stringify(body);
      headers['Content-Type'] = headers['Content-Type'] || 'application/json';
    }
    const res = await fetch(`${bridge.url}${path}`, { method, headers, body: payload });
    const text = await res.text();
    let parsed = null;
    try {
      parsed = text === '' ? null : JSON.parse(text);
    } catch {
      parsed = text;
    }
    return { status: res.status, body: parsed, headers: res.headers };
  };

  return {
    bridge,
    config,
    logs,
    events: (name) => logs.map((l) => JSON.parse(l)).filter((e) => e.event === name),
    request,
    close: () => bridge.close(),
  };
}

/**
 * A raw HTTP request with full control of the headers (Host, Origin), which fetch does not allow.
 * @param {number} port
 * @param {{method?: string, path: string, headers?: object, body?: string}} options
 * @returns {Promise<{status: number, body: *}>}
 */
function rawRequest(port, { method = 'GET', path, headers = {}, body }) {
  return new Promise((resolve, reject) => {
    const req = http.request({ host: '127.0.0.1', port, method, path, headers, setHost: false }, (res) => {
      let data = '';
      res.setEncoding('utf8');
      res.on('data', (chunk) => {
        data += chunk;
      });
      res.on('end', () => {
        let parsed = null;
        try {
          parsed = data === '' ? null : JSON.parse(data);
        } catch {
          parsed = data;
        }
        resolve({ status: res.statusCode, body: parsed });
      });
    });
    req.on('error', reject);
    if (body !== undefined) {
      req.write(body);
    }
    req.end();
  });
}

module.exports = { SECRET, makeConfig, rawRequest, startTestBridge };
