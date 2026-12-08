'use strict';

/**
 * The bridge HTTP service (docs/CHAIN-ARCHITECTURE.md §6 Path B): an Express app on 127.0.0.1 only.
 *
 *   POST /anchor/certificate   {key, tenancyKey, contentHash, issuedAt, expiresAt}   issueCertificate
 *   POST /revoke/certificate   {key, reasonCode}                                    revokeCertificate
 *   POST /anchor/batch         {root, fromSeq, toSeq, count}                        anchorBatch
 *   POST /grant-role           {address, role, institutionKey, accessLevel,         grantRole, only with the
 *                               binding: {message, signature}}                      address's own signed binding
 *   POST /revoke-role          {address}                                            revokeRole (stage 5, §16)
 *   POST /call/:contract/:fn   {args: [...]}                                        allow-list only
 *   POST /recover              {message, signature}  -> {address}                   personal_sign signer
 *   GET  /status/:txHash       -> {status: pending|confirmed|reverted|unknown, ...}
 *   GET  /health               -> {ok, chainId, blockNumber, signer, deploymentMatches, ...}
 *
 * Writes answer 202 {txHash, nonce, from, contract, fn, status: "submitted"} once the node accepted
 * the transaction; with ?wait=1 they wait for the receipt and answer 200 {status: "confirmed",
 * blockNumber, gasUsed}, or 202 {status: "pending"} when the wait times out or fails. A contract revert
 * is 409 {error: "CONTRACT_REVERT", revert: {name, signature, args}}. Validation failures are 400.
 * The bridge writes nothing to MySQL: PHP records the returned hash on its chain_anchors row.
 *
 * Role grants need the enrolled address's own personal_sign binding (validate.binding): the bridge
 * recovers the signer and refuses unless it is that address, so the secret alone cannot enrol a wallet
 * whose key its holder does not control. It does not stop an operator from enrolling keys they made
 * themselves (docs/CHAIN-ARCHITECTURE.md §15: what TWO_PARTY does and does not prove).
 */

const http = require('http');
const crypto = require('crypto');
const express = require('express');
const { ethers } = require('ethers');
const { ConfigError, HttpError, ValidationError } = require('./errors');
const { assertLocalHost, CONTAINER_BIND, inContainer, LOCAL_HOST } = require('./config');
const { DeploymentStore } = require('./deployment');
const { ChainClient, isUnreachable } = require('./chain');
const { SYSTEM_FUNCTIONS, allowedCall, assertAbiMatches } = require('./allowlist');
const { requestGate } = require('./auth');
const validate = require('./validate');

/** Largest accepted JSON body. */
const BODY_LIMIT = '16kb';

/**
 * @param {import('express').Response} res
 * @param {object} result A submission result from ChainClient.submit.
 */
function sendSubmission(res, result) {
  res.status(result.status === 'confirmed' ? 200 : 202).json(result);
}

/**
 * Wraps an async handler so its rejection reaches the error middleware.
 * @param {(req: import('express').Request, res: import('express').Response) => Promise<void>} fn
 * @returns {import('express').RequestHandler}
 */
const handle = (fn) => (req, res, next) => {
  Promise.resolve(fn(req, res)).catch(next);
};

/**
 * Builds the Express application.
 * @param {object} deps
 * @param {Readonly<object>} deps.config
 * @param {ChainClient} deps.chain
 * @param {import('./logger').Logger} deps.logger
 * @param {() => Set<string>} deps.allowedHosts
 * @returns {import('express').Express}
 */
