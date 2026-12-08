'use strict';

/**
 * Request gate, applied to EVERY request before routing (so an unauthenticated caller learns
 * nothing, not even which paths exist):
 *  1. the peer must be the loopback interface (in the container network mode, config.js: loopback or a
 *     private address of the compose network);
 *  2. the Host header must name this listener (127.0.0.1:<port> or localhost:<port>), which defeats
 *     DNS-rebinding pages that point a hostname at 127.0.0.1;
 *  3. no Origin header: browsers send one, PHP's cURL does not, so no web page can talk to the bridge;
 *  4. X-Bridge-Secret must equal BRIDGE_SECRET, compared in constant time.
 * Failures are logged by reason only; the header value is never logged.
 */

const crypto = require('crypto');
const { HttpError } = require('./errors');

/** Per-process HMAC key: both sides are hashed to equal-length digests before the constant-time compare. */
const COMPARE_KEY = crypto.randomBytes(32);

/**
 * Constant-time string comparison that does not leak the length of the expected value.
 * @param {string} given
 * @param {string} expected
 * @returns {boolean}
 */
function safeEqual(given, expected) {
  const a = crypto.createHmac('sha256', COMPARE_KEY).update(given, 'utf8').digest();
  const b = crypto.createHmac('sha256', COMPARE_KEY).update(expected, 'utf8').digest();
  return crypto.timingSafeEqual(a, b);
}

/**
 * @param {string|undefined} remote
 * @returns {boolean}
 */
function isLoopback(remote) {
  return remote === '127.0.0.1' || remote === '::ffff:127.0.0.1' || remote === '::1';
}

/**
 * A private-network peer: IPv4 10/8, 172.16/12 or 192.168/16 (also IPv4-mapped), or IPv6 fc00::/7.
 * Only the container network mode accepts these (a compose network is one of these ranges).
 * @param {string|undefined} remote
 * @returns {boolean}
 */
function isPrivateNetwork(remote) {
  if (typeof remote !== 'string') {
    return false;
  }
  const v4 = /^(?:::ffff:)?(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})$/i.exec(remote);
  if (v4) {
    const [a, b] = [Number(v4[1]), Number(v4[2])];
    return a === 10 || (a === 172 && b >= 16 && b <= 31) || (a === 192 && b === 168);
  }
  return /^f[cd][0-9a-f]{2}:/i.test(remote);
}

/**
 * @param {object} options
 * @param {string} options.secret BRIDGE_SECRET.
 * @param {() => Set<string>} options.allowedHosts Host header values accepted (known once listening).
 * @param {import('./logger').Logger} options.logger
 * @param {boolean} [options.privatePeers] Container network mode: also accept private-network peers.
 * @returns {import('express').RequestHandler}
 */
function requestGate({ secret, allowedHosts, logger, privatePeers = false }) {
  return (req, _res, next) => {
    const remote = req.socket.remoteAddress;
    if (!isLoopback(remote) && !(privatePeers && isPrivateNetwork(remote))) {
      logger.warn('auth.rejected', { reason: 'non-loopback peer' });
      next(new HttpError(403, 'FORBIDDEN_REMOTE', 'Only local callers are accepted.'));
      return;
    }
    const host = typeof req.headers.host === 'string' ? req.headers.host.toLowerCase() : '';
    if (!allowedHosts().has(host)) {
      logger.warn('auth.rejected', { reason: 'unexpected Host header' });
      next(new HttpError(403, 'FORBIDDEN_HOST', 'Unexpected Host header.'));
      return;
    }
    if (req.headers.origin !== undefined) {
      logger.warn('auth.rejected', { reason: 'browser Origin header' });
      next(new HttpError(403, 'FORBIDDEN_ORIGIN', 'Browser requests are not accepted.'));
      return;
    }
    const given = req.headers['x-bridge-secret'];
    if (typeof given !== 'string' || given === '') {
      logger.warn('auth.rejected', { reason: 'missing secret', method: req.method, path: req.path });
      next(new HttpError(401, 'UNAUTHORIZED', 'Missing or invalid X-Bridge-Secret.'));
      return;
    }
    if (!safeEqual(given, secret)) {
      logger.warn('auth.rejected', { reason: 'wrong secret', method: req.method, path: req.path });
      next(new HttpError(401, 'UNAUTHORIZED', 'Missing or invalid X-Bridge-Secret.'));
      return;
    }
    next();
  };
}

module.exports = { isLoopback, isPrivateNetwork, requestGate, safeEqual };
