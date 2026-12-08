<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AuthUser;
use App\Core\Config;
use App\Core\Database;
use App\Core\Hasher;
use App\Core\HttpException;
use App\Core\Password;
use App\Core\Uuid;
use App\Core\ValidationException;
use App\Repositories\PasswordResetRepository;
use App\Repositories\UserRepository;
use App\Services\Guards\AccountGuard;

/**
 * Account recovery (FR1, §5.1): password reset links, self-service or issued by an administrator.
 *
 * - The request form must never reveal whether an account exists: not by its answer, not by
 *   its timing, and not by the timing of the next request on the same connection. So the
 *   request (requestReset) does EXACTLY the same work whatever the identifier: it counts
 *   against the rate limits, queues one deferred action (DeferredActions, kind auth.recovery;
 *   the identifier, IP and time, encrypted) and writes one audit entry
 *   (auth.recovery_request, success, {deferred: true}, the identifier digest). No account
 *   lookup, no link and no mail in the request.
 * - completeRequest() runs that action off-request (after the response on PHP-FPM, otherwise
 *   in bin/worker.php or the process-deferred-actions job): it looks the account up, checks
 *   it may reset, creates the link — its expiry counts from this moment — and queues the email
 *   (Mailer::queue, purpose auth.recovery) in the same transaction, audited as
 *   auth.recovery_processed (success with {mail: queued}, no_match, or denied with the reason).
 *   It never sends: each queued message is delivered in its own process
 *   (OutboxDispatcher::dispatchIsolated), which retries failed deliveries itself.
 * - Symmetric outcomes: EVERY outcome — queued, coalesced, no_match, denied — queues EXACTLY ONE
 *   message due at once: the reset email, or a decoy (Mailer::queueDecoy(), suppressed by its
 *   delivery child, never sent) when there is no email to send. So each request adds one
 *   delivery child to the worker's batch whatever it named, and the arrival time of a
 *   requester's own email cannot tell whether an earlier request named an existing account
 *   (DeferredActions, OutboxDispatcher).
 * - Lock order: the account row (users) first, then its password_resets rows — in
 *   completeRequest(), issueByAdmin() and resetPassword() alike — so two of them running at
 *   once for one account wait for each other instead of deadlocking.
 * - A reset link carries a random token (Hasher::randomToken); only its keyed hash is stored.
 * - A link works once, expires (60 minutes self-service, 24 hours when an administrator
 *   issues it [Decision: the administrator has to pass it on]), and a newer link closes older ones.
 * - Setting the new password enforces the password policy, bumps session_version (every
 *   existing session of the account ends) and is audited as auth.password_reset.
 * - [Decision] Every recovery request counts against the 'recovery' rate-limit bucket (5 per
 *   identifier and 20 per IP in 15 minutes), because a request that "succeeds" looks exactly
 *   like one that does not. Invalid or expired links count against the IP bucket.
 * - Links are emailed to the account's sign-in address with the Mailer's branded template
 *   (text + HTML). Reserved demo domains and phone numbers are suppressed by the Mailer (no
 *   SMS gateway yet): such accounts get a link from an administrator instead. A delivery
 *   failure is never shown to the requester; the answer stays neutral.
 */
final class RecoveryService
{
    public const SELF_SERVICE_MINUTES = 60;

    /** A new self-service reset email is sent at most once per account in this many minutes. */
    public const COALESCE_MINUTES = 5;
    public const ADMIN_ISSUED_MINUTES = 1440;

    /** mail_outbox purpose of a self-service reset link. */
    public const MAIL_PURPOSE = 'auth.recovery';
    public const INVALID_LINK = 'This reset link is invalid or has expired. Request a new one below.';

    public function __construct(
        private readonly UserRepository $users,
        private readonly PasswordResetRepository $resets,
        private readonly Mailer $mailer,
        private readonly Audit $audit,
        private readonly Database $db,
        private readonly Hasher $hasher,
        private readonly RateLimiter $limiter,
        private readonly Config $config,
        private readonly AccountGuard $guard,
        private readonly DeferredActions $deferred,
    ) {
    }

