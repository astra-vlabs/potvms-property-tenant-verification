// POTVMS ZRP grant monitor (prompt feature 9): progressive enhancement of app/Views/zrp/monitor/*.php, and of the
// grants page's chain strips (app/Views/zrp/partials/chain_strip.php, docs/CHAIN-ZRP.md "markup contract").
//
// Without this file the monitor shows every ring as it stood at render, and "Read the chain again" re-reads it. This:
//   - ticks each countdown ring down from the server's clock at render (data-zrp-now, the chain's clock when that
//     runs ahead) plus the time since the page loaded, so a skewed device clock never matters;
//   - when a ring reaches zero, greys the grant out and asks POTVMS to ask the contract again
//     (GET /zrp/monitor/live?ids=…, JSON): the contract stops answering true by itself at the expiry, and the card
//     then says so with the time it was checked. Nothing enforces the expiry but the contract;
//   - draws a small ring into each empty [data-zrp-ring] slot of an active grant on the grants page.
// No motion beyond the arc shortening (and none of its easing under prefers-reduced-motion, in chain.css). Text is
// set with textContent only; attributes and the JSON answer are treated as untrusted.
(function () {
    'use strict';

    var SVG = 'http://www.w3.org/2000/svg';
    var SOON = 72 * 3600;
    var loaded = window.performance ? window.performance.now() : Date.now();

    function elapsed() {
        return ((window.performance ? window.performance.now() : Date.now()) - loaded) / 1000;
    }

    function int(value) {
        var n = parseInt(value || '', 10);
        return isNaN(n) ? null : n;
    }

    // The same words as GrantCountdown::short and ::words.
    function short(seconds) {
        var d = Math.floor(seconds / 86400);
        var h = Math.floor((seconds % 86400) / 3600);
        var m = Math.floor((seconds % 3600) / 60);
        if (d > 0) {
            return d + 'd ' + h + 'h';
        }
        if (h > 0) {
            return h + 'h ' + m + 'm';
        }
        return m + 'm ' + (seconds % 60) + 's';
    }

    function words(seconds) {
        var d = Math.floor(seconds / 86400);
        var h = Math.floor((seconds % 86400) / 3600);
        var m = Math.floor((seconds % 3600) / 60);
        function part(n, unit) {
            return n + ' ' + unit + (n === 1 ? '' : 's');
        }
        if (d > 0) {
            return part(d, 'day') + (h > 0 ? ' ' + part(h, 'hour') : '');
        }
        if (h > 0) {
            return part(h, 'hour') + (m > 0 ? ' ' + part(m, 'minute') : '');
        }
        return m > 0 ? part(m, 'minute') : part(seconds, 'second');
    }

    function clock(date) {
        function two(n) {
            return (n < 10 ? '0' : '') + n;
        }
        return two(date.getHours()) + ':' + two(date.getMinutes()) + ':' + two(date.getSeconds());
    }

    function closest(node, selector) {
        while (node && node.nodeType === 1) {
            if (node.matches(selector)) {
                return node;
            }
            node = node.parentNode;
        }
        return null;
    }

    // ---- one ring (the monitor's, or a mini ring on the grants page) ------------------------------------------
    function Ring(wrap, parts, onZero) {
        this.wrap = wrap;
        this.parts = parts;
        this.start = int(wrap.getAttribute('data-zrp-start'));
        this.end = int(wrap.getAttribute('data-zrp-end'));
        this.now = int(wrap.getAttribute('data-zrp-now'));
        this.live = wrap.getAttribute('data-zrp-live') === '1';
        this.onZero = onZero;
        this.shown = { text: null, dash: null, tone: null };
        if (this.start === null || (this.end !== null && this.start >= this.end)) {
            this.start = this.now;
        }
    }

    Ring.prototype.tick = function () {
        if (!this.live || this.end === null || this.now === null) {
            return;
        }
        var current = this.now + Math.floor(elapsed());
        var remaining = Math.max(0, this.end - current);
        var total = Math.max(1, this.end - this.start);
        var dash = Math.round(Math.min(1, remaining / total) * 10000) / 100;
        var tone = remaining <= 0 ? 'lapsed' : (remaining <= SOON ? 'warning' : 'ink');
        var text = remaining <= 0 ? 'Ended' : short(remaining);
        if (Math.abs(dash - (this.shown.dash === null ? -1 : this.shown.dash)) >= 0.05 || remaining <= 0) {
            this.parts.arc.setAttribute('stroke-dasharray', dash + ' 100');
            this.parts.arc.classList.toggle('is-empty', dash <= 0);
            this.shown.dash = dash;
        }
        if (text !== this.shown.text) {
            if (this.parts.figure) {
                this.parts.figure.textContent = text;
                this.parts.figure.classList.toggle('is-long', text.length >= 7);
                this.parts.figure.setAttribute('y', remaining <= 0 ? '66' : '61');
            }
            if (this.parts.unit) {
                this.parts.unit.textContent = remaining <= 0 ? '' : 'left';
            }
            if (this.parts.svg) {
                this.parts.svg.setAttribute('aria-label', remaining <= 0 ? 'Expired by the clock' : words(remaining) + ' left');
            }
            this.shown.text = text;
        }
        if (tone !== this.shown.tone) {
            this.wrap.classList.remove('tone-ink', 'tone-warning', 'tone-lapsed');
            this.wrap.classList.add('tone-' + tone);
            this.shown.tone = tone;
        }
        if (remaining <= 0) {
            this.live = false;
            if (this.onZero) {
                this.onZero(this);
            }
        }
    };

    // ---- the monitor: a card greys out at zero, then the contract is asked -----------------------------------
    function askContract(card, liveUrl, attempt) {
        var text = card.querySelector('[data-zrp-live-text]');
        var badge = card.querySelector('[data-zrp-badge]');
        var id = card.getAttribute('data-zrp-id') || '';
        if (!liveUrl || !/^[0-9a-f-]{36}$/.test(id) || !window.fetch) {
            if (text) {
                text.textContent = 'Its expiry has passed by the clock. Read the chain again to confirm with the contract.';
            }
            return;
        }
        if (text) {
            text.textContent = 'Its expiry has passed by the clock: asking the contract…';
        }
        window.fetch(liveUrl + '?ids=' + encodeURIComponent(id), {
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
        }).then(function (response) {
            if (!response.ok) {
                throw new Error('HTTP ' + response.status);
            }
            return response.json();
        }).then(function (body) {
            var answer = null;
            (body && Array.isArray(body.grants) ? body.grants : []).forEach(function (grant) {
                if (grant && grant.id === id) {
                    answer = grant;
                }
            });
            var at = clock(new Date());
            if (answer && answer.active === false) {
                var status = typeof answer.status === 'string' && /^[A-Z]{1,12}$/.test(answer.status) ? answer.status : '';
                if (text) {
                    text.textContent = 'The contract no longer confirms it' + (status ? ' (' + status.toLowerCase() + ')' : '')
                        + ', checked at ' + at + '. No transaction and no job were needed.';
                }
                if (badge) {
                    badge.textContent = status === 'REVOKED' ? 'Revoked on chain' : 'Expired on chain';
                    badge.className = 'badge badge-' + (status === 'REVOKED' ? 'danger' : 'muted');
                }
                return;
            }
            if (answer && answer.active === true && attempt < 4) {
                // The chain's clock has not reached the expiry yet (a block lands on the next transaction): ask again.
                if (text) {
                    text.textContent = 'The contract still confirmed it at ' + at + '; asking again shortly.';
                }
                window.setTimeout(function () { askContract(card, liveUrl, attempt + 1); }, 15000);
                return;
            }
            if (text) {
                text.textContent = 'The chain did not answer at ' + at + '. The officer\'s case data stays withheld until it does.';
            }
        }).catch(function () {
            if (text) {
                text.textContent = 'Its expiry has passed by the clock; the contract could not be asked. Read the chain again to confirm.';
            }
        });
    }

    function lapse(card) {
        card.classList.remove('is-live', 'is-soon');
        card.classList.add('is-lapsed');
        var badge = card.querySelector('[data-zrp-badge]');
        if (badge) {
            badge.textContent = 'Checking the contract';
            badge.className = 'badge badge-muted';
        }
    }

    // ---- a mini ring for a grants-page strip --------------------------------------------------------------------
    function miniRing(strip) {
        var slot = strip.querySelector('[data-zrp-ring]');
        var state = strip.getAttribute('data-zrp-state');
        if (!slot || slot.firstChild || (state !== 'active' && state !== 'suspended')) {
            return null;
        }
        var svg = document.createElementNS(SVG, 'svg');
        svg.setAttribute('class', 'zrp-ring zrp-ring-mini');
        svg.setAttribute('viewBox', '0 0 120 120');
        svg.setAttribute('role', 'img');
        svg.setAttribute('focusable', 'false');
        var track = document.createElementNS(SVG, 'circle');
        var arc = document.createElementNS(SVG, 'circle');
        [track, arc].forEach(function (circle) {
            circle.setAttribute('cx', '60');
            circle.setAttribute('cy', '60');
            circle.setAttribute('r', '50');
        });
        track.setAttribute('class', 'zrp-ring-track');
        arc.setAttribute('class', 'zrp-ring-arc');
        arc.setAttribute('pathLength', '100');
        arc.setAttribute('transform', 'rotate(-90 60 60)');
        arc.setAttribute('stroke-dasharray', '0 100');
        svg.appendChild(track);
        svg.appendChild(arc);
        slot.appendChild(svg);
        slot.setAttribute('data-zrp-start', strip.getAttribute('data-zrp-start') || '');
        slot.setAttribute('data-zrp-end', strip.getAttribute('data-zrp-expires') || '');
        slot.setAttribute('data-zrp-now', strip.getAttribute('data-zrp-now') || '');
        slot.setAttribute('data-zrp-live', state === 'active' ? '1' : '0');
        return new Ring(slot, { arc: arc, figure: null, unit: null, svg: svg }, null);
    }

    function boot() {
        var rings = [];
        var monitor = document.querySelector('[data-zrp-monitor]');
        var liveUrl = monitor ? monitor.getAttribute('data-zrp-live-url') : null;
        Array.prototype.forEach.call(document.querySelectorAll('[data-zrp-countdown]'), function (wrap) {
            var card = closest(wrap, '[data-zrp-card]');
            rings.push(new Ring(wrap, {
                arc: wrap.querySelector('[data-zrp-arc]'),
                figure: wrap.querySelector('[data-zrp-figure]'),
                unit: wrap.querySelector('[data-zrp-unit]'),
                svg: wrap.querySelector('[data-zrp-ring-svg]'),
            }, card ? function () {
                lapse(card);
                askContract(card, liveUrl, 0);
            } : null));
        });
        Array.prototype.forEach.call(document.querySelectorAll('[data-zrp-grant]'), function (strip) {
            var ring = miniRing(strip);
            if (ring) {
                rings.push(ring);
            }
        });
        rings = rings.filter(function (ring) { return ring.parts.arc; });
        if (!rings.length) {
            return;
        }
        var run = function () {
            rings.forEach(function (ring) { ring.tick(); });
        };
        run();
        window.setInterval(run, 1000);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
