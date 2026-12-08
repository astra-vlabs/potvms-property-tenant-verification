/*
 * The Merkle visualiser (docs/CHAIN-ARCHITECTURE.md §8; docs/CHAIN-INTEGRITY.md §7; TC33), on /audit/proofs/{id}.
 * Plain UMD, no build step. It recomputes an audit entry's proof in the browser from the entry the page shows, never
 * from values the server computed: the leaf is keccak256 of the entry's RCS-1 bytes (canonical.js), and each level
 * hashes the node with the sibling from the stored proof (merkle.js, OpenZeppelin sorted pairs), up to the root.
 *
 * Browser: <script src="/assets/js/vendor/sha3.min.js"> <script src="/assets/js/chain/canonical.js">
 *          <script src="/assets/js/chain/merkle.js"> <script src="/assets/js/chain/merkle-viz.js">   (all defer)
 *          window.POTVMSChain.merkleViz
 * Node:    const viz = require('…/public/assets/js/chain/merkle-viz.js');  (tests/js/merkle-viz.test.mjs)
 *
 * The pure core (tested against tests/fixtures/merkle):
 *   viz.pathShape(index, count)   the path's skeleton, leaf → root: [{level, index, sibling_index|null,
 *                                 position 'left'|'right'|null}] (a node without a partner is promoted; ProofService::steps)
 *   viz.recompute(record, proof, index, count [, keccak])      from the entry: {leaf, steps: [{level, index, node,
 *                                 sibling|null, sibling_index|null, position, parent}], root}
 *   viz.recomputeLeaf(leaf, proof, index, count [, keccak])    the same from a leaf hash
 *   viz.tamper(record)            a copy with ONE character changed (the last digit of created_at's seconds, or of
 *                                 the action): {record, field, at, before, after}
 *
 * The page (bindAll): [data-mv] with data-mv-entry (the record, JSON), -proof (JSON list), -index, -count, -root,
 * -block; inside it the SVG nodes g[data-mv-node][data-mv-step][data-mv-expect] with text[data-mv-hash="s"|"l"],
 * line[data-mv-edge], svg[data-mv-verdict], the step list li[data-mv-steprow] > [data-mv-stephash], the controls
 * [data-mv-controls][hidden] > [data-mv-replay], [data-mv-tamper], and the result line [data-mv-result]. The field
 * table rows tr[data-mv-field] > [data-mv-value] and pre[data-mv-bytes] show a tampered character. It animates once
 * when the tree scrolls into view (instantly under prefers-reduced-motion), and on "Recompute step by step";
 * a link ending in #tamper opens it with the entry already tampered.
 */
