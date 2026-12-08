/**
 * wallet-sim: a MetaMask stand-in for tests and demos (docs/CHAIN-E2E.md). It signs the chain steps POTVMS offers
 * with the PUBLISHED Ganache development keys (scripts/dev-accounts.js, chain 1337 only), sends them through the
 * guarded development RPC exactly as a wallet extension does, and reports the transaction back to POTVMS through
 * a real signed-in PHP session.
 *
 * It is not a re-implementation of the browser flow: it loads the real public/assets/js/chain/wallet.js into a
 * window-like realm (as the browser does, no module system) and drives its primitives — connect, ensureChain,
 * preflight, sendTransaction, personalSign, postForm, getJson, describeError — against:
 *   - window.ethereum: an EIP-1193 provider that holds ONE development key. It answers eth_requestAccounts,
 *     wallet_switchEthereumChain / wallet_addEthereumChain (chain 1337 only), personal_sign and
 *     eth_sendTransaction (signed locally, sent as eth_sendRawTransaction), and forwards every other call to the
 *     node with a browser-extension Origin, so the dev-chain guard (bridge/scripts/dev-chain.js) treats it as
 *     MetaMask: evm_*, personal_*, node-side signing and the like are refused to it;
 *   - window.fetch: the POTVMS app with the session cookie, redirects not followed.
 *
 *   node contracts/scripts/wallet-sim.js accounts
 *   node contracts/scripts/wallet-sim.js sign   --app=http://localhost:8000 --as=tendai@potvms.test --anchor=<id>
 *   node contracts/scripts/wallet-sim.js sign   --app=… --as=… --page=/tenant/tenancies/<id>
 *   node contracts/scripts/wallet-sim.js sign   --json=<file|-> [--app=… --as=…]
 *   node contracts/scripts/wallet-sim.js bind   --app=… --as=<identifier> [--account=0-9]
 *   node contracts/scripts/wallet-sim.js unbind --app=… --as=<identifier>
 *
 * sign: the step to sign comes from
 *   --anchor=<id>   GET /chain/anchors/{id} as the signed-in user: its `offer` {to, data, from, chain_id}
 *   --page=<path>   the page's [data-chain-action] markup, exactly what wallet.js binds (with its error texts)
 *   --json=<file>   an anchor JSON saved from GET /chain/anchors/{id} (the offer), or a seed-plan step
 *                   (storage/chain/seed-plan.json: {anchorId, to, data, from}); '-' reads standard input
 * then, like wallet.js: connect (the offer's linked wallet must be the account), switch to chain 1337, preflight
 * the call with eth_call (a revert is decoded and nothing is sent), send exactly `data` with value 0, wait for the
 * receipt, post the hash to POST /chain/anchors/{id}/tx, and optionally poll the status until a stage.
 *
 * bind: POST /account/wallet/nonce, personal_sign the server's challenge message, POST /account/wallet (the
 * bridge recovers the signer server-side). The account is the §10 demo mapping unless --account says otherwise.
 *
 * Options:
 *   --app=<url>        the POTVMS app (default APP_URL or http://localhost:8000)
 *   --as=<identifier>  signs in through `php bin/chain-session.php --as=…` (a real session in the app's store;
 *                      see that file for why it is not the login form), in this process's environment
 *   --session=<json>   or reuse a session: that script's JSON output ({cookie, session, csrf})
 *   --rpc=<url>        the chain (default CHAIN_RPC_URL, else http://127.0.0.1:8545: the dev-chain guard)
 *   --deployment=<f>   ABIs for decoding reverts (default DEPLOYMENT_PATH, else storage/chain/deployment.json)
 *   --signer=<0-9|0x…> sign with this development account instead of the offer's linked wallet (a test of what
 *                      the chain does with the wrong sender, e.g. TC32: the officer signing a decision)
 *   --force            send even when the preflight reverts (the chain then mines a reverted transaction)
 *   --no-post          do not report the hash to POTVMS
 *   --wait=<stage>     after posting, poll GET /chain/anchors/{id} until: submitted (default, i.e. the post), pending,
 *                      confirmed, applied (the indexer and the worker must be running), or none
 *   --timeout=<s>      for --wait (default 120)
 *   --origin=<origin>  the extension Origin sent to the node (default chrome-extension://potvmswalletsim)
 *   --php=<binary>     PHP for bin/chain-session.php (default PHP_BINARY, else php)
 *
 * Output: one JSON object on standard output (progress on standard error). Exit codes: 0 done; 1 error;
 * 3 the preflight reverted and nothing was sent; 4 mined but reverted; 5 POTVMS refused the report or the wait
 * ended in a failed stage.
 *
 * SECURITY: chain 1337 only. The keys are Ganache's published test keys (no value, known to everyone); the
 * simulator refuses any other chain id, any signer that is not one of the ten development accounts, and never
 * writes a key anywhere.
 */
