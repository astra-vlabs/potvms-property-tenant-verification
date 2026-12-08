<?php

declare(strict_types=1);

namespace App\Services\Chain;

use App\Core\Keccak;

/**
 * RCS-1, the one canonical serialisation of POTVMS records for chain commitments (CHAIN-ARCHITECTURE.md
 * §3), and the v1 record schemas (§4). public/assets/js/chain/canonical.js is the byte-identical JS twin;
 * both are held to tests/fixtures/canonical/*.json.
 *
 * Generic RCS-1 (rules 1–7, a strict subset of RFC 8785 JCS):
 *
 *   RecordCanonicaliser::canonicalise($value)   the canonical UTF-8 text of a JSON object
 *   RecordCanonicaliser::hash($value)           '0x' . keccak256(that text)
 *
 * Schema records (rule 8): build from already-DECRYPTED plaintext (no DB access here), then commit:
 *
 *   $record = RecordCanonicaliser::forProperty([
 *       'id' => …, 'stand' => …, 'address' => $crypto->decrypt(…), 'city' => …, 'locality' => …,
 *       'property_type' => …, 'occupancy_type' => …, 'managed_by' => …,
 *   ], $salt);                                   // also forTenancy, forCertificate, forZrpRequest,
 *                                                // forInstitution ($fields, $salt), forAuditEntry($fields)
 *   $commitment = RecordCanonicaliser::hashRecord($record);
 *   $canonical  = RecordCanonicaliser::canonicaliseRecord($record);   // what chain_anchors keeps (encrypted)
 *   $salt       = RecordCanonicaliser::newSalt();                     // 32 random bytes, 64 lowercase hex
 *
 * Builders take exactly the §4 field names (missing → missing_field, extra → unknown_field), add "t",
 * "v" and "salt", and coerce only these: stand → ChainKeys::normaliseStand; requested_scope from a list or
 * the stored comma list → sorted unique list; subjects (zrp_request v2, §18) from a list → sorted unique
 * list; disclose_address from true/false/1/0/"1"/"0" → bool; an audit_entry text value that is not valid
 * UTF-8 → {"bytes": hex} (below).
 *
 * Schema versions ("v"): 1 for every type except zrp_request, which is 2 since it commits the people a
 * request covers (CHAIN-ARCHITECTURE.md §18: `subjects`, each "national_id:<normalised>" or
 * "passport:<normalised>"). A field-list change is always a new version (versionOf()).
 * validate() / canonicaliseRecord() / hashRecord() accept only a record already in that exact form.
 * Nullability follows the DB columns. Never pass HMAC lookup hashes or encrypted values (§4). Ids
 * (uuid fields) must be lowercase, as Uuid::v4() writes them: MySQL compares CHAR(36) ids without case,
 * so an id taken from a URL could differ in case from the stored one and would silently commit
 * differently. Build records from the stored row, never from request input.
 *
 * Stored bytes in audit entries. audit_logs rows are append-only and can never be repaired, and the DB
 * can hold bytes that are not UTF-8 (MariaDB's utf8mb4 stores CESU-style surrogates such as ED A0 80
 * verbatim, e.g. from a User-Agent header). So every audit_entry string field except created_at is of
 * kind "text": valid UTF-8 is committed as a JSON string, anything else, losslessly, as the object
 * {"bytes": "<lowercase hex of the stored bytes>"}. No other v1 field is an object, so this cannot
 * collide, and each stored value has exactly one form: validate() refuses {"bytes"} whose bytes are valid
 * UTF-8, and a raw invalid string. Salted records have no such form: they can be corrected, so invalid
 * UTF-8 there is refused ("utf8") and the record must be fixed before it is anchored.
 *
 * PHP-specific rules (the JS side has none of these ambiguities):
 *   - the top level is always an object: an empty PHP array there is {}; a non-empty list is refused;
 *   - below the top level an array is a JSON list when array_is_list() (so [] is []), else an object;
 *     use a \stdClass for an empty object;
 *   - integer keys of a map are written as strings (["9" => …] is {"9":…});
 *   - floats are refused even when whole (1.0, -0.0), and integers outside ±(2^53 − 1);
 *   - strings must be valid UTF-8 and are escaped by hand (json_encode would escape "/", U+2028/2029
 *     and, without flags, all non-ASCII);
 *   - keys sort by UTF-16 code units, like JS: that differs from byte order only for code points above
 *     U+FFFF against U+E000–U+FFFF;
 *   - at most MAX_DEPTH (64) nested objects and arrays, the top-level object included ("depth").
 *
 * JSON text and the generic canonicalise(): decode with json_decode($text, false) (objects as \stdClass).
 * An associative decode turns {"0":"a"} into a list and {} into [], which changes the bytes. Records are
 * immune: every v1 field is a scalar, a list of scope names or a {"bytes"} map, so
 * hashRecord(json_decode($canonical, true)) reproduces the commitment exactly (tested). Chain code should
 * only ever hash records (hashRecord), never re-canonicalise arbitrary JSON.
 *
 * Failures throw ChainEncodingException with a machine reason shared with JS (see there for the order
 * in which several faults in one input are reported); messages name fields but never values.
 */
