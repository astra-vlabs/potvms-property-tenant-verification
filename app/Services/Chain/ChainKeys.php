<?php

declare(strict_types=1);

namespace App\Services\Chain;

use App\Core\Keccak;

/**
 * Stable on-chain keys and the on-chain encodings of POTVMS values (CHAIN-ARCHITECTURE.md §2, §4).
 *
 * Keys are keccak256 of a UTF-8 string (not of a canonical object), returned as 0x-prefixed lowercase
 * bytes32 hex. The same functions, with the same names, are in public/assets/js/chain/canonical.js,
 * and tests/fixtures/canonical/keys.json holds the cases both implementations must agree on.
 *
 *   ChainKeys::propertyKey($id)              keccak256("potvms:property:" ‖ id)            (C1)
 *   ChainKeys::tenancyKey($id)               keccak256("potvms:tenancy:" ‖ id)             (C1)
 *   ChainKeys::zrpRequestKey($id)            keccak256("potvms:zrp_request:" ‖ id)         (C1)
 *   ChainKeys::institutionKey($id)           keccak256("potvms:institution:" ‖ id)         (C1)
 *   ChainKeys::certificateKey($verifyToken)  keccak256("potvms:certificate:" ‖ token)      (C2: the QR token, not the id)
 *   ChainKeys::spaceKey($propertyId, $unitId|null)
 *                                            keccak256("potvms:space:" ‖ property ‖ ":" ‖ (unit or "whole"))  (C5)
 *   ChainKeys::standHash($standNumber)       keccak256("potvms:stand:" ‖ normaliseStand(stand))  (C4; superseded by:)
 *   ChainKeys::blindedStandHash($standNumber, $secret)
 *                                            keccak256("potvms:stand:v2:" ‖ secret ‖ ":" ‖ normaliseStand(stand))  (§18)
 *
 *   ChainKeys::dateToChain('2026-09-26')             unix time of 00:00 that day in Africa/Harare (UTC+2); null → 0
 *   ChainKeys::datetimeToChain('2026-09-26 14:30:05') unix time of that Harare wall-clock time; null → 0
 *   ChainKeys::chainToDate($ts) / chainToDatetime($ts)  the reverse; 0 → null (an open date)
 *   ChainKeys::scopeMask(['identity_summary', …])    ZRP scope bitmask (1, 2, 4); also takes the stored comma list
 *   ChainKeys::scopeFromMask(5)                      ['identity_summary', 'tenancy_history'] (sorted)
 *
 * Identifiers are hashed exactly as stored (no case folding), and ids must be lowercase UUIDs as
 * Uuid::v4() writes them (anything else is refused with reason "id"): MySQL compares CHAR(36) ids without
 * case, so a row found by an upper-case id from a URL would otherwise yield a silently different key.
 * Derive keys from the stored row, never from request input. hashText() refuses text that is not valid
 * UTF-8 ("utf8"), like its JS twin. Harare time is a fixed UTC+2: the zone has no DST, and a fixed offset
 * avoids the tz database's pre-1903 local mean time.
 *
 * Stand normalisation is trim + collapse whitespace + upper-case, as PropertyService stores it, but
 * restricted so PHP and every JS engine agree byte for byte: the whitespace set is spelled out (it is
 * PCRE's Unicode \s, which differs from JS \s at U+0085, U+180E and U+FEFF), and only ASCII a–z is
 * upper-cased (Unicode case tables differ between PHP 8.2 and current JS engines for letters added since
 * Unicode 14). On a stored stand_number, which PropertyService already upper-cased with mb_strtoupper,
 * this is the identity, so the stand hash is keccak256("potvms:stand:" ‖ stored value).
 */
final class ChainKeys
{
    public const PREFIX = 'potvms:';

    /** Africa/Harare is UTC+2 all year. */
    public const HARARE_OFFSET_SECONDS = 7200;

    /** Largest on-chain time the date conversions accept: 9999-12-31 23:59:59 in Harare. */
    public const MAX_CHAIN_TIME = 253402293599;

    /** ZRP scope bits (CHAIN-ARCHITECTURE.md §5.6). */
    public const SCOPE_BITS = [
        'identity_summary' => 1,
        'current_residence' => 2,
        'tenancy_history' => 4,
    ];

    /** Record types whose key is derived from the record id (certificates use the verify token instead). */
    public const ID_KEYED_TYPES = ['property', 'tenancy', 'zrp_request', 'institution'];

