<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AuthUser;
use App\Core\Config;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Hasher;
use App\Core\HttpException;
use App\Core\Password;
use App\Core\Session;
use App\Core\Totp;
use App\Core\ValidationException;
use App\Repositories\MfaRepository;
use App\Services\Guards\MfaGuard;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;

/**
 * The second sign-in factor (§5.1 "Multi-factor authentication for platform administrators
 * and ZRP supervisors", phase 2): TOTP (RFC 6238) with one-time recovery codes.
 *
 * - Mandatory for the role keys in config `mfa.required_roles`. AuthService stops such a
 *   sign-in after the password and leaves a pending marker; this service completes it.
 * - First sign-in without a second factor goes through setup: a 160-bit secret is generated
 *   and kept, encrypted with Crypto, in the session until a code from the app confirms it.
 *   Only then is it stored (users.mfa_secret_encrypted) together with
 *   config `mfa.recovery_codes` recovery codes (XXXX-XXXX, stored as password_hash values)
 *   that are shown once.
 * - A TOTP code is accepted once: the accepted time step is stored (users.mfa_last_step)
 *   under a row lock, and verification refuses that step and every earlier one.
 * - Failures give one generic message, are audited as auth.mfa_failed (stage + reason, no
 *   code) and count against the `mfa` bucket keyed by the account (whatever the IP: the
 *   password is already known to whoever is guessing) and the `mfa_ip` bucket keyed by the
 *   IP. The fifth failure is audited as auth.lockout; further attempts get a 429.
 * - The account holder can issue new recovery codes (current TOTP code required). Required
 *   roles cannot switch the second factor off; a platform administrator can reset it for
 *   another account (UserAdminService::resetMfa).
 */
final class MfaService
{
    public const GENERIC_FAILURE = 'That code was not accepted. Check your authenticator app and try again.';
    public const EXPIRED = 'Your sign-in timed out. Please sign in again.';

    public const METHOD_TOTP = 'totp';
    public const METHOD_RECOVERY_CODE = 'recovery_code';

    /** Session key of the not-yet-confirmed secret during setup (encrypted, bound to the account). */
    private const SETUP_KEY = '_mfa_setup';

    public function __construct(
        private readonly AuthService $auth,
        private readonly MfaRepository $mfa,
        private readonly MfaGuard $guard,
        private readonly RateLimiter $limiter,
        private readonly Audit $audit,
        private readonly Database $db,
        private readonly Session $session,
        private readonly Crypto $crypto,
        private readonly Hasher $hasher,
        private readonly Config $config,
    ) {
    }

    /**
     * Which second-factor page this session needs: 'verify', 'setup', or null when no sign-in
     * is pending (none started, timed out, or the account changed meanwhile).
     */
    public function pendingStep(): ?string
    {
        $row = $this->auth->pendingMfa();
        if ($row === null) {
            $this->session->forget(self::SETUP_KEY);

            return null;
        }

        return $row['mfa_enrolled'] ? 'verify' : 'setup';
    }

    /**
     * Setup page data for the pending account: the secret (grouped for manual entry) and the
     * otpauth:// URI as a PNG QR code data URI. The same secret is shown until it is confirmed.
     *
     * @return array{secret: string, qr: string, issuer: string, account: string}
     * @throws ValidationException when no sign-in is pending or the account is already enrolled
     */
    public function setupDetails(): array
    {
        $row = $this->pending();
        $userId = (string) $row['id'];
        if ($row['mfa_enrolled']) {
            throw ValidationException::withMessage('one_time_password', 'Enter a code from your authenticator app.', AuthService::MFA_VERIFY_PATH);
        }
        $secret = $this->setupSecret($userId);
        if ($secret === null) {
            $secret = Totp::generateSecret();
            $this->session->put(self::SETUP_KEY, ['user_id' => $userId, 'secret' => $this->crypto->encrypt($secret)]);
        }
        $issuer = (string) $this->config->get('mfa.issuer', 'POTVMS');
        $account = (string) $row['identifier'];

        return [
            'secret' => implode(' ', str_split($secret, 4)),
            'qr' => $this->qrDataUri(Totp::provisioningUri($issuer, $account, $secret)),
            'issuer' => $issuer,
            'account' => $account,
        ];
    }

