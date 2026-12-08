<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Keyed lookup hashes (HMAC-SHA256 with a server-side pepper) for exact-match search on
 * encrypted fields, plus random token generation.
 *
 * Values are normalised before hashing: without it, "63-123456 A 42" and "63123456a42"
 * would hash differently and lookups would silently fail (TC25).
 */
final class Hasher
{
    public const KIND_NATIONAL_ID = 'national_id';
    public const KIND_PASSPORT = 'passport';
    /** A birth certificate (entry) number: household members too young for a national ID (households). */
    public const KIND_BIRTH_CERTIFICATE = 'birth_certificate';
    public const KIND_TOKEN = 'token';
    public const KIND_DOCKET = 'docket';
    public const KIND_IDENTIFIER = 'identifier';
    public const KIND_GENERIC = 'generic';

    public function __construct(private readonly string $pepper)
    {
        if (strlen($pepper) < 32) {
            throw new \InvalidArgumentException('Hash pepper must be at least 32 bytes.');
        }
    }

    /**
     * A fresh random pepper (64 hex characters = 32 bytes), as bin/generate-keys.php writes it.
     */
    public static function generatePepper(): string
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * Pepper id: a short one-way fingerprint that names the pepper without revealing it, for
     * key rotation reports and the security.key_rotation audit entry. Safe to print and log.
     */
    public function pepperId(): string
    {
        return substr(hash('sha256', 'potvms-pepper-id|' . $this->pepper), 0, 8);
    }

    /**
     * Normalise a value for its kind: uppercase, and strip whitespace and separators for
     * identity numbers, docket references and tokens.
     */
    public static function normalise(string $value, string $kind = self::KIND_GENERIC): string
    {
        $value = trim($value);
        switch ($kind) {
            case self::KIND_NATIONAL_ID:
            case self::KIND_PASSPORT:
            case self::KIND_BIRTH_CERTIFICATE:
            case self::KIND_DOCKET:
            case self::KIND_TOKEN:
                return strtoupper((string) preg_replace('/[\s\-\/._]+/u', '', $value));
            case self::KIND_IDENTIFIER:
                return mb_strtolower((string) preg_replace('/\s+/u', '', $value));
            default:
                return mb_strtolower((string) preg_replace('/\s+/u', ' ', $value));
        }
    }

    /**
     * Keyed hash of a normalised value. The kind is mixed into the key so equal strings of
     * different kinds (e.g. a token and a docket number) never collide.
     */
    public function lookup(string $value, string $kind): string
    {
        return hash_hmac('sha256', $kind . '|' . self::normalise($value, $kind), $this->pepper);
    }

    /**
     * Keyed digest of an arbitrary query, for the audit log's query_digest column. Keyed so
     * a low-entropy search (e.g. a national ID) cannot be recovered by brute force from the log.
     *
     * @param array<string, mixed>|string $query
     */
    public function digest(array|string $query): string
    {
        $canonical = is_array($query) ? json_encode(self::sortKeys($query), JSON_UNESCAPED_UNICODE) : $query;

        return hash_hmac('sha256', 'digest|' . (string) $canonical, $this->pepper);
    }

    /**
     * Cryptographically random URL-safe token (used for certificate verify tokens, consent tokens, resets).
     */
    public static function randomToken(int $bytes = 32): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    /**
     * Random code from an unambiguous alphabet (no 0/O, 1/I), e.g. for references read aloud.
     */
    public static function randomCode(int $length): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $code = '';
        for ($i = 0; $i < $length; $i++) {
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $code;
    }

    /**
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private static function sortKeys(array $data): array
    {
        ksort($data);
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::sortKeys($value);
            }
        }

        return $data;
    }
}
