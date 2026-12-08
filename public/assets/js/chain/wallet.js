/*
 * POTVMS wallet core (docs/CHAIN-ARCHITECTURE.md §16): MetaMask through raw EIP-1193 only (§2 C12: no library,
 * no CDN; CSP script-src 'self'). Loaded with `defer` on every page from the shared head; it does nothing on a
 * page without chain markup.
 *
 * It binds two markup contracts, both rendered by PHP and both usable without JavaScript:
 *   [data-chain-action]  one user-signed (Path A) chain step with its Transaction Lifecycle Indicator
 *                        (app/Views/partials/chain-action.php documents every attribute): connect, switch to
 *                        the POTVMS chain, preflight the call (a revert is decoded before anything is signed),
 *                        send exactly the calldata PHP prepared, post the hash back, then poll the server until
 *                        the chain has confirmed it and POTVMS has recorded it. Never a frozen button: every
 *                        wait can be stopped, a declined or failed attempt offers "Try again", and a hash the
 *                        wallet returns late is still reported (it is kept in sessionStorage until it is).
 *                        With data-chain-autostart="1" (the page a save led to, §20) it scrolls the step into
 *                        view, focuses it and sends by itself, so MetaMask opens with the transaction: only while
 *                        the stage is signing, only with a provider, and once per anchor per tab.
 *                        A Path B step (queued: POTVMS signs) is only followed until it is confirmed.
 *   [data-wallet-bind]   the wallet binding on /account/wallet: connect, switch network, fetch a one-time
 *                        challenge, personal_sign it, and let the server verify it (the bridge recovers the
 *                        signer; the browser's claim is never trusted).
 *
 * The indicator's stages come from the server (AnchorLifecycleService): signing, pending (n confirmations),
 * confirmed, applied, failed. A transaction hash proves nothing by itself: only the indexer's confirmation does.
 *
 * API (window.POTVMSWallet), for other chain scripts:
 *   provider()                         the EIP-1193 provider (window.ethereum) or null
 *   connect()                          → lowercase address (eth_requestAccounts)
 *   ensureChain(network)               switch to {chainId, chainHex, name, rpcUrl, currency}, adding it if unknown
 *   personalSign(message, address)     → signature (the message is sent as UTF-8 hex)
 *   sendTransaction({from, to, data})  → transaction hash (value 0)
 *   preflight({from, to, data})        eth_call; rejects with the revert when the call would fail
 *   decodeRevert(error, errors)        {name, text, selector} from the contract's error map, or null
 *   describeError(error, errors)       {reason, text}: plain words for any wallet or contract failure
 *   postForm(url, fields, token)       → {status, body}: JSON POST with the CSRF token
 *   getJson(url)                       → {status, body}
 *   bindAction(el), bindWallet(el), bindAll(root)
 */
