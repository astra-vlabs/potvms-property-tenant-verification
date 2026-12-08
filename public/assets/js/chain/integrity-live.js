/*
 * The live tamper-detection panel (docs/CHAIN-INTEGRITY.md §7; TC30), on /admin/chain/integrity/{type}/{id}.
 * Progressive enhancement: without this script the page is the same panel, and the demo controls are plain forms.
 *
 * Markup (chain/integrity/show.php, _panel.php):
 *   [data-iv-live] data-iv-check-url, -fingerprint, -block, -anchored
 *     [data-iv-live-bar][hidden] > [data-iv-live-text], button[data-iv-live-toggle]
 *     [data-iv-slot] > section[data-iv-panel] data-iv-state, data-iv-fingerprint    (swapped in place)
 *       form[data-iv-demo="tamper"|"restore"]                                       (demo mode only)
 *     ol[data-iv-log][hidden]                                                      (what the live check saw)
 *
 * Every few seconds it asks the check endpoint for the register-side fingerprint (a state, hashes and field
 * names; never a value). When the fingerprint changes (the demo control, or an edit made in a SQL console), it
 * fetches the panel again (?panel=1, audited server-side) and swaps it in, so the panel turns red, or green, in
 * place. The demo forms are sent with fetch (their CSRF field included) and the check runs at once. Polling stops
 * while the tab is hidden, after 20 minutes (with a Resume button) and after three failed checks in a row.
 * All text is inserted with textContent.
 */
