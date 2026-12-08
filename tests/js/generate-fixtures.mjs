// Generates the cross-language chain fixtures under tests/fixtures/canonical and tests/fixtures/merkle
// (CHAIN-ARCHITECTURE.md §3, §4, §8). Run once and commit the output; PHP (tests/Unit/Chain) and JS
// (tests/js/*.test.mjs) both read the same files.
//
//   node tests/js/generate-fixtures.mjs           write the fixture files
//   node tests/js/generate-fixtures.mjs --check   exit 1 if any committed fixture differs from a fresh run
//
// Expected values are computed here WITHOUT the code under test:
//   - canonical bytes: the RFC 8785 (JCS) reference construction, i.e. JSON.stringify for strings and
//     integers, and keys sorted with the default (UTF-16 code unit) sort. canonical.js escapes by hand
//     and the PHP canonicaliser has no JSON.stringify, so the fixtures check them independently;
//   - keccak256: the vendored js-sha3 0.9.3 (public/assets/js/vendor/sha3.min.js). The PHP Keccak is
//     a separate pure-PHP implementation, so the keccak fixtures cross-check the two;
//   - expected records: written out literally below (normalisations spelled out per case);
//   - Merkle: a plain recursive build plus an OpenZeppelin processProof port.
//   - UTF-8 validity and stored-text forms: WHATWG TextDecoder (fatal, BOM kept), which agrees with PCRE's
//     //u check on every 1–3 byte string and a structured 4-byte sweep (5.9 million inputs);
//   - manifest.json: sha256 and array lengths of every other fixture file, so neither suite can pass on a
//     truncated or edited fixture.
// Everything is deterministic: random-looking inputs come from a keccak counter stream, not Math.random.
// No npm dependencies (Node built-ins only).

