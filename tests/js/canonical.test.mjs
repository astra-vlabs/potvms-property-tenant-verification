// RCS-1 canonical serialisation and the v1 record schemas in JS (public/assets/js/chain/canonical.js),
// held to the same fixtures as App\Services\Chain\RecordCanonicaliser (CHAIN-ARCHITECTURE.md §3, §4).

import test from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import { assertReason, canonical, fixture, hexToBytes, keccak, untag } from './helpers.mjs';

const generic = fixture('canonical/generic.json');
const records = fixture('canonical/records.json');
const rejects = fixture('canonical/reject.json');
const utf8Cases = fixture('canonical/utf8.json');

const BUILDERS = {
    property: 'forProperty',
    tenancy: 'forTenancy',
    certificate: 'forCertificate',
    zrp_request: 'forZrpRequest',
    institution: 'forInstitution',
    audit_entry: 'forAuditEntry',
};

for (const c of generic.cases) {
    test(`generic: ${c.name}`, () => {
        assert.equal(canonical.canonicalise(c.input), c.canonical);
        assert.equal(canonical.hash(c.input, keccak), c.keccak256);
    });
}

for (const c of records.cases) {
    test(`record: ${c.name}`, () => {
        const fields = untag(c.fields);
        const record = c.type === 'audit_entry'
            ? canonical.forAuditEntry(fields)
            : canonical[BUILDERS[c.type]](fields, c.salt);
        assert.deepEqual(record, c.record);
        assert.deepEqual(canonical.build(c.type, fields, c.salt), c.record);
        assert.equal(canonical.canonicaliseRecord(record), c.canonical);
        assert.equal(canonical.hashRecord(record, keccak), c.keccak256);
        assert.equal(canonical.validate(c.record), c.record);
        assert.equal(canonical.hashRecord(c.record, keccak), c.keccak256);
    });
}

// TC30 groundwork: editing any committed column (or swapping the salt) changes the commitment.
const CANDIDATES = ['3f0c2d9e-8a41-4b7e-9d15-6c2f0e7a1b34', '2027-01-01', '2027-01-01 00:00:00', '2027-01-01 00:00:00.000000', 'STAND 1 X', 'x'];
for (const c of records.cases) {
    test(`record: every field and the salt are committed (${c.name})`, () => {
        const fields = untag(c.fields);
        const record = canonical.build(c.type, fields, c.salt);
        const commitment = canonical.hashRecord(record, keccak);
        for (const name of canonical.fields(c.type)) {
            const current = record[name];
            let options;
            if (typeof current === 'boolean') {
                options = [!current];
            } else if (Array.isArray(current)) {
                // A scope list, or (zrp_request v2, §18) the subjects a request covers.
                options = [
                    current.length === 1 && current[0] === 'current_residence' ? ['identity_summary'] : ['current_residence'],
                    ['national_id:11111111A11'],
                ];
            } else {
                options = CANDIDATES.filter((x) => x !== current);
            }
            let edited = null;
            for (const option of options) {
                try {
                    edited = canonical.build(c.type, { ...fields, [name]: option }, c.salt);
                    break;
                } catch (error) {
                    if (!(error instanceof canonical.ChainEncodingError)) {
                        throw error;
                    }
                }
            }
            assert.notEqual(edited, null, `found a valid edit for ${name}`);
            assert.notEqual(canonical.hashRecord(edited, keccak), commitment, `${name} is committed`);
        }
        if (c.salt !== null) {
            assert.notEqual(canonical.hashRecord(canonical.build(c.type, fields, '0'.repeat(64)), keccak), commitment);
        }
    });
}

for (const c of rejects.cases) {
    const skip = c.only !== undefined && c.only !== 'js' ? `${c.only} only: ${c.why}` : false;
    test(`reject: ${c.name}`, { skip }, () => {
        assertReason(() => {
            if (c.build) {
                canonical.build(c.build.type, untag(c.build.fields), c.build.salt);
            } else if (c.validate) {
                canonical.canonicaliseRecord(untag(c.validate));
            } else if (c.input_json !== undefined) {
                canonical.canonicalise(JSON.parse(c.input_json));
            } else {
                canonical.canonicalise(untag(c.input));
            }
        }, c.error);
    });
}

test('fixtures hold at least 40 accepted canonical cases covering every schema type', () => {
    assert.ok(generic.cases.length + records.cases.length >= 40);
    assert.deepEqual([...new Set(records.cases.map((c) => c.type))].sort(), canonical.types().sort());
});

// Review finding 1: string or {"bytes": hex} depends only on UTF-8 well-formedness, on which JS
// (isUtf8Bytes) and PHP (PCRE //u) agree for every case of canonical/utf8.json.
test('utf8 fixture: stored audit bytes are committed as text exactly when they are well-formed UTF-8', () => {
    const base = untag(records.cases.find((c) => c.name === 'audit_entry: signed-in action with a JSON context string as stored').fields);
    assert.ok(utf8Cases.cases.length >= 500);
    for (const c of utf8Cases.cases) {
        const bytes = hexToBytes(c.hex);
        assert.equal(canonical.isUtf8Bytes(bytes), c.valid, c.name);
        const record = canonical.forAuditEntry({ ...base, user_agent: bytes });
        if (c.valid) {
            assert.equal(record.user_agent, c.text, c.name);
            assert.deepEqual(canonical.utf8Bytes(record.user_agent), bytes, c.name);
            assertReason(() => canonical.validate({ ...record, user_agent: { bytes: c.hex } }), 'field_type');
        } else {
            assert.deepEqual(record.user_agent, { bytes: c.hex }, c.name);
            assert.equal(canonical.validate(record), record);
        }
    }
});

