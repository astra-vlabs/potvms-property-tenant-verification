<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AuthUser;
use App\Core\Config;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\Hasher;
use App\Core\Password;
use App\Core\RequestContext;
use App\Core\Session;
use App\Core\ValidationException;
use App\Repositories\MfaRepository;
use App\Repositories\UserRepository;

/**
 * Login and logout (FR1, §5.1).
 *
 * - One generic failure message: never reveal whether the identifier, password or role was wrong.
 * - Inactive/suspended accounts are refused even with correct credentials.
 * - Every login, logout and failed attempt is audited; lockouts are audited separately (TC26).
 * - The session ID and CSRF token are regenerated on login (TC28).
 * - Multi-factor sign-in (§5.1, phase 2): for the role keys in config `mfa.required_roles`
 *   (platform administrators and ZRP supervisors) a correct password is NOT a login. The
 *   session gets a new ID and a short-lived "second factor pending" marker (user id,
 *   session_version, start time; audited as auth.password_ok), and MfaService completes the
 *   sign-in once a TOTP or recovery code is accepted. The marker expires after
 *   `mfa_pending_seconds`, is dropped if the account changes meanwhile (status, institution,
 *   session_version) and never satisfies AuthMiddleware, so no page is reachable with it.
 */
final class AuthService
{
    public const GENERIC_FAILURE = 'Sign-in failed. Check your details and try again.';

    /** Session key of the "password accepted, second factor pending" marker. */
    public const PENDING_MFA_KEY = '_mfa_pending';

    public const MFA_VERIFY_PATH = '/login/mfa';
    public const MFA_SETUP_PATH = '/login/mfa/setup';

    /** A real bcrypt hash of a random discarded secret: verifying against it costs the same as a real check. */
    private const TIMING_DUMMY_HASH = '$2y$10$njrDYgO7/uMlGPKX1sFf0uGooUT0A68RQUu9CqGGgOCKbkSjEB4De';

    public function __construct(
        private readonly UserRepository $users,
        private readonly MfaRepository $mfa,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly RateLimiter $limiter,
        private readonly Audit $audit,
        private readonly Database $db,
        private readonly RequestContext $context,
        private readonly Hasher $hasher,
        private readonly Settings $settings,
        private readonly Config $config,
    ) {
    }

    /**
     * Attempt a login. Throws ValidationException with the generic message on any failure.
     *
     * On success `mfa_path` is null when the session is now signed in, or the page that asks
     * for the second factor (verify or first-time setup) when the role requires MFA.
     *
     * @return array{user: AuthUser, mfa_path: string|null}
     */
    public function attempt(string $identifier, string $password, string $role, string $ip): array
    {
        $normalised = Hasher::normalise($identifier, Hasher::KIND_IDENTIFIER);
        $row = $this->users->findByLogin($normalised);

        // Always run password_verify, even for unknown users, so response time does not reveal
        // whether the identifier exists.
        $hash = $row !== null ? (string) $row['password_hash'] : self::TIMING_DUMMY_HASH;
        $passwordOk = Password::verify($password, $hash);

        $reason = match (true) {
            $row === null => 'unknown_identifier',
            !$passwordOk => 'bad_password',
            $row['role'] !== $role => 'role_mismatch',
            $row['status'] !== 'active' => 'account_' . $row['status'],
            $row['institution_id'] !== null && $row['institution_status'] !== 'active' => 'institution_suspended',
            default => null,
        };

        if ($reason !== null) {
            $lockedOut = $this->limiter->hitFailure('login', $ip, $normalised);
            $this->db->transaction(function () use ($row, $reason, $normalised, $lockedOut): void {
                $this->audit->record(
                    'auth.login_failed',
                    $row !== null ? 'user' : null,
                    $row !== null ? (string) $row['id'] : null,
                    Audit::OUTCOME_FAILED,
                    queryDigest: $this->hasher->digest(['identifier' => $normalised]),
                    context: ['reason' => $reason],
                );
                if ($lockedOut) {
                    $this->audit->record(
                        'auth.lockout',
                        $row !== null ? 'user' : null,
                        $row !== null ? (string) $row['id'] : null,
                        Audit::OUTCOME_DENIED,
                        queryDigest: $this->hasher->digest(['identifier' => $normalised]),
                        context: ['bucket' => 'login'],
                    );
                }
            });

            throw ValidationException::withMessage('identifier', self::GENERIC_FAILURE, '/login');
        }

        /** @var array<string, mixed> $row */
        $userId = (string) $row['id'];
        $user = AuthUser::fromRow($row);

        if ($this->requiresMfa($user)) {
            return ['user' => $user, 'mfa_path' => $this->beginMfa($row, $user, $password, $normalised, $ip)];
        }

        $this->db->transaction(function () use ($userId, $password, $row, $user): void {
            if (Password::needsRehash((string) $row['password_hash'])) {
                $this->users->updatePasswordHash($userId, Password::hash($password));
            }
            $this->users->recordLogin($userId);
            $this->context->setUser($user);
            $this->audit->record('auth.login', 'user', $userId);
        });

        $this->limiter->clearFailures('login', $ip, $normalised);
        $this->session->login($userId, (int) $row['session_version']);
        $this->csrf->rotate();

        return ['user' => $user, 'mfa_path' => null];
    }

