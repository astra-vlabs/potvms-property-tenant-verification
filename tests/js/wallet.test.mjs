// The wallet core (public/assets/js/chain/wallet.js, docs/CHAIN-ARCHITECTURE.md §16) as the browser loads it:
// a plain script in a realm with only a `window` (no module, no bundler), driving a scripted EIP-1193
// provider. It must switch or add the POTVMS chain, sign the binding message as UTF-8 hex, send exactly the
// prepared call with value 0, decode a contract revert from wherever wallets put it, and post to the server
// with the CSRF token as JSON-accepting form data.

import test from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { jsDir } from './helpers.mjs';

const NETWORK = { chainId: 1337, chainHex: '0x539', name: 'POTVMS development chain', rpcUrl: 'http://127.0.0.1:8545', currency: 'ETH' };

/** A realm with a window, a scripted provider (method => handler) and a fake fetch. */
function page(handlers = {}, fetchReply = { status: 200, body: { ok: true } }) {
    const calls = [];
    const fetches = [];
    const context = vm.createContext({});
    vm.runInContext('var window = this; var self = this;', context);
    context.ethereum = {
        request: ({ method, params }) => {
            calls.push({ method, params });
            const handler = handlers[method];
            if (!handler) {
                return Promise.reject(Object.assign(new Error('unsupported'), { code: 4200 }));
            }
            try {
                return Promise.resolve(handler(params, calls));
            } catch (error) {
                return Promise.reject(error);
            }
        },
    };
    context.fetch = (url, init) => {
        fetches.push({ url, init });
        return Promise.resolve({ status: fetchReply.status, text: () => Promise.resolve(JSON.stringify(fetchReply.body)) });
    };
    vm.runInContext(readFileSync(join(jsDir, 'chain', 'wallet.js'), 'utf8'), context, { filename: 'chain/wallet.js' });
    return { wallet: context.POTVMSWallet, calls, fetches, context };
}

test('loads as a plain script: defines window.POTVMSWallet and binds nothing without a document', () => {
    const { wallet, context } = page();
    assert.equal(vm.runInContext('typeof module + typeof require + typeof document', context), 'undefinedundefinedundefined');
    for (const fn of ['connect', 'ensureChain', 'personalSign', 'sendTransaction', 'preflight', 'decodeRevert', 'postForm', 'bindAll']) {
        assert.equal(typeof wallet[fn], 'function', fn);
    }
    assert.equal(wallet.chainHex(1337), '0x539');
});

test('connect() lower-cases the account and refuses an empty answer', async () => {
    const ok = page({ eth_requestAccounts: () => ['0x22D491Bde2303f2f43325b2108D26f1eAbA1e32b'] });
    assert.equal(await ok.wallet.connect(), '0x22d491bde2303f2f43325b2108d26f1eaba1e32b');
    const none = page({ eth_requestAccounts: () => [] });
    await assert.rejects(none.wallet.connect(), (error) => error.reason === 'no_account');
});

test('ensureChain() adds the POTVMS network when the wallet does not know it, then switches', async () => {
    let chain = '0x1';
    const { wallet, calls } = page({
        eth_chainId: () => chain,
        wallet_switchEthereumChain: (params) => {
            if (!calls.some((c) => c.method === 'wallet_addEthereumChain')) {
                throw Object.assign(new Error('Unrecognized chain ID'), { code: 4902 });
            }
            chain = params[0].chainId;
            return null;
        },
        wallet_addEthereumChain: () => null,
    });
    assert.equal(await wallet.ensureChain(NETWORK), true);
    const add = calls.find((c) => c.method === 'wallet_addEthereumChain');
    assert.deepEqual(JSON.parse(JSON.stringify(add.params)), [{
        chainId: '0x539',
        chainName: 'POTVMS development chain',
        rpcUrls: ['http://127.0.0.1:8545'],
        nativeCurrency: { name: 'Ether', symbol: 'ETH', decimals: 18 },
    }]);
    assert.deepEqual(calls.map((c) => c.method), [
        'eth_chainId', 'wallet_switchEthereumChain', 'wallet_addEthereumChain', 'wallet_switchEthereumChain', 'eth_chainId',
    ]);
});

test('ensureChain() does nothing on the right chain and fails honestly when the wallet stays elsewhere', async () => {
    const right = page({ eth_chainId: () => '0x539' });
    assert.equal(await right.wallet.ensureChain(NETWORK), true);
    assert.deepEqual(right.calls.map((c) => c.method), ['eth_chainId']);

    const stuck = page({ eth_chainId: () => '0x1', wallet_switchEthereumChain: () => null });
    await assert.rejects(stuck.wallet.ensureChain(NETWORK), (error) => error.reason === 'wrong_chain');
    const declined = page({
        eth_chainId: () => '0x1',
        wallet_switchEthereumChain: () => {
            throw Object.assign(new Error('User rejected'), { code: 4001 });
        },
    });
    await assert.rejects(declined.wallet.ensureChain(NETWORK), (error) => error.code === 4001);
});