(function () {
    'use strict';

    var INTERVAL_MS = 3000;
    var MAX_MS = 20 * 60 * 1000;
    var LOG_LIMIT = 8;

    function bind(root) {
        var checkUrl = root.getAttribute('data-iv-check-url');
        var slot = root.querySelector('[data-iv-slot]');
        if (!checkUrl || !slot || typeof window.fetch !== 'function') {
            return;
        }
        var fingerprint = root.getAttribute('data-iv-fingerprint') || '';
        var block = root.getAttribute('data-iv-block') || '';
        var bar = root.querySelector('[data-iv-live-bar]');
        var text = root.querySelector('[data-iv-live-text]');
        var toggle = root.querySelector('[data-iv-live-toggle]');
        var log = root.querySelector('[data-iv-log]');
        var timer = null;
        var busy = false;
        var paused = false;
        var failures = 0;
        var startedAt = Date.now();
        var lastCheck = null;
        var refocus = false;

        function clock(date) {
            var pad = function (n) { return (n < 10 ? '0' : '') + n; };
            return pad(date.getHours()) + ':' + pad(date.getMinutes()) + ':' + pad(date.getSeconds());
        }

        function short(hash) {
            return typeof hash === 'string' && hash.length > 20 ? hash.slice(0, 10) + '…' + hash.slice(-6) : (hash || 'none');
        }

        function blockWords() {
            return block ? 'block ' + Number(block).toLocaleString('en-GB') : 'its anchor';
        }

        function note(kind, message) {
            if (!log) {
                return;
            }
            var item = document.createElement('li');
            item.className = 'is-' + kind;
            var time = document.createElement('time');
            var at = new Date();
            time.setAttribute('datetime', at.toISOString());
            time.textContent = clock(at);
            var body = document.createElement('span');
            body.textContent = message;
            item.appendChild(time);
            item.appendChild(body);
            log.appendChild(item);
            while (log.children.length > LOG_LIMIT) {
                log.removeChild(log.firstElementChild);
            }
            log.hidden = false;
        }

        function status(message) {
            if (!text) {
                return;
            }
            if (message) {
                text.textContent = message;
                return;
            }
            text.textContent = paused
                ? 'Live check paused'
                : 'Live: re-checked against the register every ' + (INTERVAL_MS / 1000) + ' seconds'
                    + (lastCheck ? ' · last check ' + clock(lastCheck) : '');
        }

        function getJson(url) {
            return window.fetch(url, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                cache: 'no-store'
            }).then(function (response) {
                var type = response.headers.get('Content-Type') || '';
                if (!response.ok || type.indexOf('application/json') === -1) {
                    throw new Error('check_failed');
                }
                return response.json();
            });
        }

        function currentState() {
            var panel = slot.querySelector('[data-iv-panel]');
            return panel ? panel.getAttribute('data-iv-state') : null;
        }

        function swap(html) {
            slot.innerHTML = html;
            var panel = slot.querySelector('[data-iv-panel]');
            if (panel) {
                panel.classList.add('is-arriving');
                window.setTimeout(function () { panel.classList.remove('is-arriving'); }, 3200);
            }
            // After a demo step the button that was pressed is gone: keyboard focus moves to the new panel's control.
            if (refocus) {
                refocus = false;
                var next = slot.querySelector('form[data-iv-demo] button');
                if (next && typeof next.focus === 'function') {
                    next.focus({ preventScroll: true });
                }
            }
        }

        function describe(before, after, seen) {
            var fields = seen && seen.fields && seen.fields.length ? seen.fields.join(', ') : '';
            if (after === 'mismatch' && before !== 'mismatch') {
                note('bad', 'Tamper detected: the register now hashes to ' + short(seen && seen.recomputed)
                    + ', not to ' + short(seen && seen.content_hash) + ' anchored in ' + blockWords() + '.'
                    + (fields ? ' Changed: ' + fields + '.' : ''));
            } else if (after === 'match' && before !== 'match') {
                note('good', 'Matches the chain again: the register hashes to ' + short(seen && seen.content_hash)
                    + ', exactly what ' + blockWords() + ' holds.');
            } else {
                note('info', 'The register changed; the panel was compared with the chain again.');
            }
        }

        function refresh(seen) {
            var before = currentState();
            return getJson(checkUrl + (checkUrl.indexOf('?') === -1 ? '?' : '&') + 'panel=1').then(function (answer) {
                fingerprint = answer.fingerprint;
                swap(answer.html);
                describe(before, answer.state, seen);
            });
        }

        function schedule() {
            window.clearTimeout(timer);
            if (!paused && !document.hidden) {
                timer = window.setTimeout(tick, INTERVAL_MS);
            }
        }

        function pause(message) {
            paused = true;
            window.clearTimeout(timer);
            if (bar) {
                bar.classList.add('is-paused');
            }
            if (toggle) {
                toggle.textContent = 'Resume';
                toggle.setAttribute('aria-pressed', 'true');
            }
            status(message || null);
        }

        function resume() {
            paused = false;
            failures = 0;
            startedAt = Date.now();
            if (bar) {
                bar.classList.remove('is-paused');
            }
            if (toggle) {
                toggle.textContent = 'Pause';
                toggle.setAttribute('aria-pressed', 'false');
            }
            status(null);
            tick();
        }

        function tick() {
            window.clearTimeout(timer);
            if (paused) {
                return Promise.resolve();
            }
            if (Date.now() - startedAt > MAX_MS) {
                pause('Live check paused after 20 minutes');
                return Promise.resolve();
            }
            if (busy) {
                schedule();
                return Promise.resolve();
            }
            busy = true;
            return getJson(checkUrl).then(function (seen) {
                failures = 0;
                lastCheck = new Date();
                status(null);
                if (seen.fingerprint !== fingerprint) {
                    return refresh(seen);
                }
                return null;
            }).catch(function () {
                failures += 1;
                if (failures >= 3) {
                    pause('Live check stopped: the server did not answer');
                }
            }).then(function () {
                busy = false;
                schedule();
            });
        }

        function sendDemo(form) {
            var action = form.getAttribute('data-iv-demo');
            var button = form.querySelector('button');
            if (button) {
                button.disabled = true;
                button.setAttribute('aria-busy', 'true');
            }
            note('info', action === 'tamper'
                ? 'Editing tenancies.start_date directly in MySQL, bypassing POTVMS…'
                : 'Writing the anchored start date back into MySQL…');
            window.fetch(form.action, {
                method: 'POST',
                body: new FormData(form),
                headers: { Accept: 'application/json' },
                credentials: 'same-origin'
            }).then(function (response) {
                return response.json().then(function (body) {
                    return { ok: response.ok, body: body };
                });
            }).then(function (result) {
                if (!result.ok || !result.body || result.body.ok !== true) {
                    note('bad', (result.body && result.body.message) || 'The server refused the demo step.');
                    if (button) {
                        button.disabled = false;
                        button.removeAttribute('aria-busy');
                    }
                    return;
                }
                note('info', action === 'tamper'
                    ? 'Done: start_date moved back ' + (result.body.days || 90) + ' days by a raw SQL UPDATE. Nothing was sent to the chain.'
                    : 'Done: start_date is back to the value in the anchored snapshot.');
                busy = false;
                refocus = true;
                if (paused) {
                    resume();
                } else {
                    tick();
                }
            }).catch(function () {
                // Anything unexpected: send it as the plain form it is (the page comes back with the result).
                form.submit();
            });
        }

        root.addEventListener('submit', function (event) {
            var form = event.target && event.target.closest ? event.target.closest('form[data-iv-demo]') : null;
            if (!form || event.defaultPrevented) {
                return;
            }
            event.preventDefault();
            sendDemo(form);
        });

        if (toggle) {
            toggle.addEventListener('click', function () {
                if (paused) {
                    resume();
                } else {
                    pause(null);
                }
            });
        }

        document.addEventListener('visibilitychange', function () {
            if (!document.hidden && !paused) {
                tick();
            } else {
                window.clearTimeout(timer);
            }
        });

        if (bar) {
            bar.hidden = false;
        }
        status(null);
        schedule();
    }

    function start() {
        Array.prototype.forEach.call(document.querySelectorAll('[data-iv-live]'), bind);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
}());
