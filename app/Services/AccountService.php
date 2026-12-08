<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AuthUser;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Password;
use App\Core\Session;
use App\Core\ValidationException;
use App\Repositories\UserRepository;

/**
 * Self-service account settings for any signed-in user (§5.1): changing one's own password.
 *
 * Admin-issued initial passwords set users.must_change_password; ActiveAccountMiddleware
 * keeps such users on /account/password until they choose their own.
 */
final class AccountService
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly RateLimiter $limiter,
        private readonly Audit $audit,
        private readonly Database $db,
        private readonly Session $session,
        private readonly Csrf $csrf,
    ) {
    }

    /**
     * Change the signed-in user's password. Requires the current password (throttled), applies
     * the password policy, ends every other session (session_version bump) and keeps this one
     * alive under a fresh session ID.
     *
     * @throws ValidationException|HttpException 429 when too many wrong current passwords
     */
    public function changePassword(AuthUser $user, string $current, string $new, string $ip): void
    {
        $back = '/account/password';
        $key = $this->limiter->key($ip, $user->id);
        $ipKey = $this->limiter->key($ip);
        if ($this->limiter->tooManyAttempts('password_change', $key) || $this->limiter->tooManyAttempts('password_change_ip', $ipKey)) {
            throw new HttpException(429, 'Too many attempts. Please wait a few minutes and try again.', ['X-Throttle-Bucket' => 'password_change']);
        }

        $row = $this->users->find($user->id);
        if ($row === null || !Password::verify($current, (string) $row['password_hash'])) {
            $this->limiter->hitFailure('password_change', $ip, $user->id);
            $this->db->transaction(fn () => $this->audit->record(
                'auth.password_change',
                'user',
                $user->id,
                Audit::OUTCOME_FAILED,
                context: ['reason' => 'wrong_current_password'],
            ));
            throw ValidationException::withMessage('current_password', 'Your current password is not correct.', $back);
        }

        $problems = Password::policyErrors($new);
        if ($problems !== []) {
            throw new ValidationException(['password' => $problems], $back);
        }
        if (Password::verify($new, (string) $row['password_hash'])) {
            throw ValidationException::withMessage('password', 'Choose a password different from your current one.', $back);
        }

        $version = $this->db->transaction(function () use ($user, $new, $row): int {
            $this->users->setPassword($user->id, Password::hash($new));
            $this->users->bumpSessionVersion($user->id);
            $this->audit->record(
                'auth.password_change',
                'user',
                $user->id,
                context: ['was_initial_password' => (int) $row['must_change_password'] === 1],
            );

            return (int) $row['session_version'] + 1;
        });

        $this->limiter->clearFailures('password_change', $ip, $user->id);
        // Other sessions now fail the session_version check; this one continues under a new ID.
        $this->session->login($user->id, $version);
        $this->csrf->rotate();
    }
}
