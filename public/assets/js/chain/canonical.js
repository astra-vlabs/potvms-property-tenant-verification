/*
 * RCS-1 canonical serialisation, v1 record schemas, on-chain keys and conversions
 * (docs/CHAIN-ARCHITECTURE.md §2–§4). Byte-identical twin of the PHP classes
 * App\Services\Chain\RecordCanonicaliser and App\Services\Chain\ChainKeys; both are held to
 * tests/fixtures/canonical/*.json (tests/js/*.test.mjs, tests/Unit/Chain).
 *
 * Plain UMD, no build step, no dependencies. Keccak-256 comes from the vendored js-sha3.
 *
 *   Browser (CSP script-src 'self'):
 *     <script src="/assets/js/vendor/sha3.min.js"></script>   (defines window.keccak256)
 *     <script src="/assets/js/chain/canonical.js"></script>   (defines window.POTVMSChain.canonical)
 *   Node (bridge, indexer, tests):
 *     const canonical = require('…/public/assets/js/chain/canonical.js');   // or: import canonical from '…'
 *
 *   canonical.canonicalise({b: 1, a: 'x'})        '{"a":"x","b":1}'  (UTF-8 text of a JSON object)
 *   canonical.hash(obj [, keccak])                 '0x…' keccak256 of the canonical UTF-8 bytes
 *   canonical.forProperty(fields, salt)            also forTenancy, forCertificate, forZrpRequest,
 *   canonical.forAuditEntry(fields)                forInstitution (fields, salt); build(type, fields, salt)
 *   canonical.validate(record)                     rule 8: exact fields, t, v, salt; returns record
 *   canonical.canonicaliseRecord(record)           validate + canonicalise
 *   canonical.hashRecord(record [, keccak])        the record's commitment
 *   canonical.certificateKey(token [, keccak])     keccak256("potvms:certificate:" ‖ token)   (C2, TC31)
 *   canonical.propertyKey / tenancyKey / zrpRequestKey / institutionKey(id [, keccak]), recordKey(type, id)
 *   canonical.spaceKey(propertyId, unitId|null [, keccak]), standHash(stand [, keccak]), normaliseStand(stand)
 *   canonical.blindedStandHash(stand, secret [, keccak])  the on-chain stand hash since §18 (a secret, 64 hex)
 *   canonical.dateToChain('Y-m-d'|null), datetimeToChain('Y-m-d H:i:s'|null), chainToDate(ts), chainToDatetime(ts)
 *   canonical.scopeMask(list|'a,b'), scopeFromMask(mask), newSalt()
 *   canonical.hashText(text [, keccak]), isUtf8Bytes(bytes), utf8Bytes(text), MAX_DEPTH (64)
 *
 * keccak (optional everywhere) is any function taking a Uint8Array and returning hex (js-sha3, with or
 * without 0x, e.g. ethers.keccak256) or bytes (e.g. @noble/hashes keccak_256). Omitted, it is
 * window.keccak256 (js-sha3 loaded as a script) or, under Node, the vendored ../vendor/sha3.min.js.
 *
 * Rules (§3): the input is a JSON object; values are objects, arrays, strings, integers within
 * ±(2^53 − 1), booleans or null (undefined, functions, BigInt, Date, Map, class instances and non-integer
 * numbers are refused); keys sort by UTF-16 code units; no whitespace; strings are not normalised and are
 * escaped exactly as JCS (\" \\ \b \f \n \r \t, other C0 controls as \u00xx, nothing else); -0 is 0;
 * nulls are kept; at most MAX_DEPTH (64) nested objects and arrays, the top level included. JS cannot
 * tell 1.0 from 1, so a whole "float" is simply the integer.
 *
 * Records: ids (uuid fields and key derivations) must be lowercase UUIDs, as the PHP app writes them.
 * Schema version "v" is 1 for every type but zrp_request, which is 2 (§18): it commits `subjects`, the people
 * the request covers, as a sorted unique list of "national_id:<normalised>" / "passport:<normalised>".
 * Every audit_entry string field but created_at is "text": audit rows are append-only and the DB can hold
 * bytes that are not UTF-8, so those are committed losslessly as {"bytes": "<lowercase hex>"} and valid
 * text as a plain string (one form per value; see RecordCanonicaliser.php). forAuditEntry takes, per text
 * field, a string (a lone surrogate is taken as its WTF-8 bytes, as MariaDB stores it), a Uint8Array of
 * the stored bytes (e.g. a Buffer read as binary; a lossy utf8 decode would change the leaf), or an
 * already-encoded {bytes}. Salted records take well-formed strings only.
 *
 * Failures throw ChainEncodingError whose .reason matches the PHP ChainEncodingException reasons
 * (not_object, type, float, int_range, depth, utf8, schema_type, schema_version, salt, missing_field,
 * unknown_field, field_type, id, token, stand, date, datetime, range, scope, hex, empty, index; and
 * keccak when no keccak256 function can be found). With several faults in one input, both report the
 * first met: on entering an object or array its depth, then every key of that object, then the values in
 * canonical key order (arrays in index order), depth-first. Messages never include field values.
 */