    /** PCRE's Unicode \s, spelled out so PHP and JS use one set. */
    private const WHITESPACE = '\x{0009}-\x{000D}\x{0020}\x{0085}\x{00A0}\x{1680}\x{180E}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}';

    /** Lowercase only (see the class comment). */
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    // ------------------------------------------------------------------ keys

    public static function recordKey(string $type, string $id): string
    {
        if (!in_array($type, self::ID_KEYED_TYPES, true)) {
            throw new ChainEncodingException(
                'schema_type',
                'No id-derived key for record type "' . $type . '" (certificate keys come from the verify token).',
            );
        }

        return self::hashText(self::PREFIX . $type . ':' . self::uuid($id, 'id'));
    }

    public static function propertyKey(string $propertyId): string
    {
        return self::recordKey('property', $propertyId);
    }

    public static function tenancyKey(string $tenancyId): string
    {
        return self::recordKey('tenancy', $tenancyId);
    }

    public static function zrpRequestKey(string $requestId): string
    {
        return self::recordKey('zrp_request', $requestId);
    }

    public static function institutionKey(string $institutionId): string
    {
        return self::recordKey('institution', $institutionId);
    }

    /**
     * The certificate key a bank officer can compute from the QR/link token alone (C2, TC31). The token
     * is used exactly as issued (base64url is case-sensitive), so derive it from the stored token, not
     * from a lookup-normalised one.
     */
    public static function certificateKey(string $verifyToken): string
    {
        if (preg_match('/^[A-Za-z0-9_-]+$/D', $verifyToken) !== 1) {
            throw new ChainEncodingException('token', 'A certificate verify token must be non-empty base64url.');
        }

        return self::hashText(self::PREFIX . 'certificate:' . $verifyToken);
    }

    /**
     * The occupancy space of a tenancy (C5): a unit, or the whole property when $unitId is null.
     */
    public static function spaceKey(string $propertyId, ?string $unitId): string
    {
        $unit = $unitId === null ? 'whole' : self::uuid($unitId, 'unit id');

        return self::hashText(self::PREFIX . 'space:' . self::uuid($propertyId, 'property id') . ':' . $unit);
    }

    /**
     * The original, unsalted stand hash of C4. NOT what goes on chain any more (CHAIN-ARCHITECTURE.md §18): a stand
     * number has little entropy ("STAND 4521 AVONDALE"), so this hash inverts by enumeration in milliseconds, and a
     * certificate's public chain data leads to it. Kept as the primitive the fixtures and the contract tests use.
     */
    public static function standHash(string $standNumber): string
    {
        $stand = self::normaliseStand($standNumber);
        if ($stand === '') {
            throw new ChainEncodingException('stand', 'The stand number is empty.');
        }

        return self::hashText(self::PREFIX . 'stand:' . $stand);
    }

    /**
     * The stand hash that goes on chain (CHAIN-ARCHITECTURE.md §18, amending §2 C4): keccak256("potvms:stand:v2:" ‖
     * secret ‖ ":" ‖ normaliseStand(stand)), where secret is the installation's stand-hash secret (32 random bytes
     * as 64 lowercase hex, kept encrypted in chain_secrets and never on chain). Still deterministic, so the
     * contract detects a stand registered twice, but only POTVMS can compute it: nobody can invert it by trying
     * stand numbers, or test whether a given stand is registered. Faults: the stand first ("utf8", "stand"),
     * then the secret ("secret").
     */
    public static function blindedStandHash(string $standNumber, string $secret): string
    {
        $stand = self::normaliseStand($standNumber);
        if ($stand === '') {
            throw new ChainEncodingException('stand', 'The stand number is empty.');
        }
        if (preg_match('/^[0-9a-f]{64}$/D', $secret) !== 1) {
            throw new ChainEncodingException('secret', 'The stand-hash secret must be 32 bytes as 64 lowercase hex characters.');
        }

        return self::hashText(self::PREFIX . 'stand:v2:' . $secret . ':' . $stand);
    }

    /**
     * Trim, collapse runs of whitespace to one space and upper-case ASCII letters (see the class comment).
     */
    public static function normaliseStand(string $standNumber): string
    {
        $collapsed = preg_replace('/[' . self::WHITESPACE . ']+/u', ' ', $standNumber);
        if ($collapsed === null) {
            throw new ChainEncodingException('utf8', 'The stand number is not valid UTF-8.');
        }

        return strtr(trim($collapsed, ' '), 'abcdefghijklmnopqrstuvwxyz', 'ABCDEFGHIJKLMNOPQRSTUVWXYZ');
    }