const childProcess = require('child_process');
const fs = require('fs');
const http = require('http');
const https = require('https');
const path = require('path');
const vm = require('vm');
const { ethers } = require('ethers');
const { devWallets } = require('./dev-accounts');

const ROOT = path.resolve(__dirname, '..', '..');
const WALLET_JS = path.join(ROOT, 'public', 'assets', 'js', 'chain', 'wallet.js');
const DEV_CHAIN_ID = 1337;
const DEV_CHAIN_HEX = '0x539';
const DEFAULT_ORIGIN = 'chrome-extension://potvmswalletsim';

/** The §10 demo mapping (docs/CHAIN-ARCHITECTURE.md): POTVMS demo account → Ganache account index. */
const DEMO_ACCOUNTS = {
  'admin@potvms.test': 0,
  'council@hararecity.test': 1,
  'landlord@kopje.test': 2,
  'chipo.landlord@potvms.test': 3,
  'tendai@potvms.test': 4,
  'farai.mazarura@inbox.test': 5,
  'verifier@cbz.test': 6,
  'officer@zrp.test': 7,
  'supervisor@zrp.test': 8,
  'auditor@oversight.test': 9,
};

/** Stages of GET /chain/anchors/{id}, in order (failed ends any wait). */
const STAGE_ORDER = ['signing', 'queued', 'pending', 'confirmed', 'applied'];

class SimError extends Error {
  constructor(message, exitCode = 1, details = {}) {
    super(message);
    this.name = 'SimError';
    this.exitCode = exitCode;
    this.details = details;
  }
}

const lower = (value) => (typeof value === 'string' ? value.toLowerCase() : value);

// ------------------------------------------------------------------ the chain: JSON-RPC and the EIP-1193 wallet

/**
 * A JSON-RPC client for the node, sending the extension Origin (the dev-chain guard lets a wallet extension call
 * what MetaMask calls, and nothing else). Errors keep the node's code and revert data (error.data).
 * @param {string} url
 * @param {{origin?: string|null, timeoutMs?: number}} [options]
 */
function rpcClient(url, { origin = DEFAULT_ORIGIN, timeoutMs = 20000 } = {}) {
  const target = new URL(url);
  const transport = target.protocol === 'https:' ? https : http;
  let id = 0;
  return function rpc(method, params = []) {
    id += 1;
    const body = JSON.stringify({ jsonrpc: '2.0', id, method, params });
    const headers = { 'content-type': 'application/json', 'content-length': Buffer.byteLength(body) };
    if (origin) {
      headers.origin = origin;
    }
    return new Promise((resolve, reject) => {
      const req = transport.request(target, { method: 'POST', headers, timeout: timeoutMs }, (res) => {
        const chunks = [];
        res.on('data', (c) => chunks.push(c));
        res.on('end', () => {
          const text = Buffer.concat(chunks).toString('utf8');
          let parsed = null;
          try {
            parsed = JSON.parse(text);
          } catch {
            parsed = null;
          }
          if (parsed && parsed.error) {
            const error = new Error(parsed.error.message || `${method} failed`);
            error.code = parsed.error.code;
            error.data = parsed.error.data;
            error.httpStatus = res.statusCode;
            reject(error);
            return;
          }
          if (!parsed || res.statusCode !== 200) {
            const error = new Error(`${method}: HTTP ${res.statusCode} from the chain node`);
            error.httpStatus = res.statusCode;
            reject(error);
            return;
          }
          resolve(parsed.result);
        });
      });
      req.on('timeout', () => req.destroy(new Error(`${method}: the chain node did not answer`)));
      req.on('error', (error) => {
        const wrapped = new Error(`The chain node is unreachable (${error.code || error.message}).`);
        wrapped.reason = 'chain_unreachable';
        reject(wrapped);
      });
      req.end(body);
    });
  };
}

/** A provider error the way wallets report them (EIP-1193 codes). */
function providerError(code, message) {
  return Object.assign(new Error(message), { code });
}

/**
 * The development account for an address or an index (0-9), or null.
 * @param {string|number} which
 * @returns {import('ethers').HDNodeWallet|null}
 */
function devAccount(which) {
  const wallets = devWallets(10);
  if (typeof which === 'number' || /^\d+$/.test(String(which))) {
    const index = Number(which);
    return Number.isInteger(index) && index >= 0 && index <= 9 ? wallets[index] : null;
  }
  const address = lower(String(which));
  return wallets.find((w) => w.address.toLowerCase() === address) || null;
}

/**
 * An EIP-1193 provider holding one development key: what MetaMask is to wallet.js.
 * @param {{rpc: Function, wallet: import('ethers').HDNodeWallet, log?: Function}} options
 */