    /**
     * Self-service request: the same work whatever the identifier (see the class docblock).
     * The caller shows the same message either way.
     */
    public function requestReset(string $identifier, string $ip): void
    {
        $normalised = Hasher::normalise($identifier, Hasher::KIND_IDENTIFIER);
        $this->limiter->hitFailure('recovery', $ip, $normalised);
        $digest = $this->hasher->digest(['identifier' => $normalised]);

        $this->db->transaction(function () use ($normalised, $ip, $digest): void {
            $actionId = $this->deferred->enqueue(DeferredActions::KIND_RECOVERY, [
                'identifier' => $normalised,
                'ip' => $ip,
                'requested_at' => date('Y-m-d H:i:s'),
            ]);
            // The action id links this request to its processed outcome (same shape in every case).
            $this->audit->record('auth.recovery_request', queryDigest: $digest, context: ['deferred' => true, 'action_id' => $actionId]);
        });
    }

    /**
     * The deferred part of a self-service request (DeferredActions handler, never inside an
     * HTTP request): only an active account gets a link. The link and its email (queued, never
     * sent here — see OutboxDispatcher::dispatchIsolated) are written in the same transaction
     * as the outcome, audited as auth.recovery_processed: success with {mail: queued, outbox_id},
     * no_match, or denied with the reason. Whether the email then reaches the account is
     * recorded on its mail_outbox row (and as mail.delivery_failed if the outbox gives up).
     * Every other outcome (no_match, denied, coalesced) queues one decoy instead, in the same
     * transaction, named decoy_outbox_id in the audit context: exactly one message per request.
     *
     * A failed delivery is retried by the outbox with the SAME message, so the same link. A user
     * whose email arrives after the link has expired (SELF_SERVICE_MINUTES) simply asks for a
     * new one. An exception here (e.g. the database went away) makes DeferredActions run the
     * whole action again later.
     *
     * Concurrency: two processors (PHP-FPM after the response, the worker, cron) may run two
     * requests for the same account at once. The account row is locked (FOR UPDATE) inside the
     * transaction BEFORE the coalescing check, as completeResend() does, so the second waits
     * until the first has committed its link and then sees it (the check is the transaction's
     * first consistent read, taken after the lock): one link and one email, never two emails
     * whose first link the second has already closed. The eligibility checks and the email
     * use the locked row, so a status change made meanwhile is respected.
     *
     * @param array<string, mixed> $payload {identifier, ip, requested_at} from requestReset()
     */
    public function completeRequest(array $payload): void
    {
        $identifier = Hasher::normalise((string) ($payload['identifier'] ?? ''), Hasher::KIND_IDENTIFIER);
        $digest = $this->hasher->digest(['identifier' => $identifier]);
        $requested = ['requested_at' => (string) ($payload['requested_at'] ?? '')];
        $found = $identifier === '' ? null : $this->users->findByLogin($identifier);

        $this->db->transaction(function () use ($found, $digest, $requested): void {
            // Lock the account first (see above); the rest of the transaction works on this row.
            $row = $found === null ? null : $this->users->findForUpdate((string) $found['id']);
            if ($row === null) {
                $this->audit->record(
                    'auth.recovery_processed',
                    outcome: Audit::OUTCOME_NO_MATCH,
                    queryDigest: $digest,
                    context: ['decoy_outbox_id' => $this->mailer->queueDecoy()] + $requested,
                );

                return;
            }
            $userId = (string) $row['id'];
            $blocked = match (true) {
                $row['status'] !== 'active' => 'account_' . $row['status'],
                $row['institution_id'] !== null && $row['institution_status'] !== 'active' => 'institution_suspended',
                default => null,
            };
            if ($blocked !== null) {
                $this->audit->record(
                    'auth.recovery_processed',
                    'user',
                    $userId,
                    Audit::OUTCOME_DENIED,
                    queryDigest: $digest,
                    context: ['reason' => $blocked, 'decoy_outbox_id' => $this->mailer->queueDecoy()] + $requested,
                );

                return;
            }
            // Coalescing: one reset email per account per window. Repeated requests (a user
            // clicking twice, or someone email-bombing an account) get no further email, and a
            // client cannot use its own accounts to fill the delivery pool (OutboxDispatcher).
            if ($this->resets->recentSelfServiceLinkExists($userId, self::COALESCE_MINUTES)) {
                $this->audit->record(
                    'auth.recovery_processed',
                    'user',
                    $userId,
                    queryDigest: $digest,
                    context: ['mail' => 'coalesced', 'decoy_outbox_id' => $this->mailer->queueDecoy()] + $requested,
                );

                return;
            }
            $link = $this->createLink($userId, null, self::SELF_SERVICE_MINUTES);
            // Queued with the link, in its transaction: the message exists only if the link does.
            $outboxId = $this->mailer->queue(
                self::MAIL_PURPOSE,
                (string) $row['identifier'],
                'Reset your POTVMS password',
                'Reset your password',
                [
                    "Hello {$row['display_name']},",
                    'Someone (hopefully you) asked to reset the password of your POTVMS account. Open the link below within '
                    . self::SELF_SERVICE_MINUTES . ' minutes to choose a new password. The link works once.',
                    'Choosing a new password signs your account out everywhere else.',
                    'If you did not ask for this, ignore this message: your password has not changed.',
                ],
                $link['url'],
                'Choose a new password',
            );
            $this->audit->record(
                'auth.recovery_processed',
                'user',
                $userId,
                queryDigest: $digest,
                context: ['expires_at' => $link['expires_at'], 'mail' => 'queued', 'outbox_id' => $outboxId] + $requested,
            );
        });
    }