function createApp({ config, chain, logger, allowedHosts }) {
  const app = express();
  app.disable('x-powered-by');
  app.set('etag', false);
  app.set('trust proxy', false);
  app.set('json replacer', (_key, value) => (typeof value === 'bigint' ? value.toString() : value));

  app.use((req, res, next) => {
    const started = process.hrtime.bigint();
    const requestId = crypto.randomBytes(8).toString('hex');
    res.set({
      'Cache-Control': 'no-store',
      'X-Content-Type-Options': 'nosniff',
      'X-Request-Id': requestId,
    });
    res.on('finish', () => {
      logger.info('http.request', {
        requestId,
        method: req.method,
        path: req.path,
        status: res.statusCode,
        ms: Number((process.hrtime.bigint() - started) / 1000000n),
      });
    });
    next();
  });

  app.use(requestGate({ secret: config.secret, allowedHosts, logger, privatePeers: config.containerNetwork === true }));

  // A POST with a body must be JSON; a bodiless POST is an empty object (e.g. /call/.../pause).
  app.use((req, _res, next) => {
    const hasBody = (req.headers['content-length'] !== undefined && req.headers['content-length'] !== '0')
      || req.headers['transfer-encoding'] !== undefined;
    if (req.method === 'POST' && hasBody && !req.is('application/json')) {
      next(new HttpError(415, 'UNSUPPORTED_MEDIA_TYPE', 'Send the body as application/json.'));
      return;
    }
    next();
  });
  // inflate: false. PHP never compresses, so any Content-Encoding other than identity is refused (415)
  // before a decompressor runs on untrusted bytes.
  app.use(express.json({
    limit: BODY_LIMIT, strict: true, type: 'application/json', inflate: false,
  }));

  const body = (req) => (req.body === undefined ? {} : req.body);

  /**
   * One dedicated system endpoint.
   * @param {string} path
   * @param {object} spec Entry of SYSTEM_FUNCTIONS.
   */
  const systemRoute = (path, spec) => {
    app.post(path, handle(async (req, res) => {
      const wait = validate.waitFlag(req.query.wait);
      const args = validate.parseNamed(spec.params, body(req));
      sendSubmission(res, await chain.submit(spec.contract, spec.fn, args, { wait }));
    }));
  };

  systemRoute('/anchor/certificate', SYSTEM_FUNCTIONS.issueCertificate);
  systemRoute('/revoke/certificate', SYSTEM_FUNCTIONS.revokeCertificate);
  systemRoute('/anchor/batch', SYSTEM_FUNCTIONS.anchorBatch);
  // A wallet unlinked or replaced in POTVMS, or no longer fitting its role, loses it (§16). Revoking only
  // removes a capability, and the registry refuses to revoke the admin.
  systemRoute('/revoke-role', SYSTEM_FUNCTIONS.revokeRole);

  // A role grant carries the enrolled address's signed binding; the bridge checks it before signing.
  app.post('/grant-role', handle(async (req, res) => {
    const spec = SYSTEM_FUNCTIONS.grantRole;
    const wait = validate.waitFlag(req.query.wait);
    const payload = body(req);
    const names = spec.params.map((p) => p.field || p.name);
    validate.fields(payload, [...names, 'binding'], names);
    const { binding, ...call } = payload;
    const args = validate.parseNamed(spec.params, call);
    const proof = validate.binding(binding, args[0], config.chainId);
    let signer;
    try {
      signer = ethers.verifyMessage(proof.message, proof.signature);
    } catch {
      throw new ValidationError('INVALID_SIGNATURE', 'The binding signature is malformed or not recoverable.', 'binding');
    }
    if (signer !== args[0]) {
      logger.warn('grant.binding_refused', { reason: 'signer is not the enrolled address' });
      throw new ValidationError('BINDING_SIGNER_MISMATCH', 'The binding was not signed by the address being enrolled.', 'binding');
    }
    const bindingDigest = ethers.keccak256(ethers.toUtf8Bytes(proof.message));
    logger.info('grant.binding_verified', { role: args[1], bindingDigest });
    const result = await chain.submit(spec.contract, spec.fn, args, { wait });
    sendSubmission(res, { ...result, bindingDigest });
  }));

  app.post('/call/:contract/:fn', handle(async (req, res) => {
    const { contract, fn } = req.params;
    const params = allowedCall(contract, fn);
    if (params === null) {
      logger.warn('call.refused', { reason: 'not allow-listed' });
      throw new HttpError(403, 'FUNCTION_NOT_ALLOWED', 'This contract function is not on the bridge allow-list.');
    }
    const wait = validate.waitFlag(req.query.wait);
    const payload = body(req);
    validate.fields(payload, ['args'], params.length === 0 ? [] : ['args']);
    const args = validate.parsePositional(params, payload.args === undefined ? [] : payload.args);
    sendSubmission(res, await chain.submit(contract, fn, args, { wait }));
  }));

  app.post('/recover', handle(async (req, res) => {
    const payload = validate.fields(body(req), ['message', 'signature']);
    const text = validate.message(payload.message);
    const sig = validate.signature(payload.signature);
    let recovered;
    try {
      recovered = ethers.verifyMessage(text, sig);
    } catch {
      throw new ValidationError('INVALID_SIGNATURE', 'The signature is malformed or not recoverable.', 'signature');
    }
    logger.info('recover.ok', { messageBytes: Buffer.byteLength(text, 'utf8') });
    res.json({ address: recovered });
  }));

  app.get('/status/:txHash', handle(async (req, res) => {
    const hash = validate.txHash(req.params.txHash);
    res.json(await chain.status(hash));
  }));

  app.get('/health', handle(async (_req, res) => {
    const health = await chain.health();
    res.status(health.ok ? 200 : 503).json(health);
  }));

  app.use((req, _res, next) => {
    next(new HttpError(404, 'NOT_FOUND', 'No such endpoint.'));
  });

  // eslint-disable-next-line no-unused-vars
  app.use((err, req, res, _next) => {
    let error = err;
    if (!(error instanceof HttpError)) {
      if (error && error.type === 'entity.parse.failed') {
        error = new HttpError(400, 'INVALID_JSON', 'The body is not valid JSON.');
      } else if (error && error.type === 'entity.too.large') {
        error = new HttpError(413, 'PAYLOAD_TOO_LARGE', `The body exceeds ${BODY_LIMIT}.`);
      } else if (error && (error.type === 'charset.unsupported' || error.type === 'encoding.unsupported')) {
        error = new HttpError(415, 'UNSUPPORTED_MEDIA_TYPE', 'Unsupported body encoding.');
      } else if (error && typeof error.type === 'string' && Number.isInteger(error.status) && error.status >= 400 && error.status < 500) {
        // Any other body-parser refusal (e.g. an aborted or malformed body) is the caller's fault.
        error = new HttpError(400, 'INVALID_BODY', 'The request body could not be read.');
      } else if (isUnreachable(error)) {
        error = new HttpError(503, 'CHAIN_UNREACHABLE', 'The chain RPC endpoint is unreachable; retry later.');
      } else {
        logger.error('http.internal_error', { path: req.path, error: { name: err && err.name, code: err && err.code, message: err && err.message } });
        error = new HttpError(500, 'INTERNAL_ERROR', 'Internal error.');
      }
    }
    if (error.status >= 500) {
      logger.warn('http.failed', { path: req.path, code: error.code });
    }
    res.status(error.status).json(error.toJSON());
  });

  return app;
}