async function createProvider({ rpc, wallet, log = () => {} }) {
  const chainHex = lower(await rpc('eth_chainId'));
  if (Number.parseInt(chainHex, 16) !== DEV_CHAIN_ID) {
    throw new SimError(`Refusing chain ${Number.parseInt(chainHex, 16)}: wallet-sim signs with the public Ganache keys, development chain ${DEV_CHAIN_ID} only.`);
  }
  const address = wallet.address.toLowerCase();
  let selected = chainHex;
  const sent = [];

  async function feeFields() {
    const block = await rpc('eth_getBlockByNumber', ['latest', false]);
    const base = block && block.baseFeePerGas ? BigInt(block.baseFeePerGas) : null;
    if (base === null) {
      return { type: 0, gasPrice: BigInt(await rpc('eth_gasPrice')) };
    }
    let tip = 1000000000n;
    try {
      tip = BigInt(await rpc('eth_maxPriorityFeePerGas'));
    } catch {
      tip = 1000000000n;
    }
    return { type: 2, maxPriorityFeePerGas: tip, maxFeePerGas: base * 2n + tip };
  }

  async function sendTransaction(tx) {
    if (lower(tx.from) !== address) {
      throw providerError(4100, `wallet-sim holds ${address}, not ${lower(tx.from)}.`);
    }
    if (lower(selected) !== DEV_CHAIN_HEX) {
      throw providerError(4901, 'wallet-sim is not on the development chain.');
    }
    const value = tx.value === undefined ? 0n : BigInt(tx.value);
    if (value !== 0n) {
      throw providerError(4200, 'wallet-sim never sends value: POTVMS transactions carry none.');
    }
    const nonce = Number.parseInt(await rpc('eth_getTransactionCount', [address, 'pending']), 16);
    let gasLimit;
    try {
      const estimate = BigInt(await rpc('eth_estimateGas', [{ from: address, to: tx.to, data: tx.data, value: '0x0' }]));
      gasLimit = (estimate * 125n) / 100n + 10000n;
    } catch (error) {
      // Only reached with --force (the preflight already refused): the node mines it and it reverts.
      gasLimit = 1500000n;
      log(`estimateGas refused the call (${error.message}); sending with a fixed gas limit.`);
    }
    const request = {
      to: tx.to, data: tx.data, value: 0n, nonce, gasLimit, chainId: BigInt(DEV_CHAIN_ID), ...(await feeFields()),
    };
    const raw = await wallet.signTransaction(request);
    const hash = lower(await rpc('eth_sendRawTransaction', [raw]));
    sent.push(hash);
    return hash;
  }

  const provider = {
    isWalletSim: true,
    address,
    sent,
    async request({ method, params = [] }) {
      switch (method) {
        case 'eth_requestAccounts':
        case 'eth_accounts':
          return [address];
        case 'eth_chainId':
          return selected;
        case 'wallet_switchEthereumChain': {
          const wanted = lower(params[0] && params[0].chainId);
          if (wanted !== DEV_CHAIN_HEX || wanted !== chainHex) {
            throw providerError(4902, `wallet-sim only knows the development chain ${DEV_CHAIN_HEX}.`);
          }
          selected = wanted;
          return null;
        }
        case 'wallet_addEthereumChain': {
          const wanted = lower(params[0] && params[0].chainId);
          if (wanted !== DEV_CHAIN_HEX) {
            throw providerError(4001, 'wallet-sim refuses any chain but the development chain 1337.');
          }
          return null;
        }
        case 'personal_sign': {
          const [message, account] = params;
          if (lower(account) !== address) {
            throw providerError(4100, `wallet-sim holds ${address}, not ${lower(account)}.`);
          }
          return wallet.signMessage(ethers.getBytes(message));
        }
        case 'eth_sendTransaction':
          return sendTransaction(params[0] || {});
        case 'eth_sign':
        case 'eth_signTransaction':
        case 'eth_signTypedData':
        case 'eth_signTypedData_v3':
        case 'eth_signTypedData_v4':
          throw providerError(4200, `${method} is not supported by wallet-sim (nor needed by POTVMS).`);
        default:
          return rpc(method, params);
      }
    },
  };
  return provider;
}

// ------------------------------------------------------------------ the app: a signed-in session

/**
 * A signed-in POTVMS session, used the way a browser uses it: the session cookie on every request, the CSRF token
 * with every POST, redirects not followed.
 */
class AppSession {
  /**
   * @param {string} app base URL
   * @param {{cookie: string, session: string, csrf: string, user_id?: string, role?: string}} session
   */
  constructor(app, session) {
    this.app = app.replace(/\/+$/, '');
    this.cookieName = session.cookie || 'POTVMSSESSID';
    this.sessionId = session.session;
    this.csrf = session.csrf;
    this.userId = session.user_id || null;
    this.role = session.role || null;
  }