    /**
     * Whether a reset link can still be used (the GET form). Audited as auth.reset_link_open.
     */
    public function linkIsUsable(string $token): bool
    {
        return $this->db->transaction(function () use ($token): bool {
            $reset = $this->resets->findUsableByHash($this->hasher->lookup($token, Hasher::KIND_TOKEN));
            $usable = $reset !== null && $this->accountMayReset($reset);
            $this->audit->record(
                'auth.reset_link_open',
                $reset !== null ? 'user' : null,
                $reset !== null ? (string) $reset['user_id'] : null,
                $usable ? Audit::OUTCOME_SUCCESS : Audit::OUTCOME_NO_MATCH,
            );

            return $usable;
        });
    }

    /**
     * Consume a reset link: set the new password, close every other link and end all sessions.
     *
     * Lock order (the class docblock): the link is first found WITHOUT a lock, only to learn
     * its account; then the account row is locked, and only then the link is read again FOR
     * UPDATE and checked again (still usable, still the same account) — the order
     * completeRequest() and issueByAdmin() use (users, then password_resets). Locking the link
     * first, as a join on it would, could deadlock with a recovery request for the same account
     * that holds the account row and is about to close that link.
     *
     * @throws ValidationException policy failure (back to the form) or unusable link (to /recover)
     */
    public function resetPassword(string $token, string $password, string $ip): void
    {
        $policy = Password::policyErrors($password);
        if ($policy !== []) {
            throw new ValidationException(['password' => $policy], '/recover/' . rawurlencode($token));
        }
        $hash = $this->hasher->lookup($token, Hasher::KIND_TOKEN);
        $found = $this->resets->findUsableByHash($hash);

        $done = $this->db->transaction(function () use ($hash, $password, $found): bool {
            $reset = null;
            if ($found !== null) {
                // The account row first, then the link again, locked, and checked again.
                $this->users->findForUpdate((string) $found['user_id']);
                $reset = $this->resets->findUsableByHash($hash, true);
                if ($reset !== null && $reset['user_id'] !== $found['user_id']) {
                    $reset = null;
                }
            }
            if ($reset === null || !$this->accountMayReset($reset)) {
                $this->audit->record(
                    'auth.password_reset',
                    $reset !== null ? 'user' : null,
                    $reset !== null ? (string) $reset['user_id'] : null,
                    Audit::OUTCOME_FAILED,
                    context: ['reason' => $reset === null ? 'invalid_or_expired' : 'account_not_active'],
                );

                return false;
            }
            $userId = (string) $reset['user_id'];
            $this->users->setPassword($userId, Password::hash($password));
            $this->resets->markUsed((string) $reset['id']);
            $this->resets->closeOutstanding($userId);
            $this->users->bumpSessionVersion($userId);
            $this->audit->record(
                'auth.password_reset',
                'user',
                $userId,
                context: ['via' => $reset['issued_by'] !== null ? 'admin_link' : 'self_service', 'sessions_ended' => true],
                actorUserId: $userId,
            );

            return true;
        });

        if (!$done) {
            $this->limiter->hitFailure('recovery', $ip, null);
            throw ValidationException::withMessage('token', self::INVALID_LINK, '/recover');
        }
    }