/**
 * @param {http.Server} server
 * @param {number} port
 * @param {string} host
 * @returns {Promise<void>}
 */
function listen(server, port, host) {
  return new Promise((resolve, reject) => {
    const onError = (err) => {
      server.off('listening', onListening);
      reject(err);
    };
    const onListening = () => {
      server.off('error', onError);
      resolve();
    };
    server.once('error', onError);
    server.once('listening', onListening);
    server.listen(port, host);
  });
}

/**
 * Starts the bridge after the startup guard:
 *  - listen address 127.0.0.1 only (NON_LOCAL_BIND); in the container network mode (config.js,
 *    BRIDGE_CONTAINER_NETWORK=1) every interface of the bridge's own container, refused outside a container
 *    (NOT_IN_CONTAINER), with private-network peers and the service names as extra Host values;
 *  - deployment.json present, valid, for CHAIN_ID, and matching the allow-list (DEPLOYMENT_*, ALLOWLIST_ABI_MISMATCH);
 *  - when the RPC answers, its chain id must be CHAIN_ID (CHAIN_ID_MISMATCH). When it does not
 *    answer, the bridge starts degraded: writes answer 503 until the chain is back, and every write
 *    re-checks the chain id, the genesis hash and the contract code before signing.
 * @param {Readonly<object>} config See config.js (already validated).
 * @param {object} deps
 * @param {import('./logger').Logger} deps.logger
 * @param {Function} [deps.nonceTrackerFactory] Test hook (see ChainClient).
 * @param {() => boolean} [deps.inContainer] Container detection (test hook; default: the marker files).
 * @returns {Promise<{server: http.Server, url: string, port: number, chain: ChainClient, close: () => Promise<void>}>}
 * @throws {ConfigError}
 */
