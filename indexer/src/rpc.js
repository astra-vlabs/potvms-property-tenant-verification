'use strict';

/**
 * A minimal JSON-RPC 2.0 client over HTTP (Node's built-in fetch), with a timeout per request and
 * batch calls. It is deliberately not an ethers provider: the indexer must tell "the node is down"
 * (RpcUnavailableError, retried with backoff) from "the node answered with an error" (RpcError),
 * and must not start background network detection that logs while the node is down.
 */

class RpcUnavailableError extends Error {
  constructor(message, cause) {
    super(message);
    this.name = 'RpcUnavailableError';
    if (cause) {
      this.cause = cause;
    }
  }
}

class RpcError extends Error {
  constructor(method, error) {
    super(`${method}: ${error && error.message ? error.message : 'JSON-RPC error'}`);
    this.name = 'RpcError';
    this.method = method;
    this.rpcMessage = error && error.message ? error.message : '';
    this.code = error ? error.code : undefined;
    this.data = error ? error.data : undefined;
  }
}

/** Largest number of calls sent in one HTTP batch. */
const MAX_BATCH = 100;

class JsonRpcClient {
  /**
   * @param {string} url
   * @param {{ timeoutMs?: number, fetchImpl?: typeof fetch }} [options]
   */
  constructor(url, options = {}) {
    this.url = url;
    this.label = displayUrl(url);
    this.timeoutMs = options.timeoutMs || 10000;
    this.fetchImpl = options.fetchImpl || globalThis.fetch;
    this.nextId = 1;
  }

  async post(body) {
    let response;
    try {
      response = await this.fetchImpl(this.url, {
        method: 'POST',
        headers: { 'content-type': 'application/json' },
        body: JSON.stringify(body),
        signal: AbortSignal.timeout(this.timeoutMs),
      });
    } catch (error) {
      throw new RpcUnavailableError(`RPC ${this.label} unreachable: ${error.cause?.code || error.name || error.message}`, error);
    }
    let text;
    try {
      text = await response.text();
    } catch (error) {
      throw new RpcUnavailableError(`RPC ${this.label} closed the response: ${error.message}`, error);
    }
    if (response.status >= 500 || response.status === 429) {
      throw new RpcUnavailableError(`RPC ${this.label} answered HTTP ${response.status}`);
    }
    try {
      return JSON.parse(text);
    } catch (error) {
      throw new RpcUnavailableError(`RPC ${this.label} answered HTTP ${response.status} with a non-JSON body`, error);
    }
  }

  /**
   * One call. Throws RpcError when the node answers with an error.
   * @param {string} method
   * @param {unknown[]} [params]
   */
  async call(method, params = []) {
    const id = this.nextId;
    this.nextId += 1;
    const reply = await this.post({ jsonrpc: '2.0', id, method, params });
    if (!reply || typeof reply !== 'object' || Array.isArray(reply)) {
      throw new RpcUnavailableError(`RPC ${this.label} sent a malformed reply to ${method}`);
    }
    if (reply.error) {
      throw new RpcError(method, reply.error);
    }
    return reply.result;
  }

  /**
   * Several calls in one or more HTTP batches; results come back in call order. Throws RpcError on
   * the first call that failed.
   * @param {{ method: string, params?: unknown[] }[]} calls
   * @returns {Promise<unknown[]>}
   */
  async batch(calls) {
    const settled = await this.batchSettled(calls);
    return settled.map((entry, i) => {
      if (entry.error) {
        throw new RpcError(calls[i].method, entry.error);
      }
      return entry.result;
    });
  }

  /**
   * Like batch(), but returns { result } or { error } per call instead of throwing on a call error.
   * @param {{ method: string, params?: unknown[] }[]} calls
   * @returns {Promise<{ result?: unknown, error?: { code: number, message: string, data?: unknown } }[]>}
   */
  async batchSettled(calls) {
    const out = [];
    for (let start = 0; start < calls.length; start += MAX_BATCH) {
      const chunk = calls.slice(start, start + MAX_BATCH);
      if (this.batchUnsupported || chunk.length === 1) {
        // eslint-disable-next-line no-await-in-loop
        out.push(...(await this.sequentialSettled(chunk)));
        continue;
      }
      const firstId = this.nextId;
      this.nextId += chunk.length;
      const body = chunk.map((c, i) => ({ jsonrpc: '2.0', id: firstId + i, method: c.method, params: c.params || [] }));
      // eslint-disable-next-line no-await-in-loop
      const reply = await this.post(body);
      if (!Array.isArray(reply)) {
        // A node without batch support answers with one error object: fall back to single calls.
        this.batchUnsupported = true;
        // eslint-disable-next-line no-await-in-loop
        out.push(...(await this.sequentialSettled(chunk)));
        continue;
      }
      const byId = new Map(reply.map((r) => [r.id, r]));
      chunk.forEach((c, i) => {
        const r = byId.get(firstId + i);
        if (!r) {
          throw new RpcUnavailableError(`RPC ${this.label} dropped the reply to ${c.method} in a batch`);
        }
        out.push(r.error ? { error: r.error } : { result: r.result });
      });
    }
    return out;
  }

  async sequentialSettled(calls) {
    const out = [];
    for (const c of calls) {
      try {
        // eslint-disable-next-line no-await-in-loop
        out.push({ result: await this.call(c.method, c.params || []) });
      } catch (error) {
        if (!(error instanceof RpcError)) {
          throw error;
        }
        out.push({ error: { code: error.code, message: error.rpcMessage, data: error.data } });
      }
    }
    return out;
  }
}

/**
 * The URL as it may appear in logs: scheme, host and port only. Credentials in the user-info part
 * and API keys in the path (hosted providers) are never logged.
 */
function displayUrl(url) {
  try {
    const u = new URL(url);
    return u.pathname && u.pathname !== '/' ? `${u.origin}/…` : u.origin;
  } catch (error) {
    return '(invalid url)';
  }
}

/** '0x1a' → 26 (block numbers, timestamps and gas all fit in a double). */
function hexToNumber(hex) {
  if (typeof hex === 'number') {
    return hex;
  }
  if (typeof hex !== 'string' || !/^0x[0-9a-fA-F]+$/.test(hex)) {
    throw new TypeError(`Not a hex quantity: ${hex}`);
  }
  const value = Number.parseInt(hex, 16);
  if (!Number.isSafeInteger(value)) {
    throw new RangeError(`Quantity out of range: ${hex}`);
  }
  return value;
}

/** 26 → '0x1a' */
function numberToHex(n) {
  return `0x${Number(n).toString(16)}`;
}

/** The revert data carried by an eth_call error, whatever shape the node gives it. */
function revertDataOf(error) {
  if (!error) {
    return null;
  }
  const data = error.data;
  if (typeof data === 'string' && /^0x[0-9a-fA-F]*$/.test(data)) {
    return data;
  }
  if (data && typeof data === 'object') {
    for (const key of ['data', 'result', 'returnData']) {
      if (typeof data[key] === 'string' && /^0x[0-9a-fA-F]*$/.test(data[key])) {
        return data[key];
      }
    }
  }
  return null;
}

module.exports = {
  JsonRpcClient,
  displayUrl,
  RpcError,
  RpcUnavailableError,
  hexToNumber,
  numberToHex,
  revertDataOf,
};