    /**
     * An administrator issues a reset link for an account (shown once on screen, never stored).
     * Audited as account.reset_link_issued.
     *
     * @return array{url: string, expires_at: string, issued_at: string, identifier: string, display_name: string}
     */
    public function issueByAdmin(AuthUser $admin, string $userId, string $reason = 'Credentials reissued'): array
    {
        $account = $this->users->findDetailed($userId) ?? throw HttpException::notFound();
        $this->guard->authorize($admin, 'issue_reset', $account);

        return $this->db->transaction(function () use ($admin, $userId, $reason): array {
            $account = $this->users->findForUpdate($userId) ?? throw HttpException::notFound();
            if ($account['status'] !== 'active') {
                throw ValidationException::withMessage(
                    'reset',
                    'Reset links can only be issued for active accounts. Reactivate the account first.',
                    '/admin/users/' . $userId,
                );
            }
            $closed = $this->resets->closeOutstanding($userId);
            $link = $this->createLink($userId, $admin->id, self::ADMIN_ISSUED_MINUTES);
            $this->audit->record(
                'account.reset_link_issued',
                'user',
                $userId,
                // Free-text reason: only its length and keyed digest go into the audit log.
                context: [
                    'reason_length' => mb_strlen($reason),
                    'reason_digest' => $this->hasher->digest(['reason' => $reason]),
                    'expires_at' => $link['expires_at'],
                    'previous_links_closed' => $closed,
                ],
            );

            return [
                'url' => $link['url'],
                'expires_at' => $link['expires_at'],
                'issued_at' => $this->db->now(),
                'identifier' => (string) $account['identifier'],
                'display_name' => (string) $account['display_name'],
            ];
        });
    }

    /**
     * @param array<string, mixed> $reset row from PasswordResetRepository::findUsableByHash
     */
    private function accountMayReset(array $reset): bool
    {
        return $reset['user_status'] === 'active'
            && ($reset['institution_status'] === null || $reset['institution_status'] === 'active');
    }

    /**
     * Store a new link (hash only) and return the one-time URL. Call inside a transaction.
     *
     * @return array{url: string, expires_at: string}
     */
    private function createLink(string $userId, ?string $issuedBy, int $minutes): array
    {
        if ($issuedBy === null) {
            $this->resets->closeOutstanding($userId);
        }
        $token = Hasher::randomToken();
        $expiresAt = date('Y-m-d H:i:s', (int) strtotime($this->db->now()) + $minutes * 60);
        $this->resets->insert([
            'id' => Uuid::v4(),
            'user_id' => $userId,
            'token_hash' => $this->hasher->lookup($token, Hasher::KIND_TOKEN),
            'issued_by' => $issuedBy,
            'expires_at' => $expiresAt,
        ]);
        $base = rtrim((string) $this->config->get('app.url', ''), '/');

        return ['url' => $base . '/recover/' . $token, 'expires_at' => $expiresAt];
    }
}