    /**
     * keccak256 of a UTF-8 string, as 0x-prefixed lowercase hex. Bytes that are not valid UTF-8 are
     * refused ("utf8"), as in JS, where such text cannot exist.
     */
    public static function hashText(string $text): string
    {
        if (!RecordCanonicaliser::isUtf8($text)) {
            throw new ChainEncodingException('utf8', 'Key text must be valid UTF-8.');
        }

        return '0x' . Keccak::hash($text);
    }

    // ------------------------------------------------------------------ on-chain time (§4)

    /**
     * A SQL DATE ("Y-m-d") as the unix time of 00:00 that day in Africa/Harare; null (an open end date) → 0.
     */
    public static function dateToChain(?string $date): int
    {
        if ($date === null) {
            return 0;
        }
        $parts = self::parseDate($date);
        if ($parts === null) {
            throw new ChainEncodingException('date', 'Not a "Y-m-d" date.');
        }

        return self::toChainTime(self::daysFromCivil(...$parts) * 86400);
    }

    /**
     * A SQL DATETIME ("Y-m-d H:i:s", optionally with a fraction, which is truncated) read as Africa/Harare
     * wall-clock time; null → 0.
     */
    public static function datetimeToChain(?string $datetime): int
    {
        if ($datetime === null) {
            return 0;
        }
        $parts = self::parseDatetime($datetime, null);
        if ($parts === null) {
            throw new ChainEncodingException('datetime', 'Not a "Y-m-d H:i:s" datetime.');
        }
        [$y, $m, $d, $h, $i, $s] = $parts;

        return self::toChainTime(self::daysFromCivil($y, $m, $d) * 86400 + $h * 3600 + $i * 60 + $s);
    }

    /**
     * The Africa/Harare date ("Y-m-d") containing an on-chain time; 0 → null (an open date).
     */
    public static function chainToDate(int $timestamp): ?string
    {
        if ($timestamp === 0) {
            return null;
        }
        [$y, $m, $d] = self::civilFromDays(intdiv(self::fromChainTime($timestamp), 86400));

        return sprintf('%04d-%02d-%02d', $y, $m, $d);
    }

    /**
     * An on-chain time as Africa/Harare "Y-m-d H:i:s"; 0 → null.
     */
    public static function chainToDatetime(int $timestamp): ?string
    {
        if ($timestamp === 0) {
            return null;
        }
        $local = self::fromChainTime($timestamp);
        [$y, $m, $d] = self::civilFromDays(intdiv($local, 86400));
        $seconds = $local % 86400;

        return sprintf('%04d-%02d-%02d %02d:%02d:%02d', $y, $m, $d, intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
    }

    // ------------------------------------------------------------------ ZRP scope (§5.6)

    /**
     * The scope bitmask of a list of scope names or of the stored comma list ("a,b"). Duplicates are
     * harmless; an empty list is 0.
     *
     * @param list<string>|string $scope
     */
    public static function scopeMask(array|string $scope): int
    {
        $mask = 0;
        foreach (self::scopeList($scope) as $name) {
            if (!is_string($name) || !isset(self::SCOPE_BITS[$name])) {
                throw new ChainEncodingException('scope', 'Unknown ZRP scope.');
            }
            $mask |= self::SCOPE_BITS[$name];
        }

        return $mask;
    }

    /**
     * The scope names of a bitmask, sorted (the order a zrp_request record lists them in).
     *
     * @return list<string>
     */
    public static function scopeFromMask(int $mask): array
    {
        if ($mask < 0 || $mask > array_sum(self::SCOPE_BITS)) {
            throw new ChainEncodingException('scope', 'Unknown ZRP scope bit.');
        }
        $names = [];
        foreach (self::SCOPE_BITS as $name => $bit) {
            if (($mask & $bit) !== 0) {
                $names[] = $name;
            }
        }
        sort($names, SORT_STRING);

        return $names;
    }

    /**
     * @param list<string>|string $scope
     * @return array<mixed>
     */
    public static function scopeList(array|string $scope): array
    {
        if (is_string($scope)) {
            return $scope === '' ? [] : explode(',', $scope);
        }

        return array_values($scope);
    }

    // ------------------------------------------------------------------ shared validation helpers

    /**
     * A lowercase 8-4-4-4-12 hex UUID (upper-case hex is refused, see the class comment).
     */
    public static function isUuid(string $value): bool
    {
        return preg_match(self::UUID, $value) === 1;
    }

    /**
     * [year, month, day] of a real "Y-m-d" date (years 0001–9999), or null.
     *
     * @return array{0: int, 1: int, 2: int}|null
     */
    public static function parseDate(string $value): ?array
    {
        if (preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $value, $m) !== 1) {
            return null;
        }
        [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];

        return $y >= 1 && checkdate($mo, $d, $y) ? [$y, $mo, $d] : null;
    }

