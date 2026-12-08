// POTVMS charts: tooltip, keyboard navigation and reveal motion for App\Core\Chart output.
// Progressive enhancement only — every chart is complete without this file (values live in the table view).
// No dependencies. Text is inserted with textContent only; data attributes are treated as untrusted.
(function () {
    'use strict';

    var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    var MARK_CLASS = /^(s[1-5]|s-other|st-(good|warning|serious|critical)|ramp-[1-5])$/;
    var OFFSET = 14;

    var LAYER = '.chart-hits, [data-hits]';

    var tip = null;
    var activeHit = null;

    function closest(node, selector) {
        while (node && node.nodeType === 1) {
            if (node.matches(selector)) {
                return node;
            }
            node = node.parentNode;
        }
        return null;
    }

    function ensureTip() {
        if (tip) {
            return tip;
        }
        tip = document.createElement('div');
        tip.className = 'chart-tip';
        tip.setAttribute('aria-hidden', 'true');
        document.body.appendChild(tip);
        return tip;
    }

    function readRows(hit) {
        try {
            var rows = JSON.parse(hit.getAttribute('data-rows') || '[]');
            return Array.isArray(rows) ? rows : [];
        } catch (e) {
            return [];
        }
    }

    function el(tag, className, text) {
        var node = document.createElement(tag);
        node.className = className;
        if (text !== undefined) {
            node.textContent = String(text);
        }
        return node;
    }

    function keyFor(markClass) {
        var key = el('span', 'chart-tip-key');
        if (typeof markClass === 'string' && MARK_CLASS.test(markClass)) {
            key.classList.add(markClass);
        }
        return key;
    }

    // The step colour of a calendar day: its hit carries no readout rows, so the key comes from its cell.
    function markClassOf(hit) {
        var figure = closest(hit, '.chart');
        var mark = figure ? figure.querySelector('.chart-mark[data-i="' + hit.getAttribute('data-i') + '"]') : null;
        if (!mark) {
            return '';
        }
        for (var i = 0; i < mark.classList.length; i++) {
            if (MARK_CLASS.test(mark.classList[i])) {
                return mark.classList[i];
            }
        }
        return '';
    }

    // Values lead, labels follow: the number is the strong element, the name is secondary.
    function fill(hit) {
        var box = ensureTip();
        var label = hit.getAttribute('data-label') || '';
        var rows = readRows(hit);
        box.textContent = '';

        if (rows.length <= 1) {
            var row = el('div', 'chart-tip-row');
            var single = rows.length === 1 ? rows[0].c : markClassOf(hit);
            if (single) {
                row.appendChild(keyFor(single));
            }
            row.appendChild(el('span', 'chart-tip-value', hit.getAttribute('data-value') || (rows[0] ? rows[0].v : '')));
            row.appendChild(el('span', 'chart-tip-name', label));
            box.appendChild(row);
            return;
        }

        box.appendChild(el('div', 'chart-tip-head', label));
        // A row with p is a plain fact (a date range, a note): no key and no total rule.
        rows.forEach(function (item) {
            var line = el('div', 'chart-tip-row' + (item.p ? ' is-plain' : (item.c ? '' : ' is-total')));
            if (item.c) {
                line.appendChild(keyFor(item.c));
            }
            line.appendChild(el('span', 'chart-tip-value', item.v));
            line.appendChild(el('span', 'chart-tip-name', item.n));
            box.appendChild(line);
        });
    }

    // mode 'above': centred over (x, y); mode 'side': beside a crosshair at x, level with y (never over the point).
    // The readout stays inside its chart's figure (so it never drifts over the sidebar or a neighbouring
    // card) whenever the figure is wide enough, and always inside the viewport.
    function place(x, y, mode, figure) {
        var box = ensureTip();
        var width = box.offsetWidth;
        var height = box.offsetHeight;
        var viewW = document.documentElement.clientWidth;
        var viewH = document.documentElement.clientHeight;
        var minX = 8;
        var maxX = viewW - 8;
        if (figure) {
            var bounds = figure.getBoundingClientRect();
            if (bounds.width >= width) {
                minX = Math.max(minX, bounds.left);
                maxX = Math.min(maxX, bounds.right);
            }
        }
        var left;
        var top;
        if (mode === 'side') {
            left = x + OFFSET;
            if (left + width > maxX) {
                left = x - OFFSET - width;
            }
            top = Math.max(8, y - height / 2);
        } else {
            left = x - width / 2;
            top = y - height - OFFSET;
            if (top < 8) {
                top = y + OFFSET;
            }
        }
        if (top + height > viewH - 8) {
            top = Math.max(8, viewH - height - 8);
        }
        left = Math.min(Math.max(minX, left), maxX - width);
        // CSSOM positioning (not a style attribute): allowed under style-src 'self'.
        box.style.transform = 'translate(' + Math.round(left) + 'px,' + Math.round(top) + 'px)';
    }

    // Where the tooltip points (pointer and keyboard alike), as a point {x, y} in the viewport:
    // - a line: the topmost point at that X (the readout sits beside the crosshair);
    // - a column or stacked column: the top of the column, so the readout never covers the column itself;
    // - a horizontal bar or stacked row: the bar's tip. Its drawn geometry cannot be measured (the bar is a
    //   path drawn back from the tip and clipped, so its box reaches thousands of pixels to the left), so the
    //   anchor is the value text at the tip (.chart-rowcap, drawn 8px right of the tip);
    // - otherwise the centre of the hit band.
    function anchorPoint(hit) {
        if (hit.classList.contains('chart-hit-cell') || hit.getAttribute('data-anchor') === 'top') {
            var box = (hit.querySelector('.chart-hit-area') || hit).getBoundingClientRect();
            return { x: box.left + box.width / 2, y: box.top };
        }
        var dots = hit.querySelectorAll('.chart-hover-dot');
        if (dots.length) {
            var best = null;
            Array.prototype.forEach.call(dots, function (dot) {
                var r = dot.getBoundingClientRect();
                if (!best || r.top < best.top) {
                    best = r;
                }
            });
            return { x: best.left + best.width / 2, y: best.top + best.height / 2 };
        }
        var figure = closest(hit, '.chart');
        var index = hit.getAttribute('data-i');
        var anchor = figure && index !== null ? figure.querySelector('.chart-anchor[data-i="' + index + '"]') : null;
        var band = (hit.querySelector('.chart-hit-area') || hit).getBoundingClientRect();
        if (anchor && (anchor.classList.contains('chart-hbar') || anchor.classList.contains('chart-hstack'))) {
            var cap = figure.querySelector('.chart-rowcap[data-i="' + index + '"] text');
            if (cap) {
                var c = cap.getBoundingClientRect();
                var offset = parseFloat(cap.getAttribute('x') || '0') || 0;
                return { x: Math.max(band.left, c.left - offset), y: Math.max(band.top, c.top - 2) };
            }
            return { x: band.left + band.width / 2, y: band.top };
        }
        if (anchor) {
            var top = null;
            Array.prototype.forEach.call(anchor.querySelectorAll('.chart-mark, .chart-cap'), function (mark) {
                var r = mark.getBoundingClientRect();
                if (r.width > 0 && (!top || r.top < top.top)) {
                    top = r;
                }
            });
            if (top) {
                return { x: band.left + band.width / 2, y: top.top };
            }
        }
        return { x: band.left + band.width / 2, y: band.top + band.height / 2 };
    }

    function setActive(hit) {
        var figure = closest(hit, '.chart');
        if (!figure) {
            return;
        }
        var index = hit.getAttribute('data-i');
        figure.classList.add('has-active');
        hit.classList.add('is-active');
        Array.prototype.forEach.call(figure.querySelectorAll('.chart-mark'), function (mark) {
            mark.classList.toggle('is-active', mark.getAttribute('data-i') === index);
        });
    }

    function clearActive() {
        if (!activeHit) {
            return;
        }
        var figure = closest(activeHit, '.chart');
        activeHit.classList.remove('is-active');
        if (figure) {
            figure.classList.remove('has-active');
            Array.prototype.forEach.call(figure.querySelectorAll('.chart-mark.is-active'), function (mark) {
                mark.classList.remove('is-active');
            });
        }
        activeHit = null;
    }

    function show(hit) {
        if (activeHit !== hit) {
            clearActive();
            activeHit = hit;
            setActive(hit);
            fill(hit);
        }
        ensureTip().classList.add('is-visible');
    }

    function hide() {
        clearActive();
        if (tip) {
            tip.classList.remove('is-visible');
        }
    }

    function hasCrosshair(hit) {
        return hit.querySelector('.chart-crosshair') !== null;
    }

    function showAtAnchor(hit) {
        show(hit);
        var point = anchorPoint(hit);
        place(point.x, point.y, hasCrosshair(hit) ? 'side' : 'above', closest(hit, '.chart'));
    }

    // Pointer and touch: the readout is pinned to the data (above a column, at a bar's tip, beside the
    // crosshair), never under the finger and never over the mark being read.
    document.addEventListener('pointermove', function (event) {
        var hit = closest(event.target, '.chart-hit');
        if (!hit) {
            if (activeHit && event.pointerType !== 'touch' && document.activeElement !== activeHit) {
                hide();
            }
            return;
        }
        if (hit !== activeHit || !ensureTip().classList.contains('is-visible')) {
            showAtAnchor(hit);
        }
    }, { passive: true });

    document.addEventListener('pointerdown', function (event) {
        var hit = closest(event.target, '.chart-hit');
        if (!hit) {
            hide();
            return;
        }
        if (event.pointerType === 'touch') {
            showAtAnchor(hit);
        }
    }, { passive: true });

    document.addEventListener('pointerleave', hide);

    // Keyboard: focus shows the same readout as hover.
    document.addEventListener('focusin', function (event) {
        var hit = closest(event.target, '.chart-hit');
        if (hit) {
            showAtAnchor(hit);
        } else if (activeHit) {
            hide();
        }
    });

    document.addEventListener('focusout', function (event) {
        if (closest(event.target, '.chart-hit') && !closest(event.relatedTarget, '.chart-hit')) {
            hide();
        }
    });

    window.addEventListener('scroll', function () {
        if (activeHit && document.activeElement === activeHit) {
            showAtAnchor(activeHit);
        } else if (activeHit) {
            hide();
        }
    }, { passive: true });

    function shown(hit) {
        return hit.getClientRects().length > 0;
    }

    function layerHits(layer) {
        return Array.prototype.filter.call(layer.querySelectorAll('.chart-hit'), shown);
    }

    // One tab stop per chart; arrow keys, Home and End move between data points; Escape dismisses. A grid
    // layer (data-grid="7": the calendar, one column per week) moves by day with Up and Down and by week
    // with Left and Right, and its tab stop is the latest day.
    function initRoving(layer) {
        var all = layer.querySelectorAll('.chart-hit');
        var visible = layerHits(layer);
        var start = (layer.hasAttribute('data-grid') ? visible[visible.length - 1] : visible[0]) || all[0];
        Array.prototype.forEach.call(all, function (hit) {
            hit.setAttribute('tabindex', hit === start ? '0' : '-1');
        });
    }

    document.addEventListener('keydown', function (event) {
        var hit = closest(event.target, '.chart-hit');
        if (!hit) {
            return;
        }
        if (event.key === 'Escape') {
            hide();
            return;
        }
        var layer = closest(hit, LAYER);
        if (!layer) {
            return;
        }
        var hits = layerHits(layer);
        var index = hits.indexOf(hit);
        var across = parseInt(layer.getAttribute('data-grid') || '1', 10) || 1;
        var next = null;
        switch (event.key) {
            case 'ArrowRight':
                next = hits[Math.min(hits.length - 1, index + across)];
                break;
            case 'ArrowDown':
                next = hits[Math.min(hits.length - 1, index + 1)];
                break;
            case 'ArrowLeft':
                next = hits[Math.max(0, index - across)];
                break;
            case 'ArrowUp':
                next = hits[Math.max(0, index - 1)];
                break;
            case 'Home':
                next = hits[0];
                break;
            case 'End':
                next = hits[hits.length - 1];
                break;
            default:
                return;
        }
        event.preventDefault();
        if (next && next !== hit) {
            hit.setAttribute('tabindex', '-1');
            next.setAttribute('tabindex', '0');
            next.focus();
        }
    });

    // Reveal: lines draw in, bars rise, meters fill — once, when the chart scrolls into view. Printing
    // always shows the final state: the pending state is screen-only in charts.css, and everything is
    // revealed on beforeprint as well.
    function revealNow(items) {
        Array.prototype.forEach.call(items, function (item) {
            if (item.classList.contains('is-pending')) {
                item.classList.remove('is-pending');
                item.classList.add('is-revealed');
            }
        });
    }

    function initReveal(items) {
        window.addEventListener('beforeprint', function () {
            revealNow(items);
        });
        if (reduceMotion || !('IntersectionObserver' in window)) {
            return;
        }
        var observed = false;
        var observer = new IntersectionObserver(function (entries) {
            observed = true;
            entries.forEach(function (entry) {
                if (entry.isIntersecting) {
                    entry.target.classList.remove('is-pending');
                    entry.target.classList.add('is-revealed');
                    observer.unobserve(entry.target);
                }
            });
        }, { threshold: 0.2 });
        Array.prototype.forEach.call(items, function (item) {
            item.classList.add('is-pending');
            observer.observe(item);
        });
        // Never leave a chart hidden: if the observer never reports, reveal everything.
        window.setTimeout(function () {
            if (!observed) {
                revealNow(items);
            }
        }, 1500);
    }

    function init() {
        Array.prototype.forEach.call(document.querySelectorAll(LAYER), initRoving);
        initReveal(document.querySelectorAll('.chart, .chart-meter'));
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