  /**
   * Signs in through bin/chain-session.php (a real session in the app's store, see that file), with this
   * process's environment (APP_ENV, DB_TEST_NAME, POTVMS_ENV_FILE pick the same database as the app).
   */
  static signIn(app, identifier, { php = process.env.PHP_BINARY || 'php', env = process.env } = {}) {
    const script = path.join(ROOT, 'bin', 'chain-session.php');
    const result = childProcess.spawnSync(php, [script, `--as=${identifier}`], { cwd: ROOT, env, encoding: 'utf8' });
    if (result.status !== 0) {
      throw new SimError(`Could not sign in as ${identifier}: ${(result.stderr || result.error || '').toString().trim()}`);
    }
    return new AppSession(app, JSON.parse(result.stdout));
  }

  /** An application URL for a path, or the path of an absolute URL resolved against this app. */
  url(pathOrUrl) {
    const text = String(pathOrUrl);
    if (/^https?:\/\//i.test(text)) {
      const parsed = new URL(text);
      return this.app + parsed.pathname + parsed.search;
    }
    return this.app + (text.startsWith('/') ? text : `/${text}`);
  }

  /** window.fetch for wallet.js: the session cookie added, redirects returned as they are. */
  fetch(url, init = {}) {
    const headers = { ...(init.headers || {}), cookie: `${this.cookieName}=${this.sessionId}` };
    return fetch(this.url(url), { ...init, headers, redirect: 'manual' }).then((response) => {
      const set = response.headers.get('set-cookie');
      const match = set ? new RegExp(`${this.cookieName}=([^;]+)`).exec(set) : null;
      if (match && match[1] !== 'deleted') {
        this.sessionId = match[1];
      }
      return response;
    });
  }

  async get(pathOrUrl, accept = 'text/html') {
    const response = await this.fetch(pathOrUrl, { headers: { accept } });
    return { status: response.status, location: response.headers.get('location'), body: await response.text() };
  }

  async post(pathOrUrl, fields = {}, accept = 'text/html') {
    const body = new URLSearchParams({ ...fields, _token: this.csrf }).toString();
    const response = await this.fetch(pathOrUrl, {
      method: 'POST',
      headers: { accept, 'content-type': 'application/x-www-form-urlencoded;charset=UTF-8', 'x-csrf-token': this.csrf },
      body,
    });
    return { status: response.status, location: response.headers.get('location'), body: await response.text() };
  }
}

// ------------------------------------------------------------------ wallet.js, loaded as the browser loads it

/**
 * Runs public/assets/js/chain/wallet.js in a fresh window-like realm with this provider and fetch, and returns
 * its window.POTVMSWallet.
 */
function loadWalletCore({ ethereum, fetchImpl }) {
  const context = vm.createContext({});
  vm.runInContext('var window = this; var self = this;', context);
  context.ethereum = ethereum;
  context.fetch = (url, init) => fetchImpl(url, init);
  context.setTimeout = setTimeout;
  context.clearTimeout = clearTimeout;
  vm.runInContext(fs.readFileSync(WALLET_JS, 'utf8'), context, { filename: 'chain/wallet.js' });
  if (!context.POTVMSWallet) {
    throw new SimError('public/assets/js/chain/wallet.js did not define window.POTVMSWallet.');
  }
  return context.POTVMSWallet;
}

// ------------------------------------------------------------------ what to sign

const ENTITIES = { '&quot;': '"', '&#039;': "'", '&#39;': "'", '&lt;': '<', '&gt;': '>', '&amp;': '&' };
const unescapeHtml = (text) => String(text).replace(/&(quot|#0?39|lt|gt|amp);/g, (m) => ENTITIES[m] || m);

/**
 * Every [data-chain-action] of a page (the markup contract of app/Views/partials/chain-action.php), as wallet.js
 * reads it: {anchor, to, data, from, chainId, chainHex, name, rpc, currency, statusUrl, postUrl, stage, tx,
 * retryable, errors}.
 * @param {string} html
 */
function parseChainActions(html) {
  const actions = [];
  const tagRe = /<section\b[^>]*\bdata-chain-action\b[^>]*>/g;
  let match;
  while ((match = tagRe.exec(html)) !== null) {
    const attrs = {};
    const attrRe = /\bdata-chain-([a-z-]+)="([^"]*)"/g;
    let a;
    while ((a = attrRe.exec(match[0])) !== null) {
      attrs[a[1]] = unescapeHtml(a[2]);
    }
    if (/\bdata-chain-static\b/.test(match[0])) {
      continue;
    }
    let errors = {};
    try {
      errors = JSON.parse(attrs.errors || '{}') || {};
    } catch {
      errors = {};
    }
    actions.push({
      anchor: attrs.anchor,
      to: lower(attrs.to),
      data: lower(attrs.data),
      from: attrs.from ? lower(attrs.from) : null,
      chainId: Number(attrs.id),
      chainHex: attrs.hex,
      name: attrs.name,
      rpc: attrs.rpc,
      currency: attrs.currency,
      statusUrl: attrs['status-url'],
      postUrl: attrs['post-url'],
      stage: attrs.stage,
      tx: attrs.tx || null,
      retryable: attrs.retryable === '1',
      errors,
    });
  }
  return actions;
}