    /**
     * Whether this account must pass a second factor to sign in (config `mfa.required_roles`).
     */
    public function requiresMfa(AuthUser $user): bool
    {
        return in_array($user->roleKey(), (array) $this->config->get('mfa.required_roles', []), true);
    }

    /**
     * The account whose second factor is pending in this session, loaded fresh, with
     * `mfa_enrolled` added. Null (and the marker is dropped) when there is none, it has
     * expired, or the account can no longer sign in or has had its sessions revoked since.
     *
     * @return array<string, mixed>|null
     */
    public function pendingMfa(): ?array
    {
        $marker = $this->session->get(self::PENDING_MFA_KEY);
        if (!is_array($marker) || !isset($marker['user_id'], $marker['session_version'], $marker['started_at'])) {
            return null;
        }
        if (time() - (int) $marker['started_at'] > $this->settings->int('mfa_pending_seconds')) {
            $this->clearPendingMfa();

            return null;
        }
        $row = $this->users->findAuthRow((string) $marker['user_id']);
        $valid = $row !== null
            && $row['status'] === 'active'
            && ($row['institution_id'] === null || $row['institution_status'] === 'active')
            && (int) $row['session_version'] === (int) $marker['session_version']
            && $this->requiresMfa(AuthUser::fromRow($row));
        if (!$valid) {
            $this->clearPendingMfa();

            return null;
        }
        /** @var array<string, mixed> $row */
        $row['mfa_enrolled'] = $this->mfa->isEnrolled((string) $row['id']);

        return $row;
    }

    /**
     * Forget a pending second factor (expired, or the account changed).
     */
    public function clearPendingMfa(): void
    {
        $this->session->forget(self::PENDING_MFA_KEY);
    }

    /**
     * Record a completed two-step sign-in: last login time and auth.login with the method used
     * (context mfa: totp | recovery_code). Call it inside the transaction that consumed the
     * code, then call startMfaSession() once that transaction has committed.
     *
     * @param array<string, mixed> $row the pending account (pendingMfa())
     * @param array<string, scalar|null> $context extra non-PII audit context
     */
    public function recordMfaLogin(array $row, string $method, array $context = []): AuthUser
    {
        $user = AuthUser::fromRow($row);
        $this->db->transaction(function () use ($user, $method, $context): void {
            $this->users->recordLogin($user->id);
            $this->context->setUser($user);
            $this->audit->record('auth.login', 'user', $user->id, context: ['mfa' => $method] + $context);
        });

        return $user;
    }

    /**
     * Turn the pending second factor into a signed-in session: new session ID (TC28), fresh
     * CSRF token, pending marker gone (Session::login starts from clean data).
     *
     * @throws \LogicException when this session has no pending second factor for that account
     */
    public function startMfaSession(AuthUser $user, int $sessionVersion): void
    {
        $marker = $this->session->get(self::PENDING_MFA_KEY);
        if (!is_array($marker) || ($marker['user_id'] ?? null) !== $user->id) {
            throw new \LogicException('No pending two-step sign-in for this account.');
        }
        $this->session->login($user->id, $sessionVersion);
        $this->csrf->rotate();
    }

    /**
     * Log out: audit, then destroy the session and issue a fresh anonymous one.
     */
    public function logout(AuthUser $user): void
    {
        $this->db->transaction(fn () => $this->audit->record('auth.logout', 'user', $user->id));
        $this->context->setUser(null);
        $this->session->invalidate();
        $this->csrf->rotate();
    }

    /**
     * Where to send a user who has just signed in: the remembered "intended" page when it lies
     * inside their own workspace, otherwise their workspace home.
     */
    public static function landingPath(AuthUser $user, mixed $intended): string
    {
        $prefix = rtrim($user->homePath(), '/') . '/';

        return is_string($intended) && str_starts_with($intended, $prefix) ? $intended : $user->homePath();
    }

    /**
     * Password accepted for an MFA role: record it, move to a new session ID and leave only
     * the pending marker (no user id, so AuthMiddleware still treats the session as a guest).
     *
     * @param array<string, mixed> $row
     * @return string the second-factor page to go to next
     */
    private function beginMfa(array $row, AuthUser $user, string $password, string $normalised, string $ip): string
    {
        $enrolled = $this->mfa->isEnrolled($user->id);
        $this->db->transaction(function () use ($row, $user, $password, $enrolled): void {
            if (Password::needsRehash((string) $row['password_hash'])) {
                $this->users->updatePasswordHash($user->id, Password::hash($password));
            }
            $this->audit->record(
                'auth.password_ok',
                'user',
                $user->id,
                context: ['mfa_required' => true, 'mfa_enrolled' => $enrolled],
                actorUserId: $user->id,
            );
        });

        $this->limiter->clearFailures('login', $ip, $normalised);
        $this->session->regenerate();
        $this->session->put(self::PENDING_MFA_KEY, [
            'user_id' => $user->id,
            'session_version' => (int) $row['session_version'],
            'started_at' => time(),
        ]);
        $this->csrf->rotate();

        return $enrolled ? self::MFA_VERIFY_PATH : self::MFA_SETUP_PATH;
    }
}
