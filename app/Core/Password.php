<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Password hashing using PHP's password API (bcrypt/argon via PASSWORD_DEFAULT).
 * Never MD5, SHA-1 or a home-made scheme.
 */
final class Password
{
    public const MIN_LENGTH = 10;

    public static function hash(string $password): string
    {
        return password_hash($password, PASSWORD_DEFAULT);
    }

    public static function verify(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }

    public static function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, PASSWORD_DEFAULT);
    }

    /**
     * Policy check: minimum length plus at least one letter and one digit.
     *
     * @return list<string> human-readable problems; empty when the password is acceptable
     */
    public static function policyErrors(string $password): array
    {
        $errors = [];
        if (mb_strlen($password) < self::MIN_LENGTH) {
            $errors[] = 'Password must be at least ' . self::MIN_LENGTH . ' characters.';
        }
        if (!preg_match('/\p{L}/u', $password) || !preg_match('/\d/', $password)) {
            $errors[] = 'Password must contain at least one letter and one number.';
        }

        return $errors;
    }
}