/**
 * {selector: {name, text}} for every custom error of the deployed contracts (the shape of data-chain-errors), plus
 * the interfaces to decode arguments with.
 */
function errorMapFromDeployment(file) {
  const map = {};
  const interfaces = [];
  if (!file || !fs.existsSync(file)) {
    return { map, interfaces };
  }
  const deployment = JSON.parse(fs.readFileSync(file, 'utf8'));
  for (const entry of Object.values(deployment.contracts || {})) {
    const iface = new ethers.Interface(entry.abi);
    interfaces.push(iface);
    iface.forEachError((fragment) => {
      map[fragment.selector] = { name: fragment.name, text: `The contract refused this (${fragment.name}). Nothing was changed.` };
    });
  }
  return { map, interfaces };
}

/** The revert data of a node error, wherever it is (a string at error.data, or nested). */
function revertDataOf(error) {
  const seen = new Set();
  const visit = (node, depth) => {
    if (!node || typeof node !== 'object' || depth > 5 || seen.has(node)) {
      return null;
    }
    seen.add(node);
    for (const key of ['data', 'result']) {
      if (typeof node[key] === 'string' && /^0x[0-9a-fA-F]{8}/.test(node[key])) {
        return node[key].toLowerCase();
      }
    }
    for (const key of ['data', 'error', 'cause', 'originalError', 'info']) {
      const found = visit(node[key], depth + 1);
      if (found) {
        return found;
      }
    }
    return null;
  };
  return visit(error, 0);
}

/** "Name(arg=value, …)" for revert data, or null. */
function decodeRevertText(data, interfaces) {
  if (!data) {
    return null;
  }
  for (const iface of interfaces) {
    try {
      const parsed = iface.parseError(data);
      if (parsed) {
        const args = parsed.fragment.inputs.map((input, i) => {
          const value = parsed.args[i];
          const shown = typeof value === 'bigint' ? value.toString() : String(value).toLowerCase();
          return input.name ? `${input.name}=${shown}` : shown;
        });
        return { name: parsed.name, signature: `${parsed.name}(${args.join(', ')})` };
      }
    } catch {
      // try the next contract
    }
  }
  return { name: null, signature: `unknown error ${data.slice(0, 10)}` };
}

/**
 * Normalises what to sign: an anchor JSON (GET /chain/anchors/{id}, with `offer`), a bare offer, a seed-plan step
 * ({anchorId, to, data, from}) or a parsed page action.
 */
function stepFrom(json) {
  const offer = json && json.offer && typeof json.offer === 'object' ? json.offer : json;
  if (!offer || !/^0x[0-9a-fA-F]{40}$/.test(String(offer.to || '')) || !/^0x([0-9a-fA-F]{2})*$/.test(String(offer.data || ''))) {
    const why = json && json.offer === null ? ' (the anchor offers nothing to sign: already sent, applied, or not yours)' : '';
    throw new SimError(`Nothing to sign: no {to, data}${why}.`);
  }
  const chainId = offer.chain_id !== undefined ? Number(offer.chain_id) : (offer.chainId !== undefined ? Number(offer.chainId) : DEV_CHAIN_ID);
  if (chainId !== DEV_CHAIN_ID) {
    throw new SimError(`Refusing an offer for chain ${chainId}: development chain ${DEV_CHAIN_ID} only.`);
  }
  return {
    anchor: json.id || json.anchorId || json.anchor || null,
    action: json.action || null,
    to: lower(offer.to),
    data: lower(offer.data),
    from: offer.from ? lower(offer.from) : null,
    stage: json.stage || null,
    errors: json.errors || null,
  };
}

// ------------------------------------------------------------------ the flows

async function waitReceipt(rpc, hash, timeoutMs = 60000) {
  const deadline = Date.now() + timeoutMs;
  for (;;) {
    const receipt = await rpc('eth_getTransactionReceipt', [hash]);
    if (receipt && receipt.blockNumber) {
      return receipt;
    }
    if (Date.now() > deadline) {
      return null;
    }
    await new Promise((r) => setTimeout(r, 250));
  }
}

function stageReached(stage, wanted) {
  if (wanted === 'submitted' || wanted === 'none') {
    return true;
  }
  const at = STAGE_ORDER.indexOf(stage);
  return at !== -1 && at >= STAGE_ORDER.indexOf(wanted);
}