(function (root, factory) {
    'use strict';
    if (typeof module === 'object' && module.exports) {
        module.exports = factory(root, typeof require === 'function' ? require : null);
    } else {
        root.POTVMSChain = root.POTVMSChain || {};
        root.POTVMSChain.canonical = factory(root, null);
    }
}(typeof globalThis !== 'undefined' ? globalThis : this, function (root, nodeRequire) {
    'use strict';

    var VERSION = 1;
    // Types whose field list changed since v1 (docs/CHAIN-ARCHITECTURE.md §18).
    var SCHEMA_VERSIONS = { zrp_request: 2 };
    var SUBJECT = /^(?:national_id|passport):[A-Z0-9]{1,64}$/;
    var MAX_SAFE_INTEGER = 9007199254740991;
    var MAX_DEPTH = 64;
    var PREFIX = 'potvms:';
    var HARARE_OFFSET_SECONDS = 7200;
    var MAX_CHAIN_TIME = 253402293599; // 9999-12-31 23:59:59 in Harare
    var SCOPE_BITS = { identity_summary: 1, current_residence: 2, tenancy_history: 4 };
    var ID_KEYED_TYPES = ['property', 'tenancy', 'zrp_request', 'institution'];
    // PCRE's Unicode \s, spelled out: PHP and JS disagree on \s at U+0085, U+180E and U+FEFF.
    var STAND_WHITESPACE = /[\u0009-\u000d\u0020\u0085\u00a0\u1680\u180e\u2000-\u200a\u2028\u2029\u202f\u205f\u3000]+/g;
    // Lowercase only: MySQL compares CHAR(36) ids without case, keys and commitments must not.
    var UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;
    var hasOwn = Object.prototype.hasOwnProperty;

    // type: [salted, [[field, kind], …]] in §4 order. Kinds as in the PHP class; "?" allows null.
    var SCHEMAS = {
        property: [true, [
            ['id', 'uuid'], ['stand', 'stand'], ['address', 'string'], ['city', 'string'], ['locality', '?string'],
            ['property_type', 'string'], ['occupancy_type', 'string'], ['managed_by', 'uuid']
        ]],
        tenancy: [true, [
            ['id', 'uuid'], ['reference', 'string'], ['property_id', 'uuid'], ['unit_id', '?uuid'],
            ['tenant_profile_id', '?uuid'], ['landlord_institution_id', 'uuid'], ['start_date', 'date'], ['end_date', '?date']
        ]],
        certificate: [true, [
            ['id', 'uuid'], ['reference', 'string'], ['tenancy_id', 'uuid'], ['tenant_profile_id', 'uuid'],
            ['holder_name', '?string'], ['certified_address', '?string'], ['certified_city', '?string'],
            ['certified_unit_label', '?string'], ['disclose_address', 'bool'], ['issued_at', 'datetime'], ['expires_at', 'datetime']
        ]],
        zrp_request: [true, [
            ['id', 'uuid'], ['reference', 'string'], ['officer_user_id', 'uuid'], ['institution_id', 'uuid'],
            ['docket_reference', 'string'], ['lawful_purpose', 'string'], ['requested_scope', 'scope'],
            ['requested_expires_at', 'datetime'], ['subjects', 'subjects']
        ]],
        institution: [true, [
            ['id', 'uuid'], ['code', 'string'], ['type', 'string'], ['access_level', 'string']
        ]],
        // Audit rows are immutable, so every stored value must stay committable: "text" (see the header).
        audit_entry: [false, [
            ['id', 'text'], ['actor_user_id', '?text'], ['actor_institution_id', '?text'], ['actor_role', '?text'],
            ['action', 'text'], ['subject_type', '?text'], ['subject_id', '?text'], ['outcome', 'text'],
            ['purpose', '?text'], ['query_digest', '?text'], ['ip_address', '?text'], ['user_agent', '?text'],
            ['context', '?text'], ['created_at', 'datetime6']
        ]]
    };

    // ------------------------------------------------------------------ errors

    function ChainEncodingError(reason, message) {
        var error = new Error(message);
        Object.setPrototypeOf(error, ChainEncodingError.prototype);
        error.name = 'ChainEncodingError';
        error.reason = reason;
        return error;
    }
    ChainEncodingError.prototype = Object.create(Error.prototype, {
        constructor: { value: ChainEncodingError, writable: true, configurable: true }
    });

    function fail(reason, message) {
        throw new ChainEncodingError(reason, message);
    }

    // ------------------------------------------------------------------ bytes and keccak

    function isWellFormed(s) {
        for (var i = 0; i < s.length; i++) {
            var c = s.charCodeAt(i);
            if (c >= 0xd800 && c <= 0xdbff) {
                var next = i + 1 < s.length ? s.charCodeAt(i + 1) : 0;
                if (next < 0xdc00 || next > 0xdfff) {
                    return false;
                }
                i++;
            } else if (c >= 0xdc00 && c <= 0xdfff) {
                return false;
            }
        }
        return true;
    }

    /** UTF-8 bytes of a well-formed string (no TextEncoder needed). */
    function utf8Bytes(s) {
        if (!isWellFormed(s)) {
            fail('utf8', 'Strings must be well-formed Unicode (no lone surrogates).');
        }
        return wtf8Bytes(s);
    }

    /**
     * WTF-8 bytes of any string: UTF-8, except that a lone surrogate becomes its own 3-byte form
     * (U+D800 → ED A0 80), which is how MariaDB's utf8mb4 stores one. For a well-formed string this is UTF-8.
     */
    function wtf8Bytes(s) {
        var out = [];
        for (var i = 0; i < s.length; i++) {
            var c = s.charCodeAt(i);
            var next = i + 1 < s.length ? s.charCodeAt(i + 1) : 0;
            if (c < 0x80) {
                out.push(c);
            } else if (c < 0x800) {
                out.push(0xc0 | (c >> 6), 0x80 | (c & 0x3f));
            } else if (c >= 0xd800 && c <= 0xdbff && next >= 0xdc00 && next <= 0xdfff) {
                var cp = 0x10000 + ((c - 0xd800) << 10) + (next - 0xdc00);
                out.push(0xf0 | (cp >> 18), 0x80 | ((cp >> 12) & 0x3f), 0x80 | ((cp >> 6) & 0x3f), 0x80 | (cp & 0x3f));
                i++;
            } else {
                out.push(0xe0 | (c >> 12), 0x80 | ((c >> 6) & 0x3f), 0x80 | (c & 0x3f));
            }
        }
        return new Uint8Array(out);
    }

    /**
     * Length of the well-formed UTF-8 sequence at bytes[i] (Unicode Table 3-7: no overlongs, surrogates
     * or code points above U+10FFFF), or 0. PHP uses PCRE's //u check, which is the same rule.
     */
    function utf8SequenceLength(bytes, i) {
        var b = bytes[i];
        var need;
        var lo = 0x80;
        var hi = 0xbf;
        if (b < 0x80) {
            return 1;
        } else if (b >= 0xc2 && b <= 0xdf) {
            need = 1;
        } else if (b === 0xe0) {
            need = 2;
            lo = 0xa0;
        } else if (b === 0xed) {
            need = 2;
            hi = 0x9f;
        } else if (b >= 0xe1 && b <= 0xef) {
            need = 2;
        } else if (b === 0xf0) {
            need = 3;
            lo = 0x90;
        } else if (b === 0xf4) {
            need = 3;
            hi = 0x8f;
        } else if (b >= 0xf1 && b <= 0xf3) {
            need = 3;
        } else {
            return 0;
        }
        if (i + need >= bytes.length || bytes[i + 1] < lo || bytes[i + 1] > hi) {
            return 0;
        }
        for (var k = 2; k <= need; k++) {
            if (bytes[i + k] < 0x80 || bytes[i + k] > 0xbf) {
                return 0;
            }
        }
        return need + 1;
    }

    /** True when the bytes are well-formed UTF-8. */
    function isUtf8Bytes(bytes) {
        for (var i = 0; i < bytes.length;) {
            var n = utf8SequenceLength(bytes, i);
            if (n === 0) {
                return false;
            }
            i += n;
        }
        return true;
    }

    /** The string of well-formed UTF-8 bytes (a BOM is kept), or null when they are not UTF-8. */
    function decodeUtf8(bytes) {
        var units = [];
        for (var i = 0; i < bytes.length;) {
            var n = utf8SequenceLength(bytes, i);
            var cp;
            if (n === 0) {
                return null;
            } else if (n === 1) {
                cp = bytes[i];
            } else if (n === 2) {
                cp = ((bytes[i] & 0x1f) << 6) | (bytes[i + 1] & 0x3f);
            } else if (n === 3) {
                cp = ((bytes[i] & 0x0f) << 12) | ((bytes[i + 1] & 0x3f) << 6) | (bytes[i + 2] & 0x3f);
            } else {
                cp = ((bytes[i] & 0x07) << 18) | ((bytes[i + 1] & 0x3f) << 12) | ((bytes[i + 2] & 0x3f) << 6) | (bytes[i + 3] & 0x3f);
            }
            if (cp >= 0x10000) {
                units.push(0xd800 + ((cp - 0x10000) >> 10), 0xdc00 + ((cp - 0x10000) & 0x3ff));
            } else {
                units.push(cp);
            }
            i += n;
        }
        var out = '';
        for (var j = 0; j < units.length; j += 8192) {
            out += String.fromCharCode.apply(null, units.slice(j, j + 8192));
        }
        return out;
    }

    /** A Uint8Array (or Buffer) from any realm. */
    function isByteArray(value) {
        return value !== null && typeof value === 'object' && Object.prototype.toString.call(value) === '[object Uint8Array]';
    }

    function bytesToHex(bytes) {
        var hex = '';
        for (var i = 0; i < bytes.length; i++) {
            hex += (bytes[i] < 16 ? '0' : '') + bytes[i].toString(16);
        }
        return hex;
    }

    function hexToBytes(hex) {
        var clean = String(hex).replace(/^0x/i, '');
        if (clean.length % 2 !== 0 || !/^[0-9a-fA-F]*$/.test(clean)) {
            fail('hex', 'Not an even-length hex string.');
        }
        var out = new Uint8Array(clean.length / 2);
        for (var i = 0; i < out.length; i++) {
            out[i] = parseInt(clean.substr(i * 2, 2), 16);
        }
        return out;
    }

    function resolveKeccak(keccak) {
        if (typeof keccak === 'function') {
            return keccak;
        }
        if (root && typeof root.keccak256 === 'function') {
            return root.keccak256;
        }
        if (root && root.sha3 && typeof root.sha3.keccak256 === 'function') {
            return root.sha3.keccak256;
        }
        if (nodeRequire) {
            try {
                return nodeRequire('../vendor/sha3.min.js').keccak256;
            } catch (e) {
                // fall through
            }
        }
        return fail('keccak', 'No keccak256: load /assets/js/vendor/sha3.min.js or pass a keccak function.');
    }

    /** keccak256 of bytes as 0x-prefixed lowercase hex, whatever shape the injected function returns. */
    function keccakBytes(bytes, keccak) {
        var out = resolveKeccak(keccak)(bytes);
        var hex = typeof out === 'string' ? out.replace(/^0x/i, '') : bytesToHex(out);
        if (!/^[0-9a-fA-F]{64}$/.test(hex)) {
            fail('keccak', 'The keccak function did not return 32 bytes.');
        }
        return '0x' + hex.toLowerCase();
    }

    function hashText(text, keccak) {
        return keccakBytes(utf8Bytes(text), keccak);
    }

    // ------------------------------------------------------------------ RCS-1

    /** A plain JSON object from any realm: its prototype is null or a root Object.prototype. */
    function isPlainObject(value) {
        if (value === null || typeof value !== 'object' || Array.isArray(value)) {
            return false;
        }
        if (Object.prototype.toString.call(value) !== '[object Object]') {
            return false;
        }
        var proto = Object.getPrototypeOf(value);
        return proto === null || Object.getPrototypeOf(proto) === null;
    }

    function escapeChar(ch) {
        switch (ch) {
            case '"': return '\\"';
            case '\\': return '\\\\';
            case '\b': return '\\b';
            case '\f': return '\\f';
            case '\n': return '\\n';
            case '\r': return '\\r';
            case '\t': return '\\t';
        }
        var code = ch.charCodeAt(0);
        return '\\u00' + (code < 16 ? '0' : '') + code.toString(16);
    }

    function quote(s) {
        if (!isWellFormed(s)) {
            fail('utf8', 'Strings must be well-formed Unicode (no lone surrogates).');
        }
        return '"' + s.replace(/["\\\u0000-\u001f]/g, escapeChar) + '"';
    }

    function enter(depth) {
        if (depth > MAX_DEPTH) {
            fail('depth', 'More than ' + MAX_DEPTH + ' nested objects and arrays.');
        }
    }

    /** depth: how many objects and arrays enclose value. */
    function serialise(value, depth) {
        if (value === null) {
            return 'null';
        }
        switch (typeof value) {
            case 'boolean':
                return value ? 'true' : 'false';
            case 'number':
                if (!isFinite(value) || Math.floor(value) !== value) {
                    return fail('float', 'Non-integer numbers are not allowed in RCS-1.');
                }
                if (value > MAX_SAFE_INTEGER || value < -MAX_SAFE_INTEGER) {
                    return fail('int_range', 'Integers must be within ±(2^53 − 1).');
                }
                return value === 0 ? '0' : String(value);
            case 'string':
                return quote(value);
            case 'object':
                if (Array.isArray(value)) {
                    enter(depth + 1);
                    var items = [];
                    for (var i = 0; i < value.length; i++) {
                        if (!(i in value)) {
                            fail('type', 'Sparse arrays are not allowed.');
                        }
                        items.push(serialise(value[i], depth + 1));
                    }
                    return '[' + items.join(',') + ']';
                }
                if (isPlainObject(value)) {
                    return serialiseObject(value, depth + 1);
                }
                return fail('type', 'Only plain objects, arrays, strings, integers, booleans and null are allowed.');
            default:
                return fail('type', 'Unsupported value type ' + typeof value + '.');
        }
    }

    /** depth: this object's depth (the top level is 1). Every key is checked before any value, as in PHP. */
    function serialiseObject(object, depth) {
        enter(depth);
        var keys = Object.keys(object);
        for (var k = 0; k < keys.length; k++) {
            if (!isWellFormed(keys[k])) {
                fail('utf8', 'Strings must be well-formed Unicode (no lone surrogates).');
            }
        }
        // Array.prototype.sort compares UTF-16 code units, which is the JCS key order.
        keys.sort();
        var members = [];
        for (var i = 0; i < keys.length; i++) {
            members.push(quote(keys[i]) + ':' + serialise(object[keys[i]], depth));
        }
        return '{' + members.join(',') + '}';
    }

    function canonicalise(value) {
        if (!isPlainObject(value)) {
            fail('not_object', 'RCS-1 input must be a JSON object.');
        }
        return serialiseObject(value, 1);
    }

    function hash(value, keccak) {
        return keccakBytes(utf8Bytes(canonicalise(value)), keccak);
    }

    // ------------------------------------------------------------------ dates and times (§4)

    function daysInMonth(y, m) {
        var leap = (y % 4 === 0 && y % 100 !== 0) || y % 400 === 0;
        return [31, leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31][m - 1];
    }

    /** [y, m, d] of a real "Y-m-d" date (years 0001–9999), or null. */
    function parseDate(value) {
        var m = typeof value === 'string' ? /^([0-9]{4})-([0-9]{2})-([0-9]{2})$/.exec(value) : null;
        if (!m) {
            return null;
        }
        var y = Number(m[1]);
        var mo = Number(m[2]);
        var d = Number(m[3]);
        return y >= 1 && mo >= 1 && mo <= 12 && d >= 1 && d <= daysInMonth(y, mo) ? [y, mo, d] : null;
    }

    /** [y, m, d, h, i, s] of a real datetime; fractionDigits 0 = none, 6 = exactly six, null = optional 1–6. */
    function parseDatetime(value, fractionDigits) {
        var fraction = fractionDigits === 0 ? '' : (fractionDigits === null ? '(?:\\.[0-9]{1,6})?' : '\\.[0-9]{' + fractionDigits + '}');
        var pattern = new RegExp('^([0-9]{4}-[0-9]{2}-[0-9]{2}) ([0-9]{2}):([0-9]{2}):([0-9]{2})' + fraction + '$');
        var m = typeof value === 'string' ? pattern.exec(value) : null;
        var date = m ? parseDate(m[1]) : null;
        if (!date) {
            return null;
        }
        var h = Number(m[2]);
        var i = Number(m[3]);
        var s = Number(m[4]);
        return h <= 23 && i <= 59 && s <= 59 ? [date[0], date[1], date[2], h, i, s] : null;
    }

    function intdiv(a, b) {
        return Math.floor(a / b);
    }

    /** Days since 1970-01-01 (H. Hinnant's days_from_civil, years ≥ 1). */
    function daysFromCivil(y, m, d) {
        y -= m <= 2 ? 1 : 0;
        var era = intdiv(y, 400);
        var yoe = y - era * 400;
        var doy = intdiv(153 * (m + (m > 2 ? -3 : 9)) + 2, 5) + d - 1;
        var doe = yoe * 365 + intdiv(yoe, 4) - intdiv(yoe, 100) + doy;
        return era * 146097 + doe - 719468;
    }

    /** [y, m, d] of a non-negative day count since 1970-01-01. */
    function civilFromDays(days) {
        var z = days + 719468;
        var era = intdiv(z, 146097);
        var doe = z - era * 146097;
        var yoe = intdiv(doe - intdiv(doe, 1460) + intdiv(doe, 36524) - intdiv(doe, 146096), 365);
        var doy = doe - (365 * yoe + intdiv(yoe, 4) - intdiv(yoe, 100));
        var mp = intdiv(5 * doy + 2, 153);
        var d = doy - intdiv(153 * mp + 2, 5) + 1;
        var m = mp < 10 ? mp + 3 : mp - 9;
        return [yoe + era * 400 + (m <= 2 ? 1 : 0), m, d];
    }

    function toChainTime(localSeconds) {
        var ts = localSeconds - HARARE_OFFSET_SECONDS;
        if (ts < 0) {
            fail('range', 'Times before 1970-01-01 02:00 (Harare) cannot go on chain.');
        }
        return ts;
    }

    function fromChainTime(ts) {
        if (typeof ts !== 'number' || !Number.isSafeInteger(ts) || ts < 0 || ts > MAX_CHAIN_TIME) {
            fail('range', 'The on-chain time is outside 1970–9999.');
        }
        return ts + HARARE_OFFSET_SECONDS;
    }

    function pad(n, width) {
        var s = String(n);
        while (s.length < width) {
            s = '0' + s;
        }
        return s;
    }

    /** A "Y-m-d" date as the unix time of 00:00 that day in Africa/Harare (UTC+2); null → 0. */
    function dateToChain(date) {
        if (date === null || date === undefined) {
            return 0;
        }
        var p = parseDate(date);
        if (!p) {
            fail('date', 'Not a "Y-m-d" date.');
        }
        return toChainTime(daysFromCivil(p[0], p[1], p[2]) * 86400);
    }

    /** A "Y-m-d H:i:s[.u]" datetime read as Africa/Harare (fraction truncated); null → 0. */
    function datetimeToChain(datetime) {
        if (datetime === null || datetime === undefined) {
            return 0;
        }
        var p = parseDatetime(datetime, null);
        if (!p) {
            fail('datetime', 'Not a "Y-m-d H:i:s" datetime.');
        }
        return toChainTime(daysFromCivil(p[0], p[1], p[2]) * 86400 + p[3] * 3600 + p[4] * 60 + p[5]);
    }

    /** The Africa/Harare "Y-m-d" containing an on-chain time; 0 → null. */
    function chainToDate(ts) {
        if (ts === 0) {
            return null;
        }
        var c = civilFromDays(intdiv(fromChainTime(ts), 86400));
        return pad(c[0], 4) + '-' + pad(c[1], 2) + '-' + pad(c[2], 2);
    }

    /** An on-chain time as Africa/Harare "Y-m-d H:i:s"; 0 → null. */
    function chainToDatetime(ts) {
        if (ts === 0) {
            return null;
        }
        var local = fromChainTime(ts);
        var c = civilFromDays(intdiv(local, 86400));
        var s = local % 86400;
        return pad(c[0], 4) + '-' + pad(c[1], 2) + '-' + pad(c[2], 2) + ' '
            + pad(intdiv(s, 3600), 2) + ':' + pad(intdiv(s % 3600, 60), 2) + ':' + pad(s % 60, 2);
    }

    // ------------------------------------------------------------------ ZRP scope (§5.6)

    function scopeList(scope) {
        if (typeof scope === 'string') {
            return scope === '' ? [] : scope.split(',');
        }
        if (Array.isArray(scope)) {
            return scope.slice();
        }
        return fail('scope', 'A scope is a list of names or a comma list.');
    }

    /** The scope bitmask of a list of names or of the stored comma list; duplicates are harmless. */
    function scopeMask(scope) {
        var names = scopeList(scope);
        var mask = 0;
        for (var i = 0; i < names.length; i++) {
            if (typeof names[i] !== 'string' || !hasOwn.call(SCOPE_BITS, names[i])) {
                fail('scope', 'Unknown ZRP scope.');
            }
            mask |= SCOPE_BITS[names[i]];
        }
        return mask;
    }

    /** The sorted scope names of a bitmask. */
    function scopeFromMask(mask) {
        if (typeof mask !== 'number' || !Number.isInteger(mask) || mask < 0 || mask > 7) {
            fail('scope', 'Unknown ZRP scope bit.');
        }
        return Object.keys(SCOPE_BITS).filter(function (name) {
            return (mask & SCOPE_BITS[name]) !== 0;
        }).sort();
    }

    // ------------------------------------------------------------------ keys (§2 C1, C2, C4, C5)

    function isUuid(value) {
        return typeof value === 'string' && UUID.test(value);
    }

    function requireUuid(value, what) {
        if (!isUuid(value)) {
            fail('id', 'The ' + what + ' is not a lowercase UUID.');
        }
        return value;
    }

    function recordKey(type, id, keccak) {
        if (ID_KEYED_TYPES.indexOf(type) === -1) {
            fail('schema_type', 'No id-derived key for this record type (certificate keys come from the verify token).');
        }
        return hashText(PREFIX + type + ':' + requireUuid(id, 'id'), keccak);
    }

    function propertyKey(id, keccak) {
        return recordKey('property', id, keccak);
    }

    function tenancyKey(id, keccak) {
        return recordKey('tenancy', id, keccak);
    }

    function zrpRequestKey(id, keccak) {
        return recordKey('zrp_request', id, keccak);
    }

    function institutionKey(id, keccak) {
        return recordKey('institution', id, keccak);
    }

    /** keccak256("potvms:certificate:" ‖ token): what anyone holding the QR link can compute (C2). */
    function certificateKey(token, keccak) {
        if (typeof token !== 'string' || !/^[A-Za-z0-9_-]+$/.test(token)) {
            fail('token', 'A certificate verify token must be non-empty base64url.');
        }
        return hashText(PREFIX + 'certificate:' + token, keccak);
    }

    function spaceKey(propertyId, unitId, keccak) {
        var unit = unitId === null || unitId === undefined ? 'whole' : requireUuid(unitId, 'unit id');
        return hashText(PREFIX + 'space:' + requireUuid(propertyId, 'property id') + ':' + unit, keccak);
    }

    /** Trim, collapse whitespace, upper-case ASCII only (see ChainKeys.php for why not full Unicode). */
    function normaliseStand(stand) {
        if (typeof stand !== 'string') {
            fail('stand', 'The stand number must be a string.');
        }
        if (!isWellFormed(stand)) {
            fail('utf8', 'The stand number is not well-formed Unicode.');
        }
        return stand.replace(STAND_WHITESPACE, ' ').replace(/^ +| +$/g, '').replace(/[a-z]+/g, function (s) {
            return s.toUpperCase();
        });
    }

    /** The original unsalted stand hash (C4); superseded on chain by blindedStandHash (§18). */
    function standHash(stand, keccak) {
        var normalised = normaliseStand(stand);
        if (normalised === '') {
            fail('stand', 'The stand number is empty.');
        }
        return hashText(PREFIX + 'stand:' + normalised, keccak);
    }

    /**
     * The stand hash that goes on chain (§18): keccak256("potvms:stand:v2:" + secret + ":" + normalised stand), with
     * the installation's secret (64 lowercase hex), so nobody without it can invert or test a stand number. Faults:
     * the stand first ("utf8", "stand"), then the secret ("secret"), as ChainKeys::blindedStandHash.
     */
    function blindedStandHash(stand, secret, keccak) {
        var normalised = normaliseStand(stand);
        if (normalised === '') {
            fail('stand', 'The stand number is empty.');
        }
        if (typeof secret !== 'string' || !/^[0-9a-f]{64}$/.test(secret)) {
            fail('secret', 'The stand-hash secret must be 32 bytes as 64 lowercase hex characters.');
        }
        return hashText(PREFIX + 'stand:v2:' + secret + ':' + normalised, keccak);
    }

    // ------------------------------------------------------------------ schema records (§4)

    function schemaOf(type) {
        if (typeof type !== 'string' || !hasOwn.call(SCHEMAS, type)) {
            fail('schema_type', 'Unknown or missing record type "t".');
        }
        return SCHEMAS[type];
    }

    function checkSalt(salted, salt) {
        if (!salted) {
            if (salt !== null && salt !== undefined) {
                fail('salt', 'This record type is not salted.');
            }
            return;
        }
        if (typeof salt !== 'string' || !/^[0-9a-f]{64}$/.test(salt)) {
            fail('salt', 'The salt must be 32 bytes as 64 lowercase hex characters.');
        }
    }

    function checkFieldNames(fields, values, reserved) {
        var names = fields.map(function (f) {
            return f[0];
        });
        Object.keys(values).forEach(function (key) {
            if (names.indexOf(key) === -1 && reserved.indexOf(key) === -1) {
                fail('unknown_field', 'Field "' + key + '" is not part of the schema.');
            }
        });
        names.forEach(function (name) {
            if (!hasOwn.call(values, name)) {
                fail('missing_field', 'Field "' + name + '" is missing.');
            }
        });
    }

    /** The schema version records of a type carry now (the base VERSION unless SCHEMA_VERSIONS says otherwise). */
    function versionOf(type) {
        return hasOwn.call(SCHEMA_VERSIONS, type) ? SCHEMA_VERSIONS[type] : VERSION;
    }

    /** A strictly ascending list (possibly empty) of committed ZRP subjects. */
    function isCanonicalSubjects(value) {
        if (!Array.isArray(value)) {
            return false;
        }
        for (var i = 0; i < value.length; i++) {
            if (typeof value[i] !== 'string' || !SUBJECT.test(value[i]) || (i > 0 && value[i - 1] >= value[i])) {
                return false;
            }
        }
        return true;
    }

    function isCanonicalScope(value) {
        if (!Array.isArray(value) || value.length === 0) {
            return false;
        }
        for (var i = 0; i < value.length; i++) {
            if (typeof value[i] !== 'string' || !hasOwn.call(SCOPE_BITS, value[i]) || (i > 0 && value[i - 1] >= value[i])) {
                return false;
            }
        }
        return true;
    }

    /**
     * The canonical {"bytes": hex} form of a stored audit value that is not UTF-8: exactly one member,
     * non-empty lowercase hex, and bytes that are NOT well-formed UTF-8 (valid text is a plain string).
     */
    function isStoredBytes(value) {
        if (!isPlainObject(value)) {
            return false;
        }
        var keys = Object.keys(value);
        if (keys.length !== 1 || keys[0] !== 'bytes' || typeof value.bytes !== 'string' || !/^(?:[0-9a-f]{2})+$/.test(value.bytes)) {
            return false;
        }
        return !isUtf8Bytes(hexToBytes(value.bytes));
    }

    /** Builder-only coercions to the canonical form; anything unexpected is left for checkField to refuse. */
    function coerce(kind, value) {
        kind = kind.charAt(0) === '?' ? kind.slice(1) : kind;
        if (kind === 'text') {
            if (typeof value === 'string') {
                return isWellFormed(value) ? value : { bytes: bytesToHex(wtf8Bytes(value)) };
            }
            if (isByteArray(value)) {
                var text = decodeUtf8(value);
                return text !== null ? text : { bytes: bytesToHex(value) };
            }
            return value;
        }
        if (kind === 'stand') {
            return typeof value === 'string' ? normaliseStand(value) : value;
        }
        if (kind === 'bool') {
            if (value === 1 || value === '1') {
                return true;
            }
            if (value === 0 || value === '0') {
                return false;
            }
            return value;
        }
        if (kind === 'scope') {
            if (typeof value !== 'string' && !Array.isArray(value)) {
                return value;
            }
            var names = scopeList(value);
            if (!names.every(function (n) {
                return typeof n === 'string';
            })) {
                return value;
            }
            return names.filter(function (n, i) {
                return names.indexOf(n) === i;
            }).sort();
        }
        if (kind === 'subjects') {
            if (!Array.isArray(value) || !value.every(function (s) {
                return typeof s === 'string';
            })) {
                return value;
            }
            return value.filter(function (s, i) {
                return value.indexOf(s) === i;
            }).sort();
        }
        return value;
    }

    function checkField(name, kind, value) {
        var nullable = kind.charAt(0) === '?';
        var base = nullable ? kind.slice(1) : kind;
        if (value === null) {
            if (nullable) {
                return null;
            }
            fail('field_type', 'Field "' + name + '" may not be null.');
        }
        var ok;
        if (base === 'bool') {
            ok = typeof value === 'boolean';
        } else if (base === 'scope') {
            ok = isCanonicalScope(value);
        } else if (base === 'subjects') {
            ok = isCanonicalSubjects(value);
        } else if (base === 'text' && typeof value !== 'string') {
            ok = isStoredBytes(value);
        } else {
            ok = typeof value === 'string';
            if (ok) {
                if (!isWellFormed(value)) {
                    fail('utf8', 'Strings must be well-formed Unicode (no lone surrogates).');
                }
                switch (base) {
                    case 'uuid': ok = isUuid(value); break;
                    case 'date': ok = parseDate(value) !== null; break;
                    case 'datetime': ok = parseDatetime(value, 0) !== null; break;
                    case 'datetime6': ok = parseDatetime(value, 6) !== null; break;
                    case 'stand': ok = value !== '' && normaliseStand(value) === value; break;
                }
            }
        }
        if (!ok) {
            fail('field_type', 'Field "' + name + '" is not a valid ' + base + '.');
        }
        return value;
    }

    /** A validated record of type: t, v, the schema fields (coerced) and salt (null for audit_entry). */
    function build(type, fields, salt) {
        var schema = schemaOf(type);
        checkSalt(schema[0], salt);
        if (!isPlainObject(fields)) {
            fail('not_object', 'Record fields must be a plain object.');
        }
        checkFieldNames(schema[1], fields, []);
        var record = { t: type, v: versionOf(type) };
        schema[1].forEach(function (f) {
            record[f[0]] = checkField(f[0], f[1], coerce(f[1], fields[f[0]]));
        });
        if (schema[0]) {
            record.salt = salt;
        }
        return record;
    }

    /** Rule 8 on a complete record (values must already be canonical); returns it unchanged. */
    function validate(record) {
        if (!isPlainObject(record)) {
            fail('not_object', 'A record must be a plain object.');
        }
        var schema = schemaOf(hasOwn.call(record, 't') ? record.t : undefined);
        if (!hasOwn.call(record, 'v') || record.v !== versionOf(record.t)) {
            fail('schema_version', 'Record version "v" must be the integer ' + versionOf(record.t) + '.');
        }
        if (schema[0] !== hasOwn.call(record, 'salt')) {
            fail('salt', schema[0] ? 'This record type needs a salt.' : 'This record type has no salt.');
        }
        if (schema[0]) {
            checkSalt(true, record.salt);
        }
        checkFieldNames(schema[1], record, schema[0] ? ['t', 'v', 'salt'] : ['t', 'v']);
        schema[1].forEach(function (f) {
            checkField(f[0], f[1], record[f[0]]);
        });
        return record;
    }

    function canonicaliseRecord(record) {
        return canonicalise(validate(record));
    }

    function hashRecord(record, keccak) {
        return keccakBytes(utf8Bytes(canonicaliseRecord(record)), keccak);
    }

    function fieldsOf(type) {
        return schemaOf(type)[1].map(function (f) {
            return f[0];
        });
    }

    /** 32 random bytes as 64 lowercase hex (crypto.getRandomValues: browsers and Node ≥ 19). */
    function newSalt() {
        var cryptoApi = root && root.crypto;
        if (!cryptoApi || typeof cryptoApi.getRandomValues !== 'function') {
            fail('salt', 'No secure random source (crypto.getRandomValues).');
        }
        return bytesToHex(cryptoApi.getRandomValues(new Uint8Array(32)));
    }

    return {
        VERSION: VERSION,
        SCHEMA_VERSIONS: SCHEMA_VERSIONS,
        versionOf: versionOf,
        MAX_SAFE_INTEGER: MAX_SAFE_INTEGER,
        MAX_DEPTH: MAX_DEPTH,
        HARARE_OFFSET_SECONDS: HARARE_OFFSET_SECONDS,
        SCOPE_BITS: SCOPE_BITS,
        ChainEncodingError: ChainEncodingError,
        // RCS-1
        canonicalise: canonicalise,
        hash: hash,
        // schema records
        types: function () {
            return Object.keys(SCHEMAS);
        },
        fields: fieldsOf,
        isSalted: function (type) {
            return schemaOf(type)[0];
        },
        build: build,
        forProperty: function (fields, salt) {
            return build('property', fields, salt);
        },
        forTenancy: function (fields, salt) {
            return build('tenancy', fields, salt);
        },
        forCertificate: function (fields, salt) {
            return build('certificate', fields, salt);
        },
        forZrpRequest: function (fields, salt) {
            return build('zrp_request', fields, salt);
        },
        forInstitution: function (fields, salt) {
            return build('institution', fields, salt);
        },
        forAuditEntry: function (fields) {
            return build('audit_entry', fields, null);
        },
        validate: validate,
        canonicaliseRecord: canonicaliseRecord,
        hashRecord: hashRecord,
        newSalt: newSalt,
        // keys
        recordKey: recordKey,
        propertyKey: propertyKey,
        tenancyKey: tenancyKey,
        zrpRequestKey: zrpRequestKey,
        institutionKey: institutionKey,
        certificateKey: certificateKey,
        spaceKey: spaceKey,
        standHash: standHash,
        blindedStandHash: blindedStandHash,
        normaliseStand: normaliseStand,
        hashText: hashText,
        // on-chain conversions
        dateToChain: dateToChain,
        datetimeToChain: datetimeToChain,
        chainToDate: chainToDate,
        chainToDatetime: chainToDatetime,
        scopeMask: scopeMask,
        scopeFromMask: scopeFromMask,
        // byte helpers (shared with merkle.js)
        utf8Bytes: utf8Bytes,
        isUtf8Bytes: isUtf8Bytes,
        bytesToHex: bytesToHex,
        hexToBytes: hexToBytes,
        keccakBytes: keccakBytes
    };
}));