import { createHash } from 'node:crypto';
import { createRequire } from 'node:module';
import { readFileSync, writeFileSync, mkdirSync, existsSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = join(here, '..', '..');
const require = createRequire(import.meta.url);
const sha3 = require(join(root, 'public', 'assets', 'js', 'vendor', 'sha3.min.js'));

const CHECK = process.argv.includes('--check');
const NEG_ZERO = '__NEGATIVE_ZERO_LITERAL__';

// ---------------------------------------------------------------- reference helpers

const enc = new TextEncoder();
const utf8 = (s) => enc.encode(s);
const k256 = (bytes) => '0x' + sha3.keccak256(bytes);
const hexToBytes = (hex) => Uint8Array.from(hex.replace(/^0x/, '').match(/../g) ?? [], (b) => parseInt(b, 16));
const bytesToHex = (bytes) => Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');

/** RFC 8785 reference: the construction the JCS spec itself describes. */
function jcs(value) {
    if (value === null || typeof value !== 'object') {
        return JSON.stringify(value);
    }
    if (Array.isArray(value)) {
        return '[' + value.map(jcs).join(',') + ']';
    }
    return '{' + Object.keys(value).sort().map((k) => JSON.stringify(k) + ':' + jcs(value[k])).join(',') + '}';
}

/** Deterministic byte stream: keccak256(label ‖ counter) blocks. */
function stream(label) {
    let counter = 0;
    let buf = new Uint8Array(0);
    return (n) => {
        while (buf.length < n) {
            const block = hexToBytes(k256(utf8(label + ':' + counter++)));
            const next = new Uint8Array(buf.length + block.length);
            next.set(buf);
            next.set(block, buf.length);
            buf = next;
        }
        const out = buf.slice(0, n);
        buf = buf.slice(n);
        return out;
    };
}

function uuidFrom(label) {
    const h = k256(utf8('potvms:fixture:uuid:' + label)).slice(2);
    // RFC 4122 v4 shape, like App\Core\Uuid::v4().
    const v = ((parseInt(h[16], 16) & 0x3) | 0x8).toString(16);
    return `${h.slice(0, 8)}-${h.slice(8, 12)}-4${h.slice(13, 16)}-${v}${h.slice(17, 20)}-${h.slice(20, 32)}`;
}

/** The upper-case spelling of a lowercase id (it must contain a hex letter, or the case would be vacuous). */
function upper(id) {
    if (id.toUpperCase() === id) {
        throw new Error('generator bug: ' + id + ' has no hex letter to upper-case');
    }
    return id.toUpperCase();
}

const saltFrom = (label) => k256(utf8('potvms:fixture:salt:' + label)).slice(2);
const tokenFrom = (label) => Buffer.from(hexToBytes(k256(utf8('potvms:fixture:token:' + label)))).toString('base64url');

// ---------------------------------------------------------------- tagged values and stored text

// Tagged fixture values (resolved by tests/Support/ChainFixtures.php untag and tests/js/helpers.mjs untag):
//   {"$bytes": "hex"}           a stored byte string: a PHP string, a Uint8Array in JS
//   {"$lone_surrogate": "d800"} that lone UTF-16 code unit: in JS the code unit, in PHP its WTF-8 bytes
//   "…{$lone_surrogate:dc00}…"  the same, inline in any string or object key
// Fixtures never put two surrogate tags side by side (in JS they would pair up).
const LONE = /\{\$lone_surrogate:([0-9a-f]{4})\}/g;
const lone = (cu) => `{$lone_surrogate:${cu}}`;
const wtf8Unit = (cu) => [0xe0 | (cu >> 12), 0x80 | ((cu >> 6) & 0x3f), 0x80 | (cu & 0x3f)];

/** The stored bytes a tagged fixture value stands for (PHP's view of it). */
function taggedBytes(value) {
    if (typeof value === 'string') {
        const out = [];
        let last = 0;
        for (const m of value.matchAll(LONE)) {
            out.push(...utf8(value.slice(last, m.index)), ...wtf8Unit(parseInt(m[1], 16)));
            last = m.index + m[0].length;
        }
        out.push(...utf8(value.slice(last)));
        return Uint8Array.from(out);
    }
    if (value.$bytes !== undefined) {
        return hexToBytes(value.$bytes);
    }
    return Uint8Array.from(wtf8Unit(parseInt(value.$lone_surrogate, 16)));
}

const strictUtf8 = new TextDecoder('utf-8', { fatal: true, ignoreBOM: true });

/** What an audit_entry "text" field commits for stored bytes: the string if UTF-8, else {bytes: hex}. */
function storedText(bytes) {
    try {
        return strictUtf8.decode(bytes);
    } catch {
        return { bytes: bytesToHex(bytes) };
    }
}

/** containers nested objects and arrays, alternating, outermost an object; innermost holds bottom. */
function nest(containers, bottom = 'bottom') {
    let value = bottom;
    for (let level = containers; level >= 1; level--) {
        value = level % 2 === 1 ? { d: value } : [value];
    }
    return value;
}

function arrays(count, bottom = 'bottom') {
    let value = bottom;
    for (let i = 0; i < count; i++) {
        value = [value];
    }
    return value;
}

// ---------------------------------------------------------------- keccak vectors

function keccakFixtures() {
    const vectors = [
        { name: 'empty string (CHAIN-ARCHITECTURE.md §3)', input_utf8: '' },
        { name: '"abc" (CHAIN-ARCHITECTURE.md §3)', input_utf8: 'abc' },
        { name: 'pangram', input_utf8: 'The quick brown fox jumps over the lazy dog' },
        { name: 'pangram with full stop', input_utf8: 'The quick brown fox jumps over the lazy dog.' },
        { name: 'multi-byte UTF-8: Shona orthography and an em dash', input_utf8: 'Nyasha Mùtasa — Ʋambe, Chiŋono, ɓaba, ɗama (Harare)' },
        { name: 'multi-byte UTF-8: 4-byte code point', input_utf8: '\u{1D413}endai Moyo' },
        { name: 'multi-byte UTF-8: NFD combining grave', input_utf8: 'Mu\u0300tasa' },
        { name: 'a canonical record prefix', input_utf8: '{"t":"property","v":1}' },
    ];
    const next = stream('potvms:fixture:keccak-boundaries');
    for (const len of [1, 55, 56, 64, 127, 128, 135, 136, 137, 200, 271, 272, 273, 407, 408, 409]) {
        vectors.push({ name: `${len} bytes (rate is 136)`, input_hex: bytesToHex(next(len)) });
    }
    for (const v of vectors) {
        const bytes = v.input_utf8 !== undefined ? utf8(v.input_utf8) : hexToBytes(v.input_hex);
        v.length = bytes.length;
        v.keccak256 = k256(bytes);
    }
    const generated = [
        { name: '1 MiB: byte i is i mod 251', generate: { pattern: 'mod251', length: 1048576 } },
        { name: 'one million ASCII "a"', generate: { pattern: 'a', length: 1000000 } },
        { name: '2 KiB record-sized input: byte i is i mod 251', generate: { pattern: 'mod251', length: 2048 } },
    ];
    for (const g of generated) {
        g.keccak256 = k256(generateBytes(g.generate));
    }
    return {
        description: 'Keccak-256 (original Keccak, 0x01 padding; NOT NIST SHA3-256). Expected values from js-sha3 0.9.3. '
            + 'input_utf8 is hashed as UTF-8 bytes, input_hex as raw bytes; generate.pattern "mod251" means byte i = i % 251, '
            + '"a" means that many 0x61 bytes.',
        vectors,
        generated,
    };
}

function generateBytes({ pattern, length }) {
    const out = new Uint8Array(length);
    for (let i = 0; i < length; i++) {
        out[i] = pattern === 'mod251' ? i % 251 : 0x61;
    }
    return out;
}

function keccakRandomFixtures() {
    const next = stream('potvms:fixture:keccak-random');
    const cases = [];
    for (let i = 0; i < 200; i++) {
        const [hi, lo] = next(2);
        const len = ((hi << 8) | lo) % 700;
        const bytes = next(len);
        cases.push({ length: len, input_hex: bytesToHex(bytes), keccak256: k256(bytes) });
    }
    return {
        description: '200 pseudo-random inputs (0..699 bytes, keccak counter stream) hashed with js-sha3 0.9.3 keccak256; '
            + 'the PHP Keccak must reproduce every one.',
        cases,
    };
}

// ---------------------------------------------------------------- generic RCS-1 cases

function genericFixtures() {
    const allControls = Array.from({ length: 0x20 }, (_, i) => String.fromCharCode(i)).join('') + '\u007f';
    const cases = [
        ['empty object', {}],
        ['flat strings, keys out of order', { b: '2', a: '1', c: '3' }],
        ['key-order traps: case, digits, underscore, prefixes', { a: 1, B: 2, aa: 3, a_b: 4, A: 5, _: 6, a0: 7, Z: 8, 0: 9, 10: 10, 9: 11 }],
        ['key-order trap: prefixes sort before extensions', { abcd: 4, abc: 3, ab: 2, a: 1 }],
        ['key-order trap: UTF-16 code units, not UTF-8 bytes (non-BMP before U+E000)', { '\uff71': 1, '\u{1D400}': 2, '\ue000': 3, z: 4, 'é': 5 }],
        ['key-order trap: accented and plain letters', { 'É': 1, e: 2, E: 3, 'é': 4 }],
        ['keys containing quote, backslash and newline are escaped and sorted by raw code unit', { 'a"b': 1, 'a\\b': 2, 'a\nb': 3 }],
        ['empty key and empty string value', { '': '', a: '' }],
        ['explicit nulls are kept', { a: null, b: [null, null], c: { d: null } }],
        ['booleans', { t: true, f: false }],
        ['integer edges within ±(2^53−1)', { max: 9007199254740991, min: -9007199254740991, zero: 0, one: 1, neg: -1, big: 1234567890123 }],
        ['negative zero is written as 0', { nz: NEG_ZERO }],
        ['negative zero inside an array', { list: [NEG_ZERO, 0, 9007199254740991, -9007199254740991] }],
        ['quotes and backslashes', { q: 'say "hi"', bs: 'C:\\path\\to', mix: '\\"\\' }],
        ['every C0 control character plus DEL', { s: allControls }],
        ['short escapes one by one', { b: '\b', f: '\f', n: '\n', r: '\r', t: '\t' }],
        ['forward slash is not escaped', { url: 'https://potvms.test/verify/abc/def' }],
        ['non-ASCII is not escaped: Shona and Ndebele names', { name: 'Nyasha Mùtasa', city: 'Chitungwiza', ndebele: 'Sipho Ndlovu-Ncube' }],
        ['historic Shona orthography letters', { letters: 'Ʋ ʋ ŋ Ŋ ɓ ɗ ȿ ʃ ʒ', surname: 'Chiŋono' }],
        ['typographic quotes and dashes are not escaped', { note: 'Ngiyabonga — “quoted” ‘single’ … Bulawayo' }],
        ['U+2028 and U+2029 are not escaped (JCS, unlike json_encode)', { ls: 'line\u2028separator', ps: 'para\u2029separator' }],
        ['zero-width characters and BOM are not escaped', { zw: 'a\u200bb\u200dc\ufeffd' }],
        ['4-byte code point in a value', { name: '\u{1D413}endai' }],
        ['NFC composed ù (U+00F9) is not normalised', { name: 'Mùtasa' }],
        ['NFD u + combining grave is not normalised (hashes differently from NFC)', { name: 'Mu\u0300tasa' }],
        ['whitespace inside strings is preserved', { s: '  leading and trailing  ', tab: 'a\tb', nbsp: 'a\u00a0b' }],
        ['strings that look like other JSON types', { n: 'null', t: 'true', num: '0123', neg: '-0', f: '1.5' }],
        ['nested objects and arrays', { outer: { z: { b: 1, a: [{ d: 4, c: 3 }] }, a: [] } }],
        ['arrays keep their order', { list: [3, 1, 2, 'b', 'a', null, true, false] }],
        ['empty array and empty object nested', { arr: [], obj: {} }],
        ['arrays of arrays', { m: [[1, 2], [3, [4, []]], [{}]] }],
        ['ten levels of nesting', { l1: { l2: { l3: { l4: { l5: { l6: { l7: { l8: { l9: { l10: 'deep' } } } } } } } } } }],
        ['maximum depth: 64 nested objects and arrays, the top level included', nest(64)],
        ['maximum depth: the top-level object and 63 nested arrays', { a: arrays(63) }],
        ['an object whose keys look like list indexes stays an object (PHP: decode as \\stdClass, never assoc)', { x: { 0: 'a', 1: 'b' }, y: [] }],
        ['a top-level object whose only key is "0"', { 0: 'a' }],
        ['record-shaped object with every value type', {
            t: 'example', v: 1, id: '3f0c2d9e-8a41-4b7e-9d15-6c2f0e7a1b34', count: 42, ok: true,
            note: null, tags: ['harare', 'avondale'], nested: { k: 'v' },
        }],
    ];
    return {
        description: 'RCS-1 canonical serialisation cases (CHAIN-ARCHITECTURE.md §3). input is the JSON object; canonical is the exact '
            + 'UTF-8 text the canonicaliser must produce; keccak256 is keccak256 of those bytes. Objects decode as objects in both '
            + 'languages (PHP: json_decode without assoc, so {} stays an object).',
        cases: cases.map(([name, input]) => {
            const real = JSON.parse(JSON.stringify(input).replaceAll(`"${NEG_ZERO}"`, '-0'));
            const canonical = jcs(real);
            return { name, input, canonical, keccak256: k256(utf8(canonical)) };
        }),
    };
}

// ---------------------------------------------------------------- schema records (§4)

const ID = {
    avondale: uuidFrom('property:avondale'),
    belvedere: uuidFrom('property:belvedere'),
    hillside: uuidFrom('property:hillside'),
    kopje: uuidFrom('institution:kopje'),
    chipo: uuidFrom('institution:chipo'),
    cbz: uuidFrom('institution:cbz'),
    zrp: uuidFrom('institution:zrp'),
    oversight: uuidFrom('institution:oversight'),
    flat2: uuidFrom('unit:belvedere:flat-2'),
    tendai: uuidFrom('tenant:tendai'),
    farai: uuidFrom('tenant:farai'),
    tenancyA: uuidFrom('tenancy:avondale'),
    tenancyB: uuidFrom('tenancy:belvedere:flat-2'),
    tenancyC: uuidFrom('tenancy:hillside:invited'),
    certA: uuidFrom('certificate:avondale'),
    certB: uuidFrom('certificate:belvedere'),
    officer: uuidFrom('user:officer@zrp'),
    admin: uuidFrom('user:admin'),
    zrpReq1: uuidFrom('zrp:request:1'),
    zrpReq2: uuidFrom('zrp:request:2'),
    audit1: uuidFrom('audit:1'),
    audit2: uuidFrom('audit:2'),
    audit3: uuidFrom('audit:3'),
    verifier: uuidFrom('user:verifier@cbz'),
};

/**
 * An audit_entry case whose fields may hold tagged stored bytes: the expected record commits each tagged
 * or string text value as storedText(its bytes); an already-encoded {bytes} value is expected unchanged.
 */
function storedAudit(name, fields) {
    const overrides = {};
    for (const [key, value] of Object.entries(fields)) {
        const tagged = value !== null && typeof value === 'object' && (value.$bytes !== undefined || value.$lone_surrogate !== undefined);
        if (tagged || (typeof value === 'string' && key !== 'created_at' && value.search(LONE) !== -1)) {
            overrides[key] = storedText(taggedBytes(value));
        }
    }
    return [name, 'audit_entry', fields, null, overrides];
}

// Schema versions (§18): every type is v1 except zrp_request, v2 since it commits the subjects it covers.
const SCHEMA_VERSIONS = { zrp_request: 2 };

function recordCases() {
    // [name, type, builder fields, salt label or null, expected record without t/v/salt]
    const cases = [
        ['property: Avondale house, single occupancy', 'property', {
            id: ID.avondale, stand: 'STAND 4521 AVONDALE', address: '14 King George Road, Avondale', city: 'Harare',
            locality: 'Avondale', property_type: 'residential', occupancy_type: 'single', managed_by: ID.kopje,
        }, 'property:avondale', null],
        ['property: multi-occupancy block, stand typed messily is normalised', 'property', {
            id: ID.belvedere, stand: '  stand 889\t belvedere ', address: '3 Tongogara Avenue, Belvedere', city: 'Harare',
            locality: 'Belvedere', property_type: 'residential', occupancy_type: 'multi', managed_by: ID.kopje,
        }, 'property:belvedere', { stand: 'STAND 889 BELVEDERE' }],
        ['property: Bulawayo commercial, null locality, quotes in the address', 'property', {
            id: ID.hillside, stand: 'Stand 12 Hillside', address: 'Shop 4, "Fife Street Arcade", 9th Avenue', city: 'Bulawayo',
            locality: null, property_type: 'commercial', occupancy_type: 'single', managed_by: ID.chipo,
        }, 'property:hillside', { stand: 'STAND 12 HILLSIDE' }],
        ['tenancy: whole property, open-ended', 'tenancy', {
            id: ID.tenancyA, reference: 'TN-7K3Q-9XPA', property_id: ID.avondale, unit_id: null, tenant_profile_id: ID.tendai,
            landlord_institution_id: ID.kopje, start_date: '2025-03-01', end_date: null,
        }, 'tenancy:avondale', null],
        ['tenancy: a unit, fixed term', 'tenancy', {
            id: ID.tenancyB, reference: 'TN-4MNB-2WQZ', property_id: ID.belvedere, unit_id: ID.flat2, tenant_profile_id: ID.farai,
            landlord_institution_id: ID.kopje, start_date: '2026-01-01', end_date: '2026-12-31',
        }, 'tenancy:belvedere', null],
        ['tenancy: invited tenant not yet registered (null profile)', 'tenancy', {
            id: ID.tenancyC, reference: 'TN-8HJK-3LMN', property_id: ID.hillside, unit_id: null, tenant_profile_id: null,
            landlord_institution_id: ID.chipo, start_date: '2026-10-01', end_date: '2027-09-30',
        }, 'tenancy:hillside', null],
        ['certificate: address disclosed, whole property', 'certificate', {
            id: ID.certA, reference: 'POR-2026-7K3Q9X', tenancy_id: ID.tenancyA, tenant_profile_id: ID.tendai,
            holder_name: 'Tendai Moyo', certified_address: '14 King George Road, Avondale', certified_city: 'Harare',
            certified_unit_label: null, disclose_address: true, issued_at: '2026-09-01 09:15:00', expires_at: '2026-11-30 09:15:00',
        }, 'certificate:avondale', null],
        ['certificate: address withheld (0 from the DB becomes false), unit label, diacritics in the name', 'certificate', {
            id: ID.certB, reference: 'POR-2026-4MNB2W', tenancy_id: ID.tenancyB, tenant_profile_id: ID.farai,
            holder_name: 'Farai Mazarura-Chiŋono', certified_address: '3 Tongogara Avenue, Belvedere', certified_city: 'Harare',
            certified_unit_label: 'Flat 2', disclose_address: 0, issued_at: '2026-02-14 16:40:05', expires_at: '2026-05-15 16:40:05',
        }, 'certificate:belvedere', { disclose_address: false }],
        ['certificate: "1" string from PDO becomes true; NFD name kept as stored', 'certificate', {
            id: ID.certA, reference: 'POR-2026-9QWE3R', tenancy_id: ID.tenancyA, tenant_profile_id: ID.tendai,
            holder_name: 'Nyasha Mu\u0300tasa', certified_address: 'Stand 4521, King George Road', certified_city: 'Harare',
            certified_unit_label: 'Cottage A', disclose_address: '1', issued_at: '2026-09-26 00:00:00', expires_at: '2026-12-25 23:59:59',
        }, 'certificate:nfd', { disclose_address: true }],
        ['zrp_request: scope given as the stored comma list, unsorted', 'zrp_request', {
            id: ID.zrpReq1, reference: 'IA-2026-7K3Q9X', officer_user_id: ID.officer, institution_id: ID.zrp,
            docket_reference: 'CR 123/09/2026 Harare Central',
            lawful_purpose: 'Locate a witness to an armed robbery at "Copacabana" rank — statement required under s.26.',
            requested_scope: 'tenancy_history,identity_summary,current_residence', requested_expires_at: '2026-10-10 17:00:00',
            subjects: ['passport:DN482913', 'national_id:63123456A42'],
        }, 'zrp:1', {
            requested_scope: ['current_residence', 'identity_summary', 'tenancy_history'],
            subjects: ['national_id:63123456A42', 'passport:DN482913'],
        }],
        ['zrp_request: scope as a list with a duplicate, purpose with a newline', 'zrp_request', {
            id: ID.zrpReq2, reference: 'IA-2026-2WQZ4M', officer_user_id: ID.officer, institution_id: ID.zrp,
            docket_reference: 'CR 88/08/2026 Mbare',
            lawful_purpose: 'Serve summons on a suspect in a fraud case.\nCurrent address only; no history needed.',
            requested_scope: ['current_residence', 'current_residence'], requested_expires_at: '2026-09-30 08:00:00',
            subjects: [],
        }, 'zrp:2', { requested_scope: ['current_residence'] }],
        ['institution: bank at confirmation level', 'institution', {
            id: ID.cbz, code: 'CBZ', type: 'bank', access_level: 'confirmation',
        }, 'institution:cbz', null],
        ['institution: ZRP at investigative level', 'institution', {
            id: ID.zrp, code: 'ZRP-HQ', type: 'zrp', access_level: 'investigative',
        }, 'institution:zrp', null],
        ['institution: oversight body', 'institution', {
            id: ID.oversight, code: 'OVS', type: 'audit_body', access_level: 'oversight',
        }, 'institution:oversight', null],
        ['institution: individual landlord (no access level)', 'institution', {
            id: ID.chipo, code: 'IL-CHIPO', type: 'individual_landlord', access_level: 'none',
        }, 'institution:chipo', null],
        ['audit_entry: signed-in action with a JSON context string as stored', 'audit_entry', {
            id: ID.audit1, actor_user_id: ID.admin, actor_institution_id: null, actor_role: 'platform_admin',
            action: 'property.endorse', subject_type: 'property', subject_id: ID.avondale, outcome: 'success', purpose: null,
            query_digest: null, ip_address: '192.168.1.20', user_agent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Firefox/131.0',
            context: '{"reason_length":42,"reason_digest":"9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08"}',
            created_at: '2026-09-26 10:15:02.123456',
        }, null, null],
        ['audit_entry: anonymous public verification (no actor, no IP, no user agent)', 'audit_entry', {
            id: ID.audit2, actor_user_id: null, actor_institution_id: null, actor_role: 'anonymous',
            action: 'certificate.public_verify', subject_type: 'certificate', subject_id: ID.certA, outcome: 'success',
            purpose: null, query_digest: 'b5bb9d8014a0f9b1d61e21e796d78dccdf1352f23cd32812f4850b878ae4944c', ip_address: null,
            user_agent: null, context: null, created_at: '2026-09-26 10:15:02.000000',
        }, null, null],
        ['audit_entry: institution verifier, IPv6, escaped unicode inside the stored context', 'audit_entry', {
            id: ID.audit3, actor_user_id: ID.verifier, actor_institution_id: ID.cbz, actor_role: 'institution.verifier',
            action: 'verification.confirm', subject_type: 'certificate', subject_id: 'POR-2026-7K3Q9X', outcome: 'no_match',
            purpose: 'Account opening — KYC address check', query_digest: '2c26b46b68ffc68ff99b453c1d30413413422d706483bfa0f98a5e886266e7ae',
            ip_address: '2001:db8::7334', user_agent: '',
            context: '{"level":2,"note":"caf\\u00e9 \\"quoted\\"","path":"\\/verify"}', created_at: '2026-01-31 23:59:59.999999',
        }, null, null],
        // Review finding 1: a raw-socket POST /login with no CSRF token and "User-Agent: Mozilla/5.0 <ED A0 80>
        // probe-8841" returned 419 and left this row; MariaDB utf8mb4 stores the surrogate bytes verbatim.
        storedAudit('audit_entry: CSRF rejection whose User-Agent holds a lone surrogate as MariaDB stores it (ED A0 80), committed losslessly as {"bytes": hex}', {
            id: uuidFrom('audit:csrf'), actor_user_id: null, actor_institution_id: null, actor_role: 'anonymous',
            action: 'security.csrf_rejected', subject_type: null, subject_id: null, outcome: 'denied', purpose: null,
            query_digest: null, ip_address: '203.0.113.50', user_agent: `Mozilla/5.0 ${lone('d800')} probe-8841`,
            context: '{"method":"POST","path":"/login"}', created_at: '2026-09-26 11:02:13.402117',
        }),
        storedAudit('audit_entry: other stored bytes that are not UTF-8 (a CESU-8 surrogate pair, a lone low surrogate) given as raw bytes', {
            id: uuidFrom('audit:cesu'), actor_user_id: ID.verifier, actor_institution_id: ID.cbz, actor_role: 'institution.verifier',
            action: 'verification.confirm', subject_type: 'certificate',
            subject_id: { $bytes: bytesToHex(utf8('POR-2026-')) + 'edb080' }, outcome: 'no_match',
            purpose: { $bytes: bytesToHex(utf8('KYC check ')) + 'eda0bdedb880' },
            query_digest: '2c26b46b68ffc68ff99b453c1d30413413422d706483bfa0f98a5e886266e7ae', ip_address: '10.0.0.7',
            user_agent: 'Mozilla/5.0', context: null, created_at: '2026-09-26 11:05:00.000001',
        }),
        storedAudit('audit_entry: raw stored bytes that are valid UTF-8 (NUL, astral, BOM) are committed as a plain string', {
            id: uuidFrom('audit:valid-bytes'), actor_user_id: ID.admin, actor_institution_id: null, actor_role: 'platform_admin',
            action: 'system.health.view', subject_type: null, subject_id: null, outcome: 'success', purpose: null, query_digest: null,
            ip_address: '::1', user_agent: { $bytes: bytesToHex(utf8('Mùtasa-Agent/1.0 \u{1D413}\u0000﻿')) },
            context: { $bytes: bytesToHex(utf8('{"encryption_ok":true}')) }, created_at: '2026-09-26 11:06:00.500000',
        }),
        storedAudit('audit_entry: an already-encoded {"bytes"} value passes through the builder unchanged', {
            id: uuidFrom('audit:encoded'), actor_user_id: null, actor_institution_id: null, actor_role: 'anonymous',
            action: 'security.throttled', subject_type: null, subject_id: null, outcome: 'denied', purpose: null, query_digest: null,
            ip_address: '198.51.100.4', user_agent: { bytes: 'eda080' }, context: null, created_at: '2026-09-26 11:07:59.999999',
        }),
    ];

    return cases.map(([name, type, fields, saltLabel, overrides]) => {
        const salt = saltLabel === null ? null : saltFrom(saltLabel);
        const record = { t: type, v: SCHEMA_VERSIONS[type] ?? 1, ...fields, ...(overrides ?? {}) };
        if (salt !== null) {
            record.salt = salt;
        }
        const canonical = jcs(record);
        return { name, type, fields, salt, record, canonical, keccak256: k256(utf8(canonical)) };
    });
}

function recordFixtures() {
    return {
        description: 'Schema records (CHAIN-ARCHITECTURE.md §4; v1, and zrp_request v2 with subjects, §18). fields is what the caller passes to the builder '
            + '(forProperty, forTenancy, forCertificate, forZrpRequest, forInstitution, forAuditEntry) together with salt '
            + '(null for audit_entry); record is the exact record the builder must return (with t, v and salt), canonical its RCS-1 text '
            + 'and keccak256 the commitment. fields may hold tagged stored bytes (see reject.json), resolved before the call: '
            + '{"$bytes": hex} is a PHP byte string or a JS Uint8Array, and {$lone_surrogate:xxxx} inline is that code unit in JS '
            + 'and its WTF-8 bytes in PHP. Every audit_entry field but created_at is "text": valid UTF-8 is committed as a string, '
            + 'other stored bytes as {"bytes": "<lowercase hex>"}.',
        cases: recordCases(),
    };
}

// ---------------------------------------------------------------- rejections

function rejectFixtures() {
    const good = Object.fromEntries(recordCases().map((c) => [c.name, c]));
    const avondale = good['property: Avondale house, single occupancy'];
    const tenancy = good['tenancy: whole property, open-ended'];
    const cert = good['certificate: address disclosed, whole property'];
    const zrp = good['zrp_request: scope given as the stored comma list, unsorted'];
    const audit = good['audit_entry: signed-in action with a JSON context string as stored'];
    const inst = good['institution: bank at confirmation level'];
    const without = (obj, key) => Object.fromEntries(Object.entries(obj).filter(([k]) => k !== key));
    const build = (c, fields, salt = c.salt) => ({ type: c.type, fields, salt });

    const cases = [
        { name: 'fraction 1.5', input: { x: 1.5 }, error: 'float' },
        { name: 'fraction 0.1 nested in an array', input: { list: [1, 0.1] }, error: 'float' },
        { name: 'tiny exponent 1e-7', input: { x: 1e-7 }, error: 'float' },
        { name: 'overflow to infinity (1e400)', input_json: '{"x":1e400}', error: 'float' },
        { name: 'integer 2^53 is one past the safe range', input: { x: 9007199254740992 }, error: 'int_range' },
        { name: 'integer -2^53', input: { x: -9007199254740992 }, error: 'int_range' },
        { name: 'PHP_INT_MAX', input_json: '{"x":9223372036854775807}', error: 'int_range' },
        { name: 'integral 1e20 beyond the safe range', input_json: '{"x":100000000000000000000}', error: 'int_range' },
        {
            name: 'whole float 1.0', input_json: '{"x":1.0}', error: 'float', only: 'php',
            why: 'A PHP float is rejected even when whole. JS numbers carry no int/float distinction (JSON.parse("1.0") === 1), so JS sees the integer 1.',
        },
        {
            name: 'float negative zero -0.0', input_json: '{"x":-0.0}', error: 'float', only: 'php',
            why: 'PHP float -0.0 is a float; in JS it is the number -0, which is a safe integer written as 0.',
        },
        { name: 'top level is an array', input: [1, 2], error: 'not_object' },
        { name: 'top level is a string', input: 'record', error: 'not_object' },
        { name: 'top level is null', input: null, error: 'not_object' },
        { name: 'lone high surrogate U+D800 in a value', input: { name: { $lone_surrogate: 'd800' } }, error: 'utf8' },
        { name: 'lone low surrogate U+DC00 inside a nested array', input: { list: ['ok', { $lone_surrogate: 'dc00' }] }, error: 'utf8' },
        { name: 'invalid UTF-8: overlong encoding of "/"', input: { s: { $bytes: 'c0af' } }, error: 'utf8', only: 'php', why: 'JS strings cannot hold invalid UTF-8.' },
        { name: 'invalid UTF-8: stray continuation byte', input: { s: { $bytes: '4180' } }, error: 'utf8', only: 'php', why: 'JS strings cannot hold invalid UTF-8.' },
        { name: 'invalid UTF-8: truncated sequence', input: { s: { $bytes: 'e282' } }, error: 'utf8', only: 'php', why: 'JS strings cannot hold invalid UTF-8.' },
        { name: 'invalid UTF-8: beyond U+10FFFF', input: { s: { $bytes: 'f4908080' } }, error: 'utf8', only: 'php', why: 'JS strings cannot hold invalid UTF-8.' },
        { name: 'invalid UTF-8: byte 0xFF', input: { s: { $bytes: '48ff' } }, error: 'utf8', only: 'php', why: 'JS strings cannot hold invalid UTF-8.' },
        { name: 'Latin-1 bytes passed as a string (Mù as ISO-8859-1)', input: { s: { $bytes: '4df9' } }, error: 'utf8', only: 'php', why: 'JS strings cannot hold invalid UTF-8.' },

        { name: 'builder: missing field (property without city)', build: build(avondale, without(avondale.fields, 'city')), error: 'missing_field' },
        { name: 'builder: unknown field (status is not committed)', build: build(tenancy, { ...tenancy.fields, status: 'active' }), error: 'unknown_field' },
        { name: 'builder: t passed as a field', build: build(inst, { ...inst.fields, t: 'institution' }), error: 'unknown_field' },
        { name: 'builder: salt passed as a field', build: build(inst, { ...inst.fields, salt: inst.salt }), error: 'unknown_field' },
        { name: 'builder: HMAC lookup hash is never committed', build: build(zrp, { ...zrp.fields, docket_reference_hash: 'ab'.repeat(32) }), error: 'unknown_field' },
        { name: 'builder: salt in upper-case hex', build: build(inst, inst.fields, inst.salt.toUpperCase()), error: 'salt' },
        { name: 'builder: salt one hex digit short', build: build(inst, inst.fields, inst.salt.slice(1)), error: 'salt' },
        { name: 'builder: salted type without a salt', build: build(inst, inst.fields, null), error: 'salt' },
        { name: 'builder: unsalted type given a salt', build: build(audit, audit.fields, saltFrom('audit')), error: 'salt' },
        { name: 'builder: id is not a UUID', build: build(avondale, { ...avondale.fields, id: 'prop-1' }), error: 'field_type' },
        { name: 'builder: required string is null', build: build(avondale, { ...avondale.fields, address: null }), error: 'field_type' },
        { name: 'builder: reference is a number', build: build(tenancy, { ...tenancy.fields, reference: 42 }), error: 'field_type' },
        { name: 'builder: date with slashes', build: build(tenancy, { ...tenancy.fields, start_date: '2026/09/01' }), error: 'field_type' },
        { name: 'builder: impossible date 2026-02-29', build: build(tenancy, { ...tenancy.fields, end_date: '2026-02-29' }), error: 'field_type' },
        { name: 'builder: datetime in ISO T form', build: build(cert, { ...cert.fields, issued_at: '2026-09-01T09:15:00' }), error: 'field_type' },
        { name: 'builder: datetime hour 24', build: build(cert, { ...cert.fields, expires_at: '2026-11-30 24:00:00' }), error: 'field_type' },
        { name: 'builder: disclose_address "yes"', build: build(cert, { ...cert.fields, disclose_address: 'yes' }), error: 'field_type' },
        { name: 'builder: disclose_address 2', build: build(cert, { ...cert.fields, disclose_address: 2 }), error: 'field_type' },
        { name: 'builder: unknown ZRP scope', build: build(zrp, { ...zrp.fields, requested_scope: ['identity_summary', 'everything'] }), error: 'field_type' },
        { name: 'builder: empty ZRP scope', build: build(zrp, { ...zrp.fields, requested_scope: '' }), error: 'field_type' },
        // §18: the subjects a ZRP request covers are committed as normalised identifiers with their kind.
        { name: 'builder: ZRP subject without its identifier kind', build: build(zrp, { ...zrp.fields, subjects: ['63123456A42'] }), error: 'field_type' },
        { name: 'builder: ZRP subject not normalised (spaces, lower case)', build: build(zrp, { ...zrp.fields, subjects: ['national_id:63-123456 a 42'] }), error: 'field_type' },
        { name: 'builder: ZRP subjects as a comma string', build: build(zrp, { ...zrp.fields, subjects: 'national_id:63123456A42' }), error: 'field_type' },
        { name: 'builder: ZRP subjects missing (a v1 request)', build: build(zrp, without(zrp.fields, 'subjects')), error: 'missing_field' },
        { name: 'builder: stand that is only whitespace', build: build(avondale, { ...avondale.fields, stand: ' \t ' }), error: 'field_type' },
        { name: 'builder: audit created_at without microseconds', build: build(audit, { ...audit.fields, created_at: '2026-09-26 10:15:02' }), error: 'field_type' },

        { name: 'record: unknown type', validate: { ...inst.record, t: 'lease' }, error: 'schema_type' },
        { name: 'record: missing t', validate: without(inst.record, 't'), error: 'schema_type' },
        { name: 'record: version 2', validate: { ...inst.record, v: 2 }, error: 'schema_version' },
        { name: 'record: version as a string', validate: { ...inst.record, v: '1' }, error: 'schema_version' },
        { name: 'record: missing v', validate: without(inst.record, 'v'), error: 'schema_version' },
        { name: 'record: salted type without salt', validate: without(tenancy.record, 'salt'), error: 'salt' },
        { name: 'record: audit_entry carrying a salt', validate: { ...audit.record, salt: saltFrom('audit') }, error: 'salt' },
        { name: 'record: extra field', validate: { ...cert.record, status: 'valid' }, error: 'unknown_field' },
        { name: 'record: missing field', validate: without(cert.record, 'holder_name'), error: 'missing_field' },
        { name: 'record: stand not in normalised form', validate: { ...avondale.record, stand: 'stand 4521 avondale' }, error: 'field_type' },
        { name: 'record: scope list not sorted', validate: { ...zrp.record, requested_scope: ['tenancy_history', 'identity_summary'] }, error: 'field_type' },
        { name: 'record: scope as a comma string', validate: { ...zrp.record, requested_scope: 'identity_summary' }, error: 'field_type' },
        { name: 'record: subjects not sorted', validate: { ...zrp.record, subjects: ['passport:DN482913', 'national_id:63123456A42'] }, error: 'field_type' },
        { name: 'record: subjects with a duplicate', validate: { ...zrp.record, subjects: ['national_id:63123456A42', 'national_id:63123456A42'] }, error: 'field_type' },
        { name: 'record: zrp_request at version 1 (subjects need v2)', validate: { ...zrp.record, v: 1 }, error: 'schema_version' },
        { name: 'record: disclose_address as 1 (builders coerce, records must be exact)', validate: { ...cert.record, disclose_address: 1 }, error: 'field_type' },

        // Review finding 2: several faults in one input report the same reason in both languages.
        { name: 'two faults: an ill-formed key is reported before a float under an earlier key', input: { a: 1.5, [`b${lone('dc00')}`]: 1 }, error: 'utf8' },
        { name: 'two faults: an ill-formed key is reported before an unsafe integer', input: { a: 9007199254740992, [`z${lone('d800')}`]: null }, error: 'utf8' },
        { name: 'two faults: values are checked in canonical key order, not insertion order', input: { b: 9007199254740992, a: 1.5 }, error: 'float' },
        { name: 'two faults on two levels: an ill-formed nested key under an earlier key wins', input: { a: { [`k${lone('dc00')}`]: 1 }, b: 1.5 }, error: 'utf8' },
        { name: 'two faults on two levels: a float under an earlier key beats a later nested ill-formed key', input: { a: 1.5, b: { [`k${lone('dc00')}`]: 1 } }, error: 'float' },

        // Review finding 7: a nesting limit both languages enforce (JS used to overflow its stack).
        { name: 'depth: 65 nested objects and arrays', input: nest(65), error: 'depth' },
        { name: 'depth: the top-level object and 64 nested arrays', input: { a: arrays(64) }, error: 'depth' },
        { name: 'depth is checked on entering a container, before a float at the bottom', input: nest(65, 1.5), error: 'depth' },
        { name: 'depth: a float under an earlier key is reported before a too-deep later value', input: { a: 1.5, b: nest(64) }, error: 'float' },

        // Review finding 6: ids are lowercase, as stored; MySQL matches CHAR(36) ids without case.
        { name: 'builder: upper-case UUID id', build: build(avondale, { ...avondale.fields, id: upper(avondale.fields.id) }), error: 'field_type' },
        { name: 'record: upper-case property_id', validate: { ...tenancy.record, property_id: upper(tenancy.record.property_id) }, error: 'field_type' },

        // Review finding 1: the {"bytes"} form of stored audit bytes has exactly one spelling, and only there.
        { name: 'record: {"bytes"} holding valid UTF-8 must be a plain string (one form per value)', validate: { ...audit.record, user_agent: { bytes: bytesToHex(utf8('Mozilla/5.0 \u{1D413}')) } }, error: 'field_type' },
        { name: 'record: {"bytes"} holding a NUL byte (valid UTF-8)', validate: { ...audit.record, context: { bytes: '00' } }, error: 'field_type' },
        { name: 'record: {"bytes"} in upper-case hex', validate: { ...audit.record, user_agent: { bytes: 'EDA080' } }, error: 'field_type' },
        { name: 'record: {"bytes"} empty', validate: { ...audit.record, user_agent: { bytes: '' } }, error: 'field_type' },
        { name: 'record: {"bytes"} with an odd number of hex digits', validate: { ...audit.record, user_agent: { bytes: 'eda08' } }, error: 'field_type' },
        { name: 'record: {"bytes"} with a second member', validate: { ...audit.record, user_agent: { bytes: 'eda080', note: 'x' } }, error: 'field_type' },
        { name: 'record: {"bytes"} as a list', validate: { ...audit.record, user_agent: ['eda080'] }, error: 'field_type' },
        { name: 'record: audit created_at never takes {"bytes"}', validate: { ...audit.record, created_at: { bytes: 'eda080' } }, error: 'field_type' },
        { name: 'record: salted records never take {"bytes"}', validate: { ...avondale.record, address: { bytes: 'eda080' } }, error: 'field_type' },
        { name: 'record: an unencoded lone surrogate in an audit value (only the builder encodes)', validate: { ...audit.record, user_agent: `Mozilla/5.0 ${lone('d800')} probe` }, error: 'utf8' },
        { name: 'builder: an encoded {"bytes"} holding valid UTF-8 is not re-decoded', build: build(audit, { ...audit.fields, user_agent: { bytes: bytesToHex(utf8('Mozilla')) } }), error: 'field_type' },
        { name: 'builder: a salted record with a lone surrogate is refused (it must be corrected before anchoring)', build: build(avondale, { ...avondale.fields, address: `14 King George ${lone('d800')} Road` }), error: 'utf8' },
        {
            name: 'builder: a salted record with bytes that are not UTF-8 is refused', build: build(avondale, { ...avondale.fields, city: { $bytes: '4861726172ff' } }),
            error: 'utf8', only: 'php', why: 'Salted builders take strings; JS strings cannot hold these bytes (a Uint8Array there is a field_type error).',
        },
    ];
    return {
        description: 'Inputs the canonicaliser must refuse, with the error reason both languages report. input: canonicalise(input). '
            + 'input_json: decode this JSON text natively, then canonicalise. build: call the builder for type with fields and salt. '
            + 'validate: validate(record) / canonicaliseRecord(record). only: the case applies to that language alone (why says why). '
            + 'Tagged values, resolved in input, build.fields and validate before the call: {"$lone_surrogate": "d800"} is that UTF-16 '
            + 'code unit in JS and its WTF-8 bytes (ED A0 80) in PHP, and {$lone_surrogate:d800} is the same inline in any string or '
            + 'object key; {"$bytes": "hex"} is a PHP byte string (a Uint8Array in JS). With several faults in one input the reason is '
            + 'the first met: on entering an object or array its depth, then all keys of that object, then values in canonical key order.',
        cases,
    };
}

// ---------------------------------------------------------------- UTF-8 validity (stored audit bytes)

function utf8Fixtures() {
    const labelled = [
        ['c280', 'U+0080, the smallest 2-byte form'], ['dfbf', 'U+07FF'], ['e0a080', 'U+0800, the smallest 3-byte form'],
        ['e0bfbf', 'U+0FFF'], ['ecbfbf', 'U+CFFF'], ['ed8080', 'U+D000'], ['ed9fbf', 'U+D7FF, just below the surrogates'],
        ['ee8080', 'U+E000, just above the surrogates'], ['efbfbf', 'U+FFFF'], ['efbbbf', 'BOM (kept, not stripped)'],
        ['e2808b', 'zero-width space'], ['e280a8', 'U+2028'], ['f0908080', 'U+10000, the smallest 4-byte form'],
        ['f0bfbfbf', 'U+3FFFF'], ['f1808080', 'U+40000'], ['f3bfbfbf', 'U+FFFFF'], ['f4808080', 'U+100000'],
        ['f48fbfbf', 'U+10FFFF, the largest code point'], ['4d75cc807461736120', 'NFD text'], ['00', 'NUL'],
        ['c080', 'overlong NUL'], ['c0af', 'overlong "/"'], ['c1bf', 'overlong U+007F'], ['e08080', 'overlong 3-byte NUL'],
        ['e09fbf', 'overlong U+07FF'], ['f08fbfbf', 'overlong U+FFFF'], ['eda080', 'U+D800, a lone high surrogate as MariaDB stores it'],
        ['edafbf', 'U+DBFF'], ['edb080', 'U+DC00, a lone low surrogate'], ['edbfbf', 'U+DFFF'],
        ['eda0bdedb880', 'U+1F600 as a CESU-8 surrogate pair'], ['eda080edb080', 'U+10000 as a CESU-8 surrogate pair'],
        ['f4908080', 'U+110000, beyond Unicode'], ['f5808080', 'lead byte F5'], ['f7bfbfbf', 'lead byte F7'],
        ['f888808080', 'a 5-byte form'], ['fc8480808080', 'a 6-byte form'], ['c2', 'truncated 2-byte form'],
        ['e282', 'truncated 3-byte form'], ['f09080', 'truncated 4-byte form'], ['c27f', 'bad continuation (ASCII)'],
        ['c2c0', 'bad continuation (lead byte)'], ['e228a1', 'bad second byte'], ['e282c0', 'bad third byte'],
        ['f0908028', 'bad fourth byte'], ['80', 'stray continuation byte'], ['bfbf', 'two stray continuation bytes'],
        ['41ff42', 'FF between ASCII letters'], [bytesToHex(taggedBytes(`Mozilla/5.0 ${lone('d800')} probe-8841`)), 'the review\'s User-Agent'],
        ['e282ac', 'euro sign'], ['e282ace282', 'valid then truncated'], ['c3a9c3', 'valid then truncated 2-byte form'],
    ];
    const seen = new Set();
    const cases = [];
    const add = (hex, label) => {
        if (seen.has(hex)) {
            return;
        }
        seen.add(hex);
        const bytes = hexToBytes(hex);
        const stored = storedText(bytes);
        const valid = typeof stored === 'string';
        cases.push({ name: label === undefined ? hex : `${hex}: ${label}`, hex, valid, ...(valid ? { text: stored } : {}) });
    };
    labelled.forEach(([hex, label]) => add(hex, label));
    for (let b = 0; b < 256; b++) {
        add(b.toString(16).padStart(2, '0'));
    }
    // Pseudo-random strings of 1–6 bytes drawn from the bytes where UTF-8 rules change.
    const pool = [0x00, 0x41, 0x7f, 0x80, 0x8f, 0x90, 0x9f, 0xa0, 0xbf, 0xc0, 0xc1, 0xc2, 0xdf, 0xe0, 0xe1, 0xec, 0xed, 0xee, 0xef, 0xf0, 0xf1, 0xf3, 0xf4, 0xf5, 0xff];
    const next = stream('potvms:fixture:utf8');
    while (cases.length < 520) {
        const [len] = next(1);
        const picks = next((len % 6) + 1);
        add(bytesToHex(Uint8Array.from(picks, (p) => pool[p % pool.length])));
    }
    return {
        description: 'Well-formed UTF-8 (Unicode Table 3-7), the rule that decides whether a stored audit value is committed as a '
            + 'string or as {"bytes": hex}. valid comes from WHATWG TextDecoder (fatal, BOM kept); PHP must agree through '
            + 'RecordCanonicaliser::isUtf8 (PCRE //u) and JS through canonical.isUtf8Bytes. text is the decoded string of a valid '
            + 'case. For each case, forAuditEntry with that user_agent (a PHP byte string, a JS Uint8Array) must commit text when valid '
            + 'and {"bytes": hex} otherwise, and validate() must accept {"bytes": hex} exactly when the bytes are not valid.',
        cases,
    };
}

// ---------------------------------------------------------------- key derivations and on-chain conversions

function keyFixtures() {
    // Stand-hash secrets for the blinded cases: fixed test values (64 lowercase hex), never an installation's.
    const SECRET_A = k256(utf8('fixture stand secret A')).slice(2);
    const SECRET_B = k256(utf8('fixture stand secret B')).slice(2);
    const token1 = tokenFrom('certificate:avondale');
    const token2 = tokenFrom('certificate:belvedere');
    const utcSeconds = (y, m, d, hh = 0, mm = 0, ss = 0) => Date.UTC(y, m - 1, d, hh, mm, ss) / 1000 - 7200;
    const hashed = (name, fn, args, preimage) => ({ name, fn, args, preimage, expected: k256(utf8(preimage)) });
    const cases = [
        hashed('certificate key from a verify token (C2)', 'certificateKey', [token1], 'potvms:certificate:' + token1),
        hashed('certificate key from another token', 'certificateKey', [token2], 'potvms:certificate:' + token2),
        hashed('space key for a whole property (C5)', 'spaceKey', [ID.avondale, null], `potvms:space:${ID.avondale}:whole`),
        hashed('space key for a unit (C5)', 'spaceKey', [ID.belvedere, ID.flat2], `potvms:space:${ID.belvedere}:${ID.flat2}`),
        hashed('stand hash of a stored stand number (C4)', 'standHash', ['STAND 4521 AVONDALE'], 'potvms:stand:STAND 4521 AVONDALE'),
        hashed('stand hash normalises spacing and ASCII case first', 'standHash', ['  stand 4521 \t avondale\u00a0'], 'potvms:stand:STAND 4521 AVONDALE'),
        // §18: the stand hash on chain is blinded with the installation's secret, so it cannot be inverted by trying stands.
        hashed('blinded stand hash (§18)', 'blindedStandHash', ['STAND 4521 AVONDALE', SECRET_A], `potvms:stand:v2:${SECRET_A}:STAND 4521 AVONDALE`),
        hashed('blinded stand hash normalises the stand first', 'blindedStandHash', ['  stand 4521 \t avondale\u00a0', SECRET_A], `potvms:stand:v2:${SECRET_A}:STAND 4521 AVONDALE`),
        hashed('blinded stand hash under another secret differs', 'blindedStandHash', ['STAND 4521 AVONDALE', SECRET_B], `potvms:stand:v2:${SECRET_B}:STAND 4521 AVONDALE`),
        hashed('property key (C1)', 'propertyKey', [ID.avondale], 'potvms:property:' + ID.avondale),
        hashed('tenancy key (C1)', 'tenancyKey', [ID.tenancyA], 'potvms:tenancy:' + ID.tenancyA),
        hashed('ZRP request key (C1)', 'zrpRequestKey', [ID.zrpReq1], 'potvms:zrp_request:' + ID.zrpReq1),
        hashed('institution key (C1)', 'institutionKey', [ID.cbz], 'potvms:institution:' + ID.cbz),
        hashed('generic record key', 'recordKey', ['tenancy', ID.tenancyB], 'potvms:tenancy:' + ID.tenancyB),
        hashed('hashText of multi-byte UTF-8 text', 'hashText', ['potvms:stand:STAND 7 Ñ \u{1D413} Chiŋono'], 'potvms:stand:STAND 7 Ñ \u{1D413} Chiŋono'),

        { name: 'stand: already normalised is unchanged', fn: 'normaliseStand', args: ['STAND 4521 AVONDALE'], expected: 'STAND 4521 AVONDALE' },
        { name: 'stand: trim, collapse and upper-case ASCII', fn: 'normaliseStand', args: ['  stand  889\tbelvedere\n'], expected: 'STAND 889 BELVEDERE' },
        { name: 'stand: Unicode spaces (NBSP, em space, NEL, U+180E, ideographic) collapse', fn: 'normaliseStand', args: ['stand\u00a012\u2003\u0085b\u180e\u3000c'], expected: 'STAND 12 B C' },
        { name: 'stand: BOM and zero-width space are not whitespace', fn: 'normaliseStand', args: ['a\ufeffb\u200bc'], expected: 'A\ufeffB\u200bC' },
        { name: 'stand: non-ASCII letters are kept as stored (PropertyService already upper-cased them)', fn: 'normaliseStand', args: ['stand 7 ñandú ß'], expected: 'STAND 7 ñANDú ß' },

        { name: 'date to chain: Harare midnight (UTC+2)', fn: 'dateToChain', args: ['2026-09-26'], expected: utcSeconds(2026, 9, 26) },
        { name: 'date to chain: leap day', fn: 'dateToChain', args: ['2028-02-29'], expected: utcSeconds(2028, 2, 29) },
        { name: 'date to chain: first representable day', fn: 'dateToChain', args: ['1970-01-02'], expected: utcSeconds(1970, 1, 2) },
        { name: 'date to chain: 9999-12-31', fn: 'dateToChain', args: ['9999-12-31'], expected: utcSeconds(9999, 12, 31) },
        { name: 'date to chain: open end date (null) is 0', fn: 'dateToChain', args: [null], expected: 0 },
        { name: 'datetime to chain: read as Africa/Harare', fn: 'datetimeToChain', args: ['2026-09-26 14:30:05'], expected: utcSeconds(2026, 9, 26, 14, 30, 5) },
        { name: 'datetime to chain: microseconds are truncated', fn: 'datetimeToChain', args: ['2026-09-26 23:59:59.999999'], expected: utcSeconds(2026, 9, 26, 23, 59, 59) },
        { name: 'datetime to chain: just after local midnight is the previous UTC day', fn: 'datetimeToChain', args: ['2026-01-01 01:00:00'], expected: utcSeconds(2026, 1, 1, 1) },
        { name: 'datetime to chain: null is 0', fn: 'datetimeToChain', args: [null], expected: 0 },
        { name: 'chain to date', fn: 'chainToDate', args: [utcSeconds(2026, 9, 26)], expected: '2026-09-26' },
        { name: 'chain to date: 21:59:59 UTC is still that Harare day', fn: 'chainToDate', args: [utcSeconds(2026, 9, 26) + 86399], expected: '2026-09-26' },
        { name: 'chain to date: 22:00 UTC is the next Harare day', fn: 'chainToDate', args: [utcSeconds(2026, 9, 26) + 86400], expected: '2026-09-27' },
        { name: 'chain to date: 0 is an open date (null)', fn: 'chainToDate', args: [0], expected: null },
        { name: 'chain to datetime', fn: 'chainToDatetime', args: [utcSeconds(2026, 9, 26, 14, 30, 5)], expected: '2026-09-26 14:30:05' },
        { name: 'chain to datetime: 0 is null', fn: 'chainToDatetime', args: [0], expected: null },

        { name: 'scope mask from a list', fn: 'scopeMask', args: [['identity_summary', 'current_residence']], expected: 3 },
        { name: 'scope mask from the stored comma list', fn: 'scopeMask', args: ['tenancy_history,identity_summary'], expected: 5 },
        { name: 'scope mask of all three', fn: 'scopeMask', args: [['tenancy_history', 'current_residence', 'identity_summary']], expected: 7 },
        { name: 'scope mask ignores duplicates', fn: 'scopeMask', args: [['current_residence', 'current_residence']], expected: 2 },
        { name: 'scope names from a mask are sorted', fn: 'scopeFromMask', args: [7], expected: ['current_residence', 'identity_summary', 'tenancy_history'] },
        { name: 'scope names from mask 4', fn: 'scopeFromMask', args: [4], expected: ['tenancy_history'] },

        { name: 'error: empty token', fn: 'certificateKey', args: [''], error: 'token' },
        { name: 'error: token with a space (not base64url)', fn: 'certificateKey', args: ['abc def'], error: 'token' },
        { name: 'error: property id is not a UUID', fn: 'propertyKey', args: ['STAND 4521 AVONDALE'], error: 'id' },
        { name: 'error: unit id "whole" is not a UUID (pass null)', fn: 'spaceKey', args: [ID.avondale, 'whole'], error: 'id' },
        { name: 'error: certificate keys come from the token, not recordKey', fn: 'recordKey', args: ['certificate', ID.certA], error: 'schema_type' },
        { name: 'error: stand that is only whitespace', fn: 'standHash', args: [' \u00a0 '], error: 'stand' },
        { name: 'error: blinded stand that is only whitespace (the stand is checked first)', fn: 'blindedStandHash', args: [' \u00a0 ', 'XYZ'], error: 'stand' },
        { name: 'error: blinded stand hash with an upper-case secret', fn: 'blindedStandHash', args: ['STAND 1', SECRET_A.toUpperCase()], error: 'secret' },
        { name: 'error: blinded stand hash with a short secret', fn: 'blindedStandHash', args: ['STAND 1', SECRET_A.slice(2)], error: 'secret' },
        { name: 'error: impossible date', fn: 'dateToChain', args: ['2026-02-29'], error: 'date' },
        { name: 'error: date before the epoch in Harare', fn: 'dateToChain', args: ['1970-01-01'], error: 'range' },
        { name: 'error: datetime in ISO T form', fn: 'datetimeToChain', args: ['2026-09-26T10:00:00'], error: 'datetime' },
        { name: 'error: negative chain time', fn: 'chainToDate', args: [-1], error: 'range' },
        { name: 'error: unknown scope name', fn: 'scopeMask', args: [['everything']], error: 'scope' },
        { name: 'error: mask with an unknown bit', fn: 'scopeFromMask', args: [8], error: 'scope' },

        // Review finding 3: hashText refuses text that is not UTF-8 in both languages.
        { name: 'error: hashText of a lone surrogate (in PHP its WTF-8 bytes ED A0 80)', fn: 'hashText', args: [{ $lone_surrogate: 'd800' }], error: 'utf8' },
        { name: 'error: hashText with a lone low surrogate inside', fn: 'hashText', args: [`potvms:stand:A${lone('dc00')}B`], error: 'utf8' },
        {
            name: 'error: hashText of bytes that are not UTF-8', fn: 'hashText', args: [{ $bytes: '48ff' }], error: 'utf8', only: 'php',
            why: 'JS strings cannot hold invalid UTF-8.',
        },
        // Review finding 6: ids must be lowercase, as stored, or the key would silently differ.
        { name: 'error: upper-case property id (MySQL matches ids case-insensitively; keys must not)', fn: 'propertyKey', args: [upper(ID.avondale)], error: 'id' },
        { name: 'error: upper-case unit id', fn: 'spaceKey', args: [ID.belvedere, upper(ID.flat2)], error: 'id' },
        { name: 'error: upper-case id through recordKey', fn: 'recordKey', args: ['institution', upper(ID.cbz)], error: 'id' },
    ];
    return {
        description: 'Key derivations (CHAIN-ARCHITECTURE.md §2 C1, C2, C4, C5) and on-chain conversions (§4, §5.6). Call fn(...args) '
            + '(PHP: App\\Services\\Chain\\ChainKeys::fn; JS: canonical.fn). Hash results are 0x-prefixed lowercase hex keccak256 of '
            + 'the UTF-8 preimage shown. error: the reason both languages report. Ids must be lowercase UUIDs. args may hold the '
            + 'tagged values of reject.json (error cases only); only: the case applies to that language alone.',
        cases,
    };
}

// ---------------------------------------------------------------- Merkle (§8)

function hashPair(a, b) {
    const [x, y] = a <= b ? [a, b] : [b, a];
    const bytes = new Uint8Array(64);
    bytes.set(hexToBytes(x), 0);
    bytes.set(hexToBytes(y), 32);
    return k256(bytes);
}

function buildLevels(leaves) {
    const levels = [leaves.slice()];
    while (levels[levels.length - 1].length > 1) {
        const prev = levels[levels.length - 1];
        const next = [];
        for (let i = 0; i < prev.length; i += 2) {
            next.push(i + 1 < prev.length ? hashPair(prev[i], prev[i + 1]) : prev[i]);
        }
        levels.push(next);
    }
    return levels;
}

function proofOf(levels, index) {
    const proof = [];
    for (let level = 0; level < levels.length - 1; level++) {
        const sibling = index ^ 1;
        if (sibling < levels[level].length) {
            proof.push(levels[level][sibling]);
        }
        index >>= 1;
    }
    return proof;
}

/** OpenZeppelin MerkleProof.processProof, ported literally. */
const ozProcess = (leaf, proof) => proof.reduce((computed, p) => hashPair(computed, p), leaf);

function merkleCase(name, description, leaves, extra = {}) {
    const levels = buildLevels(leaves);
    const root = levels[levels.length - 1][0];
    const proofs = leaves.map((_, i) => proofOf(levels, i));
    proofs.forEach((p, i) => {
        if (ozProcess(leaves[i], p) !== root) {
            throw new Error(`generator bug: proof ${i} of ${name} does not verify`);
        }
    });
    return { name, description, ...extra, leaves, root, proofs, levels };
}

function syntheticLeaves(n, label = String(n)) {
    return Array.from({ length: n }, (_, i) => k256(utf8(`potvms:fixture:leaf:${label}:${i}`)));
}

function merkleFixtures() {
    const files = {};
    const describe = 'Leaves are in batch order (audit_merkle_leaves.seq). Parents are keccak256(min(a,b) ‖ max(a,b)) over the raw '
        + '32-byte values; an odd node is promoted unchanged; a one-leaf root is the leaf. proofs[i] lists the sibling hashes from '
        + 'leaf i to the root (promotions contribute nothing), exactly what OpenZeppelin MerkleProof.verify expects. levels[0] is '
        + 'the leaves, the last level is [root].';
    for (const n of [1, 2, 3, 4, 7, 8, 33]) {
        files[`tree-${String(n).padStart(2, '0')}.json`] = merkleCase(`${n} leaves`, describe, syntheticLeaves(n));
    }
    const dup = syntheticLeaves(4, 'dup');
    dup[2] = dup[1];
    files['tree-04-duplicate-leaves.json'] = merkleCase('4 leaves, two identical', describe, dup);

    const auditRecords = [
        ['created_at 10:00:00.000001', 'auth.login', 'success', 'user', '192.168.1.20'],
        ['created_at 10:00:05.250000', 'tenancy.create', 'success', 'tenancy', '192.168.1.21'],
        ['created_at 10:01:00.000000', 'certificate.public_verify', 'success', 'certificate', null],
        ['created_at 10:02:30.999999', 'zrp.request.submit', 'success', 'investigative_access_request', '10.0.0.7'],
        ['created_at 10:03:00.500000', 'security.access_denied', 'denied', null, '203.0.113.9'],
    ].map(([label, action, outcome, subjectType, ip], i) => ({
        t: 'audit_entry', v: 1, id: uuidFrom('audit:batch:' + i), actor_user_id: ip === null ? null : uuidFrom('user:' + i),
        actor_institution_id: null, actor_role: ip === null ? 'anonymous' : 'tenant', action, subject_type: subjectType,
        subject_id: subjectType === null ? null : uuidFrom('subject:' + i), outcome, purpose: null, query_digest: null,
        ip_address: ip, user_agent: ip === null ? null : 'Mozilla/5.0', context: i === 4 ? '{"route":"/admin/users"}' : null,
        created_at: '2026-09-26 ' + label.slice(11),
    }));
    const auditLeaves = auditRecords.map((r) => k256(utf8(jcs(r))));
    files['tree-05-audit.json'] = merkleCase('5 audit entries', describe + ' Here each leaf is keccak256 of the RCS-1 bytes of the '
        + 'audit_entry record in entries (the same index).', auditLeaves, { entries: auditRecords });

    // Review finding 1: a batch holding rows whose stored bytes are not UTF-8 still gets a root.
    const storedRow = (i, action, outcome, extra) => ({
        t: 'audit_entry', v: 1, id: uuidFrom('audit:stored:' + i), actor_user_id: null, actor_institution_id: null,
        actor_role: 'anonymous', action, subject_type: null, subject_id: null, outcome, purpose: null, query_digest: null,
        ip_address: '203.0.113.' + (50 + i), user_agent: 'Mozilla/5.0', context: null,
        created_at: `2026-09-26 11:0${i}:00.00000${i}`, ...extra,
    });
    const storedRecords = [
        storedRow(0, 'auth.login_failed', 'failed', { subject_type: 'user', subject_id: uuidFrom('subject:stored') }),
        storedRow(1, 'security.csrf_rejected', 'denied', { user_agent: storedText(taggedBytes(`Mozilla/5.0 ${lone('d800')} probe-8841`)) }),
        storedRow(2, 'security.throttled', 'denied', { user_agent: storedText(hexToBytes('eda0bdedb880')) }),
        storedRow(3, 'certificate.public_verify', 'success', { actor_role: 'anonymous', ip_address: null, user_agent: null }),
        storedRow(4, 'security.access_denied', 'denied', { purpose: storedText(taggedBytes(`probe ${lone('dc00')}`)) }),
        storedRow(5, 'auth.login', 'success', { actor_user_id: uuidFrom('user:stored'), actor_role: 'tenant' }),
    ];
    files['tree-06-audit-stored-bytes.json'] = merkleCase('6 audit entries, three holding stored bytes that are not UTF-8',
        describe + ' Here each leaf is keccak256 of the RCS-1 bytes of the audit_entry record in entries (the same index); '
        + 'entries 1, 2 and 4 hold stored bytes as {"bytes": hex} (review finding 1).',
        storedRecords.map((r) => k256(utf8(jcs(r)))), { entries: storedRecords });

    const t7 = files['tree-07.json'];
    const t4 = files['tree-04.json'];
    const t5 = files['tree-05-audit.json'];
    const t6 = files['tree-06-audit-stored-bytes.json'];
    const flip = (hex) => hex.slice(0, -1) + (hex.endsWith('0') ? '1' : '0');
    const lossy = { ...t6.entries[1], user_agent: 'Mozilla/5.0 � probe-8841' };
    files['invalid.json'] = {
        name: 'Proof checks that must fail (and those that must pass)',
        description: 'cases: verify(leaf, proof, root) === valid, on tree-07.json and tree-04.json (AuditAnchor.verifyEntry gives the '
            + 'same answers once those roots are anchored). One valid case pins a known property of these proofs: an inner node '
            + 'with its shorter proof also verifies, so verifiers must derive the leaf from the entry. record_cases: '
            + 'verifyRecord(entry, proof, root) === valid, where the leaf is computed from the audit_entry record, on '
            + 'tree-05-audit.json and tree-06-audit-stored-bytes.json.',
        record_cases: [
            { name: 'valid: audit entry 2 with its proof', entry: t5.entries[2], proof: t5.proofs[2], root: t5.root, valid: true },
            { name: 'entry edited after anchoring (outcome flipped)', entry: { ...t5.entries[2], outcome: 'denied' }, proof: t5.proofs[2], root: t5.root, valid: false },
            { name: 'entry edited by one microsecond', entry: { ...t5.entries[2], created_at: '2026-09-26 10:01:00.000001' }, proof: t5.proofs[2], root: t5.root, valid: false },
            { name: 'entry checked with its neighbour\'s proof', entry: t5.entries[2], proof: t5.proofs[3], root: t5.root, valid: false },
            { name: 'valid: the CSRF entry whose stored User-Agent is not UTF-8', entry: t6.entries[1], proof: t6.proofs[1], root: t6.root, valid: true },
            { name: 'the same entry after a lossy decode (U+FFFD in place of ED A0 80)', entry: lossy, proof: t6.proofs[1], root: t6.root, valid: false },
        ],
        cases: [
            {
                name: 'known property, valid: an inner node with its shorter proof also verifies (so derive leaves with leafOf)',
                leaf: t7.levels[1][0], proof: t7.proofs[0].slice(1), root: t7.root, valid: true,
            },
            { name: 'valid: leaf 3 of 7', leaf: t7.leaves[3], proof: t7.proofs[3], root: t7.root, valid: true },
            { name: 'valid: the promoted last leaf of 7', leaf: t7.leaves[6], proof: t7.proofs[6], root: t7.root, valid: true },
            { name: 'tampered leaf (last bit flipped)', leaf: flip(t7.leaves[3]), proof: t7.proofs[3], root: t7.root, valid: false },
            { name: 'tampered sibling', leaf: t7.leaves[3], proof: [flip(t7.proofs[3][0]), ...t7.proofs[3].slice(1)], root: t7.root, valid: false },
            { name: 'proof of another leaf', leaf: t7.leaves[3], proof: t7.proofs[4], root: t7.root, valid: false },
            { name: 'truncated proof', leaf: t7.leaves[3], proof: t7.proofs[3].slice(0, -1), root: t7.root, valid: false },
            { name: 'extra proof element', leaf: t7.leaves[3], proof: [...t7.proofs[3], t7.leaves[0]], root: t7.root, valid: false },
            { name: 'proof elements reordered', leaf: t7.leaves[3], proof: [...t7.proofs[3]].reverse(), root: t7.root, valid: false },
            { name: 'empty proof for a multi-leaf tree', leaf: t7.leaves[0], proof: [], root: t7.root, valid: false },
            { name: 'root of a different batch', leaf: t7.leaves[3], proof: t7.proofs[3], root: t4.root, valid: false },
        ],
    };
    return files;
}

// ---------------------------------------------------------------- write / check

function serialise(data) {
    return JSON.stringify(data, null, 4).replaceAll(`"${NEG_ZERO}"`, '-0') + '\n';
}

const outputs = {
    'canonical/keccak.json': keccakFixtures(),
    'canonical/keccak-random.json': keccakRandomFixtures(),
    'canonical/generic.json': genericFixtures(),
    'canonical/records.json': recordFixtures(),
    'canonical/reject.json': rejectFixtures(),
    'canonical/keys.json': keyFixtures(),
    'canonical/utf8.json': utf8Fixtures(),
};
for (const [file, data] of Object.entries(merkleFixtures())) {
    outputs['merkle/' + file] = data;
}

// Review finding 4: both suites check every fixture file against this manifest, so a deleted case, a
// truncated file or a stray file fails PHPUnit too (not only generate-fixtures.mjs --check).
const texts = Object.fromEntries(Object.entries(outputs).map(([file, data]) => [file, serialise(data)]));
const manifestFiles = {};
for (const file of Object.keys(texts).sort()) {
    const counts = {};
    for (const [key, value] of Object.entries(outputs[file])) {
        if (Array.isArray(value)) {
            counts[key] = value.length;
        }
    }
    manifestFiles[file] = { sha256: createHash('sha256').update(texts[file], 'utf8').digest('hex'), counts };
}
texts['manifest.json'] = serialise({
    description: 'Every fixture file under canonical/ and merkle/ with the sha256 of its text (LF line endings) and the length '
        + 'of each top-level array. Written by tests/js/generate-fixtures.mjs; tests/Unit/Chain/FixtureManifestTest.php and '
        + 'tests/js/fixtures.test.mjs assert that the files on disk are exactly these.',
    files: manifestFiles,
});

let stale = 0;
for (const [file, text] of Object.entries(texts)) {
    const path = join(root, 'tests', 'fixtures', file);
    if (CHECK) {
        if (!existsSync(path) || readFileSync(path, 'utf8') !== text) {
            console.error('stale fixture: tests/fixtures/' + file);
            stale++;
        }
        continue;
    }
    mkdirSync(dirname(path), { recursive: true });
    writeFileSync(path, text);
    console.log('wrote tests/fixtures/' + file);
}
if (CHECK) {
    console.log(stale === 0 ? `all ${Object.keys(texts).length} fixture files are current` : `${stale} stale fixture file(s)`);
    process.exit(stale === 0 ? 0 : 1);
}