/**
 * Signs one offered step, like wallet.js's bindAction: connect, switch chain, preflight, send, report, poll.
 *
 * @param {object} p
 * @param {object} p.step          stepFrom(): {anchor, to, data, from}
 * @param {Function} p.rpc
 * @param {object|null} p.session  AppSession (null: sign only, report nothing)
 * @param {string|number|null} [p.signer]  override the signing account (index or address)
 * @param {boolean} [p.force]      send even when the preflight reverts
 * @param {boolean} [p.post]       report the hash (default true when there is a session and an anchor)
 * @param {string} [p.wait]        stage to poll for after the report
 * @param {number} [p.timeoutMs]
 * @param {{map: object, interfaces: object[]}} p.errors
 * @param {Function} [p.log]
 */
async function signStep({ step, rpc, session = null, signer = null, force = false, post = true, wait = 'submitted', timeoutMs = 120000, errors, log = () => {} }) {
  const account = devAccount(signer !== null && signer !== undefined ? signer : (step.from || ''));
  if (!account) {
    throw new SimError(signer !== null && signer !== undefined
      ? `--signer ${signer} is not one of the ten development accounts.`
      : `The step's linked wallet ${step.from || '(none)'} is not one of the ten development accounts: wallet-sim only signs with the published Ganache keys (use --signer to choose one).`);
  }
  const provider = await createProvider({ rpc, wallet: account, log });
  const core = loadWalletCore({ ethereum: provider, fetchImpl: session ? (u, i) => session.fetch(u, i) : () => Promise.reject(new Error('no app session')) });
  const errorMap = { ...errors.map, ...(step.errors || {}) };
  const result = {
    ok: false,
    command: 'sign',
    anchor: step.anchor,
    action: step.action,
    signer: account.address.toLowerCase(),
    linked_wallet: step.from,
    to: step.to,
    chain_id: DEV_CHAIN_ID,
    preflight: null,
    sent: false,
    tx_hash: null,
    receipt: null,
    posted: null,
    final: null,
  };

  const from = await core.connect();
  if (step.from && from !== step.from) {
    log(`WARNING: signing as ${from}, not the linked wallet ${step.from}: the indexer accepts only the linked wallet as the sender.`);
  }
  await core.ensureChain({ chainId: DEV_CHAIN_ID, chainHex: DEV_CHAIN_HEX, name: 'POTVMS development chain', rpcUrl: '', currency: 'ETH' });

  try {
    await core.preflight({ from, to: step.to, data: step.data });
    result.preflight = { ok: true };
  } catch (error) {
    const described = core.describeError(error, errorMap);
    const decoded = decodeRevertText(revertDataOf(error), errors.interfaces);
    result.preflight = { ok: false, reason: described.reason, text: described.text, revert: decoded };
    log(`preflight: the contract would refuse this: ${decoded ? decoded.signature : described.text}`);
    if (!force) {
      result.error = 'preflight_reverted';
      return { result, exitCode: 3 };
    }
    log('--force: sending it anyway; the chain will mine a reverted transaction.');
  }

  const hash = await core.sendTransaction({ from, to: step.to, data: step.data });
  result.sent = true;
  result.tx_hash = hash;
  log(`sent ${hash} from ${from}`);
  const receipt = await waitReceipt(rpc, hash);
  if (receipt) {
    result.receipt = {
      status: receipt.status === '0x1' ? 'success' : 'reverted',
      block_number: Number.parseInt(receipt.blockNumber, 16),
      gas_used: Number.parseInt(receipt.gasUsed, 16),
      logs: Array.isArray(receipt.logs) ? receipt.logs.length : 0,
    };
    if (receipt.status !== '0x1') {
      // Why it reverted: the same call replayed on the state just before its block.
      try {
        const before = `0x${(Number.parseInt(receipt.blockNumber, 16) - 1).toString(16)}`;
        await rpc('eth_call', [{ from, to: step.to, data: step.data }, before]);
      } catch (error) {
        result.receipt.revert = decodeRevertText(revertDataOf(error), errors.interfaces);
      }
      log(`mined in block ${result.receipt.block_number} but REVERTED: ${result.receipt.revert ? result.receipt.revert.signature : '(no data)'}`);
    } else {
      log(`mined in block ${result.receipt.block_number} (gas ${result.receipt.gas_used})`);
    }
  }

  let exitCode = result.receipt && result.receipt.status === 'reverted' ? 4 : 0;
  if (post && session && step.anchor) {
    const reply = await core.postForm(session.url(`/chain/anchors/${step.anchor}/tx`), { tx_hash: hash }, session.csrf);
    result.posted = { status: reply.status, body: reply.body };
    if (reply.status !== 200) {
      log(`POTVMS refused the report: HTTP ${reply.status} ${reply.body && reply.body.message ? reply.body.message : ''}`);
      return { result: { ...result, error: 'report_refused' }, exitCode: 5 };
    }
    log(`reported to POTVMS: stage ${reply.body.stage}`);
    result.final = reply.body;
    if (wait !== 'submitted' && wait !== 'none') {
      const deadline = Date.now() + timeoutMs;
      for (;;) {
        const status = await core.getJson(session.url(`/chain/anchors/${step.anchor}`));
        if (status.status === 200 && status.body) {
          result.final = status.body;
          if (status.body.stage === 'failed' || stageReached(status.body.stage, wait)) {
            break;
          }
        }
        if (Date.now() > deadline) {
          result.error = 'wait_timeout';
          break;
        }
        await new Promise((r) => setTimeout(r, 1000));
      }
      log(`POTVMS stage: ${result.final && result.final.stage}${result.final && result.final.error ? ` (${result.final.error})` : ''}`);
      if (result.final && result.final.stage === 'failed') {
        exitCode = exitCode || 5;
      }
    }
  }
  result.ok = exitCode === 0 && !result.error;
  return { result, exitCode: result.error === 'wait_timeout' ? 5 : exitCode };
}