    /**
     * Confirm setup with the first code from the app: store the secret, issue recovery codes
     * (returned once), audit auth.mfa_enrolled and complete the sign-in.
     *
     * @return array{user: AuthUser, codes: list<string>}
     * @throws ValidationException|HttpException 429 while throttled
     */
    public function enrolPending(string $code, string $ip): array
    {
        $row = $this->pending();
        $userId = (string) $row['id'];
        if ($row['mfa_enrolled']) {
            throw ValidationException::withMessage(
                'one_time_password',
                'Two-step sign-in is already set up for this account. Enter a code from your authenticator app.',
                AuthService::MFA_VERIFY_PATH,
            );
        }
        $this->assertNotThrottled($userId, $ip);
        $secret = $this->setupSecret($userId);
        if ($secret === null) {
            throw ValidationException::withMessage(
                'one_time_password',
                'The setup key expired. Add the key shown now to your app and try again.',
                AuthService::MFA_SETUP_PATH,
            );
        }

        [$kind, $value] = self::classify($code);
        $step = $kind === self::METHOD_TOTP ? Totp::verify($secret, $value) : null;
        if ($step === null) {
            $this->failed($userId, $ip, 'enrolment', $kind === self::METHOD_TOTP ? 'invalid_code' : 'malformed', $userId);
            throw ValidationException::withMessage('one_time_password', self::GENERIC_FAILURE, AuthService::MFA_SETUP_PATH);
        }

        [$codes, $hashes] = $this->newRecoveryCodes();
        $user = $this->db->transaction(function () use ($row, $userId, $secret, $step, $codes, $hashes): AuthUser {
            $state = $this->mfa->stateForUpdate($userId);
            if ($state === null || $state['mfa_secret_encrypted'] !== null) {
                throw ValidationException::withMessage(
                    'one_time_password',
                    'Two-step sign-in is already set up for this account. Enter a code from your authenticator app.',
                    AuthService::MFA_VERIFY_PATH,
                );
            }
            $this->mfa->enable($userId, $this->crypto->encrypt($secret), $step);
            $this->mfa->replaceRecoveryCodes($userId, $hashes);
            $this->audit->record('auth.mfa_enrolled', 'user', $userId, context: ['recovery_codes' => count($codes)], actorUserId: $userId);

            return $this->auth->recordMfaLogin($row, self::METHOD_TOTP, ['enrolled' => true]);
        });

        $this->limiter->clear('mfa', $this->userKey($userId));
        $this->auth->startMfaSession($user, (int) $row['session_version']);

        return ['user' => $user, 'codes' => $codes];
    }

    /**
     * Complete a pending sign-in with a current TOTP code or an unused recovery code.
     *
     * @return array{user: AuthUser, method: string, remaining: int|null} remaining recovery
     *         codes when one was used, otherwise null
     * @throws ValidationException|HttpException 429 while throttled
     */
    public function completeLogin(string $code, string $ip): array
    {
        $row = $this->pending();
        $userId = (string) $row['id'];
        if (!$row['mfa_enrolled']) {
            throw ValidationException::withMessage('one_time_password', 'Set up two-step sign-in first.', AuthService::MFA_SETUP_PATH);
        }
        $this->assertNotThrottled($userId, $ip);
        [$kind, $value] = self::classify($code);

        /** @var array{reason?: string, user?: AuthUser, remaining?: int|null} $outcome */
        $outcome = $this->db->transaction(function () use ($row, $userId, $kind, $value): array {
            $state = $this->mfa->stateForUpdate($userId);
            if ($state === null || $state['mfa_secret_encrypted'] === null) {
                return ['reason' => 'not_enrolled'];
            }
            $remaining = null;
            if ($kind === self::METHOD_TOTP) {
                $reason = $this->consumeTotp($userId, $state, $value);
                if ($reason !== null) {
                    return ['reason' => $reason];
                }
            } elseif ($kind === self::METHOD_RECOVERY_CODE) {
                $remaining = $this->consumeRecoveryCode($userId, $value);
                if ($remaining === null) {
                    return ['reason' => 'invalid_recovery_code'];
                }
                $this->audit->record('auth.mfa_recovery_used', 'user', $userId, context: ['remaining' => $remaining], actorUserId: $userId);
            } else {
                return ['reason' => 'malformed'];
            }

            return ['user' => $this->auth->recordMfaLogin($row, $kind), 'remaining' => $remaining];
        });

        if (!isset($outcome['user'])) {
            $this->failed($userId, $ip, 'login', $outcome['reason'] ?? 'invalid_code', $userId);
            throw ValidationException::withMessage('one_time_password', self::GENERIC_FAILURE, AuthService::MFA_VERIFY_PATH);
        }

        $this->limiter->clear('mfa', $this->userKey($userId));
        $this->auth->startMfaSession($outcome['user'], (int) $row['session_version']);

        return ['user' => $outcome['user'], 'method' => $kind, 'remaining' => $outcome['remaining'] ?? null];
    }

