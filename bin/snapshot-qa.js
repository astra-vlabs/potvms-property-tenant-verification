// Layout checks for bin/snapshot.php --qa (development only; served by bin/snapshot-router.php as
// /_snap/_qa.js and added to a copy of the snapshot, never to a real page).
//
// Once the page has loaded it checks:
// - the page never scrolls sideways: document scrollWidth <= the viewport width;
// - every chart's keyboard readout sits inside its chart: the first and the last data point on screen of
//   each chart are focused in turn, and the tooltip must lie within the figure horizontally (whenever the
//   figure is wider than the tooltip) and touch the figure's vertical band.
// The report is written as JSON into <pre id="snapshot-qa">, or posted to the harness page when the
// snapshot runs framed at a phone width.
(function () {
    'use strict';

    var report = {
        width: document.documentElement.clientWidth,
        scrollWidth: document.documentElement.scrollWidth,
        checked: 0,
        failures: []
    };

    function describe(figure, which) {
        var title = figure.querySelector('.chart-title');
        return (figure.id || 'chart') + ' "' + (title ? title.textContent.trim() : '') + '", ' + which + ' point';
    }

    function finish() {
        report.scrollWidth = Math.max(report.scrollWidth, document.documentElement.scrollWidth);
        report.pageHeight = document.documentElement.scrollHeight;
        // The window width media queries see (clientWidth above excludes a classic scrollbar).
        report.innerWidth = window.innerWidth;
        if (window.parent !== window) {
            window.parent.postMessage({ snapshotQa: report }, '*');
            return;
        }
        var out = document.createElement('pre');
        out.id = 'snapshot-qa';
        out.hidden = true;
        out.textContent = JSON.stringify(report);
        document.body.appendChild(out);
    }

    function checkCharts() {
        var jobs = [];
        // Every layer of targets (the SVG overlay, or the unit matrix's HTML groups), and only the targets on
        // screen: a narrow calendar hides its oldest weeks.
        Array.prototype.forEach.call(document.querySelectorAll('.chart-hits, [data-hits]'), function (layer) {
            var hits = Array.prototype.filter.call(layer.querySelectorAll('.chart-hit'), function (hit) {
                return hit.getClientRects().length > 0;
            });
            var figure = layer.closest('.chart');
            if (hits.length === 0 || !figure || figure.getBoundingClientRect().width === 0) {
                return;
            }
            jobs.push([hits[0], figure, 'first']);
            if (hits.length > 1) {
                jobs.push([hits[hits.length - 1], figure, 'last']);
            }
        });
        var index = 0;
        var next = function () {
            if (index >= jobs.length) {
                if (document.activeElement && document.activeElement.blur) {
                    document.activeElement.blur();
                }
                finish();
                return;
            }
            var job = jobs[index++];
            var hit = job[0];
            var figure = job[1];
            // Scroll first and let the scroll settle, then focus without scrolling: the readout is placed
            // for the page as it will be read. A headless window may not deliver focus events, so the
            // focusin is also dispatched explicitly (charts.js treats both alike).
            hit.scrollIntoView({ block: 'center' });
            window.setTimeout(function () {
                hit.focus({ preventScroll: true });
                hit.dispatchEvent(new FocusEvent('focusin', { bubbles: true }));
                window.setTimeout(read, 250);
            }, 250);
            var read = function () {
                var tip = document.querySelector('.chart-tip');
                var f = figure.getBoundingClientRect();
                report.checked++;
                if (!tip || !tip.classList.contains('is-visible')) {
                    report.failures.push(describe(figure, job[2]) + ': no readout shown');
                } else {
                    // Where charts.js put it: its translate() (a headless window may not have laid the new
                    // transform out yet when it is read back), sized by the tooltip's own box.
                    var t = tip.getBoundingClientRect();
                    var moved = /translate\(\s*(-?[\d.]+)px,\s*(-?[\d.]+)px\)/.exec(tip.style.transform || '');
                    if (moved) {
                        var x = parseFloat(moved[1]);
                        var y = parseFloat(moved[2]);
                        t = { left: x, top: y, right: x + tip.offsetWidth, bottom: y + tip.offsetHeight, width: tip.offsetWidth };
                    }
                    var across = f.width < t.width || (t.left >= f.left - 1 && t.right <= f.right + 1);
                    var band = t.bottom >= f.top - 1 && t.top <= f.bottom + 1;
                    if (!across || !band) {
                        report.failures.push(describe(figure, job[2]) + ': readout at x ' + Math.round(t.left) + '–' + Math.round(t.right)
                            + ', y ' + Math.round(t.top) + '–' + Math.round(t.bottom) + '; chart at x ' + Math.round(f.left) + '–'
                            + Math.round(f.right) + ', y ' + Math.round(f.top) + '–' + Math.round(f.bottom));
                    }
                }
                next();
            };
        };
        next();
    }

    var start = function () {
        window.setTimeout(checkCharts, 400);
    };
    if (document.readyState === 'complete') {
        start();
    } else {
        window.addEventListener('load', start);
    }
})();