test('personalSign() sends the exact message as UTF-8 hex with the address', async () => {
    const signature = `0x${'ab'.repeat(65)}`;
    const { wallet, calls } = page({ personal_sign: () => signature });
    const message = 'POTVMS wallet binding\nAddress: 0xabc\nHarare é';
    assert.equal(await wallet.personalSign(message, '0xabc'), signature);
    const [hex, address] = calls[0].params;
    assert.equal(Buffer.from(hex.slice(2), 'hex').toString('utf8'), message);
    assert.equal(address, '0xabc');
    const bad = page({ personal_sign: () => '0x1234' });
    await assert.rejects(bad.wallet.personalSign(message, '0xabc'), (error) => error.reason === 'bad_signature');
});

test('sendTransaction() sends exactly the prepared call with value 0; preflight() is an eth_call', async () => {
    const hash = `0x${'CD'.repeat(32)}`;
    const { wallet, calls } = page({ eth_sendTransaction: () => hash, eth_call: () => '0x' });
    const tx = { from: '0xaa', to: '0xbb', data: '0x12345678' };
    assert.equal(await wallet.preflight(tx), null);
    assert.equal(await wallet.sendTransaction(tx), hash.toLowerCase());
    assert.deepEqual(JSON.parse(JSON.stringify(calls[0].params)), [{ from: '0xaa', to: '0xbb', data: '0x12345678' }, 'latest']);
    assert.deepEqual(JSON.parse(JSON.stringify(calls[1].params)), [{ from: '0xaa', to: '0xbb', data: '0x12345678', value: '0x0' }]);
});

test('reverts are decoded from nested error data; wallet refusals are said plainly', () => {
    const { wallet } = page();
    const errors = { '0x8a0cfd17': { name: 'TenancyOverlap', text: 'Another active tenancy already occupies this space for these dates.' } };
    const nested = { code: -32603, data: { originalError: { code: 3, data: `0x8a0cfd17${'00'.repeat(64)}` } } };
    assert.deepEqual(JSON.parse(JSON.stringify(wallet.decodeRevert(nested, errors))), {
        name: 'TenancyOverlap', text: errors['0x8a0cfd17'].text, selector: '0x8a0cfd17',
    });
    assert.equal(wallet.describeError(nested, errors).reason, 'TenancyOverlap');
    assert.equal(wallet.describeError({ data: '0xdeadbeef' }, errors).reason, 'reverted');
    assert.equal(wallet.describeError({ code: 4001 }, errors).reason, 'user_rejected');
    assert.equal(wallet.describeError({ code: -32002 }, errors).reason, 'wallet_busy');
    assert.equal(wallet.describeError(new Error('boom'), errors).reason, 'wallet_error');
    assert.equal(wallet.decodeRevert({ message: 'no data' }, errors), null);
});

test('postForm() sends the CSRF token as a header and a field and reads the JSON answer', async () => {
    const { wallet, fetches } = page({}, { status: 409, body: { error: 'nonce_invalid', message: 'This challenge was already used.' } });
    const result = await wallet.postForm('/account/wallet', { address: '0xab', nonce: 'n' }, 'tok&en');
    assert.equal(result.status, 409);
    assert.equal(wallet.serverText(result), 'This challenge was already used.');
    const { url, init } = fetches[0];
    assert.equal(url, '/account/wallet');
    assert.equal(init.method, 'POST');
    assert.equal(init.credentials, 'same-origin');
    assert.equal(init.headers['X-CSRF-Token'], 'tok&en');
    assert.equal(init.headers.Accept, 'application/json');
    assert.equal(init.body, 'address=0xab&nonce=n&_token=tok%26en');
    assert.equal(wallet.serverText({ status: 429, body: null }), 'Too many attempts. Wait a few minutes and try again.');
});

test('without MetaMask every call fails with a clear reason', async () => {
    const context = vm.createContext({});
    vm.runInContext('var window = this;', context);
    vm.runInContext(readFileSync(join(jsDir, 'chain', 'wallet.js'), 'utf8'), context);
    assert.equal(context.POTVMSWallet.provider(), null);
    await assert.rejects(context.POTVMSWallet.connect(), (error) => error.reason === 'no_wallet');
});

// ---- data-chain-autostart (docs/CHAIN-ARCHITECTURE.md §20): a save leads straight into MetaMask, once ----------

