<?php

declare(strict_types=1);

namespace App\Core;

/**
 * PHP native sessions with hardened settings.
 *
 * - use_strict_mode: the server never adopts a session ID it did not issue (anti-fixation)
 * - HttpOnly cookie: not readable by JavaScript
 * - Secure cookie: HTTPS only (configurable off for local HTTP development only)
 * - SameSite=Lax: not sent on cross-site POSTs
 */
final class NativeSessionStore implements SessionStore
{
    public function __construct(private readonly Config $config)
    {
    }

    public function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.cookie_httponly', '1');
        ini_set('session.sid_length', '48');
        ini_set('session.sid_bits_per_character', '6');
        ini_set('session.gc_maxlifetime', (string) $this->config->get('session.absolute_timeout', 28800));

        $savePath = (string) $this->config->get('session.save_path', '');
        if ($savePath !== '') {
            if (!is_dir($savePath)) {
                mkdir($savePath, 0700, true);
            }
            session_save_path($savePath);
        }

        session_name((string) $this->config->get('session.cookie_name', 'POTVMSSESSID'));
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => (bool) $this->config->get('session.secure_cookie', true),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        session_start();
    }

    public function id(): string
    {
        return (string) session_id();
    }

    public function regenerate(): void
    {
        session_regenerate_id(true);
    }

    public function destroy(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            $params = session_get_cookie_params();
            setcookie(session_name() ?: 'POTVMSSESSID', '', [
                'expires' => time() - 42000,
                'path' => $params['path'],
                'domain' => $params['domain'],
                'secure' => $params['secure'],
                'httponly' => $params['httponly'],
                'samesite' => $params['samesite'] ?? 'Lax',
            ]);
            session_destroy();
        }
    }

    public function &data(): array
    {
        return $_SESSION;
    }
}
