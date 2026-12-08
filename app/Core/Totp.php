<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Time-based one-time passwords for the second sign-in factor (§5.1 MFA, phase 2).
 *
 * - HOTP (RFC 4226): HMAC-SHA1 over an 8-byte big-endian counter, dynamic truncation, N digits.
 * - TOTP (RFC 6238): the counter is the 30-second time step since the UNIX epoch.
 * - Secrets are exchanged in RFC 4648 base32 (the format authenticator apps read from the
 *   otpauth:// QR code); the encoder/decoder is hand-built so no extra dependency is needed.
 * - verify() accepts the current step plus/minus a small window for clock drift, compares in
 *   constant time and never accepts a step at or before the last accepted one, so a code
 *   (or an older code) cannot be replayed.
 *
 *   $secret = Totp::generateSecret();                       // 160-bit, base32
 *   $step = Totp::verify($secret, '123456', $lastStep);     // matched step, or null
 */
final class Totp
{
    public const PERIOD = 30;
    public const DIGITS = 6;
    public const SECRET_BYTES = 20;
    public const ALGORITHM = 'SHA1';

    private const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /**
     * A new random shared secret (160 bits, as recommended by RFC 4226 §4), base32 encoded.
     */
    public static function generateSecret(int $bytes = self::SECRET_BYTES): string
    {
        if ($bytes < 16) {
            throw new \InvalidArgumentException('A TOTP secret must be at least 128 bits.');
        }

        return self::base32Encode(random_bytes($bytes));
    }

    /**
     * RFC 4648 §6 base32. Padding ("=") is optional because authenticator apps omit it.
     */
    public static function base32Encode(string $data, bool $pad = false): string
    {
        if ($data === '') {
            return '';
        }
        $bits = '';
        foreach (str_split($data) as $char) {
            $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        }
        $encoded = '';
        foreach (str_split($bits, 5) as $chunk) {
            $encoded .= self::BASE32_ALPHABET[(int) bindec(str_pad($chunk, 5, '0', STR_PAD_RIGHT))];
        }
        if ($pad && strlen($encoded) % 8 !== 0) {
            $encoded .= str_repeat('=', 8 - strlen($encoded) % 8);
        }

        return $encoded;
    }

    /**
     * Decode base32, ignoring case, spaces, hyphens and padding (people type grouped keys).
     *
     * @throws \InvalidArgumentException on characters outside the base32 alphabet
     */
    public static function base32Decode(string $encoded): string
    {
        $clean = strtoupper((string) preg_replace('/[\s\-=]+/', '', $encoded));
        if ($clean === '') {
            return '';
        }
        $bits = '';
        foreach (str_split($clean) as $char) {
            $value = strpos(self::BASE32_ALPHABET, $char);
            if ($value === false) {
                throw new \InvalidArgumentException('Invalid base32 character.');
            }
            $bits .= str_pad(decbin($value), 5, '0', STR_PAD_LEFT);
        }
        $decoded = '';
        // Trailing bits that do not fill a whole byte are padding and are dropped.
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $decoded .= chr((int) bindec($byte));
            }
        }

        return $decoded;
    }

    /**
     * RFC 4226 HOTP value for a raw (binary) key and counter.
     */
    public static function hotp(string $key, int $counter, int $digits = self::DIGITS): string
    {
        if ($digits < 6 || $digits > 10) {
            throw new \InvalidArgumentException('HOTP codes have 6 to 10 digits.');
        }
        if ($counter < 0) {
            throw new \InvalidArgumentException('The HOTP counter cannot be negative.');
        }
        $hash = hash_hmac('sha1', pack('J', $counter), $key, true);
        $offset = ord($hash[19]) & 0x0f;
        $binary = ((ord($hash[$offset]) & 0x7f) << 24)
            | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8)
            | ord($hash[$offset + 3]);

        return str_pad((string) ($binary % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    /**
     * The TOTP time step (counter) for a UNIX timestamp.
     */
    public static function timeStep(int $timestamp, int $period = self::PERIOD): int
    {
        return intdiv($timestamp, $period);
    }

    /**
     * The code an authenticator app shows at a given time.
     */
    public static function at(string $base32Secret, int $timestamp, int $digits = self::DIGITS, int $period = self::PERIOD): string
    {
        return self::hotp(self::base32Decode($base32Secret), self::timeStep($timestamp, $period), $digits);
    }

    /**
     * Check a submitted code against the current step ± $window steps.
     *
     * Every candidate step is computed and compared with hash_equals() (no early exit), and a
     * step at or before $lastStep is never accepted (replay protection: store the returned step
     * and pass it back next time).
     *
     * @return int|null the matched time step, or null when the code is not acceptable
     */
    public static function verify(
        string $base32Secret,
        string $code,
        ?int $lastStep = null,
        int $window = 1,
        ?int $timestamp = null,
        int $digits = self::DIGITS,
        int $period = self::PERIOD,
    ): ?int {
        if (preg_match('/^\d{' . $digits . '}$/', $code) !== 1) {
            return null;
        }
        $key = self::base32Decode($base32Secret);
        if ($key === '') {
            return null;
        }
        $current = self::timeStep($timestamp ?? time(), $period);
        $matched = null;
        for ($offset = -$window; $offset <= $window; $offset++) {
            $step = $current + $offset;
            if ($step < 0) {
                continue;
            }
            $equal = hash_equals(self::hotp($key, $step, $digits), $code);
            if ($equal && ($lastStep === null || $step > $lastStep) && $matched === null) {
                $matched = $step;
            }
        }

        return $matched;
    }

    /**
     * Key URI for authenticator apps (the Google Authenticator "Key Uri Format"), shown as a QR code:
     * otpauth://totp/{issuer}:{account}?secret=...&issuer=...&algorithm=SHA1&digits=6&period=30
     */
    public static function provisioningUri(string $issuer, string $account, string $base32Secret): string
    {
        return 'otpauth://totp/' . rawurlencode($issuer) . ':' . rawurlencode($account) . '?' . http_build_query([
            'secret' => $base32Secret,
            'issuer' => $issuer,
            'algorithm' => self::ALGORITHM,
            'digits' => self::DIGITS,
            'period' => self::PERIOD,
        ], '', '&', PHP_QUERY_RFC3986);
    }
}
