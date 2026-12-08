<?php

declare(strict_types=1);

namespace App\Services\Chain;

/**
 * A value cannot be canonicalised, keyed, converted for the chain or put in a Merkle tree
 * (CHAIN-ARCHITECTURE.md §3, §4, §8).
 *
 * $reason is a stable machine code shared with the JS implementation (canonical.js / merkle.js throw
 * a ChainEncodingError with the same `reason`), and the fixtures in tests/fixtures/canonical assert it:
 *
 *   not_object      the top level is not a JSON object
 *   type            unsupported value type (an object other than \stdClass, a closure, a resource)
 *   float           a non-integer number (PHP floats are rejected even when whole, e.g. 1.0)
 *   int_range       an integer outside ±(2^53 − 1)
 *   depth           more than RecordCanonicaliser::MAX_DEPTH (64) nested objects and arrays
 *   utf8            a string or key that is not valid UTF-8 (in JS: a lone surrogate); also hashText()
 *   schema_type     unknown or missing record type "t" (or a type a key derivation does not take)
 *   schema_version  "v" is not the type's current schema version (RecordCanonicaliser::versionOf)
 *   salt            salt missing, malformed (not 64 lowercase hex) or present on an unsalted type
 *   missing_field   a schema field is absent
 *   unknown_field   a field the schema does not have (including t, v or salt passed as a field)
 *   field_type      a field value has the wrong type or format
 *   id              a key derivation was given something other than a lowercase UUID
 *   token           a certificate verify token that is empty or not base64url
 *   stand           a stand number that is empty after normalisation
 *   secret          a stand-hash secret that is not 64 lowercase hex characters (§18)
 *   date, datetime  not a real "Y-m-d" / "Y-m-d H:i:s[.u]" value
 *   range           an on-chain time that would be negative
 *   scope           an unknown ZRP scope name or mask bit
 *   hex             not a 0x-prefixed 32-byte hex value
 *   empty           a Merkle tree with no leaves
 *   index           a leaf index outside the tree
 *
 * When one input has several faults, both languages report the first one met in this order: on entering
 * an object or array its depth; then every key of that object; then the values, in canonical key order
 * (arrays in index order), depth-first. Record checks run t, v, salt, field names (unknown before
 * missing), then the fields in §4 order.
 *
 * The message may name the offending field but never includes its value (values can be personal data).
 */
final class ChainEncodingException extends \InvalidArgumentException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