    /**
     * The signed-in user's own second-factor status (/account/mfa).
     *
     * @return array{enrolled: bool, enabled_at: string|null, remaining: int, required: bool}
     */
    public function accountStatus(AuthUser $user): array
    {
        $state = $this->mfa->state($user->id) ?? throw HttpException::notFound();
        $this->guard->authorize($user, 'manage_own', $state);
        $enrolled = $state['mfa_secret_encrypted'] !== null;

        return [
            'enrolled' => $enrolled,
            'enabled_at' => $state['mfa_enabled_at'] !== null ? (string) $state['mfa_enabled_at'] : null,
            'remaining' => $enrolled ? $this->mfa->countUnusedRecoveryCodes($user->id) : 0,
            'required' => $this->auth->requiresMfa($user),
        ];
    }

    /**
     * Replace the signed-in user's recovery codes (a current TOTP code is required). Audited as
     * auth.mfa_recovery_regenerated. The new codes are returned once and never stored in clear.
     *
     * @return list<string>
     * @throws ValidationException|HttpException 429 while throttled
     */
    public function regenerateRecoveryCodes(AuthUser $user, string $code, string $ip): array
    {
        $back = '/account/mfa';
        $state = $this->mfa->state($user->id) ?? throw HttpException::notFound();
        $this->guard->authorize($user, 'manage_own', $state);
        if ($state['mfa_secret_encrypted'] === null) {
            throw ValidationException::withMessage('one_time_password', 'Two-step sign-in is not set up for your account.', $back);
        }
        $this->assertNotThrottled($user->id, $ip);

        [$kind, $value] = self::classify($code);
        $codes = [];
        $reason = 'malformed';
        if ($kind === self::METHOD_TOTP) {
            [$codes, $hashes] = $this->newRecoveryCodes();
            $reason = $this->db->transaction(function () use ($user, $value, $codes, $hashes): ?string {
                $locked = $this->mfa->stateForUpdate($user->id);
                if ($locked === null || $locked['mfa_secret_encrypted'] === null) {
                    return 'not_enrolled';
                }
                $reason = $this->consumeTotp($user->id, $locked, $value);
                if ($reason !== null) {
                    return $reason;
                }
                $this->mfa->replaceRecoveryCodes($user->id, $hashes);
                $this->audit->record('auth.mfa_recovery_regenerated', 'user', $user->id, context: ['recovery_codes' => count($codes)]);

                return null;
            });
        }
        if ($reason !== null) {
            $this->failed($user->id, $ip, 'regenerate', $reason, null);
            throw ValidationException::withMessage('one_time_password', self::GENERIC_FAILURE, $back);
        }
        $this->limiter->clear('mfa', $this->userKey($user->id));

        return $codes;
    }

    /**
     * The pending account, or back to the login page.
     *
     * @return array<string, mixed>
     */
    private function pending(): array
    {
        $row = $this->auth->pendingMfa();
        if ($row === null) {
            $this->session->forget(self::SETUP_KEY);
            throw ValidationException::withMessage('identifier', self::EXPIRED, '/login');
        }

        return $row;
    }

    /**
     * Accept a TOTP code once: verify against the stored secret after the last accepted step,
     * then record the step (the row is locked by the caller).
     *
     * @param array<string, mixed> $state locked MFA columns
     * @return string|null failure reason, or null when accepted
     */
    private function consumeTotp(string $userId, array $state, string $code): ?string
    {
        $secret = $this->crypto->decrypt((string) $state['mfa_secret_encrypted']);
        $lastStep = $state['mfa_last_step'] !== null ? (int) $state['mfa_last_step'] : null;
        $step = Totp::verify($secret, $code, $lastStep);
        if ($step === null) {
            return Totp::verify($secret, $code) !== null ? 'replayed' : 'invalid_code';
        }

        return $this->mfa->advanceLastStep($userId, $step) ? null : 'replayed';
    }

