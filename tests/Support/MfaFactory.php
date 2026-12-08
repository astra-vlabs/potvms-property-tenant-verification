<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Password;
use App\Core\Totp;
use App\Core\Uuid;

/**
 * Test builders for two-step sign-in (§5.1 MFA): enrol an account directly (known secret and
 * recovery codes) and compute the codes an authenticator app would show.
 *
 * Note: FeatureTestCase::actingAs() signs a user in directly and so bypasses the second
 * factor by design, exactly as it bypasses the password. Tests of the MFA flow itself sign in
 * through POST /login and the /login/mfa pages instead.
 */
final class MfaFactory
{
    public function __construct(private readonly Factory $factory)
    {
    }

    /**
     * Enrol a user as if they had completed setup. Returns the base32 secret.
     *
     * @param list<string> $recoveryCodes plain codes, e.g. ['ABCD-EFGH'] (stored hashed, like the app does)
     */
    public function enrol(string $userId, array $recoveryCodes = [], ?int $lastStep = null): string
    {
        $secret = Totp::generateSecret();
        $this->factory->db->run(
            'UPDATE users SET mfa_secret_encrypted = ?, mfa_enabled_at = NOW(), mfa_last_step = ? WHERE id = ?',
            [$this->factory->crypto()->encrypt($secret), $lastStep, $userId],
        );
        foreach ($recoveryCodes as $code) {
            $this->factory->db->insert('mfa_recovery_codes', [
                'id' => Uuid::v4(),
                'user_id' => $userId,
                'code_hash' => Password::hash(str_replace('-', '', $code)),
            ]);
        }

        return $secret;
    }

    /**
     * The code an authenticator app shows now, or $steps periods later (use +1 to get a fresh
     * code when the current one was already used in this test).
     */
    public static function code(string $secret, int $steps = 0): string
    {
        return Totp::at($secret, time() + $steps * Totp::PERIOD);
    }

    public function identifier(string $userId): string
    {
        return (string) $this->factory->db->fetchValue('SELECT identifier FROM users WHERE id = ?', [$userId]);
    }

    /**
     * The login form's role value for a role key (institution.* → institution).
     */
    public static function loginRole(string $roleKey): string
    {
        return explode('.', $roleKey, 2)[0];
    }
}