final class RecordCanonicaliser
{
    /** The base schema version: every type's, unless SCHEMA_VERSIONS says otherwise. */
    public const VERSION = 1;

    /**
     * Types whose field list changed since v1 (CHAIN-ARCHITECTURE.md §18): zrp_request v2 adds `subjects`.
     */
    public const SCHEMA_VERSIONS = [self::TYPE_ZRP_REQUEST => 2];

    /** A committed ZRP subject: its identifier kind and the normalised identifier (Hasher::normalise). */
    public const SUBJECT_PATTERN = '/^(?:national_id|passport):[A-Z0-9]{1,64}$/D';

    public const TYPE_PROPERTY = 'property';
    public const TYPE_TENANCY = 'tenancy';
    public const TYPE_CERTIFICATE = 'certificate';
    public const TYPE_ZRP_REQUEST = 'zrp_request';
    public const TYPE_INSTITUTION = 'institution';
    public const TYPE_AUDIT_ENTRY = 'audit_entry';

    public const MAX_SAFE_INTEGER = 9007199254740991;

    /** Most objects and arrays that may be nested, the top-level object included. */
    public const MAX_DEPTH = 64;

    /**
     * type => [salted, [field => kind]]. Kinds: uuid (lowercase), string, text (audit only: a string, or
     * {"bytes": hex} for stored bytes that are not UTF-8), date, datetime ("Y-m-d H:i:s"), datetime6
     * ("Y-m-d H:i:s.u"), bool, stand, scope, subjects (a strictly ascending list, possibly empty, of
     * SUBJECT_PATTERN strings); a leading "?" allows null.
     */
    private const SCHEMAS = [
        self::TYPE_PROPERTY => [true, [
            'id' => 'uuid',
            'stand' => 'stand',
            'address' => 'string',
            'city' => 'string',
            'locality' => '?string',
            'property_type' => 'string',
            'occupancy_type' => 'string',
            'managed_by' => 'uuid',
        ]],
        self::TYPE_TENANCY => [true, [
            'id' => 'uuid',
            'reference' => 'string',
            'property_id' => 'uuid',
            'unit_id' => '?uuid',
            'tenant_profile_id' => '?uuid',
            'landlord_institution_id' => 'uuid',
            'start_date' => 'date',
            'end_date' => '?date',
        ]],
        self::TYPE_CERTIFICATE => [true, [
            'id' => 'uuid',
            'reference' => 'string',
            'tenancy_id' => 'uuid',
            'tenant_profile_id' => 'uuid',
            'holder_name' => '?string',
            'certified_address' => '?string',
            'certified_city' => '?string',
            'certified_unit_label' => '?string',
            'disclose_address' => 'bool',
            'issued_at' => 'datetime',
            'expires_at' => 'datetime',
        ]],
        self::TYPE_ZRP_REQUEST => [true, [
            'id' => 'uuid',
            'reference' => 'string',
            'officer_user_id' => 'uuid',
            'institution_id' => 'uuid',
            'docket_reference' => 'string',
            'lawful_purpose' => 'string',
            'requested_scope' => 'scope',
            'requested_expires_at' => 'datetime',
            'subjects' => 'subjects',
        ]],
        self::TYPE_INSTITUTION => [true, [
            'id' => 'uuid',
            'code' => 'string',
            'type' => 'string',
            'access_level' => 'string',
        ]],
        // Every audit_logs column, as stored. Audit rows are immutable, so every value must stay
        // committable rather than block its batch forever: ids are not checked as UUIDs, and any stored
        // bytes are accepted ("text"). created_at is a DATETIME(6) column, so its format is guaranteed.
        self::TYPE_AUDIT_ENTRY => [false, [
            'id' => 'text',
            'actor_user_id' => '?text',
            'actor_institution_id' => '?text',
            'actor_role' => '?text',
            'action' => 'text',
            'subject_type' => '?text',
            'subject_id' => '?text',
            'outcome' => 'text',
            'purpose' => '?text',
            'query_digest' => '?text',
            'ip_address' => '?text',
            'user_agent' => '?text',
            'context' => '?text',
            'created_at' => 'datetime6',
        ]],
    ];