(function (root, factory) {
    'use strict';
    if (typeof module === 'object' && module.exports) {
        module.exports = factory(require('./canonical.js'), require('./merkle.js'), null);
    } else {
        root.POTVMSChain = root.POTVMSChain || {};
        var chain = root.POTVMSChain;
        chain.merkleViz = factory(chain.canonical, chain.merkle, root);
    }
}(typeof globalThis !== 'undefined' ? globalThis : this, function (canonical, merkle, win) {
    'use strict';

    // ------------------------------------------------------------------ the pure core

    function pathShape(index, count) {
        if (!Number.isInteger(index) || !Number.isInteger(count) || count < 1 || index < 0 || index >= count) {
            throw new canonical.ChainEncodingError('index', 'Leaf index outside the batch.');
        }
        var shape = [];
        for (var level = 0, n = count; n > 1; level++) {
            var siblingIndex = index ^ 1;
            var has = siblingIndex < n;
            shape.push({
                level: level,
                index: index,
                sibling_index: has ? siblingIndex : null,
                position: has ? (index % 2 === 0 ? 'left' : 'right') : null
            });
            index >>= 1;
            n = (n + 1) >> 1;
        }
        return shape;
    }

    function recomputeLeaf(leaf, proof, index, count, keccak) {
        var shape = pathShape(index, count);
        var node = merkle.processProof(leaf, [], keccak);
        var next = 0;
        var steps = shape.map(function (s) {
            var sibling = null;
            var parent = node;
            if (s.sibling_index !== null) {
                if (next >= proof.length) {
                    throw new canonical.ChainEncodingError('index', 'The proof is shorter than the path.');
                }
                sibling = String(proof[next]).toLowerCase();
                next++;
                parent = merkle.hashPair(node, sibling, keccak);
            }
            var step = {
                level: s.level,
                index: s.index,
                node: node,
                sibling: sibling,
                sibling_index: s.sibling_index,
                position: s.position,
                parent: parent
            };
            node = parent;
            return step;
        });
        if (next !== proof.length) {
            throw new canonical.ChainEncodingError('index', 'The proof is longer than the path.');
        }
        return { leaf: steps.length ? steps[0].node : node, steps: steps, root: node };
    }

    function recompute(record, proof, index, count, keccak) {
        return recomputeLeaf(merkle.leafOf(record, keccak), proof, index, count, keccak);
    }

    function flip(text, at) {
        var ch = text.charAt(at);
        var next = /[0-9]/.test(ch) ? String((Number(ch) + 1) % 10) : (ch === 'a' ? 'b' : 'a');
        return text.slice(0, at) + next + text.slice(at + 1);
    }

    function tamper(record) {
        var copy = {};
        Object.keys(record).forEach(function (key) {
            copy[key] = record[key];
        });
        var field = typeof copy.created_at === 'string' && /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}/.test(copy.created_at)
            ? 'created_at'
            : 'action';
        var before = String(copy[field]);
        var at = field === 'created_at' ? 18 : before.length - 1;
        var after = flip(before, at);
        copy[field] = after;
        return { record: copy, field: field, at: at, before: before, after: after };
    }

    var core = {
        pathShape: pathShape,
        recompute: recompute,
        recomputeLeaf: recomputeLeaf,
        tamper: tamper
    };
    if (!win || !win.document) {
        return core;
    }

    // ------------------------------------------------------------------ the page

    var doc = win.document;

    function short(hash, head, tail) {
        return hash.length > head + tail + 2 ? hash.slice(0, head) + '…' + hash.slice(-tail) : hash;
    }

    function reducedMotion() {
        return !!(win.matchMedia && win.matchMedia('(prefers-reduced-motion: reduce)').matches);
    }

    function wait(ms) {
        return new Promise(function (resolve) {
            win.setTimeout(resolve, ms);
        });
    }

    function setClass(el, remove, add) {
        if (!el) {
            return;
        }
        remove.forEach(function (c) { el.classList.remove(c); });
        if (add) {
            el.classList.add(add);
        }
    }

    function bind(figure) {
        var record;
        var proof;
        try {
            record = JSON.parse(figure.getAttribute('data-mv-entry') || 'null');
            proof = JSON.parse(figure.getAttribute('data-mv-proof') || '[]');
        } catch (e) {
            return;
        }
        var index = Number(figure.getAttribute('data-mv-index'));
        var count = Number(figure.getAttribute('data-mv-count'));
        var anchoredRoot = String(figure.getAttribute('data-mv-root') || '').toLowerCase();
        var block = figure.getAttribute('data-mv-block') || '';
        if (!record || typeof record !== 'object') {
            return;
        }
        var controls = figure.querySelector('[data-mv-controls]');
        var replay = figure.querySelector('[data-mv-replay]');
        var tamperButton = figure.querySelector('[data-mv-tamper]');
        var result = figure.querySelector('[data-mv-result]');
        var where = doc.querySelector('[data-mv-where]');
        var tampered = null;
        var run = 0;

        var nodes = {};
        Array.prototype.forEach.call(figure.querySelectorAll('[data-mv-node]'), function (g) {
            nodes[g.getAttribute('data-mv-node')] = g;
        });
        var edges = Array.prototype.slice.call(figure.querySelectorAll('[data-mv-edge]'));
        var verdict = figure.querySelector('[data-mv-verdict]');
        var stepRows = Array.prototype.slice.call(doc.querySelectorAll('[data-mv-steprow]'));

        function write(g, hash) {
            if (!g) {
                return;
            }
            var s = g.querySelector('[data-mv-hash="s"]');
            var l = g.querySelector('[data-mv-hash="l"]');
            if (s) {
                s.textContent = hash === null ? '…' : short(hash, 6, 4);
            }
            if (l) {
                l.textContent = hash === null ? '…' : short(hash, 10, 8);
            }
        }

        function mark(g, hash) {
            var ok = hash === g.getAttribute('data-mv-expect');
            write(g, hash);
            setClass(g, ['is-idle', 'is-active', 'is-done', 'is-bad'], ok ? 'is-done' : 'is-bad');
            return ok;
        }

        function stepRow(i, hash, ok) {
            var row = stepRows[i];
            if (!row) {
                return;
            }
            var cell = row.querySelector('[data-mv-stephash]');
            if (cell && hash !== null) {
                cell.textContent = hash;
            }
            setClass(row, ['is-idle', 'is-active', 'is-done', 'is-bad'], ok === null ? 'is-active' : (ok ? 'is-done' : 'is-bad'));
        }

        function reset() {
            Object.keys(nodes).forEach(function (key) {
                var g = nodes[key];
                var role = g.getAttribute('data-mv-role');
                if (role === 'sibling') {
                    setClass(g, ['is-active', 'is-done', 'is-bad'], 'is-given');
                    return;
                }
                write(g, null);
                setClass(g, ['is-active', 'is-done', 'is-bad', 'is-given'], 'is-idle');
            });
            edges.forEach(function (edge) {
                setClass(edge, ['is-done', 'is-bad', 'is-drawn'], 'is-idle');
            });
            stepRows.forEach(function (row) {
                setClass(row, ['is-active', 'is-done', 'is-bad'], 'is-idle');
            });
            if (verdict) {
                setClass(verdict, ['is-good', 'is-bad', 'is-shown'], 'is-hidden');
            }
            if (result) {
                result.hidden = true;
            }
        }

        function say(ok, computedRoot) {
            if (!result) {
                return;
            }
            result.hidden = false;
            result.className = 'mv-result ' + (ok ? 'is-good' : 'is-bad');
            result.textContent = ok
                ? 'Recomputed in your browser: the root ' + short(computedRoot, 10, 8) + ' equals the root anchored'
                    + (block ? ' in block ' + Number(block).toLocaleString('en-GB') : '') + '.'
                : 'Recomputed in your browser: the root ' + short(computedRoot, 10, 8) + ' is not the anchored root '
                    + short(anchoredRoot, 10, 8) + '. '
                    + (tampered ? 'One changed character in the entry and the proof fails.' : 'The entry does not verify.');
        }

        function animate() {
            var mine = ++run;
            var source = tampered ? tampered.record : record;
            var computed;
            try {
                computed = recompute(source, proof, index, count);
            } catch (e) {
                if (result) {
                    result.hidden = false;
                    result.className = 'mv-result is-bad';
                    result.textContent = 'This browser could not recompute the proof (' + (e && e.reason ? e.reason : 'error') + ').';
                }
                return Promise.resolve();
            }
            var instant = reducedMotion();
            var pace = instant ? 0 : (computed.steps.length > 7 ? 420 : 640);
            reset();
            if (where) {
                where.textContent = tampered
                    ? 'In your browser, from the entry with one character changed.'
                    : 'In your browser, from the entry shown below.';
            }
            var chainOk = true;
            var p = wait(instant ? 0 : 240).then(function () {
                if (mine !== run) {
                    return null;
                }
                var leafNode = nodes['spine-0'];
                setClass(leafNode, ['is-idle'], 'is-active');
                return wait(pace / 2).then(function () {
                    if (mine !== run) {
                        return;
                    }
                    var ok = mark(leafNode, computed.leaf);
                    chainOk = chainOk && ok;
                    stepRow(0, computed.leaf, ok);
                });
            });
            computed.steps.forEach(function (step, k) {
                p = p.then(function () {
                    if (mine !== run) {
                        return null;
                    }
                    var sibling = nodes['sibling-' + step.level];
                    var parent = nodes['spine-' + (step.level + 1)];
                    stepRow(k + 1, null, null);
                    if (sibling) {
                        setClass(sibling, ['is-given'], 'is-active');
                    }
                    setClass(parent, ['is-idle'], 'is-active');
                    edges.forEach(function (edge) {
                        if (Number(edge.getAttribute('data-mv-edge')) === k + 1) {
                            setClass(edge, ['is-idle'], 'is-drawn');
                        }
                    });
                    return wait(pace).then(function () {
                        if (mine !== run) {
                            return;
                        }
                        var ok = mark(parent, step.parent);
                        chainOk = chainOk && ok;
                        if (sibling) {
                            setClass(sibling, ['is-active'], 'is-given');
                        }
                        edges.forEach(function (edge) {
                            if (Number(edge.getAttribute('data-mv-edge')) === k + 1) {
                                setClass(edge, ['is-drawn'], ok ? 'is-done' : 'is-bad');
                            }
                        });
                        stepRow(k + 1, step.parent, ok);
                    });
                });
            });
            return p.then(function () {
                if (mine !== run) {
                    return;
                }
                var ok = computed.root === anchoredRoot;
                stepRow(computed.steps.length + 1, computed.root, ok);
                if (verdict) {
                    setClass(verdict, ['is-hidden', 'is-good', 'is-bad'], ok ? 'is-good' : 'is-bad');
                    verdict.classList.add('is-shown');
                }
                say(ok, computed.root);
            });
        }

        function showTamper() {
            var row = doc.querySelector('[data-mv-field="' + (tampered ? tampered.field : 'created_at') + '"] [data-mv-value]');
            var rows = doc.querySelectorAll('[data-mv-field] [data-mv-value]');
            Array.prototype.forEach.call(rows, function (cell) {
                if (cell.getAttribute('data-mv-original') !== null) {
                    cell.textContent = cell.getAttribute('data-mv-original');
                    cell.removeAttribute('data-mv-original');
                    cell.classList.remove('is-tampered');
                }
            });
            var bytes = doc.querySelector('[data-mv-bytes]');
            if (bytes && bytes.getAttribute('data-mv-original') !== null) {
                bytes.textContent = bytes.getAttribute('data-mv-original');
                bytes.removeAttribute('data-mv-original');
            }
            if (!tampered || !row) {
                return;
            }
            row.setAttribute('data-mv-original', row.textContent);
            row.textContent = '';
            row.classList.add('is-tampered');
            var text = tampered.after;
            row.appendChild(doc.createTextNode(text.slice(0, tampered.at)));
            var changed = doc.createElement('mark');
            changed.textContent = text.charAt(tampered.at);
            changed.setAttribute('title', 'was ' + tampered.before.charAt(tampered.at));
            row.appendChild(changed);
            row.appendChild(doc.createTextNode(text.slice(tampered.at + 1)));
            if (bytes) {
                bytes.setAttribute('data-mv-original', bytes.textContent);
                bytes.textContent = bytes.textContent.replace(JSON.stringify(tampered.before), JSON.stringify(tampered.after));
            }
        }

        if (controls) {
            controls.hidden = false;
        }
        if (replay) {
            replay.addEventListener('click', function () {
                animate();
            });
        }
        if (tamperButton) {
            tamperButton.addEventListener('click', function () {
                tampered = tampered ? null : tamper(record);
                tamperButton.setAttribute('aria-pressed', tampered ? 'true' : 'false');
                tamperButton.classList.toggle('is-on', !!tampered);
                showTamper();
                animate();
            });
        }

        // A link to /audit/proofs/{id}#tamper opens with the entry already tampered (in this browser only).
        if (tamperButton && win.location && win.location.hash === '#tamper') {
            tampered = tamper(record);
            tamperButton.setAttribute('aria-pressed', 'true');
            tamperButton.classList.add('is-on');
            showTamper();
        }

        var started = false;
        function startOnce() {
            if (!started) {
                started = true;
                animate();
            }
        }
        if ('IntersectionObserver' in win) {
            var observer = new win.IntersectionObserver(function (entries) {
                entries.forEach(function (entry) {
                    if (entry.isIntersecting) {
                        observer.disconnect();
                        startOnce();
                    }
                });
            }, { threshold: 0.2 });
            observer.observe(figure.querySelector('.mv-figure') || figure);
        } else {
            startOnce();
        }
        win.addEventListener('beforeprint', function () {
            run++;
            tampered = null;
            showTamper();
            recomputeFinal();
        });

        function recomputeFinal() {
            var computed = recompute(record, proof, index, count);
            mark(nodes['spine-0'], computed.leaf);
            computed.steps.forEach(function (step) {
                mark(nodes['spine-' + (step.level + 1)], step.parent);
            });
            edges.forEach(function (edge) {
                setClass(edge, ['is-idle', 'is-drawn'], 'is-done');
            });
        }
    }

    function bindAll() {
        if (!canonical || !merkle) {
            return;
        }
        Array.prototype.forEach.call(doc.querySelectorAll('[data-mv]'), bind);
    }

    if (doc.readyState === 'loading') {
        doc.addEventListener('DOMContentLoaded', bindAll);
    } else {
        bindAll();
    }

    core.bindAll = bindAll;
    return core;
}));