    /**
     * Use an unused recovery code (the caller holds the account's users row lock).
     *
     * @return int|null codes left after this one, or null when it matches no unused code
     */
    private function consumeRecoveryCode(string $userId, string $code): ?int
    {
        foreach ($this->mfa->unusedRecoveryCodes($userId) as $candidate) {
            if (Password::verify($code, $candidate['code_hash'])) {
                return $this->mfa->markRecoveryCodeUsed($candidate['id']) ? $this->mfa->countUnusedRecoveryCodes($userId) : null;
            }
        }

        return null;
    }

    /**
     * Throttle, audit and (on the limit) lock out after a rejected code.
     */
    private function failed(string $userId, string $ip, string $stage, string $reason, ?string $actorUserId): void
    {
        $locked = $this->limiter->hit('mfa', $this->userKey($userId), $ip);
        $locked = $this->limiter->hit('mfa_ip', $this->limiter->key($ip), $ip) || $locked;
        $this->db->transaction(function () use ($userId, $stage, $reason, $locked, $actorUserId): void {
            $this->audit->record(
                'auth.mfa_failed',
                'user',
                $userId,
                Audit::OUTCOME_FAILED,
                context: ['stage' => $stage, 'reason' => $reason],
                actorUserId: $actorUserId,
            );
            if ($locked) {
                $this->audit->record('auth.lockout', 'user', $userId, Audit::OUTCOME_DENIED, context: ['bucket' => 'mfa'], actorUserId: $actorUserId);
            }
        });
    }

    /**
     * @throws HttpException 429 (audited by the kernel) while either MFA bucket is over its limit
     */
    private function assertNotThrottled(string $userId, string $ip): void
    {
        foreach (['mfa' => $this->userKey($userId), 'mfa_ip' => $this->limiter->key($ip)] as $bucket => $key) {
            if ($this->limiter->tooManyAttempts($bucket, $key)) {
                $retry = $this->limiter->retryAfter($bucket, $key);
                throw new HttpException(
                    429,
                    'Too many attempts. Please wait ' . (int) ceil($retry / 60) . ' minute(s) and try again.',
                    ['Retry-After' => (string) $retry, 'X-Throttle-Bucket' => $bucket],
                );
            }
        }
    }

    /**
     * Limiter key of the account's `mfa` bucket: the account alone, from any IP.
     */
    private function userKey(string $userId): string
    {
        return $this->hasher->lookup('mfa-user|' . $userId, Hasher::KIND_GENERIC);
    }

    /**
     * The not-yet-confirmed secret from the session, if it belongs to this account.
     */
    private function setupSecret(string $userId): ?string
    {
        $stored = $this->session->get(self::SETUP_KEY);
        if (!is_array($stored) || ($stored['user_id'] ?? null) !== $userId || !is_string($stored['secret'] ?? null)) {
            return null;
        }
        try {
            return $this->crypto->decrypt($stored['secret']);
        } catch (\RuntimeException) {
            return null;
        }
    }

    /**
     * New recovery codes (XXXX-XXXX from the unambiguous alphabet, about 40 bits each) and
     * their password_hash() values over the normalised form (no hyphen).
     *
     * @return array{0: list<string>, 1: list<string>} [codes to show once, hashes to store]
     */
    private function newRecoveryCodes(): array
    {
        $count = max(1, (int) $this->config->get('mfa.recovery_codes', 10));
        $codes = [];
        while (count($codes) < $count) {
            $code = Hasher::randomCode(4) . '-' . Hasher::randomCode(4);
            if (!in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }
        $hashes = array_map(static fn (string $code): string => Password::hash(str_replace('-', '', $code)), $codes);

        return [$codes, $hashes];
    }

    /**
     * Tell a TOTP code (6 digits) from a recovery code (8 characters) after removing spaces
     * and hyphens.
     *
     * @return array{0: string, 1: string} [kind: totp | recovery_code | malformed, normalised value]
     */
    private static function classify(string $input): array
    {
        $clean = strtoupper((string) preg_replace('/[\s\-]+/', '', $input));
        if (preg_match('/^\d{' . Totp::DIGITS . '}$/', $clean) === 1) {
            return [self::METHOD_TOTP, $clean];
        }
        if (preg_match('/^[A-Z0-9]{8}$/', $clean) === 1) {
            return [self::METHOD_RECOVERY_CODE, $clean];
        }

        return ['malformed', ''];
    }

    private function qrDataUri(string $data): string
    {
        $qrCode = new QrCode(data: $data, errorCorrectionLevel: ErrorCorrectionLevel::Medium, size: 220, margin: 8);

        return (new PngWriter())->write($qrCode)->getDataUri();
    }
}
