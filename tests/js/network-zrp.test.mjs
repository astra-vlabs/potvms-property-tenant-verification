// The stage 7 'network-zrp' scripts as the browser loads them (plain <script defer>, no module, no bundler), driven
// through a minimal DOM: public/assets/js/chain/network.js (the attestation network's neighbour highlighting and
// growth replay) and public/assets/js/chain/zrp-monitor.js (the grant monitor's countdown rings, the contract asked
// again at zero, and the grants page's mini rings). No npm dependencies.

import test from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { jsDir } from './helpers.mjs';

// ---- a very small DOM ---------------------------------------------------------------------------------------------

class ClassList {
    constructor(el) { this.el = el; }
    get list() { return (this.el.attributes.class || '').split(/\s+/).filter(Boolean); }
    set list(names) { this.el.attributes.class = names.join(' '); }
    contains(name) { return this.list.includes(name); }
    add(...names) { this.list = [...new Set([...this.list, ...names])]; }
    remove(...names) { this.list = this.list.filter((n) => !names.includes(n)); }
    toggle(name, force) {
        const on = force === undefined ? !this.contains(name) : force;
        if (on) { this.add(name); } else { this.remove(name); }
        return on;
    }
}

function parseSelector(selector) {
    const m = /^([a-z]+)?((?:\.[\w-]+)*)((?:\[[\w-]+(?:="[^"]*")?\])*)$/.exec(selector.trim());
    if (!m) { throw new Error('unsupported selector ' + selector); }
    const classes = (m[2] || '').split('.').filter(Boolean);
    const attrs = [...(m[3] || '').matchAll(/\[([\w-]+)(?:="([^"]*)")?\]/g)].map((a) => [a[1], a[2]]);
    return { tag: m[1], classes, attrs };
}

class El {
    constructor(tag, attributes = {}, children = []) {
        this.tagName = tag.toUpperCase();
        this.nodeType = 1;
        this.attributes = { ...attributes };
        this.children = [];
        this.parentNode = null;
        this.listeners = {};
        this.textContent = '';
        this.value = attributes.value ?? '';
        this.classList = new ClassList(this);
        children.forEach((c) => this.appendChild(c));
    }
    get hidden() { return 'hidden' in this.attributes; }
    set hidden(on) { if (on) { this.attributes.hidden = ''; } else { delete this.attributes.hidden; } }
    get className() { return this.attributes.class || ''; }
    set className(v) { this.attributes.class = v; }
    get firstChild() { return this.children[0] || null; }
    getAttribute(name) { return name in this.attributes ? String(this.attributes[name]) : null; }
    setAttribute(name, value) { this.attributes[name] = String(value); }
    hasAttribute(name) { return name in this.attributes; }
    appendChild(child) { child.parentNode = this; this.children.push(child); return child; }
    addEventListener(type, fn) { (this.listeners[type] ||= []).push(fn); }
    dispatch(type, event = {}) { (this.listeners[type] || []).forEach((fn) => fn({ target: this, ...event })); }
    matches(selector) {
        return selector.split(',').some((part) => {
            const s = parseSelector(part);
            return (!s.tag || s.tag.toUpperCase() === this.tagName)
                && s.classes.every((c) => this.classList.contains(c))
                && s.attrs.every(([name, value]) => name in this.attributes && (value === undefined || this.attributes[name] === value));
        });
    }
    descendants() { return this.children.flatMap((c) => [c, ...c.descendants()]); }
    querySelectorAll(selector) { return this.descendants().filter((el) => el.matches(selector)); }
    querySelector(selector) { return this.querySelectorAll(selector)[0] || null; }
}

const h = (tag, attributes, ...children) => new El(tag, attributes, children);

function realm(script, root, { reduceMotion = false, fetchReply = null } = {}) {
    const timers = [];
    const fetches = [];
    let now = 0;
    const context = vm.createContext({});
    vm.runInContext('var window = this; var self = this;', context);
    Object.assign(context, {
        document: {
            readyState: 'complete',
            activeElement: null,
            addEventListener() {},
            querySelector: (s) => root.querySelector(s),
            querySelectorAll: (s) => root.querySelectorAll(s),
            createElementNS: (ns, tag) => new El(tag),
        },
        matchMedia: () => ({ matches: reduceMotion }),
        performance: { now: () => now },
        requestAnimationFrame: () => 1,
        cancelAnimationFrame() {},
        setInterval: (fn, ms) => { timers.push({ fn, ms }); return timers.length; },
        setTimeout: (fn, ms) => { timers.push({ fn, ms, once: true }); return timers.length; },
        fetch: (url, init) => {
            fetches.push({ url, init });
            return Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve(fetchReply) });
        },
    });
    context.window.addEventListener = () => {};
    vm.runInContext(readFileSync(join(jsDir, 'chain', script), 'utf8'), context, { filename: script });
    return { context, timers, fetches, advance: (ms) => { now += ms; } };
}

// ---- network.js -------------------------------------------------------------------------------------------------------

function networkFigure() {
    // Two frames (wide and tall), like the page: every element exists twice with the same data-n / data-e.
    const frame = () => h('div', { class: 'net-frame' },
        h('line', { class: 'net-edge s4', 'data-e': 'e1', 'data-from': 'n1', 'data-to': 'n2', 'data-dates': '2024-01-10', 'stroke-width': '1.25' }),
        h('line', { class: 'net-edge s2', 'data-e': 'e2', 'data-from': 'n2', 'data-to': 'n3', 'data-dates': '2025-03-01 2025-03-04 2025-06-01', 'stroke-width': '3' }),
        h('g', { class: 'net-node', 'data-n': 'n1' }),
        h('g', { class: 'net-node', 'data-n': 'n2' }),
        h('g', { class: 'net-node', 'data-n': 'n3' }),
        h('text', { class: 'net-label', 'data-n': 'n1' }),
        h('a', { class: 'chart-hit net-hit', 'data-n': 'n1' }),
        h('a', { class: 'chart-hit net-hit', 'data-n': 'n3' }),
    );
    const replay = h('div', { class: 'net-replay', 'data-net-replay': '', hidden: '' },
        h('button', { 'data-net-play': '' }, h('span', { 'data-net-play-label': '' })),
        h('p', { 'data-net-asof': '' }),
        h('rect', { class: 'net-scrub-bar', 'data-day': '2024-01-01' }),
        h('rect', { class: 'net-scrub-bar', 'data-day': '2025-06-01' }),
        h('input', { 'data-net-scrub': '', value: '1000' }),
    );
    const wide = frame();
    const tall = frame();
    const figure = h('figure', { class: 'chart net', 'data-net': '' }, h('div', { 'data-net-stage': '' }, wide, tall), replay);
    return { root: h('body', {}, figure), figure, wide, tall, replay };
}

test('network.js: hovering a node keeps it, its neighbours and their edges, in both frames', () => {
    const { root, figure, wide, tall } = networkFigure();
    realm('network.js', root);
    const hit = wide.querySelector('.net-hit[data-n="n1"]');
    hit.dispatch('pointerenter');
    assert.ok(figure.classList.contains('is-focusing'));
    for (const frame of [wide, tall]) {
        assert.ok(frame.querySelector('.net-node[data-n="n1"]').classList.contains('is-lit'));
        assert.ok(frame.querySelector('.net-node[data-n="n2"]').classList.contains('is-lit'), 'a neighbour');
        assert.ok(!frame.querySelector('.net-node[data-n="n3"]').classList.contains('is-lit'), 'not a neighbour of n1');
        assert.ok(frame.querySelector('.net-edge[data-e="e1"]').classList.contains('is-lit'));
        assert.ok(!frame.querySelector('.net-edge[data-e="e2"]').classList.contains('is-lit'));
    }
    hit.dispatch('pointerleave');
    assert.ok(!figure.classList.contains('is-focusing'));
    assert.equal(root.querySelectorAll('.is-lit').length, 0);
});

test('network.js: the replay shows the network as it stood on a day, counting each attestation once', () => {
    const { root, wide, tall, replay } = networkFigure();
    realm('network.js', root);
    assert.equal(replay.hidden, false, 'shown only once the script runs');
    const readout = replay.querySelector('[data-net-asof]');
    assert.equal(readout.textContent, 'All 4 attestations, to 1 Jun 2025');

    const scrub = replay.querySelector('[data-net-scrub]');
    // Day 0 is 10 Jan 2024: only the first edge existed, and n3 did not.
    scrub.value = '0';
    scrub.dispatch('input');
    assert.equal(readout.textContent, 'As of 10 Jan 2024: 1 of 4 attestations');
    for (const frame of [wide, tall]) {
        assert.ok(!frame.querySelector('.net-edge[data-e="e1"]').classList.contains('is-future'));
        assert.ok(frame.querySelector('.net-edge[data-e="e2"]').classList.contains('is-future'));
        assert.ok(frame.querySelector('.net-node[data-n="n3"]').classList.contains('is-future'));
        assert.ok(frame.querySelector('.net-hit[data-n="n3"]').classList.contains('is-future'), 'a node not there yet cannot be focused');
    }
    const bars = replay.querySelectorAll('.net-scrub-bar');
    assert.deepEqual(bars.map((b) => b.classList.contains('is-past')), [true, false]);

    // Near the end: e2 has two of its three attestations, and is drawn thinner than at the end.
    scrub.value = '980';
    scrub.dispatch('input');
    assert.match(readout.textContent, /^As of \d+ May 2025: 3 of 4 attestations$/);
    const edge = wide.querySelector('.net-edge[data-e="e2"]');
    assert.equal(edge.getAttribute('stroke-width'), '2.35');
    assert.ok(!edge.classList.contains('is-future'));
});

test('network.js: no playback under prefers-reduced-motion, only the scrubber', () => {
    const { root, replay } = networkFigure();
    realm('network.js', root, { reduceMotion: true });
    assert.equal(replay.querySelector('[data-net-play]').hidden, true);
    assert.equal(replay.hidden, false);
});

// ---- zrp-monitor.js ---------------------------------------------------------------------------------------------------

const ID = '0f0e0d0c-0b0a-4000-8000-000000000001';

function monitorPage(start, end, now) {
    const card = h('article', { class: 'zrp-mon-card is-live', 'data-zrp-card': '', 'data-zrp-id': ID },
        h('div', { class: 'zrp-ring-wrap tone-ink', 'data-zrp-countdown': '', 'data-zrp-id': ID, 'data-zrp-start': String(start),
            'data-zrp-end': String(end), 'data-zrp-now': String(now), 'data-zrp-live': '1' },
        h('svg', { 'data-zrp-ring-svg': '' },
            h('circle', { class: 'zrp-ring-arc', 'data-zrp-arc': '', 'stroke-dasharray': '50 100' }),
            h('text', { 'data-zrp-figure': '' }),
            h('text', { 'data-zrp-unit': '' }))),
        h('span', { class: 'badge badge-success', 'data-zrp-badge': '' }),
        h('span', { 'data-zrp-live-text': '' }),
    );
    const strip = h('div', { 'data-zrp-grant': '', 'data-zrp-state': 'active', 'data-zrp-start': String(start),
        'data-zrp-expires': String(end), 'data-zrp-now': String(now) }, h('span', { class: 'zrp-ring-slot', 'data-zrp-ring': '' }));
    const monitor = h('div', { 'data-zrp-monitor': '', 'data-zrp-live-url': 'http://localhost:8000/zrp/monitor/live' }, card, strip);
    return { root: h('body', {}, monitor), card, strip };
}

test('zrp-monitor.js: the ring counts down from the server\'s clock, and warns in the last 72 hours', () => {
    const now = 1790000000;
    const { root, card } = monitorPage(now - 10 * 86400, now + 4 * 86400 + 3600, now);
    const page = realm('zrp-monitor.js', root);
    const wrap = card.querySelector('[data-zrp-countdown]');
    assert.equal(wrap.querySelector('[data-zrp-figure]').textContent, '4d 1h');
    assert.equal(wrap.querySelector('[data-zrp-unit]').textContent, 'left');
    assert.equal(wrap.querySelector('[data-zrp-arc]').getAttribute('stroke-dasharray'), '28.78 100');
    assert.equal(page.timers[0].ms, 1000);

    page.advance(34 * 3600 * 1000);   // 2 days 15 hours left
    page.timers[0].fn();
    assert.equal(wrap.querySelector('[data-zrp-figure]').textContent, '2d 15h');
    assert.ok(wrap.classList.contains('tone-warning'));
    assert.equal(wrap.querySelector('[data-zrp-ring-svg]').getAttribute('aria-label'), '2 days 15 hours left');
});

test('zrp-monitor.js: at zero the grant greys out and the contract is asked again', async () => {
    const now = 1790000000;
    const { root, card } = monitorPage(now - 3600, now + 90, now);
    const page = realm('zrp-monitor.js', root, { fetchReply: { checked_at: '2026-09-27 10:00:00', grants: [{ id: ID, active: false, status: 'EXPIRED' }] } });
    page.advance(91 * 1000);
    page.timers[0].fn();
    assert.equal(card.querySelector('[data-zrp-figure]').textContent, 'Ended');
    assert.ok(card.classList.contains('is-lapsed'));
    assert.ok(!card.classList.contains('is-live'));
    assert.equal(page.fetches.length, 1);
    assert.equal(page.fetches[0].url, 'http://localhost:8000/zrp/monitor/live?ids=' + ID);
    assert.equal(page.fetches[0].init.headers.Accept, 'application/json');
    await new Promise((resolve) => setImmediate(resolve));
    await new Promise((resolve) => setImmediate(resolve));
    assert.match(card.querySelector('[data-zrp-live-text]').textContent, /^The contract no longer confirms it \(expired\), checked at \d\d:\d\d:\d\d\./);
    assert.equal(card.querySelector('[data-zrp-badge]').textContent, 'Expired on chain');

    // It asks once: the next ticks change nothing.
    page.timers[0].fn();
    assert.equal(page.fetches.length, 1);
});

test('zrp-monitor.js: an active grant on the grants page gets a small ring in its empty slot', () => {
    const now = 1790000000;
    const { root, strip } = monitorPage(now - 86400, now + 86400, now);
    realm('zrp-monitor.js', root);
    const svg = strip.querySelector('[data-zrp-ring]').firstChild;
    assert.ok(svg && svg.classList.contains('zrp-ring-mini'));
    const arc = svg.children[1];
    assert.equal(arc.getAttribute('stroke-dasharray'), '50 100');
    assert.equal(svg.getAttribute('aria-label'), '1 day left');
});