    /** @var array<string, string>|null */
    private static ?array $escapes = null;

    // ------------------------------------------------------------------ generic RCS-1

    /**
     * The canonical UTF-8 text of a JSON object (an array map or a \stdClass). For JSON text, decode
     * with json_decode($text, false) first (see the class comment).
     */
    public static function canonicalise(mixed $value): string
    {
        if ($value instanceof \stdClass) {
            return self::object(get_object_vars($value), 1);
        }
        if (is_array($value) && ($value === [] || !array_is_list($value))) {
            return self::object($value, 1);
        }

        throw new ChainEncodingException('not_object', 'RCS-1 input must be a JSON object.');
    }

    /**
     * keccak256 of canonicalise($value), as 0x-prefixed lowercase hex.
     */
    public static function hash(mixed $value): string
    {
        return '0x' . Keccak::hash(self::canonicalise($value));
    }

    // ------------------------------------------------------------------ schema records

    /**
     * @return list<string>
     */
    public static function types(): array
    {
        return array_keys(self::SCHEMAS);
    }

    /**
     * The schema's fields for a type, in §4 order (without t, v and salt).
     *
     * @return list<string>
     */
    public static function fields(string $type): array
    {
        return array_keys(self::schema($type)[1]);
    }

    public static function isSalted(string $type): bool
    {
        return self::schema($type)[0];
    }

    /**
     * The schema version ("v") records of $type carry now; the base VERSION for types without a schema of
     * their own (an account or an audit batch anchor records it too).
     */
    public static function versionOf(string $type): int
    {
        return self::SCHEMA_VERSIONS[$type] ?? self::VERSION;
    }