/**
 * Links the account's development wallet, like wallet.js's bindWallet: challenge, personal_sign, verify.
 */
async function bindWallet({ session, rpc, account, log = () => {} }) {
  const provider = await createProvider({ rpc, wallet: account, log });
  const core = loadWalletCore({ ethereum: provider, fetchImpl: (u, i) => session.fetch(u, i) });
  const address = await core.connect();
  await core.ensureChain({ chainId: DEV_CHAIN_ID, chainHex: DEV_CHAIN_HEX, name: 'POTVMS development chain', rpcUrl: '', currency: 'ETH' });
  const challenge = await core.postForm(session.url('/account/wallet/nonce'), { address }, session.csrf);
  if (challenge.status !== 200 || !challenge.body || !challenge.body.message) {
    return { result: { ok: false, command: 'bind', address, error: 'challenge_refused', challenge }, exitCode: 5 };
  }
  log(`challenge ${challenge.body.nonce.slice(0, 12)}…, signing it`);
  const signature = await core.personalSign(challenge.body.message, address);
  const reply = await core.postForm(session.url('/account/wallet'), { address, nonce: challenge.body.nonce, signature }, session.csrf);
  const ok = reply.status === 200 && reply.body && reply.body.ok === true;
  log(ok ? `linked: ${reply.body.outcome}` : `refused: HTTP ${reply.status} ${reply.body && reply.body.message}`);
  return {
    result: { ok, command: 'bind', address, outcome: ok ? reply.body.outcome : null, status: reply.status, body: reply.body },
    exitCode: ok ? 0 : 5,
  };
}

// ------------------------------------------------------------------ CLI

function parseArgs(argv) {
  const args = { _: [] };
  for (const arg of argv) {
    const m = /^--([a-z-]+)(?:=(.*))?$/s.exec(arg);
    if (m) {
      args[m[1]] = m[2] === undefined ? true : m[2];
    } else {
      args._.push(arg);
    }
  }
  return args;
}

function readJsonArg(value) {
  const text = value === '-' ? fs.readFileSync(0, 'utf8') : fs.readFileSync(path.resolve(value), 'utf8');
  try {
    return JSON.parse(text);
  } catch {
    throw new SimError(`${value} is not valid JSON.`);
  }
}

