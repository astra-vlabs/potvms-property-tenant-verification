/*
 * POTVMS block explorer, live (/admin/chain/explorer; prompt "Embedded Block Explorer"). A progressive enhancement:
 * the page is complete without it (server-rendered blocks, a Refresh link). With it, the page asks the server for
 * the blocks mined since the newest one shown every few seconds (GET <data-explorer-url>&after=N, JSON) and puts
 * each on top, using the server's own rendering of that block (its "html", escaped by PHP: one markup for both
 * paths). No SSE, no library, CSP-clean (script-src 'self').
 *
 * Markup contract (chain/explorer/index.php):
 *   ol[data-explorer][data-explorer-url][data-explorer-after][data-explorer-poll]   the block list
 *   [data-explorer-status] > [data-explorer-head], [data-explorer-updated]         the live status line
 *   [data-explorer-toggle] (hidden until this runs)                                 Pause / Resume (aria-pressed)
 *   [data-explorer-announce] (aria-live="polite")                                   new blocks, in words
 *
 * It pauses while the tab is hidden and on request, backs off when the server does not answer, keeps at most
 * MAX_BLOCKS rows, and never moves anything under prefers-reduced-motion (the new-row highlight is CSS, and
 * chain.css turns it off there).
 *
 * API (window.POTVMSExplorer): bind(list), bindAll(root), and the pure helpers the tests use: pollUrl(url, after),
 * newBlocks(blocks, after, present), announcement(blocks), relative(seconds).
 */
