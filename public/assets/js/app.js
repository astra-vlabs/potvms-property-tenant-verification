// Progressive enhancement only: every page works, and every piece of content is visible,
// without JavaScript. Loaded with `defer` from the layouts (CSP: script-src 'self').
(function () {
    'use strict';

    var root = document.documentElement;
    root.classList.add('js');

    var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    // Mobile navigation: the sidebar becomes a full-screen panel under the top bar. While it is
    // open, everything it covers (the page, the footer, the skip link) is inert, so Tab and
    // screen-reader swiping stay inside the menu and never land on something hidden behind it.
    // Opening moves focus to the first menu link; closing with Escape returns it to the toggle.
    var toggle = document.querySelector('[data-nav-toggle]');
    var sidebar = document.getElementById('sidebar');
    var covered = [document.getElementById('main'), document.querySelector('.footer'), document.querySelector('.skip-link')]
        .filter(function (el) {
            return el !== null;
        });
    var setNav = function (open, moveFocus) {
        if (!toggle || !sidebar) {
            return;
        }
        sidebar.classList.toggle('is-open', open);
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        root.classList.toggle('nav-open', open);
        covered.forEach(function (el) {
            el.inert = open;
            el.toggleAttribute('inert', open);
        });
        if (open && moveFocus) {
            var first = sidebar.querySelector('a[href]');
            if (first) {
                first.focus();
            }
        }
    };
    if (toggle && sidebar) {
        toggle.addEventListener('click', function () {
            setNav(!sidebar.classList.contains('is-open'), true);
        });
        window.addEventListener('resize', function () {
            if (window.innerWidth >= 1120 && sidebar.classList.contains('is-open')) {
                setNav(false, false);
            }
        });
    }

    // Disclosure menus (<details data-menu>): close on outside click, on Escape, and when another opens.
    var menus = Array.prototype.slice.call(document.querySelectorAll('details[data-menu]'));
    document.addEventListener('click', function (event) {
        menus.forEach(function (menu) {
            if (menu.open && !menu.contains(event.target)) {
                menu.open = false;
            }
        });
    });
    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Escape') {
            return;
        }
        menus.forEach(function (menu) {
            if (menu.open) {
                menu.open = false;
                var summary = menu.querySelector('summary');
                if (summary) {
                    summary.focus();
                }
            }
        });
        if (sidebar && sidebar.classList.contains('is-open')) {
            setNav(false, false);
            toggle.focus();
        }
    });

    // Confirm destructive actions: <form data-confirm="Revoke this certificate?">.
    document.querySelectorAll('form[data-confirm]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (!window.confirm(form.getAttribute('data-confirm'))) {
                event.preventDefault();
            }
        });
    });

    // Print buttons: <button type="button" data-print>Print</button>.
    // Insight pages' location filter: choosing a province, district, city or ward submits the form at once, and
    // clears the levels below the one changed (a district of another province would be ignored anyway).
    document.querySelectorAll('[data-location-filter]').forEach(function (form) {
        var order = ['province', 'district', 'city', 'area'];
        form.addEventListener('change', function (event) {
            var level = event.target.getAttribute('data-location-level');
            if (!level) {
                return;
            }
            order.slice(order.indexOf(level) + 1).forEach(function (below) {
                var select = form.querySelector('[data-location-level="' + below + '"]');
                if (select) {
                    select.value = '';
                    select.disabled = true;
                }
            });
            form.submit();
        });
    });

    document.querySelectorAll('[data-print]').forEach(function (button) {
        button.addEventListener('click', function () {
            window.print();
        });
    });

    // "Go back" buttons are rendered hidden and only shown when history exists:
    // <button type="button" class="btn" data-back hidden>Go back</button>.
    document.querySelectorAll('[data-back]').forEach(function (button) {
        if (window.history.length > 1) {
            button.hidden = false;
            button.addEventListener('click', function () {
                window.history.back();
            });
        }
    });

    // Show/hide password: <button type="button" data-password-toggle="password-id" hidden>.
    document.querySelectorAll('[data-password-toggle]').forEach(function (button) {
        var input = document.getElementById(button.getAttribute('data-password-toggle'));
        if (!input) {
            return;
        }
        var label = button.querySelector('.sr-only');
        var show = button.querySelector('[data-when="hidden"]');
        var hide = button.querySelector('[data-when="shown"]');
        button.hidden = false;
        button.addEventListener('click', function () {
            var reveal = input.type === 'password';
            input.type = reveal ? 'text' : 'password';
            button.setAttribute('aria-pressed', reveal ? 'true' : 'false');
            if (label) {
                label.textContent = reveal ? 'Hide password' : 'Show password';
            }
            if (show && hide) {
                show.hidden = reveal;
                hide.hidden = !reveal;
            }
        });
    });

    // Character counters: <textarea data-min-length="30" data-counter="id-of-output">.
    // The count stays muted until the person has typed in the field (or tried to submit), so an
    // untouched form never opens in error red. The visible counter is not a live region (it would
    // announce every keystroke): a hidden live region speaks only when the count crosses the
    // minimum. The field is described by the counter.
    document.querySelectorAll('[data-counter]').forEach(function (field) {
        var output = document.getElementById(field.getAttribute('data-counter'));
        if (!output) {
            return;
        }
        var min = parseInt(field.getAttribute('data-min-length') || '0', 10);
        var described = (field.getAttribute('aria-describedby') || '').split(/\s+/).filter(Boolean);
        if (described.indexOf(output.id) === -1) {
            described.push(output.id);
            field.setAttribute('aria-describedby', described.join(' '));
        }
        output.setAttribute('aria-live', 'off');
        var live = document.createElement('span');
        live.className = 'sr-only';
        live.setAttribute('aria-live', 'polite');
        output.parentNode.insertBefore(live, output.nextSibling);
        var holder = field.closest('.field');
        var touched = holder !== null && holder.classList.contains('has-error');
        var wasShort = null;
        var update = function () {
            var length = field.value.trim().length;
            var short = min > 0 && length < min;
            output.textContent = min > 0 ? length + ' / ' + min + ' characters minimum' : length + ' characters';
            output.classList.toggle('is-short', touched && short);
            if (touched && wasShort !== null && short !== wasShort) {
                live.textContent = short
                    ? 'Fewer than ' + min + ' characters.'
                    : 'Minimum of ' + min + ' characters reached.';
            }
            wasShort = short;
        };
        var touch = function () {
            touched = true;
            update();
        };
        field.addEventListener('input', touch);
        field.addEventListener('invalid', touch);
        if (field.form) {
            field.form.addEventListener('submit', touch);
        }
        update();
    });

    // Stat tiles: a sparkline is for every tile in a row or for none (docs/design-system.md §8). A row
    // where only some tiles carry one is marked, and app.css §25 drops those trends, so the tiles in a
    // row always share one anatomy.
    document.querySelectorAll('.kpi-row, .grid').forEach(function (row) {
        var tiles = Array.prototype.filter.call(row.children, function (child) {
            return child.classList.contains('stat');
        });
        var trending = tiles.filter(function (tile) {
            return tile.querySelector('.stat-trend') !== null;
        });
        row.classList.toggle('has-mixed-trends', trending.length > 0 && trending.length < tiles.length);
    });

    // File drop zones: <label class="file-drop"> holding an <input type="file"> (app.css §13).
    // The input itself covers the zone, so a click or a dropped file works natively; this only
    // names the chosen file and marks the drag-over state. Without JavaScript the native input shows.
    document.querySelectorAll('.file-drop input[type="file"]').forEach(function (input) {
        var zone = input.closest('.file-drop');
        var name = zone.querySelector('.file-drop-name');
        var show = function () {
            var files = input.files;
            var text = files && files.length > 0
                ? (files.length === 1 ? files[0].name : files.length + ' files selected')
                : '';
            if (name) {
                name.textContent = text;
                name.hidden = text === '';
            }
            zone.classList.toggle('has-file', text !== '');
        };
        input.addEventListener('change', show);
        ['dragenter', 'dragover'].forEach(function (type) {
            input.addEventListener(type, function () {
                zone.classList.add('is-dragover');
            });
        });
        ['dragleave', 'dragend', 'drop'].forEach(function (type) {
            input.addEventListener(type, function () {
                zone.classList.remove('is-dragover');
            });
        });
        show();
    });

    // Reveal-on-scroll hook for illustrations (.il) and any [data-reveal] block: adds
    // .is-visible (alias .is-inview) once a fifth is visible. illustrations.css keys its draw-in
    // and pop motion off `.js .il.is-visible`; without JS (or with reduced motion) everything
    // is simply shown in its final state. Safety net: after 2.5s every drawing is revealed,
    // whether or not the observer ever reported (print, headless capture, odd layouts).
    var revealables = document.querySelectorAll('.il, [data-reveal]');
    var revealAll = function () {
        revealables.forEach(function (el) {
            el.classList.add('is-inview', 'is-visible');
        });
    };
    if (revealables.length > 0) {
        if (reduceMotion || !('IntersectionObserver' in window)) {
            revealAll();
        } else {
            var observer = new IntersectionObserver(function (entries) {
                entries.forEach(function (entry) {
                    if (entry.isIntersecting) {
                        entry.target.classList.add('is-inview', 'is-visible');
                        observer.unobserve(entry.target);
                    }
                });
            }, { threshold: 0.2 });
            revealables.forEach(function (el) {
                observer.observe(el);
            });
            window.setTimeout(revealAll, 2500);
        }
        window.addEventListener('beforeprint', revealAll);
    }

    // Responsive tables. A record table (app.css §10) stacks each row into a card whenever its
    // columns do not fit: always on phones (<= 600px), and at any width where the table would
    // overflow its wrap (a tablet, a narrow dashboard cell). The first cell is the row's title and
    // every other cell reads "heading  value"; each cell gets its column heading as data-label and
    // the table carries .table-stack while it needs it. Tables marked .table-scroll or .table-keep,
    // and numeric tables (every heading after the first is .text-right: count tables, matrices),
    // keep their columns instead. Any wrap that still overflows (those tables, a chart's "View as
    // table") is marked [data-overflow] and gets a short hint above it. Without JavaScript nothing
    // changes: every table keeps horizontal scrolling inside its wrap.
    var headingsOf = function (table) {
        var rows = table.tHead ? table.tHead.rows : [];
        var heads = [];
        if (rows.length === 0) {
            return heads;
        }
        Array.prototype.forEach.call(rows[rows.length - 1].cells, function (cell) {
            var text = (cell.textContent || '').replace(/\s+/g, ' ').trim();
            for (var span = 0; span < (cell.colSpan || 1); span++) {
                heads.push(text);
            }
        });
        return heads;
    };
    // A key/count table keeps its columns: a two-column table ("Status | Count"), or one whose
    // columns after the first are all numbers (headings marked .text-right, or every body cell a
    // figure such as "12", "1,284", "38%" or "—").
    var FIGURE = /^[\u2212+-]?[\d.,\s]*\d[\d.,\s]*%?$|^\u2014$|^$/;
    var isNumeric = function (table) {
        var rows = table.tHead ? table.tHead.rows : [];
        if (rows.length === 0) {
            return false;
        }
        var cells = Array.prototype.slice.call(rows[rows.length - 1].cells, 1);
        if (cells.length === 0) {
            return false;
        }
        if (cells.length === 1 || cells.every(function (cell) {
            return cell.classList.contains('text-right');
        })) {
            return true;
        }
        var body = Array.prototype.slice.call(table.tBodies).reduce(function (all, section) {
            return all.concat(Array.prototype.slice.call(section.rows));
        }, []);
        return body.length > 0 && body.every(function (row) {
            return Array.prototype.slice.call(row.cells, 1).every(function (cell) {
                return FIGURE.test((cell.textContent || '').replace(/\s+/g, ' ').trim());
            });
        });
    };
    var phone = window.matchMedia ? window.matchMedia('(max-width: 600px)') : { matches: false };
    var records = [];
    var scrollers = Array.prototype.slice.call(document.querySelectorAll('.table-wrap, .chart-table-wrap'));
    document.querySelectorAll('table.table').forEach(function (table) {
        var heads = headingsOf(table);
        if (table.classList.contains('table-scroll') || table.classList.contains('table-keep') || isNumeric(table) || heads.length === 0) {
            return;
        }
        Array.prototype.forEach.call(table.tBodies, function (body) {
            Array.prototype.forEach.call(body.rows, function (row) {
                var column = 0;
                Array.prototype.forEach.call(row.cells, function (cell, index) {
                    var label = heads[column] || '';
                    if (index > 0 && label !== '' && !cell.hasAttribute('data-label')) {
                        cell.setAttribute('data-label', label);
                    }
                    column += cell.colSpan || 1;
                });
            });
        });
        records.push({ table: table, wrap: table.closest('.table-wrap') });
    });
    var overflows = function (wrap) {
        return wrap.clientWidth > 0 && wrap.scrollWidth > wrap.clientWidth + 1;
    };
    var markOverflow = function () {
        scrollers.forEach(function (wrap) {
            var overflowing = overflows(wrap);
            var hint = wrap.previousElementSibling;
            var hasHint = hint !== null && hint.classList.contains('table-hint');
            wrap.toggleAttribute('data-overflow', overflowing);
            if (overflowing && !hasHint) {
                hint = document.createElement('p');
                hint.className = 'table-hint';
                hint.textContent = 'Scroll sideways for more columns';
                wrap.parentNode.insertBefore(hint, wrap);
            } else if (!overflowing && hasHint) {
                hint.remove();
            }
        });
    };
    // Every table is measured unstacked first, then all are decided, so a layout is never read
    // half-changed.
    var layoutTables = function () {
        if (!phone.matches) {
            records.forEach(function (record) {
                record.table.classList.remove('table-stack');
            });
        }
        var stack = records.map(function (record) {
            return phone.matches || (record.wrap !== null && overflows(record.wrap));
        });
        records.forEach(function (record, index) {
            record.table.classList.toggle('table-stack', stack[index]);
        });
        markOverflow();
    };
    if (records.length > 0 || scrollers.length > 0) {
        var queued = false;
        var relayout = function () {
            if (queued) {
                return;
            }
            queued = true;
            window.requestAnimationFrame(function () {
                queued = false;
                layoutTables();
            });
        };
        layoutTables();
        window.addEventListener('resize', relayout);
        window.addEventListener('load', relayout);
        // A table inside a closed <details> ("View as table") has no width until it opens.
        document.addEventListener('toggle', relayout, true);
    }
})();
