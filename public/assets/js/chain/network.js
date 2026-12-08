// POTVMS attestation network (prompt feature 6): progressive enhancement of app/Views/chain/network/index.php.
//
// The graph is complete without this file: the server lays it out and draws it, every node links to its record (for
// the administrator), and both tables list everything. This adds:
//   - neighbour highlighting: hovering or focusing a node keeps it, its neighbours and the edges between them, and
//     lets the rest recede (charts.js gives the same node its readout and the arrow-key roving);
//   - the growth replay: a scrubber over the attestations per day or month shows the network as it stood on any day, each
//     edge as thick as the attestations it had by then; "Replay the growth" plays it from the first day. The replay
//     never plays by itself, and under prefers-reduced-motion there is no playback at all, only the scrubber.
//
// Markup contract: figure[data-net] > line.net-edge[data-e][data-from][data-to][data-dates], g.net-node[data-n],
// text.net-label[data-n], .net-hit[data-n], [data-net-replay] (hidden until this runs) with [data-net-play],
// [data-net-play-label], [data-net-scrub] (0–1000), [data-net-asof] and rect.net-scrub-bar[data-day].
// Each may appear once per frame (wide and tall): elements are grouped by their data-n / data-e.
// Text is set with textContent only; attributes are treated as untrusted.
(function () {
    'use strict';

    var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    var DAY = 86400000;
    var PLAY_MS = 12000;
    var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    function all(root, selector) {
        return Array.prototype.slice.call(root.querySelectorAll(selector));
    }

    function parseDay(text) {
        var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(text || '');
        return m ? Date.UTC(+m[1], +m[2] - 1, +m[3]) : null;
    }

    function formatDay(ms) {
        var d = new Date(ms);
        return d.getUTCDate() + ' ' + MONTHS[d.getUTCMonth()] + ' ' + d.getUTCFullYear();
    }

    // The same stroke as AttestationNetworkService::strokeWidth.
    function strokeWidth(count) {
        return Math.round(Math.min(5.5, 1.25 + 1.1 * Math.log2(Math.max(1, count))) * 100) / 100;
    }

    // How many sorted day values are on or before a day.
    function countUpTo(days, day) {
        var lo = 0;
        var hi = days.length;
        while (lo < hi) {
            var mid = (lo + hi) >> 1;
            if (days[mid] <= day) {
                lo = mid + 1;
            } else {
                hi = mid;
            }
        }
        return lo;
    }

    function init(figure) {
        // The page draws the network in two frames (wide, and transposed for a phone); every node, label, target and
        // edge is therefore a list of elements that share one data-n / data-e.
        function group(selector, attribute) {
            var map = {};
            all(figure, selector).forEach(function (el) {
                var id = el.getAttribute(attribute);
                (map[id] = map[id] || []).push(el);
            });
            return map;
        }
        var nodes = group('.net-node[data-n]', 'data-n');
        var labels = group('.net-label[data-n]', 'data-n');
        var hits = group('.net-hit[data-n]', 'data-n');
        var edgeEls = group('.net-edge[data-e][data-from][data-to]', 'data-e');

        var edges = Object.keys(edgeEls).map(function (id) {
            var el = edgeEls[id][0];
            var days = (el.getAttribute('data-dates') || '').split(' ').map(parseDay).filter(function (d) { return d !== null; });
            days.sort(function (a, b) { return a - b; });
            return { els: edgeEls[id], from: el.getAttribute('data-from'), to: el.getAttribute('data-to'), days: days, shown: -1 };
        });
        var neighbours = {};
        var incident = {};
        var firstDay = {};
        edges.forEach(function (edge) {
            [[edge.from, edge.to], [edge.to, edge.from]].forEach(function (pair) {
                (neighbours[pair[0]] = neighbours[pair[0]] || []).push(pair[1]);
                (incident[pair[0]] = incident[pair[0]] || []).push(edge);
                if (edge.days.length && (firstDay[pair[0]] === undefined || edge.days[0] < firstDay[pair[0]])) {
                    firstDay[pair[0]] = edge.days[0];
                }
            });
        });
        function each(map, id, fn) {
            (map[id] || []).forEach(fn);
        }

        // ---- neighbour highlighting ---------------------------------------------------------------------------
        var lit = [];
        function unlight() {
            lit.forEach(function (el) { el.classList.remove('is-lit'); });
            lit = [];
            figure.classList.remove('is-focusing');
        }
        function light(id) {
            unlight();
            var add = function (el) {
                el.classList.add('is-lit');
                lit.push(el);
            };
            [id].concat(neighbours[id] || []).forEach(function (n) {
                each(nodes, n, add);
                each(labels, n, add);
            });
            (incident[id] || []).forEach(function (edge) {
                edge.els.forEach(add);
            });
            figure.classList.add('is-focusing');
        }
        Object.keys(hits).forEach(function (id) {
            hits[id].forEach(function (hit) {
                hit.addEventListener('pointerenter', function () { light(id); });
                hit.addEventListener('pointerleave', function () {
                    if (document.activeElement !== hit) {
                        unlight();
                    }
                });
                hit.addEventListener('focus', function () { light(id); });
                hit.addEventListener('blur', unlight);
            });
        });

        // ---- the growth replay ----------------------------------------------------------------------------------
        var replay = figure.querySelector('[data-net-replay]');
        var scrub = replay && replay.querySelector('[data-net-scrub]');
        if (!replay || !scrub || !edges.length) {
            return;
        }
        var start = Infinity;
        var end = -Infinity;
        var total = 0;
        edges.forEach(function (edge) {
            total += edge.days.length;
            if (edge.days.length) {
                start = Math.min(start, edge.days[0]);
                end = Math.max(end, edge.days[edge.days.length - 1]);
            }
        });
        if (!isFinite(start) || end <= start) {
            return;
        }
        var readout = replay.querySelector('[data-net-asof]');
        var play = replay.querySelector('[data-net-play]');
        var playLabel = replay.querySelector('[data-net-play-label]');
        var bars = all(replay, '.net-scrub-bar[data-day]').map(function (el) {
            return { el: el, day: parseDay(el.getAttribute('data-day')) };
        });

        function dayAt(value) {
            return start + Math.round((end - start) / DAY * value / 1000) * DAY;
        }

        function show(day) {
            var count = 0;
            edges.forEach(function (edge) {
                var n = countUpTo(edge.days, day);
                count += n;
                if (n !== edge.shown) {
                    edge.shown = n;
                    edge.els.forEach(function (el) {
                        el.classList.toggle('is-future', n === 0);
                        if (n > 0) {
                            el.setAttribute('stroke-width', String(strokeWidth(n)));
                        }
                    });
                }
            });
            Object.keys(nodes).forEach(function (id) {
                var future = firstDay[id] === undefined || firstDay[id] > day;
                var toggle = function (el) {
                    el.classList.toggle('is-future', future);
                };
                each(nodes, id, toggle);
                each(labels, id, toggle);
                each(hits, id, toggle);
            });
            bars.forEach(function (bar) {
                bar.el.classList.toggle('is-past', bar.day !== null && bar.day <= day);
            });
            if (readout) {
                readout.textContent = day >= end
                    ? 'All ' + total.toLocaleString('en-GB') + ' attestations, to ' + formatDay(end)
                    : 'As of ' + formatDay(day) + ': ' + count.toLocaleString('en-GB') + ' of ' + total.toLocaleString('en-GB') + ' attestations';
            }
            scrub.setAttribute('aria-valuetext', formatDay(day));
        }

        var frame = null;
        var playStart = 0;
        var playFrom = 0;
        function setPlaying(on) {
            if (play) {
                play.setAttribute('aria-pressed', on ? 'true' : 'false');
            }
            if (playLabel) {
                playLabel.textContent = on ? 'Pause' : 'Replay the growth';
            }
        }
        function stop() {
            if (frame !== null) {
                window.cancelAnimationFrame(frame);
                frame = null;
            }
            setPlaying(false);
        }
        function tick(now) {
            var value = Math.min(1000, playFrom + (now - playStart) / PLAY_MS * 1000);
            scrub.value = String(Math.round(value));
            show(dayAt(value));
            if (value >= 1000) {
                stop();
                return;
            }
            frame = window.requestAnimationFrame(tick);
        }

        scrub.addEventListener('input', function () {
            stop();
            show(dayAt(+scrub.value));
        });
        if (play) {
            if (reduceMotion) {
                play.hidden = true;
            } else {
                play.addEventListener('click', function () {
                    if (frame !== null) {
                        stop();
                        return;
                    }
                    playFrom = +scrub.value >= 1000 ? 0 : +scrub.value;
                    playStart = window.performance.now();
                    setPlaying(true);
                    frame = window.requestAnimationFrame(tick);
                });
            }
        }
        // Printing shows the whole network, whatever the scrubber says.
        window.addEventListener('beforeprint', function () {
            stop();
            scrub.value = '1000';
            show(end);
        });
        replay.hidden = false;
        show(end);
    }

    function boot() {
        all(document, 'figure[data-net]').forEach(init);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