(function (root, factory) {
    'use strict';

    var api = factory(root);
    if (typeof module === 'object' && module && module.exports) {
        module.exports = api;
    }
    if (root) {
        root.POTVMSExplorer = api;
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

    var MAX_BLOCKS = 36;
    var MIN_POLL = 1500;
    var MAX_BACKOFF = 60000;

    /** The poll URL: the page's endpoint with after=N (replacing any after already there). */
    function pollUrl(url, after) {
        var base = String(url).replace(/([?&])after=[^&]*(&|$)/, function (match, lead, tail) {
            return tail === '&' ? lead : '';
        });
        return base + (base.indexOf('?') >= 0 ? '&' : '?') + 'after=' + encodeURIComponent(String(Math.max(0, Math.floor(after))));
    }

    /**
     * The blocks to add, oldest first (so inserting each on top leaves the newest first): newer than after, not on
     * the page yet (present(number) says), with an html row.
     */
    function newBlocks(blocks, after, present) {
        if (!Array.isArray(blocks)) {
            return [];
        }
        var seen = {};
        return blocks.filter(function (block) {
            var n = block && typeof block.number === 'number' ? block.number : NaN;
            if (!isFinite(n) || n <= after || seen[n] || typeof block.html !== 'string' || (present && present(n))) {
                return false;
            }
            seen[n] = true;
            return true;
        }).sort(function (a, b) {
            return a.number - b.number;
        });
    }

    /** New blocks in words for the polite live region. */
    function announcement(blocks) {
        if (!blocks.length) {
            return '';
        }
        var latest = blocks[blocks.length - 1];
        var what = typeof latest.summary === 'string' && latest.summary !== '' ? ': ' + latest.summary : '';
        if (blocks.length === 1) {
            return 'Block ' + latest.number + ' mined' + what + '.';
        }
        return blocks.length + ' new blocks, the latest ' + latest.number + what + '.';
    }

    /** "just now", "12 s ago", "3 min ago". */
    function relative(seconds) {
        var s = Math.max(0, Math.floor(seconds));
        if (s < 5) {
            return 'just now';
        }
        if (s < 60) {
            return s + ' s ago';
        }
        if (s < 3600) {
            return Math.floor(s / 60) + ' min ago';
        }
        return Math.floor(s / 3600) + ' h ago';
    }

    function closest(el, selector) {
        while (el && el.nodeType === 1) {
            if (el.matches && el.matches(selector)) {
                return el;
            }
            el = el.parentNode;
        }
        return null;
    }

    function rowFrom(doc, html) {
        var template = doc.createElement('template');
        template.innerHTML = String(html).trim();
        var row = template.content.firstElementChild;
        return row && row.tagName === 'LI' && row.hasAttribute('data-block') ? row : null;
    }

    function getJson(url) {
        var fetcher = root && root.fetch ? root.fetch.bind(root) : null;
        if (!fetcher) {
            return Promise.reject(new Error('no fetch'));
        }
        return fetcher(url, {
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
            redirect: 'manual',
        }).then(function (response) {
            if (response.status !== 200) {
                throw new Error('status ' + response.status);
            }
            return response.json();
        });
    }

    function bind(list) {
        if (!list || list.getAttribute('data-explorer-bound') === '1') {
            return;
        }
        list.setAttribute('data-explorer-bound', '1');
        var doc = list.ownerDocument;
        var scope = closest(list, '.chain-explorer-feed') || doc;
        var url = list.getAttribute('data-explorer-url') || '';
        var after = parseInt(list.getAttribute('data-explorer-after') || '0', 10) || 0;
        var poll = Math.max(MIN_POLL, parseInt(list.getAttribute('data-explorer-poll') || '4000', 10) || 4000);
        var status = scope.querySelector('[data-explorer-status]');
        var head = scope.querySelector('[data-explorer-head]');
        var updated = scope.querySelector('[data-explorer-updated]');
        var announce = scope.querySelector('[data-explorer-announce]');
        var toggle = scope.querySelector('[data-explorer-toggle]');
        var pulse = status ? status.querySelector('.chain-ops-pulse') : null;
        var paused = false;
        var busy = false;
        var failures = 0;
        var timer = null;
        var lastOk = Date.now();
        var stopped = false;

        if (!url) {
            return;
        }

        function setLive(on) {
            if (pulse) {
                pulse.classList.toggle('is-live', on);
            }
            if (status) {
                status.classList.toggle('is-paused', !on);
            }
        }

        function hidden() {
            return doc.visibilityState === 'hidden';
        }

        function schedule(delay) {
            if (timer !== null) {
                root.clearTimeout(timer);
                timer = null;
            }
            if (!stopped && !paused && !hidden()) {
                timer = root.setTimeout(tick, delay);
            }
        }

        function present(number) {
            return list.querySelector('[data-block="' + number + '"]') !== null;
        }

        function apply(data) {
            if (data && data.enabled === false) {
                stopped = true;
                setLive(false);
                if (updated) {
                    updated.textContent = 'the blockchain layer was switched off';
                }
                return;
            }
            if (head && data && data.head !== null && data.head !== undefined) {
                head.textContent = Number(data.head).toLocaleString('en-GB');
            }
            var fresh = newBlocks(data ? data.blocks : [], after, present);
            fresh.forEach(function (block) {
                var row = rowFrom(doc, block.html);
                if (!row) {
                    return;
                }
                row.classList.add('is-new');
                list.insertBefore(row, list.firstChild);
                after = Math.max(after, block.number);
            });
            if (fresh.length && announce) {
                announce.textContent = announcement(fresh);
            }
            while (list.children.length > MAX_BLOCKS) {
                list.removeChild(list.lastElementChild);
            }
            list.setAttribute('data-explorer-after', String(after));
        }

        function tick() {
            timer = null;
            if (busy || paused || stopped) {
                return;
            }
            busy = true;
            getJson(pollUrl(url, after)).then(function (data) {
                busy = false;
                failures = 0;
                lastOk = Date.now();
                if (status) {
                    status.classList.remove('is-error');
                }
                apply(data);
                refreshAge();
                schedule(poll);
            }).catch(function () {
                busy = false;
                failures += 1;
                if (status) {
                    status.classList.add('is-error');
                }
                if (updated) {
                    updated.textContent = 'the server did not answer; trying again';
                }
                schedule(Math.min(MAX_BACKOFF, poll * Math.pow(2, failures)));
            });
        }

        function refreshAge() {
            if (updated && !stopped && !(status && status.classList.contains('is-error'))) {
                updated.textContent = paused ? 'paused' : 'updated ' + relative((Date.now() - lastOk) / 1000);
            }
        }

        if (toggle) {
            toggle.hidden = false;
            toggle.addEventListener('click', function () {
                paused = !paused;
                toggle.setAttribute('aria-pressed', paused ? 'true' : 'false');
                var label = toggle.querySelector('span');
                if (label) {
                    label.textContent = paused ? 'Resume' : 'Pause';
                }
                setLive(!paused);
                refreshAge();
                if (!paused) {
                    tick();
                } else {
                    schedule(0);
                }
            });
        }
        doc.addEventListener('visibilitychange', function () {
            if (!hidden() && !paused) {
                tick();
            }
        });
        // Opening a row settles its highlight: it is no longer new.
        list.addEventListener('toggle', function (event) {
            var row = closest(event.target, 'li[data-block]');
            if (row) {
                row.classList.remove('is-new');
            }
        }, true);

        setLive(true);
        root.setInterval(refreshAge, 1000);
        schedule(poll);
    }

    function bindAll(scope) {
        if (!scope || typeof scope.querySelectorAll !== 'function') {
            return;
        }
        Array.prototype.forEach.call(scope.querySelectorAll('ol[data-explorer]'), bind);
    }

    return {
        bind: bind,
        bindAll: bindAll,
        pollUrl: pollUrl,
        newBlocks: newBlocks,
        announcement: announcement,
        relative: relative,
        MAX_BLOCKS: MAX_BLOCKS,
    };
}));
