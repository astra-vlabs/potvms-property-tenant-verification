'use strict';

/**
 * Error types of the chain bridge.
 *
 * HttpError reaches the caller as JSON `{ error: CODE, message, ...extra }` with its HTTP status.
 * ConfigError is a startup refusal: the bridge does not start, and the process exits non-zero.
 * Neither ever carries a secret, a private key or a request payload in its message.
 */

class HttpError extends Error {
  /**
   * @param {number} status HTTP status code.
   * @param {string} code Stable machine-readable code (UPPER_SNAKE_CASE).
   * @param {string} message Human-readable explanation (no secrets, no payload values).
   * @param {object} [extra] Extra JSON fields for the response body (e.g. `field`, `txHash`, `revert`).
   */
  constructor(status, code, message, extra = {}) {
    super(message);
    this.name = 'HttpError';
    this.status = status;
    this.code = code;
    this.extra = extra;
  }

  /** @returns {object} The response body. */
  toJSON() {
    return { error: this.code, message: this.message, ...this.extra };
  }
}

/** A malformed request (HTTP 400). */
class ValidationError extends HttpError {
  /**
   * @param {string} code
   * @param {string} message
   * @param {string|null} [field] The offending field, when there is one.
   */
  constructor(code, message, field = null) {
    super(400, code, message, field === null ? {} : { field });
    this.name = 'ValidationError';
  }
}

/** The bridge refuses to start (bad configuration, wrong chain, non-local bind, …). */
class ConfigError extends Error {
  /**
   * @param {string} code Stable machine-readable code.
   * @param {string} message Human-readable explanation (never contains a secret value).
   */
  constructor(code, message) {
    super(message);
    this.name = 'ConfigError';
    this.code = code;
  }
}

module.exports = { HttpError, ValidationError, ConfigError };
