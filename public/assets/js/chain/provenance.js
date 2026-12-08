/*
 * POTVMS provenance timeline and "Verify independently" (chain.css §5a). Plain script, no dependencies, CSP-clean.
 * Progressive enhancement only: every page it touches is complete without it.
 *
 * 1. Live timeline. A timeline ([data-pv]) whose live part says a step is on its way (data-pv-pending="1") asks its
 *    status URL (GET /chain/provenance/{type}/{id}, JSON {signature, pending, html}) every few seconds while the tab is
 *    visible. When the chain has moved (a new signature) the live part is swapped for the server's new rendering: a
 *    node that was pending and is now confirmed "settles" (class is-settled; the CSS animates it only under
 *    prefers-reduced-motion: no-preference), open details stay open, and a polite live region says what changed.
 *    Polling stops once nothing is pending, after ten minutes, or on the first error it cannot recover from.
 * 2. Copy buttons. Every button[data-copy="<element id>"] (hidden in the markup, so there is no dead button without
 *    JavaScript) is shown and copies that element's text.
 */
(function () {
    'use strict';

    if (window.POTVMSProvenance) {
        return;
    }

    var FAST_MS = 4000;
    var SLOW_MS = 10000;
    var FAST_FOR_MS = 60000;
    var GIVE_UP_MS = 600000;
    var SETTLED = ['confirmed', 'imported', 'verified', 'derived'];

    // ------------------------------------------------------------------ copy buttons

    var status = null;

    function announce(text) {
        if (status === null) {
            status = document.createElement('p');
            status.className = 'sr-only';
            status.setAttribute('role', 'status');
            document.body.appendChild(status);
        }
        status.textContent = '';
        window.setTimeout(function () { status.textContent = text; }, 30);
    }

    function copyText(text) {
        if (navigator.clipboard && window.isSecureContext) {
            return navigator.clipboard.writeText(text);
        }
        return new Promise(function (resolve, reject) {
            var area = document.createElement('textarea');
            area.value = text;
            area.setAttribute('readonly', '');
            area.className = 'sr-only';
            document.body.appendChild(area);
            area.select();
            var ok = false;
            try {
                ok = document.execCommand('copy');
            } catch (e) {
                ok = false;
            }
            document.body.removeChild(area);
            if (ok) {
                resolve();
            } else {
                reject(new Error('copy failed'));
            }
        });
    }

    function bindCopy(root) {
        var buttons = root.querySelectorAll('button[data-copy]');
        Array.prototype.forEach.call(buttons, function (button) {
            if (button.getAttribute('data-copy-bound') === '1') {
                return;
            }
            var target = document.getElementById(button.getAttribute('data-copy'));
            if (!target) {
                return;
            }
            button.setAttribute('data-copy-bound', '1');
            button.hidden = false;
            var label = button.querySelector('span');
            button.addEventListener('click', function () {
                copyText(target.textContent.trim()).then(function () {
                    button.classList.add('is-copied');
                    if (label) {
                        label.textContent = 'Copied';
                    }
                    announce('Copied to the clipboard.');
                    window.setTimeout(function () {
                        button.classList.remove('is-copied');
                        if (label) {
                            label.textContent = 'Copy';
                        }
                    }, 1800);
                }, function () {
                    // Leave the text selected so the person can copy it by hand.
                    var range = document.createRange();
                    range.selectNodeContents(target);
                    var selection = window.getSelection();
                    selection.removeAllRanges();
                    selection.addRange(range);
                    announce('Select the text and copy it with your keyboard.');
                });
            });
        });
    }

    // ------------------------------------------------------------------ the live timeline

    function states(live) {
        var out = {};
        Array.prototype.forEach.call(live.querySelectorAll('[data-pv-node]'), function (node) {
            out[node.getAttribute('data-pv-node')] = {
                state: node.getAttribute('data-pv-state'),
                open: !!(node.querySelector('details') && node.querySelector('details').open)
            };
        });
        return out;
    }

    /**
     * What happened to one node between two renderings: 'new' (it was not there), 'settled' (it was on its way and
     * is now on chain or checked), or 'kept'. Pure, so it is tested on its own (tests/js/provenance.test.mjs).
     */
    function classify(was, now) {
        if (!was) {
            return 'new';
        }
        return was === 'pending' && SETTLED.indexOf(now) !== -1 ? 'settled' : 'kept';
    }

    function swap(section, html) {
        var live = section.querySelector('[data-pv-live]');
        if (!live) {
            return null;
        }
        var doc = new DOMParser().parseFromString(html, 'text/html');
        var next = doc.querySelector('[data-pv-live]');
        if (!next) {
            return null;
        }
        var before = states(live);
        var settled = 0;
        Array.prototype.forEach.call(next.querySelectorAll('[data-pv-node]'), function (node) {
            var id = node.getAttribute('data-pv-node');
            var was = before[id];
            var change = classify(was ? was.state : null, node.getAttribute('data-pv-state'));
            // A node already on the page must not rise again: only what changed moves.
            node.classList.add('is-kept');
            if (change === 'new') {
                node.classList.add('is-new');
            } else if (change === 'settled') {
                node.classList.add('is-settled');
                settled++;
            }
            if (was && was.open && node.querySelector('details')) {
                node.querySelector('details').open = true;
            }
        });
        live.replaceWith(next);
        bindCopy(next);
        var region = section.querySelector('[data-pv-announce]');
        if (region) {
            region.textContent = settled > 0
                ? (settled === 1 ? 'A step was confirmed on chain.' : settled + ' steps were confirmed on chain.')
                : 'The chain of custody was updated.';
        }
        return next;
    }

    function watch(section) {
        var url = section.getAttribute('data-pv-status');
        var started = Date.now();
        var failures = 0;
        var timer = null;

        function live() {
            return section.querySelector('[data-pv-live]');
        }

        function schedule() {
            var elapsed = Date.now() - started;
            if (elapsed > GIVE_UP_MS) {
                return;
            }
            timer = window.setTimeout(tick, elapsed < FAST_FOR_MS ? FAST_MS : SLOW_MS);
        }

        function tick() {
            timer = null;
            var current = live();
            if (!current || current.getAttribute('data-pv-pending') !== '1') {
                return;
            }
            if (document.hidden) {
                schedule();
                return;
            }
            fetch(url, {credentials: 'same-origin', headers: {Accept: 'application/json'}})
                .then(function (response) {
                    if (!response.ok) {
                        throw new Error('HTTP ' + response.status);
                    }
                    return response.json();
                })
                .then(function (body) {
                    failures = 0;
                    var now = live();
                    if (now && body && typeof body.html === 'string' && body.signature !== now.getAttribute('data-pv-signature')) {
                        swap(section, body.html);
                    }
                    if (body && body.pending) {
                        schedule();
                    }
                })
                .catch(function () {
                    failures++;
                    if (failures < 3) {
                        schedule();
                    }
                });
        }

        if (url && live() && live().getAttribute('data-pv-pending') === '1' && window.fetch && window.DOMParser) {
            schedule();
            document.addEventListener('visibilitychange', function () {
                if (!document.hidden && timer === null) {
                    schedule();
                }
            });
        }
    }

    function init() {
        bindCopy(document);
        Array.prototype.forEach.call(document.querySelectorAll('[data-pv]'), watch);
    }

    window.POTVMSProvenance = {bindCopy: bindCopy, swap: swap, classify: classify};

    if (typeof document === 'undefined') {
        return;
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
}());