async function startBridge(config, { logger, nonceTrackerFactory, inContainer: detectContainer = inContainer } = {}) {
  assertLocalHost(config.host);
  // The container network mode (config.js) binds every interface of the CONTAINER: checked again here, so a
  // configuration built by hand can never make the bridge listen on every interface of a real machine.
  const containerNetwork = config.containerNetwork === true;
  if (containerNetwork && !detectContainer()) {
    throw new ConfigError('NOT_IN_CONTAINER', 'The container network mode is refused outside a container.');
  }
  const bindAddress = containerNetwork ? CONTAINER_BIND : LOCAL_HOST;

  // The allow-list is checked against the ABIs on every (re)load, so a redeploy of changed contracts
  // makes writes answer 503 instead of encoding arguments for a function that moved.
  const deployments = new DeploymentStore(config.deploymentPath, { logger, validate: assertAbiMatches });
  let deployment;
  try {
    deployment = deployments.current();
  } catch {
    if (deployments.problemCode === 'ALLOWLIST_ABI_MISMATCH') {
      throw new ConfigError('ALLOWLIST_ABI_MISMATCH', deployments.problem);
    }
    throw new ConfigError('DEPLOYMENT_UNAVAILABLE', `Cannot read a valid deployment file at ${config.deploymentPath}; deploy the contracts first.`);
  }
  if (deployment.chainId !== config.chainId) {
    throw new ConfigError('DEPLOYMENT_CHAIN_MISMATCH', `deployment.json is for chain ${deployment.chainId}, but CHAIN_ID is ${config.chainId}.`);
  }

  const chain = new ChainClient({ config, deployments, logger, nonceTrackerFactory });
  let rpcChainId = null;
  try {
    rpcChainId = await chain.rpcChainId();
  } catch (err) {
    if (!isUnreachable(err)) {
      chain.close();
      throw new ConfigError('CHAIN_ERROR', `The chain RPC endpoint (${config.rpcOrigin}) answered eth_chainId with an error.`);
    }
    logger.warn('chain.unreachable_at_startup', { rpc: config.rpcOrigin, note: 'starting degraded; writes answer 503 until the chain is reachable' });
  }
  if (rpcChainId !== null && rpcChainId !== config.chainId) {
    chain.close();
    throw new ConfigError('CHAIN_ID_MISMATCH', `The RPC endpoint reports chain ${rpcChainId}, but CHAIN_ID is ${config.chainId}; refusing to start.`);
  }
  if (config.developmentChain) {
    logger.warn('chain.development', {
      banner: 'DEVELOPMENT CHAIN 1337: public Ganache test keys, no real value. Never use in production.',
    });
  }

  let hosts = new Set();
  const app = createApp({ config, chain, logger, allowedHosts: () => hosts });
  const server = http.createServer(app);
  server.requestTimeout = 120000;
  try {
    await listen(server, config.port, bindAddress);
  } catch (err) {
    chain.close();
    throw new ConfigError('LISTEN_FAILED', `Cannot listen on ${bindAddress}:${config.port} (${err.code || err.message}).`);
  }
  const address = server.address();
  if (address === null || typeof address !== 'object' || address.address !== bindAddress) {
    server.close();
    chain.close();
    throw new ConfigError('NON_LOCAL_BIND', `The server is not bound to ${bindAddress}; refusing to run.`);
  }
  hosts = new Set([
    `${LOCAL_HOST}:${address.port}`,
    `localhost:${address.port}`,
    ...(containerNetwork ? (config.containerHostnames || []).map((name) => `${name}:${address.port}`) : []),
  ]);

  logger.info('bridge.started', {
    listen: `${bindAddress}:${address.port}`,
    ...(containerNetwork ? { containerNetwork: true, serviceNames: config.containerHostnames } : {}),
    chainId: config.chainId,
    rpc: config.rpcOrigin,
    rpcReachable: rpcChainId !== null,
    signer: chain.address,
    deployBlock: deployment.deployBlock,
  });

  let closed = false;
  const close = async () => {
    if (closed) {
      return;
    }
    closed = true;
    await new Promise((resolve) => {
      server.close(() => resolve());
      server.closeIdleConnections();
    });
    chain.close();
    logger.info('bridge.stopped', {});
  };

  return { server, url: `http://${LOCAL_HOST}:${address.port}`, port: address.port, chain, close };
}

module.exports = { createApp, startBridge };