/** A minimal element: attributes, dataset, classList, children found by selector, and the calls a step makes. */
function fakeElement(doc, selectors = {}) {
    const attrs = {};
    const classes = new Set();
    const el = {
        ownerDocument: doc,
        dataset: {},
        hidden: false,
        disabled: false,
        textContent: '',
        className: '',
        children: [],
        scrolled: 0,
        focused: 0,
        listeners: {},
        get firstChild() { return this.children[0] || null; },
        appendChild(child) { this.children.push(child); return child; },
        removeChild(child) { this.children = this.children.filter((c) => c !== child); return child; },
        getAttribute: (name) => (name in attrs ? attrs[name] : null),
        setAttribute: (name, value) => { attrs[name] = String(value); },
        removeAttribute: (name) => { delete attrs[name]; },
        hasAttribute: (name) => name in attrs,
        classList: { add: (...c) => c.forEach((x) => classes.add(x)), remove: (...c) => c.forEach((x) => classes.delete(x)), contains: (c) => classes.has(c) },
        querySelector: (selector) => selectors[selector] || null,
        querySelectorAll: () => [],
        addEventListener(type, fn) { (this.listeners[type] ||= []).push(fn); },
        scrollIntoView() { this.scrolled++; },
        focus() { this.focused++; },
    };
    return el;
}

/** One rendered chain step (partials/chain-action.php) bound in a realm with (or without) MetaMask. */
function step(realm, over = {}) {
    const doc = { createElement: () => fakeElement(null), createElementNS: () => fakeElement(null), createTextNode: (t) => ({ textContent: t }) };
    const parts = {
        '[data-chain-steps]': fakeElement(doc),
        '[data-chain-message]': fakeElement(doc),
        '[data-chain-badge]': fakeElement(doc),
        '[data-chain-send]': fakeElement(doc),
        '[data-chain-retry]': fakeElement(doc),
        '[data-chain-cancel]': fakeElement(doc),
    };
    const el = fakeElement(doc, parts);
    Object.assign(el.dataset, {
        chainAnchor: 'a1b2c3d4-0000-4000-8000-000000000001',
        chainTo: '0x5b1869d9a4c187f2eaa108f3062412ecf0526b24',
        chainData: '0x8f0e1d2c',
        chainId: '1337',
        chainHex: '0x539',
        chainFrom: '0xd03ea8624c8c5987235048901fb614fdca89b117',
        chainStatusUrl: '/chain/anchors/a1',
        chainPostUrl: '/chain/anchors/a1/tx',
        chainStage: 'signing',
        chainRetryable: '1',
        chainErrors: '{}',
        chainAutostart: '1',
    }, over);
    realm.wallet.bindAction(el);
    return { el, message: () => parts['[data-chain-message]'].children.map((c) => c.children?.[0]?.textContent ?? c.textContent).join(' ') };
}

/** A realm whose MetaMask never answers the connect prompt (so a send stays open), with a tab's sessionStorage. */
function metamaskRealm(withProvider = true) {
    const storage = new Map();
    const realm = page({ eth_requestAccounts: () => new Promise(() => {}) });
    realm.context.sessionStorage = {
        getItem: (k) => (storage.has(k) ? storage.get(k) : null),
        setItem: (k, v) => storage.set(k, String(v)),
        removeItem: (k) => storage.delete(k),
    };
    if (!withProvider) {
        realm.context.ethereum = undefined;
    }
    realm.prompts = () => realm.calls.filter((c) => c.method === 'eth_requestAccounts').length;
    return realm;
}

const settle = () => new Promise((resolve) => setImmediate(resolve));

test('autostart: a step a save led to opens MetaMask by itself, scrolled into view and focused, once per anchor', async () => {
    const realm = metamaskRealm();
    const first = step(realm);
    await settle();
    assert.equal(realm.prompts(), 1, 'MetaMask was asked to connect without a click');
    assert.equal(first.el.scrolled, 1);
    assert.equal(first.el.focused, 1);
    assert.match(first.message(), /Opening MetaMask/);

    // A reload renders the same step again (even if the mark were still there): no second prompt.
    step(realm);
    await settle();
    assert.equal(realm.prompts(), 1, 'a reload never re-prompts');

    // Another anchor is its own step.
    step(realm, { chainAnchor: 'a1b2c3d4-0000-4000-8000-000000000002' });
    await settle();
    assert.equal(realm.prompts(), 2);
});

test('autostart: never when the step is not awaiting a signature, and never without the mark', async () => {
    const realm = metamaskRealm();
    step(realm, { chainStage: 'failed' });
    step(realm, { chainStage: 'applied', chainAnchor: 'a1b2c3d4-0000-4000-8000-000000000003', chainRetryable: '0' });
    step(realm, { chainAutostart: '', chainAnchor: 'a1b2c3d4-0000-4000-8000-000000000004' });
    await settle();
    assert.equal(realm.prompts(), 0);
});

test('autostart: without MetaMask the honest message stays and nothing is sent', async () => {
    const realm = metamaskRealm(false);
    const s = step(realm);
    await settle();
    assert.equal(realm.calls.length, 0);
    assert.match(s.message(), /MetaMask is not available in this browser/);
    assert.equal(s.el.scrolled, 1, 'the step is still brought into view');
});