(function (root, factory) {
    'use strict';

    var api = factory(root);
    if (typeof module === 'object' && module && module.exports) {
        module.exports = api;
    }
    if (root) {
        root.POTVMSWallet = api;
        var doc = root.document;
        if (doc && typeof doc.addEventListener === 'function' && typeof doc.querySelectorAll === 'function') {
            if (doc.readyState === 'loading') {
                doc.addEventListener('DOMContentLoaded', function () {
                    api.bindAll(doc);
                });
            } else {
                api.bindAll(doc);
            }
        }
    }
}(typeof window !== 'undefined' ? window : (typeof globalThis !== 'undefined' ? globalThis : this), function (root) {
    'use strict';

    var USER_REJECTED = 4001;
    var REQUEST_PENDING = -32002;
    var UNKNOWN_CHAIN = 4902;
    var STORE_PREFIX = 'potvms.chain.tx.';
    var AUTOSTART_PREFIX = 'potvms.chain.autostart.';

    // ------------------------------------------------------------------ EIP-1193 primitives

    function failure(reason, text) {
        var error = new Error(text);
        error.reason = reason;
        return error;
    }

    function provider() {
        var eth = root && root.ethereum;
        return eth && typeof eth.request === 'function' ? eth : null;
    }

    function request(method, params) {
        var eth = provider();
        if (!eth) {
            return Promise.reject(failure('no_wallet', 'MetaMask is not available in this browser.'));
        }
        return eth.request(params === undefined ? { method: method } : { method: method, params: params });
    }

    function lower(value) {
        return typeof value === 'string' ? value.toLowerCase() : '';
    }

    function connect() {
        return request('eth_requestAccounts').then(function (accounts) {
            var first = Array.isArray(accounts) ? lower(accounts[0]) : '';
            if (!/^0x[0-9a-f]{40}$/.test(first)) {
                throw failure('no_account', 'MetaMask did not share an account.');
            }
            return first;
        });
    }

    function chainHex(id) {
        return '0x' + Number(id).toString(16);
    }

    function unknownChain(error) {
        var nested = error && error.data && error.data.originalError;
        return !!error && (error.code === UNKNOWN_CHAIN || (nested && nested.code === UNKNOWN_CHAIN));
    }

    /**
     * Makes the wallet use the POTVMS chain: switch to it, or add it first when the wallet does not know it
     * (MetaMask then reaches the node through the dev-chain guard's RPC URL, §15 F8).
     */
    function ensureChain(network) {
        var wanted = lower(network.chainHex || chainHex(network.chainId));
        return request('eth_chainId').then(function (current) {
            if (lower(current) === wanted) {
                return true;
            }
            return request('wallet_switchEthereumChain', [{ chainId: wanted }]).catch(function (error) {
                if (!unknownChain(error)) {
                    throw error;
                }
                return request('wallet_addEthereumChain', [{
                    chainId: wanted,
                    chainName: network.name || 'POTVMS development chain',
                    rpcUrls: [network.rpcUrl],
                    nativeCurrency: { name: 'Ether', symbol: network.currency || 'ETH', decimals: 18 },
                }]).then(function () {
                    return request('wallet_switchEthereumChain', [{ chainId: wanted }]);
                });
            }).then(function () {
                return request('eth_chainId');
            }).then(function (after) {
                if (lower(after) !== wanted) {
                    throw failure('wrong_chain', 'MetaMask is still on another network. Select the ' + (network.name || 'POTVMS') + ' network.');
                }
                return true;
            });
        });
    }

    /** UTF-8 bytes of a string as 0x hex (no TextEncoder needed). */
    function utf8Hex(text) {
        var encoded = unescape(encodeURIComponent(String(text)));
        var hex = '0x';
        for (var i = 0; i < encoded.length; i++) {
            hex += ('0' + encoded.charCodeAt(i).toString(16)).slice(-2);
        }
        return hex;
    }

    function personalSign(message, address) {
        return request('personal_sign', [utf8Hex(message), address]).then(function (signature) {
            if (typeof signature !== 'string' || !/^0x[0-9a-fA-F]{130}$/.test(signature)) {
                throw failure('bad_signature', 'The wallet returned no usable signature.');
            }
            return signature;
        });
    }

    function preflight(tx) {
        return request('eth_call', [{ from: tx.from, to: tx.to, data: tx.data }, 'latest']).then(function () {
            return null;
        });
    }

    function sendTransaction(tx) {
        return request('eth_sendTransaction', [{ from: tx.from, to: tx.to, data: tx.data, value: '0x0' }]).then(function (hash) {
            if (typeof hash !== 'string' || !/^0x[0-9a-fA-F]{64}$/.test(hash)) {
                throw failure('no_hash', 'The wallet did not return a transaction hash.');
            }
            return hash.toLowerCase();
        });
    }

    // ------------------------------------------------------------------ errors in plain words

    /** Revert data wherever wallets and nodes put it. */
    function revertData(error, depth) {
        if (!error || (depth || 0) > 4) {
            return null;
        }
        var candidates = [error.data, error.data && error.data.data, error.data && error.data.originalError && error.data.originalError.data,
            error.error && error.error.data, error.cause];
        for (var i = 0; i < candidates.length; i++) {
            var value = candidates[i];
            if (typeof value === 'string' && /^0x[0-9a-fA-F]{8}/.test(value)) {
                return value.toLowerCase();
            }
            if (value && typeof value === 'object' && value !== error) {
                var nested = revertData(value, (depth || 0) + 1);
                if (nested) {
                    return nested;
                }
            }
        }
        return null;
    }

    function decodeRevert(error, errors) {
        var data = revertData(error, 0);
        if (!data) {
            return null;
        }
        var selector = data.slice(0, 10);
        var known = errors && Object.prototype.hasOwnProperty.call(errors, selector) ? errors[selector] : null;
        return known ? { name: known.name, text: known.text, selector: selector } : { name: null, text: null, selector: selector };
    }

    function describeError(error, errors) {
        if (error && error.reason) {
            return { reason: error.reason, text: error.message };
        }
        if (error && error.code === USER_REJECTED) {
            return { reason: 'user_rejected', text: 'You declined in MetaMask. Nothing was sent.' };
        }
        if (error && error.code === REQUEST_PENDING) {
            return { reason: 'wallet_busy', text: 'MetaMask already has a request waiting. Open MetaMask to finish or dismiss it, then try again.' };
        }
        var revert = decodeRevert(error, errors);
        if (revert && revert.name) {
            return { reason: revert.name, text: revert.text || ('The contract refused this (' + revert.name + '). Nothing was changed.') };
        }
        if (revert) {
            return { reason: 'reverted', text: 'The contract refused this. Nothing was changed.' };
        }
        return { reason: 'wallet_error', text: 'The wallet could not complete this. Check MetaMask and try again.' };
    }

    // ------------------------------------------------------------------ the server

    function encodeFields(fields) {
        return Object.keys(fields).map(function (key) {
            return encodeURIComponent(key) + '=' + encodeURIComponent(fields[key]);
        }).join('&');
    }

    function readJson(response) {
        return response.text().then(function (text) {
            var body = null;
            try {
                body = JSON.parse(text);
            } catch (ignored) {
                body = null;
            }
            return { status: response.status, body: body };
        });
    }

    function postForm(url, fields, token) {
        var all = {};
        Object.keys(fields).forEach(function (key) {
            all[key] = fields[key];
        });
        all._token = token;
        return root.fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
                'X-CSRF-Token': token,
            },
            body: encodeFields(all),
        }).then(readJson);
    }

    function getJson(url) {
        return root.fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } }).then(readJson);
    }

    /** Plain words for a refused request (the JSON message when there is one). */
    function serverText(result) {
        if (result.body && typeof result.body.message === 'string') {
            return result.body.message;
        }
        switch (result.status) {
            case 419:
                return 'Your session expired. Reload the page and try again.';
            case 429:
                return 'Too many attempts. Wait a few minutes and try again.';
            case 403:
                return 'Your account cannot do this.';
            case 404:
                return 'This step no longer exists. Reload the page.';
            default:
                return 'The server could not record this (HTTP ' + result.status + '). Try again.';
        }
    }

    // ------------------------------------------------------------------ small DOM helpers

    function spriteUrl(scope) {
        var use = (scope && scope.querySelector && scope.querySelector('svg.icon use')) || (root.document && root.document.querySelector('svg.icon use'));
        var href = use ? (use.getAttribute('href') || use.getAttribute('xlink:href') || '') : '';
        return href.split('#')[0];
    }

    function icon(doc, sprite, name) {
        var ns = 'http://www.w3.org/2000/svg';
        var svg = doc.createElementNS(ns, 'svg');
        svg.setAttribute('class', 'icon');
        svg.setAttribute('aria-hidden', 'true');
        svg.setAttribute('focusable', 'false');
        var use = doc.createElementNS(ns, 'use');
        use.setAttribute('href', sprite + '#i-' + name);
        svg.appendChild(use);
        return svg;
    }

    /** Replaces a status line's content: an icon, the text and an optional code pill (textContent only). */
    function say(line, tone, iconName, text, code) {
        if (!line) {
            return;
        }
        var doc = line.ownerDocument;
        var sprite = spriteUrl(line);
        line.classList.remove('is-good', 'is-bad');
        if (tone) {
            line.classList.add(tone);
        }
        while (line.firstChild) {
            line.removeChild(line.firstChild);
        }
        if (sprite) {
            line.appendChild(icon(doc, sprite, iconName));
        }
        var span = doc.createElement('span');
        span.textContent = text;
        if (code) {
            var pill = doc.createElement('span');
            pill.className = 'chain-code';
            pill.textContent = code;
            span.appendChild(doc.createTextNode(' '));
            span.appendChild(pill);
        }
        line.appendChild(span);
    }

    function show(el, visible) {
        if (el) {
            el.hidden = !visible;
        }
    }

    function busy(button, on) {
        if (!button) {
            return;
        }
        button.disabled = !!on;
        if (on) {
            button.setAttribute('aria-busy', 'true');
        } else {
            button.removeAttribute('aria-busy');
        }
    }

    /** Sets a rail's steps: every key before `current` done, `current` current (or failed), the rest open. */
    function rail(list, keys, current, failed, busyNow) {
        if (!list) {
            return;
        }
        var index = keys.indexOf(current);
        keys.forEach(function (key, i) {
            var li = list.querySelector('[data-step="' + key + '"]');
            if (!li) {
                return;
            }
            li.classList.remove('is-done', 'is-current', 'is-failed', 'is-busy');
            li.removeAttribute('aria-current');
            if (current === 'done' || i < index) {
                li.classList.add('is-done');
            } else if (i === index) {
                li.classList.add(failed ? 'is-failed' : 'is-current');
                if (!failed) {
                    li.setAttribute('aria-current', 'step');
                    if (busyNow) {
                        li.classList.add('is-busy');
                    }
                }
            }
        });
    }

    function note(list, key, text) {
        var li = list && list.querySelector('[data-step="' + key + '"] [data-step-note]');
        if (li) {
            li.textContent = text;
        }
    }

    function shortHex(hex) {
        return typeof hex === 'string' && hex.length > 18 ? hex.slice(0, 10) + '…' + hex.slice(-6) : (hex || '');
    }

    function store(key, value) {
        try {
            if (value === null) {
                root.sessionStorage.removeItem(STORE_PREFIX + key);
            } else {
                root.sessionStorage.setItem(STORE_PREFIX + key, value);
            }
        } catch (ignored) {
            // Private mode or storage off: the hash is still posted now; only a reload could lose it.
        }
    }

    function stored(key) {
        try {
            return root.sessionStorage.getItem(STORE_PREFIX + key);
        } catch (ignored) {
            return null;
        }
    }

    /**
     * The once-per-anchor auto-start guard (data-chain-autostart): true the first time for an anchor in this tab,
     * false afterwards, so a reload or a back navigation never opens MetaMask again by itself. Without storage
     * the server's one-time mark is the only guard.
     */
    function firstAutostart(anchor) {
        try {
            if (root.sessionStorage.getItem(AUTOSTART_PREFIX + anchor) !== null) {
                return false;
            }
            root.sessionStorage.setItem(AUTOSTART_PREFIX + anchor, String(Date.now()));
        } catch (ignored) {
            return true;
        }
        return true;
    }

    /** Brings a step the user did not click into view and gives it focus (the section has tabindex="-1"). */
    function reveal(el) {
        try {
            if (typeof el.scrollIntoView === 'function') {
                el.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
            if (typeof el.focus === 'function') {
                el.focus({ preventScroll: true });
            }
        } catch (ignored) {
            // Older browsers: the step is still on the page.
        }
    }

    // ------------------------------------------------------------------ [data-chain-action]

    var STEPS = ['sign', 'submit', 'mine', 'confirm'];
    var BADGES = {
        signing: ['Awaiting your signature', 'badge-warning'],
        queued: ['Queued', 'badge-info'],
        pending: ['Pending', 'badge-warning'],
        confirmed: ['Confirmed', 'badge-success'],
        applied: ['Done', 'badge-success'],
        failed: ['Did not go through', 'badge-danger'],
    };

    function bindAction(el) {
        if (!el || el.getAttribute('data-chain-bound') === '1' || el.hasAttribute('data-chain-static')) {
            return;
        }
        el.setAttribute('data-chain-bound', '1');
        var data = el.dataset;
        var errors = {};
        try {
            errors = JSON.parse(data.chainErrors || '{}') || {};
        } catch (ignored) {
            errors = {};
        }
        var network = { chainId: Number(data.chainId), chainHex: data.chainHex, name: data.chainName, rpcUrl: data.chainRpc, currency: data.chainCurrency };
        var form = el.querySelector('[data-chain-form]');
        var tokenInput = form ? form.querySelector('input[name="_token"]') : null;
        var ui = {
            steps: el.querySelector('[data-chain-steps]'),
            message: el.querySelector('[data-chain-message]'),
            badge: el.querySelector('[data-chain-badge]'),
            send: el.querySelector('[data-chain-send]'),
            retry: el.querySelector('[data-chain-retry]'),
            cancel: el.querySelector('[data-chain-cancel]'),
        };
        var state = {
            anchor: data.chainAnchor,
            stage: data.chainStage || 'signing',
            tx: data.chainTx || null,
            retryable: data.chainRetryable === '1',
            attempt: 0,
            timer: null,
            polling: false,
            startedPolling: 0,
            lastStatus: null,
        };

        function badge(stage) {
            var b = BADGES[stage];
            if (!ui.badge || !b) {
                return;
            }
            ui.badge.className = 'badge ' + b[1];
            ui.badge.textContent = b[0];
        }

        function tone(stage) {
            el.classList.remove('is-good', 'is-bad');
            if (stage === 'applied' || stage === 'confirmed') {
                el.classList.add('is-good');
            } else if (stage === 'failed') {
                el.classList.add('is-bad');
            }
        }

        function idle(canSend) {
            busy(ui.send, false);
            show(ui.cancel, false);
            show(ui.send, canSend && !!provider() && state.stage === 'signing');
            show(ui.retry, canSend && !!provider() && state.stage === 'failed');
        }

        function failed(reason, text, withTx) {
            state.stage = 'failed';
            badge('failed');
            tone('failed');
            rail(ui.steps, STEPS, withTx ? 'mine' : 'sign', true, false);
            say(ui.message, 'is-bad', 'alert-triangle', text, reason);
            idle(state.retryable || !withTx);
        }

        /** Applies the server's view (AnchorLifecycleService::present). */
        function apply(status) {
            state.lastStatus = status;
            state.stage = status.stage;
            state.retryable = !!status.retryable;
            if (status.tx_hash) {
                state.tx = status.tx_hash;
                note(ui.steps, 'submit', shortHex(status.tx_hash));
            }
            badge(status.stage);
            tone(status.stage);
            switch (status.stage) {
                case 'queued':
                    // Path B: POTVMS signs it; the worker sends it (a transient refusal is retried with backoff).
                    rail(ui.steps, STEPS, 'sign', false, true);
                    say(ui.message, '', 'clock', status.error
                        ? 'Queued: the chain is not answering yet. POTVMS retries by itself; this page follows it.'
                        : 'Queued: POTVMS sends this to the chain for you. This page follows it until it is confirmed.');
                    show(ui.send, false);
                    show(ui.retry, false);
                    return 'poll';
                case 'signing':
                    rail(ui.steps, STEPS, 'sign', false, false);
                    if (status.error) {
                        say(ui.message, 'is-bad', 'alert-triangle', status.error_text || 'The last attempt did not reach the chain. Send it again.', status.error);
                    }
                    idle(true);
                    return 'stop';
                case 'pending':
                    rail(ui.steps, STEPS, 'mine', false, true);
                    note(ui.steps, 'mine', status.block_number
                        ? 'Block ' + status.block_number + (status.confirmations !== null ? ' · ' + status.confirmations + ' confirmation' + (status.confirmations === 1 ? '' : 's') : '')
                        : 'Waiting for a block');
                    say(ui.message, '', 'clock', 'Sent. Waiting for the chain to include and confirm it. You can leave this page; it counts once confirmed.');
                    show(ui.send, false);
                    show(ui.retry, false);
                    return 'poll';
                case 'confirmed':
                    rail(ui.steps, STEPS, 'confirm', false, true);
                    if (status.block_number) {
                        note(ui.steps, 'mine', 'Block ' + status.block_number);
                    }
                    note(ui.steps, 'confirm', 'Recording in POTVMS');
                    say(ui.message, 'is-good', 'check-circle', 'Confirmed on chain. POTVMS is recording it now.');
                    show(ui.send, false);
                    show(ui.retry, false);
                    return 'poll';
                case 'applied':
                    rail(ui.steps, STEPS, 'done', false, false);
                    if (status.block_number) {
                        note(ui.steps, 'mine', 'Block ' + status.block_number);
                    }
                    note(ui.steps, 'confirm', 'Recorded in POTVMS');
                    say(ui.message, 'is-good', 'check-circle', 'Done. The chain holds this, and POTVMS has recorded it.');
                    show(ui.send, false);
                    show(ui.retry, false);
                    show(ui.cancel, false);
                    store(state.anchor, null);
                    if (data.chainDoneUrl) {
                        root.setTimeout(function () {
                            root.location.assign(data.chainDoneUrl);
                        }, 1500);
                    }
                    return 'stop';
                default:
                    failed(status.error || 'failed', status.error_text || 'This did not go through.', !!status.tx_hash);
                    return 'stop';
            }
        }

        /** While the server still says "pending", show the block as it lands (from the wallet's node). */
        function peekReceipt() {
            if (!state.tx || !provider() || state.stage !== 'pending') {
                return;
            }
            request('eth_getTransactionReceipt', [state.tx]).then(function (receipt) {
                if (!receipt || !receipt.blockNumber || state.stage !== 'pending') {
                    return null;
                }
                var block = parseInt(receipt.blockNumber, 16);
                return request('eth_blockNumber').then(function (head) {
                    var confirmations = Math.max(0, parseInt(head, 16) - block);
                    note(ui.steps, 'mine', 'Block ' + block + ' · ' + confirmations + ' confirmation' + (confirmations === 1 ? '' : 's'));
                    if (receipt.status === '0x0') {
                        say(ui.message, 'is-bad', 'alert-triangle', 'The chain refused this transaction. Waiting for POTVMS to read why…');
                    }
                });
            }).catch(function () {
                return null;
            });
        }

        function poll() {
            if (state.polling) {
                return;
            }
            state.polling = true;
            state.startedPolling = Date.now();
            var tick = function () {
                state.timer = null;
                if (root.document && root.document.hidden) {
                    state.polling = false;
                    return;
                }
                getJson(data.chainStatusUrl).then(function (result) {
                    var next = result.status === 200 && result.body ? apply(result.body) : 'poll';
                    if (next === 'poll') {
                        peekReceipt();
                        schedule();
                    } else {
                        state.polling = false;
                    }
                }).catch(function () {
                    schedule(15000);
                });
            };
            var schedule = function (delay) {
                var elapsed = Date.now() - state.startedPolling;
                state.timer = root.setTimeout(tick, delay || (elapsed < 30000 ? 2000 : 5000));
            };
            tick();
        }

        /** Reports the hash; keeps it until the server has it (a lost answer never loses a sent transaction). */
        function report(hash, tries) {
            store(state.anchor, hash);
            state.tx = hash;
            state.stage = 'pending';
            badge('pending');
            rail(ui.steps, STEPS, 'submit', false, true);
            note(ui.steps, 'submit', shortHex(hash));
            say(ui.message, '', 'clock', 'Sent from your wallet. Recording the transaction…');
            show(ui.send, false);
            show(ui.retry, false);
            show(ui.cancel, false);
            busy(ui.send, false);
            return postForm(data.chainPostUrl, { tx_hash: hash }, tokenInput ? tokenInput.value : '').then(function (result) {
                if (result.status === 200 && result.body) {
                    store(state.anchor, null);
                    if (apply(result.body) === 'poll') {
                        poll();
                    }
                    return;
                }
                // A node that has not seen the transaction yet (tx_unknown) is asked again, like a server hiccup.
                var unknownYet = result.status === 409 && result.body && result.body.error === 'tx_unknown';
                if ((result.status >= 500 || unknownYet) && (tries || 0) < 3) {
                    root.setTimeout(function () {
                        report(hash, (tries || 0) + 1);
                    }, 2000);
                    return;
                }
                if (result.status >= 500 || unknownYet) {
                    // Still not recorded, but not refused either: the hash stays stored and a reload reports it again.
                    say(ui.message, 'is-bad', 'alert-triangle', 'The transaction was sent, but POTVMS could not check it on the chain yet. Reload the page in a moment: it will report it again.');
                    return;
                }
                store(state.anchor, null);
                failed(result.body && result.body.error ? result.body.error : 'not_recorded', serverText(result), true);
            }).catch(function () {
                if ((tries || 0) < 3) {
                    root.setTimeout(function () {
                        report(hash, (tries || 0) + 1);
                    }, 3000);
                    return;
                }
                say(ui.message, 'is-bad', 'alert-triangle', 'The transaction was sent, but this page could not reach POTVMS to record it. Reload the page: it will report it again.');
            });
        }

        function send(auto) {
            if (ui.send && ui.send.getAttribute('aria-busy') === 'true') {
                return;
            }
            var attempt = ++state.attempt;
            var from = (data.chainFrom || '').toLowerCase();
            state.stage = 'signing';
            badge('signing');
            tone('signing');
            rail(ui.steps, STEPS, 'sign', false, true);
            say(ui.message, '', 'key', auto === true
                ? 'Opening MetaMask… Your record is saved; check the transaction MetaMask shows, then confirm it to put it on chain.'
                : 'Check MetaMask: it shows this transaction for you to confirm.');
            busy(ui.send, true);
            show(ui.send, true);
            show(ui.retry, false);
            show(ui.cancel, true);
            connect().then(function (account) {
                if (from && account !== from) {
                    throw failure('wrong_account', 'MetaMask is using ' + shortHex(account) + '. Switch it to the wallet linked to your account, '
                        + shortHex(from) + ', and try again.');
                }
                return ensureChain(network).then(function () {
                    return account;
                });
            }).then(function (account) {
                var tx = { from: account, to: data.chainTo, data: data.chainData };
                return preflight(tx).then(function () {
                    return sendTransaction(tx);
                });
            }).then(function (hash) {
                // Reported even if the user pressed "Stop waiting": a sent transaction is never lost.
                return report(hash, 0);
            }).catch(function (error) {
                if (attempt !== state.attempt) {
                    return;
                }
                var described = describeError(error, errors);
                state.retryable = true;
                failed(described.reason, described.text, false);
            });
        }

        function cancel() {
            state.attempt++;
            state.stage = 'signing';
            badge('signing');
            rail(ui.steps, STEPS, 'sign', false, false);
            say(ui.message, '', 'info', 'Stopped waiting. If MetaMask still shows the request, you can finish or reject it there.');
            idle(true);
        }

        var manual = function () {
            send(false);
        };
        if (ui.send) {
            ui.send.addEventListener('click', manual);
        }
        if (ui.retry) {
            ui.retry.addEventListener('click', manual);
        }
        if (ui.cancel) {
            ui.cancel.addEventListener('click', cancel);
        }
        if (root.document && typeof root.document.addEventListener === 'function') {
            root.document.addEventListener('visibilitychange', function () {
                if (!root.document.hidden && !state.polling && (state.stage === 'pending' || state.stage === 'confirmed')) {
                    poll();
                }
            });
        }

        // Start from the server's state at render time.
        var pendingHash = stored(state.anchor);
        if (pendingHash && state.stage !== 'applied' && pendingHash !== state.tx) {
            report(pendingHash, 0);
            return;
        }
        if (state.stage === 'pending' || state.stage === 'confirmed' || state.stage === 'queued') {
            poll();
            return;
        }
        var autostart = data.chainAutostart === '1' && state.stage === 'signing';
        if (autostart) {
            reveal(el);
        }
        if (!provider()) {
            if (state.stage === 'signing' || (state.stage === 'failed' && state.retryable)) {
                say(ui.message, '', 'info', 'MetaMask is not available in this browser. Install it (see the POTVMS MetaMask guide), or use “Sign without MetaMask” below.');
            }
            return;
        }
        idle(state.stage === 'signing' || state.retryable);
        // The save that led here asked for this step: open MetaMask at once, once per anchor (the button stays for retries).
        if (autostart && firstAutostart(state.anchor)) {
            send(true);
        }
    }

    // ------------------------------------------------------------------ [data-wallet-bind]

    var BIND_STEPS = ['connect', 'network', 'sign', 'verify'];

    function bindWallet(el) {
        if (!el || el.getAttribute('data-chain-bound') === '1') {
            return;
        }
        el.setAttribute('data-chain-bound', '1');
        var data = el.dataset;
        var network = { chainId: Number(data.chainId), chainHex: data.chainHex, name: data.chainName, rpcUrl: data.chainRpc, currency: data.chainCurrency };
        var button = el.querySelector('[data-wallet-connect]');
        var steps = el.querySelector('[data-wallet-steps]');
        var line = el.querySelector('[data-wallet-message]');
        var tokenInput = el.querySelector('input[name="_token"]');
        var token = tokenInput ? tokenInput.value : '';

        if (!provider()) {
            say(line, '', 'info', 'MetaMask is not available in this browser. Install it (see the POTVMS MetaMask guide), or use “Link without MetaMask” below.');
            return;
        }
        show(button, true);
        say(line, '', 'info', data.bound
            ? 'Linked. To use another wallet, select it in MetaMask and link it here; the old one then loses its role.'
            : 'Connect MetaMask, then sign a one-time message. It costs nothing and sends no transaction.');

        function stop(step, text, reason) {
            rail(steps, BIND_STEPS, step, true, false);
            say(line, 'is-bad', 'alert-triangle', text, reason);
            busy(button, false);
        }

        function run() {
            if (button && button.getAttribute('aria-busy') === 'true') {
                return;
            }
            busy(button, true);
            var step = 'connect';
            var address = null;
            rail(steps, BIND_STEPS, 'connect', false, true);
            say(line, '', 'link', 'Approve the connection in MetaMask.');
            connect().then(function (account) {
                address = account;
                step = 'network';
                rail(steps, BIND_STEPS, 'network', false, true);
                say(line, '', 'layers', 'Switching MetaMask to ' + (network.name || 'the POTVMS network') + '…');
                return ensureChain(network);
            }).then(function () {
                step = 'sign';
                rail(steps, BIND_STEPS, 'sign', false, true);
                say(line, '', 'key', 'Sign the message in MetaMask. It proves you hold ' + shortHex(address) + '.');
                return postForm(data.nonceUrl, { address: address }, token);
            }).then(function (result) {
                if (result.status !== 200 || !result.body || typeof result.body.message !== 'string') {
                    throw failure(result.body && result.body.error ? result.body.error : 'challenge_refused', serverText(result));
                }
                var challenge = result.body;
                return personalSign(challenge.message, address).then(function (signature) {
                    step = 'verify';
                    rail(steps, BIND_STEPS, 'verify', false, true);
                    say(line, '', 'shield-check', 'Checking the signature…');
                    return postForm(data.bindUrl, { address: address, nonce: challenge.nonce, signature: signature }, token);
                });
            }).then(function (result) {
                if (result.status !== 200 || !result.body || result.body.ok !== true) {
                    throw failure(result.body && result.body.error ? result.body.error : 'not_linked', serverText(result));
                }
                rail(steps, BIND_STEPS, 'done', false, false);
                say(line, 'is-good', 'check-circle', result.body.message || 'Your wallet is linked.');
                root.setTimeout(function () {
                    root.location.assign(result.body.redirect || root.location.href);
                }, 900);
            }).catch(function (error) {
                var described = describeError(error, {});
                stop(step, described.text, described.reason);
            });
        }

        if (button) {
            button.addEventListener('click', run);
        }
    }

    function bindAll(scope) {
        var base = scope || root.document;
        if (!base || typeof base.querySelectorAll !== 'function') {
            return;
        }
        Array.prototype.forEach.call(base.querySelectorAll('[data-chain-action]'), bindAction);
        Array.prototype.forEach.call(base.querySelectorAll('[data-wallet-bind]'), bindWallet);
    }

    return {
        provider: provider,
        request: request,
        connect: connect,
        chainHex: chainHex,
        ensureChain: ensureChain,
        utf8Hex: utf8Hex,
        personalSign: personalSign,
        preflight: preflight,
        sendTransaction: sendTransaction,
        revertData: revertData,
        decodeRevert: decodeRevert,
        describeError: describeError,
        postForm: postForm,
        getJson: getJson,
        serverText: serverText,
        bindAction: bindAction,
        bindWallet: bindWallet,
        bindAll: bindAll,
    };
}));