test('stored audit bytes: a Buffer, a lone surrogate and an encoded value commit identically', () => {
    const base = untag(records.cases.find((c) => c.type === 'audit_entry').fields);
    const expected = { bytes: '4d6f7a696c6c612f352e3020eda080' };
    for (const userAgent of [Buffer.from(expected.bytes, 'hex'), 'Mozilla/5.0 \ud800', { bytes: expected.bytes }]) {
        assert.deepEqual(canonical.forAuditEntry({ ...base, user_agent: userAgent }).user_agent, expected);
    }
    // A Uint8Array from another realm (a browser frame) is bytes too.
    const foreign = vm.runInNewContext('new Uint8Array([0xed, 0xa0, 0x80])');
    assert.deepEqual(canonical.forAuditEntry({ ...base, user_agent: foreign }).user_agent, { bytes: 'eda080' });
    // Salted records take strings only.
    const property = records.cases.find((c) => c.type === 'property');
    assertReason(() => canonical.forProperty({ ...property.fields, address: Buffer.from('eda080', 'hex') }, property.salt), 'field_type');
});

// Review finding 7: a nesting limit instead of a stack overflow.
test('nesting stops at 64: deep input and cycles fail with reason depth, not a RangeError', () => {
    assert.equal(canonical.MAX_DEPTH, 64);
    let deep = 'bottom';
    for (let i = 0; i < 100000; i++) {
        deep = [deep];
    }
    assertReason(() => canonical.canonicalise({ a: deep }), 'depth');
    const cycle = { a: 1 };
    cycle.self = cycle;
    assertReason(() => canonical.canonicalise(cycle), 'depth');
});

// Review finding 2: every key of an object is checked before any of its values, as in PHP.
test('an ill-formed key is reported before any faulty value of the same object', () => {
    assertReason(() => canonical.canonicalise({ a: 1.5, ['b\udc00']: 1 }), 'utf8');
    assertReason(() => canonical.canonicalise({ a: 2 ** 53, b: undefined, ['c\ud800']: 1 }), 'utf8');
    assertReason(() => canonical.canonicalise({ b: 1, a: 1.5, ['\ud800']: 1 }), 'utf8');
});

test('JS-only values are refused: undefined, functions, BigInt, symbols, Date, Map, class instances, sparse arrays', () => {
    class Point {
        constructor() {
            this.x = 1;
        }
    }
    assertReason(() => canonical.canonicalise({ a: undefined }), 'type');
    assertReason(() => canonical.canonicalise({ a: () => 1 }), 'type');
    assertReason(() => canonical.canonicalise({ a: 1n }), 'type');
    assertReason(() => canonical.canonicalise({ a: Symbol('s') }), 'type');
    assertReason(() => canonical.canonicalise({ a: new Date(0) }), 'type');
    assertReason(() => canonical.canonicalise({ a: new Map() }), 'type');
    assertReason(() => canonical.canonicalise({ a: new Point() }), 'type');
    // eslint-disable-next-line no-sparse-arrays
    assertReason(() => canonical.canonicalise({ a: [1, , 3] }), 'type');
    assertReason(() => canonical.canonicalise(new Point()), 'not_object');
    assertReason(() => canonical.canonicalise([]), 'not_object');
});

test('numbers: NaN and Infinity are floats, -0 is 0, unsafe integers are out of range', () => {
    assertReason(() => canonical.canonicalise({ x: NaN }), 'float');
    assertReason(() => canonical.canonicalise({ x: -Infinity }), 'float');
    assertReason(() => canonical.canonicalise({ x: 2 ** 53 }), 'int_range');
    assert.equal(canonical.canonicalise({ x: -0, y: [-0] }), '{"x":0,"y":[0]}');
    assert.equal(canonical.canonicalise({ x: 1.0 }), '{"x":1}');
});

test('a lone surrogate in a key is refused', () => {
    assertReason(() => canonical.canonicalise({ ['a\ud800']: 1 }), 'utf8');
});

test('objects from another realm (a browser frame, a vm context) and null-prototype objects are plain objects', () => {
    const foreign = vm.runInNewContext('({ b: [1, { d: null }], a: "x" })');
    assert.equal(canonical.canonicalise(foreign), '{"a":"x","b":[1,{"d":null}]}');
    const bare = Object.assign(Object.create(null), { z: true, a: false });
    assert.equal(canonical.canonicalise(bare), '{"a":false,"z":true}');
});

test('schema field lists match the architecture (§4) and PHP', () => {
    assert.deepEqual(canonical.fields('property'), ['id', 'stand', 'address', 'city', 'locality', 'property_type', 'occupancy_type', 'managed_by']);
    assert.deepEqual(canonical.fields('institution'), ['id', 'code', 'type', 'access_level']);
    assert.equal(canonical.fields('audit_entry').length, 14);
    assert.equal(canonical.isSalted('audit_entry'), false);
    assert.equal(canonical.isSalted('certificate'), true);
    assertReason(() => canonical.fields('lease'), 'schema_type');
});

test('builders refuse non-object fields', () => {
    assertReason(() => canonical.build('institution', ['a'], 'ab'.repeat(32)), 'not_object');
    assertReason(() => canonical.validate('not a record'), 'not_object');
});

test('newSalt is 32 fresh random bytes as lowercase hex', () => {
    const salt = canonical.newSalt();
    assert.match(salt, /^[0-9a-f]{64}$/);
    assert.notEqual(salt, canonical.newSalt());
});

test('ChainEncodingError carries the reason and is an Error', () => {
    const error = new canonical.ChainEncodingError('float', 'message');
    assert.ok(error instanceof Error);
    assert.equal(error.name, 'ChainEncodingError');
    assert.equal(error.reason, 'float');
    assert.equal(error.message, 'message');
    assert.ok(typeof error.stack === 'string');
});