    /**
     * A fresh commitment salt: 32 random bytes as 64 lowercase hex characters (kept in chain_anchors.salt).
     */
    public static function newSalt(): string
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * Well-formed UTF-8 (Unicode Table 3-7: no overlongs, no surrogates, nothing above U+10FFFF), the
     * same rule as canonical.js isUtf8Bytes; tests/fixtures/canonical/utf8.json holds both to it.
     */
    public static function isUtf8(string $bytes): bool
    {
        return preg_match('//u', $bytes) === 1;
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    public static function forProperty(array $fields, string $salt): array
    {
        return self::build(self::TYPE_PROPERTY, $fields, $salt);
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    public static function forTenancy(array $fields, string $salt): array
    {
        return self::build(self::TYPE_TENANCY, $fields, $salt);
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    public static function forCertificate(array $fields, string $salt): array
    {
        return self::build(self::TYPE_CERTIFICATE, $fields, $salt);
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    public static function forZrpRequest(array $fields, string $salt): array
    {
        return self::build(self::TYPE_ZRP_REQUEST, $fields, $salt);
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    public static function forInstitution(array $fields, string $salt): array
    {
        return self::build(self::TYPE_INSTITUTION, $fields, $salt);
    }

    /**
     * An audit_logs row as a record (unsalted: only the batch's Merkle root goes on chain).
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    public static function forAuditEntry(array $fields): array
    {
        return self::build(self::TYPE_AUDIT_ENTRY, $fields, null);
    }

    /**
     * Builds a validated record of $type: t, v, the schema fields (coerced as described above) and salt.
     *
     * @param array<array-key, mixed> $fields exactly the schema's fields
     * @param string|null $salt 64 lowercase hex for salted types, null for audit_entry
     * @return array<string, mixed>
     */
    public static function build(string $type, array $fields, ?string $salt): array
    {
        [$salted, $schema] = self::schema($type);
        self::checkSalt($salted, $salt);
        self::checkFieldNames($schema, $fields, []);

        $record = ['t' => $type, 'v' => self::versionOf($type)];
        foreach ($schema as $name => $kind) {
            $record[$name] = self::field($name, $kind, self::coerce($kind, $fields[$name]));
        }
        if ($salted) {
            $record['salt'] = $salt;
        }

        return $record;
    }

    /**
     * Checks a complete record against its schema (rule 8) and returns it unchanged. Stricter than the
     * builders: values must already be canonical (normalised stand, sorted scope list, real booleans).
     *
     * @param array<array-key, mixed> $record
     * @return array<array-key, mixed>
     */
    public static function validate(array $record): array
    {
        $type = $record['t'] ?? null;
        if (!is_string($type) || !isset(self::SCHEMAS[$type])) {
            throw new ChainEncodingException('schema_type', 'Unknown or missing record type "t".');
        }
        if (!array_key_exists('v', $record) || $record['v'] !== self::versionOf($type)) {
            throw new ChainEncodingException('schema_version', 'Record version "v" must be the integer ' . self::versionOf($type) . '.');
        }
        [$salted, $schema] = self::SCHEMAS[$type];
        if ($salted !== array_key_exists('salt', $record)) {
            throw new ChainEncodingException('salt', $salted ? 'A ' . $type . ' record needs a salt.' : 'A ' . $type . ' record has no salt.');
        }
        if ($salted) {
            self::checkSalt(true, $record['salt']);
        }
        self::checkFieldNames($schema, $record, $salted ? ['t', 'v', 'salt'] : ['t', 'v']);
        foreach ($schema as $name => $kind) {
            self::field($name, $kind, $record[$name]);
        }

        return $record;
    }

    /**
     * @param array<array-key, mixed> $record
     */
    public static function canonicaliseRecord(array $record): string
    {
        return self::canonicalise(self::validate($record));
    }

    /**
     * The record's commitment: 0x-prefixed keccak256 of its canonical text.
     *
     * @param array<array-key, mixed> $record
     */
    public static function hashRecord(array $record): string
    {
        return '0x' . Keccak::hash(self::canonicaliseRecord($record));
    }

    // ------------------------------------------------------------------ serialisation internals

    /**
     * @param int $depth how many objects and arrays enclose $value
     */
    private static function value(mixed $value, int $depth): string
    {
        if ($value === null) {
            return 'null';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value)) {
            if ($value > self::MAX_SAFE_INTEGER || $value < -self::MAX_SAFE_INTEGER) {
                throw new ChainEncodingException('int_range', 'Integers must be within ±(2^53 − 1).');
            }

            return (string) $value;
        }
        if (is_float($value)) {
            if (is_finite($value) && floor($value) === $value && abs($value) > self::MAX_SAFE_INTEGER) {
                throw new ChainEncodingException('int_range', 'Integers must be within ±(2^53 − 1).');
            }

            throw new ChainEncodingException('float', 'Floats are not allowed in RCS-1 (use an integer or a string).');
        }
        if (is_string($value)) {
            return self::string($value);
        }
        if (is_array($value)) {
            if (!array_is_list($value)) {
                return self::object($value, $depth + 1);
            }
            self::enter($depth + 1);
            $items = [];
            foreach ($value as $item) {
                $items[] = self::value($item, $depth + 1);
            }

            return '[' . implode(',', $items) . ']';
        }
        if ($value instanceof \stdClass) {
            return self::object(get_object_vars($value), $depth + 1);
        }

        throw new ChainEncodingException('type', 'Unsupported value type ' . get_debug_type($value) . '.');
    }

    private static function enter(int $depth): void
    {
        if ($depth > self::MAX_DEPTH) {
            throw new ChainEncodingException('depth', 'More than ' . self::MAX_DEPTH . ' nested objects and arrays.');
        }
    }

    /**
     * Every key is checked before any value, and values are serialised in canonical key order, so an
     * input with several faults reports the same one as canonical.js.
     *
     * @param array<array-key, mixed> $map
     * @param int $depth this object's depth (the top-level object is 1)
     */
    private static function object(array $map, int $depth): string
    {
        self::enter($depth);
        $entries = [];
        $ascii = true;
        foreach ($map as $key => $item) {
            $key = (string) $key;
            self::assertUtf8($key);
            $ascii = $ascii && preg_match('/[\x80-\xFF]/', $key) !== 1;
            $entries[] = [$key, $item];
        }
        if ($ascii) {
            usort($entries, static fn (array $a, array $b): int => strcmp($a[0], $b[0]));
        } else {
            // Compare as UTF-16 code units (JS / JCS order): big-endian UTF-16 bytes compare the same way.
            foreach ($entries as $i => $entry) {
                $entries[$i][2] = mb_convert_encoding($entry[0], 'UTF-16BE', 'UTF-8');
            }
            usort($entries, static fn (array $a, array $b): int => strcmp($a[2], $b[2]));
        }

        $members = [];
        foreach ($entries as $entry) {
            $members[] = self::string($entry[0]) . ':' . self::value($entry[1], $depth);
        }

        return '{' . implode(',', $members) . '}';
    }

    /**
     * A JSON string escaped exactly as JCS / ECMAScript JSON.stringify: \" \\ \b \f \n \r \t, other
     * C0 controls as \u00xx (lowercase hex), everything else (including "/", DEL and non-ASCII) raw.
     */
    private static function string(string $value): string
    {
        self::assertUtf8($value);

        return '"' . strtr($value, self::escapes()) . '"';
    }

    private static function assertUtf8(string $value): void
    {
        if (!self::isUtf8($value)) {
            throw new ChainEncodingException('utf8', 'Strings must be valid UTF-8.');
        }
    }

    /**
     * @return array<string, string>
     */
    private static function escapes(): array
    {
        if (self::$escapes === null) {
            $map = ['"' => '\\"', '\\' => '\\\\'];
            for ($c = 0; $c < 0x20; $c++) {
                $map[chr($c)] = sprintf('\\u%04x', $c);
            }
            $map["\x08"] = '\\b';
            $map["\x09"] = '\\t';
            $map["\x0A"] = '\\n';
            $map["\x0C"] = '\\f';
            $map["\x0D"] = '\\r';
            self::$escapes = $map;
        }

        return self::$escapes;
    }

    // ------------------------------------------------------------------ schema internals

    /**
     * @return array{0: bool, 1: array<string, string>}
     */
    private static function schema(string $type): array
    {
        if (!isset(self::SCHEMAS[$type])) {
            throw new ChainEncodingException('schema_type', 'Unknown record type "' . $type . '".');
        }

        return self::SCHEMAS[$type];
    }

    private static function checkSalt(bool $salted, mixed $salt): void
    {
        if (!$salted) {
            if ($salt !== null) {
                throw new ChainEncodingException('salt', 'This record type is not salted.');
            }

            return;
        }
        if (!is_string($salt) || preg_match('/^[0-9a-f]{64}$/D', $salt) !== 1) {
            throw new ChainEncodingException('salt', 'The salt must be 32 bytes as 64 lowercase hex characters.');
        }
    }

    /**
     * @param array<string, string> $schema
     * @param array<array-key, mixed> $values
     * @param list<string> $reserved keys allowed besides the schema fields
     */
    private static function checkFieldNames(array $schema, array $values, array $reserved): void
    {
        foreach (array_keys($values) as $key) {
            if (!is_string($key) || (!isset($schema[$key]) && !in_array($key, $reserved, true))) {
                throw new ChainEncodingException('unknown_field', 'Field "' . $key . '" is not part of the schema.');
            }
        }
        foreach (array_keys($schema) as $name) {
            if (!array_key_exists($name, $values)) {
                throw new ChainEncodingException('missing_field', 'Field "' . $name . '" is missing.');
            }
        }
    }

    /**
     * Builder-only coercions to the canonical form (see the class comment). Anything unexpected is left
     * for field() to refuse.
     */
    private static function coerce(string $kind, mixed $value): mixed
    {
        switch (ltrim($kind, '?')) {
            case 'text':
                // Stored bytes that are not UTF-8 are committed losslessly (see the class comment).
                return is_string($value) && !self::isUtf8($value) ? ['bytes' => bin2hex($value)] : $value;
            case 'stand':
                return is_string($value) ? ChainKeys::normaliseStand($value) : $value;
            case 'bool':
                return match (true) {
                    $value === 1, $value === '1' => true,
                    $value === 0, $value === '0' => false,
                    default => $value,
                };
            case 'scope':
                if (!is_string($value) && !is_array($value)) {
                    return $value;
                }
                $names = ChainKeys::scopeList($value);
                if (array_filter($names, 'is_string') !== $names) {
                    return $value;
                }
                $names = array_values(array_unique($names));
                sort($names, SORT_STRING);

                return $names;
            case 'subjects':
                if (!is_array($value) || !array_is_list($value) || array_filter($value, 'is_string') !== $value) {
                    return $value;
                }
                $subjects = array_values(array_unique($value));
                sort($subjects, SORT_STRING);

                return $subjects;
            default:
                return $value;
        }
    }

    /**
     * Checks one field value against its kind and returns it.
     */
    private static function field(string $name, string $kind, mixed $value): mixed
    {
        $nullable = str_starts_with($kind, '?');
        $kind = ltrim($kind, '?');
        if ($value === null) {
            if ($nullable) {
                return null;
            }
            throw new ChainEncodingException('field_type', 'Field "' . $name . '" may not be null.');
        }

        $ok = match ($kind) {
            'bool' => is_bool($value),
            'scope' => self::isCanonicalScope($value),
            'subjects' => self::isCanonicalSubjects($value),
            'text' => is_string($value) || self::isStoredBytes($value),
            default => is_string($value),
        };
        if ($ok && is_string($value)) {
            self::assertUtf8($value);
            $ok = match ($kind) {
                'uuid' => ChainKeys::isUuid($value),
                'date' => ChainKeys::parseDate($value) !== null,
                'datetime' => ChainKeys::parseDatetime($value, 0) !== null,
                'datetime6' => ChainKeys::parseDatetime($value, 6) !== null,
                'stand' => $value !== '' && ChainKeys::normaliseStand($value) === $value,
                default => true,
            };
        }
        if (!$ok) {
            throw new ChainEncodingException('field_type', 'Field "' . $name . '" is not a valid ' . $kind . '.');
        }

        return $value;
    }

    /**
     * The canonical {"bytes": hex} form of a stored audit value that is not UTF-8: exactly one member,
     * non-empty lowercase hex, and bytes that are NOT valid UTF-8 (valid text must be a plain string, so
     * each stored value has one form). An array map or a \stdClass.
     */
    private static function isStoredBytes(mixed $value): bool
    {
        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);
        }
        if (!is_array($value) || count($value) !== 1 || !isset($value['bytes']) || !is_string($value['bytes'])) {
            return false;
        }
        $hex = $value['bytes'];

        return preg_match('/^(?:[0-9a-f]{2})+$/D', $hex) === 1 && !self::isUtf8((string) hex2bin($hex));
    }

    /**
     * A non-empty, strictly ascending list of known ZRP scope names.
     */
    private static function isCanonicalScope(mixed $value): bool
    {
        if (!is_array($value) || $value === [] || !array_is_list($value)) {
            return false;
        }
        $previous = null;
        foreach ($value as $name) {
            if (!is_string($name) || !isset(ChainKeys::SCOPE_BITS[$name]) || ($previous !== null && strcmp($previous, $name) >= 0)) {
                return false;
            }
            $previous = $name;
        }

        return true;
    }

    /**
     * A strictly ascending list (possibly empty) of committed ZRP subjects (SUBJECT_PATTERN), in byte order.
     */
    private static function isCanonicalSubjects(mixed $value): bool
    {
        if (!is_array($value) || !array_is_list($value)) {
            return false;
        }
        $previous = null;
        foreach ($value as $subject) {
            $ascending = $previous === null || (is_string($subject) && strcmp($previous, $subject) < 0);
            if (!is_string($subject) || preg_match(self::SUBJECT_PATTERN, $subject) !== 1 || !$ascending) {
                return false;
            }
            $previous = $subject;
        }

        return true;
    }
}