async function main(argv = process.argv.slice(2), { stdout = process.stdout, stderr = process.stderr } = {}) {
  const args = parseArgs(argv);
  const command = args._[0];
  const log = (msg) => stderr.write(`wallet-sim: ${msg}\n`);
  const print = (obj) => stdout.write(`${JSON.stringify(obj)}\n`);
  if (!command || args.help || !['accounts', 'sign', 'bind', 'unbind'].includes(command)) {
    stderr.write('Usage: node contracts/scripts/wallet-sim.js accounts | sign | bind | unbind [options] (see the header of the file)\n');
    return command && !args.help ? 2 : 0;
  }
  if (command === 'accounts') {
    const byIndex = Object.fromEntries(Object.entries(DEMO_ACCOUNTS).map(([who, i]) => [i, who]));
    print({ chain_id: DEV_CHAIN_ID, accounts: devWallets(10).map((w, i) => ({ index: i, address: w.address.toLowerCase(), demo_account: byIndex[i] })) });
    return 0;
  }

  const app = String(args.app || process.env.APP_URL || 'http://localhost:8000');
  const rpcUrl = String(args.rpc || process.env.CHAIN_RPC_URL || 'http://127.0.0.1:8545');
  const origin = args.origin === undefined ? DEFAULT_ORIGIN : (args.origin === 'none' ? null : String(args.origin));
  const rpc = rpcClient(rpcUrl, { origin });
  const deploymentFile = args.deployment || process.env.DEPLOYMENT_PATH || path.join(ROOT, 'storage', 'chain', 'deployment.json');
  const errors = errorMapFromDeployment(path.isAbsolute(String(deploymentFile)) ? String(deploymentFile) : path.join(ROOT, String(deploymentFile)));
  const session = () => {
    if (args.session) {
      return new AppSession(app, typeof args.session === 'string' && args.session.trim().startsWith('{') ? JSON.parse(args.session) : readJsonArg(args.session));
    }
    if (!args.as) {
      return null;
    }
    return AppSession.signIn(app, String(args.as), { php: args.php || undefined });
  };

  if (command === 'bind' || command === 'unbind') {
    const s = session();
    if (!s) {
      throw new SimError(`${command} needs --as=<identifier> (or --session).`);
    }
    if (command === 'unbind') {
      const reply = await s.post('/account/wallet/unbind', {}, 'application/json');
      let body = null;
      try {
        body = JSON.parse(reply.body);
      } catch {
        body = null;
      }
      const ok = reply.status === 200 && body && body.ok === true;
      print({ ok, command, status: reply.status, body });
      return ok ? 0 : 5;
    }
    const which = args.account !== undefined ? String(args.account) : DEMO_ACCOUNTS[String(args.as || '').toLowerCase()];
    const account = which === undefined ? null : devAccount(which);
    if (!account) {
      throw new SimError('No development account for this identity: pass --account=0-9.');
    }
    const { result, exitCode } = await bindWallet({ session: s, rpc, account, log });
    print(result);
    return exitCode;
  }

  // sign
  const s = session();
  let step;
  if (args.page) {
    if (!s) {
      throw new SimError('--page needs --as=<identifier> (or --session).');
    }
    // Git Bash (MSYS) turns "/council/…" into "C:/Program Files/Git/council/…": undo that (as bin/snapshot.php does).
    args.page = String(args.page).replace(/\\/g, '/').replace(/^[A-Za-z]:\/.*?\/Git(?=\/|$)/, '');
    const page = await s.get(String(args.page));
    if (page.status !== 200) {
      throw new SimError(`GET ${args.page} answered HTTP ${page.status}${page.location ? ` (redirect to ${page.location})` : ''}.`);
    }
    const actions = parseChainActions(page.body).filter((a) => !args.anchor || a.anchor === args.anchor);
    const open = actions.find((a) => a.stage === 'signing' || (a.stage === 'failed' && a.retryable));
    if (!open) {
      throw new SimError(`No chain step to sign on ${args.page} (${actions.length} chain action(s), none awaiting a signature).`);
    }
    step = { anchor: open.anchor, action: null, to: open.to, data: open.data, from: open.from, stage: open.stage, errors: open.errors };
  } else if (args.json) {
    step = stepFrom(readJsonArg(String(args.json)));
  } else if (args.anchor) {
    if (!s) {
      throw new SimError('--anchor needs --as=<identifier> (or --session): GET /chain/anchors/{id} is the actor\'s.');
    }
    const reply = await s.get(`/chain/anchors/${args.anchor}`, 'application/json');
    if (reply.status !== 200) {
      throw new SimError(`GET /chain/anchors/${args.anchor} answered HTTP ${reply.status}.`);
    }
    step = stepFrom(JSON.parse(reply.body));
  } else {
    throw new SimError('sign needs --anchor, --page or --json.');
  }
  const { result, exitCode } = await signStep({
    step,
    rpc,
    session: s,
    signer: args.signer === undefined ? null : String(args.signer),
    force: args.force === true,
    post: args['no-post'] !== true,
    wait: String(args.wait || 'submitted'),
    timeoutMs: Number(args.timeout || 120) * 1000,
    errors,
    log,
  });
  print(result);
  return exitCode;
}

if (require.main === module) {
  main().then((code) => {
    process.exitCode = code;
  }).catch((error) => {
    process.stderr.write(`wallet-sim: ${error instanceof SimError ? error.message : (error && error.stack) || error}\n`);
    process.stdout.write(`${JSON.stringify({ ok: false, error: error.message })}\n`);
    process.exitCode = error instanceof SimError ? error.exitCode : 1;
  });
}

module.exports = {
  DEMO_ACCOUNTS,
  DEFAULT_ORIGIN,
  AppSession,
  SimError,
  bindWallet,
  createProvider,
  decodeRevertText,
  devAccount,
  errorMapFromDeployment,
  loadWalletCore,
  main,
  parseChainActions,
  revertDataOf,
  rpcClient,
  signStep,
  stepFrom,
};
