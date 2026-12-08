<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Per-session CSRF token (synchroniser token pattern).
 *
 * Every state-changing request must carry the token in the `_token` field (or the
 * X-CSRF-Token header); comparison is constant-time.
 */
final class Csrf
{
    private const SESSION_KEY = '_csrf_token';

    public function __construct(private readonly Session $session)
    {
    }

    /**
     * The current token, creating one on first use.
     */
    public function token(): string
    {
        $token = $this->session->get(self::SESSION_KEY);
        if (!is_string($token) || strlen($token) !== 64) {
            $token = bin2hex(random_bytes(32));
            $this->session->put(self::SESSION_KEY, $token);
        }

        return $token;
    }

    /**
     * Whether the submitted token matches the session token.
     */
    public function isValid(?string $submitted): bool
    {
        $expected = $this->session->get(self::SESSION_KEY);
        if (!is_string($expected) || $expected === '' || $submitted === null || $submitted === '') {
            return false;
        }

        return hash_equals($expected, $submitted);
    }

    /**
     * Replace the token (after login and logout, alongside session ID regeneration).
     */
    public function rotate(): void
    {
        $this->session->put(self::SESSION_KEY, bin2hex(random_bytes(32)));
    }
}