    /**
     * [y, m, d, h, i, s] of a real "Y-m-d H:i:s" datetime, or null. $fractionDigits: 0 = no fraction
     * allowed, 6 = exactly six digits required ("Y-m-d H:i:s.u"), null = an optional fraction of 1–6 digits.
     *
     * @return array{0: int, 1: int, 2: int, 3: int, 4: int, 5: int}|null
     */
    public static function parseDatetime(string $value, ?int $fractionDigits = 0): ?array
    {
        $fraction = match ($fractionDigits) {
            0 => '',
            null => '(?:\.[0-9]{1,6})?',
            default => '\.[0-9]{' . $fractionDigits . '}',
        };
        if (preg_match('/^([0-9]{4}-[0-9]{2}-[0-9]{2}) ([0-9]{2}):([0-9]{2}):([0-9]{2})' . $fraction . '$/D', $value, $m) !== 1) {
            return null;
        }
        $date = self::parseDate($m[1]);
        [$h, $i, $s] = [(int) $m[2], (int) $m[3], (int) $m[4]];
        if ($date === null || $h > 23 || $i > 59 || $s > 59) {
            return null;
        }

        return [$date[0], $date[1], $date[2], $h, $i, $s];
    }

    // ------------------------------------------------------------------ internals

    private static function uuid(string $value, string $what): string
    {
        if (!self::isUuid($value)) {
            throw new ChainEncodingException('id', 'The ' . $what . ' is not a lowercase UUID.');
        }

        return $value;
    }

    private static function toChainTime(int $localSeconds): int
    {
        $timestamp = $localSeconds - self::HARARE_OFFSET_SECONDS;
        if ($timestamp < 0) {
            throw new ChainEncodingException('range', 'Times before 1970-01-01 02:00 (Harare) cannot go on chain.');
        }

        return $timestamp;
    }

    private static function fromChainTime(int $timestamp): int
    {
        if ($timestamp < 0 || $timestamp > self::MAX_CHAIN_TIME) {
            throw new ChainEncodingException('range', 'The on-chain time is outside 1970–9999.');
        }

        return $timestamp + self::HARARE_OFFSET_SECONDS;
    }

    /**
     * Days since 1970-01-01 of a proleptic Gregorian date (H. Hinnant's days_from_civil, for years ≥ 1).
     */
    private static function daysFromCivil(int $y, int $m, int $d): int
    {
        $y -= $m <= 2 ? 1 : 0;
        $era = intdiv($y, 400);
        $yoe = $y - $era * 400;
        $doy = intdiv(153 * ($m + ($m > 2 ? -3 : 9)) + 2, 5) + $d - 1;
        $doe = $yoe * 365 + intdiv($yoe, 4) - intdiv($yoe, 100) + $doy;

        return $era * 146097 + $doe - 719468;
    }

    /**
     * [y, m, d] of a day count since 1970-01-01 (civil_from_days, for non-negative counts).
     *
     * @return array{0: int, 1: int, 2: int}
     */
    private static function civilFromDays(int $days): array
    {
        $z = $days + 719468;
        $era = intdiv($z, 146097);
        $doe = $z - $era * 146097;
        $yoe = intdiv($doe - intdiv($doe, 1460) + intdiv($doe, 36524) - intdiv($doe, 146096), 365);
        $doy = $doe - (365 * $yoe + intdiv($yoe, 4) - intdiv($yoe, 100));
        $mp = intdiv(5 * $doy + 2, 153);
        $d = $doy - intdiv(153 * $mp + 2, 5) + 1;
        $m = $mp < 10 ? $mp + 3 : $mp - 9;

        return [$yoe + $era * 400 + ($m <= 2 ? 1 : 0), $m, $d];
    }
}
