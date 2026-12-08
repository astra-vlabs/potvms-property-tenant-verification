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
use App\Core\Reference;
use App\Core\RequestContext;
use App\Core\Uuid;
use App\Core\ValidationException;
use App\Repositories\EmailVerificationRepository;
use App\Repositories\TenantProfileRepository;
use App\Repositories\UserRepository;
use Random\Randomizer;

/**
 * Tenant self-registration with email verification (FR2, FR5, §5.2, §5.4).
 *
 * A registration creates a pending tenant account and its identity profile in one
 * transaction: the full name and identity number are stored encrypted, with keyed hashes for
 * exact-match lookup, and the profile starts at trust tier 'pending' until an administrator
 * checks the identity document. The account can only be used after the registrant follows
 * the one-time link emailed to them.
 *
 * Business rules:
 * - One national ID (or passport) hash = one tenant profile; one sign-in identifier = one account.
 * - [Blueprint decision] Registration never lets an unauthenticated registrant learn whether
 *   an email address or an identity number is already registered: not from the HTTP answer,
 *   not from its timing, not from the email they receive, not from WHEN it arrives, and not from
 *   what their account shows afterwards. Only a platform administrator's identity-document
 *   review may reveal a conflict to them. Self-registration needs an EMAIL address as the
 *   sign-in identifier (the only out-of-band channel POTVMS has; phone numbers remain possible
 *   for accounts an administrator creates).
 *
 * The request (register()) does the same work for every valid submission and looks nothing up:
 *   it checks the form's format only (email, password policy, identity number format; the
 *   controller checks the rest and the consent), counts against the 'register' (email + IP),
 *   'register_ip' (IP) and 'register_email' (the email, from any IP) buckets and is refused with
 *   the same 429 when any of them is used up — they are keyed only on values the registrant
 *   controls, so a refusal never depends on what is registered. The identity number's own
 *   volume ('register_identity', its lookup hash, from any IP) is counted but NEVER refused: a
 *   refusal (or a Retry-After) would expose that number's attempt history — including its
 *   holder's own registration; a busy number only stops repeat holder alerts and is flagged in
 *   the audit context for the administrator. It then hashes the password (the plaintext never
 *   leaves the request), queues ONE deferred action (DeferredActions, kind registration.submit;
 *   payload encrypted: the address, names, identity type and number, the password HASH, the
 *   busy flag, the time and the IP), writes ONE audit entry (tenant.register_request, success,
 *   {deferred: true}, digests only) and redirects to the same neutral "check your email" page.
 *   No users, profiles, verification links or mail are read or written in the request.
 *
 * The handler (completeRegistration(), off-request: the worker, cron, or PHP-FPM after the
 *   response) does the rest and audits the real outcome as tenant.register:
 *     a) new email, identity number free: the account (status 'pending') and profile (hash in
 *        national_id_hash / passport_hash) are created and the registrant is emailed a
 *        verification link that expires after Settings 'registration_verify_hours';
 *     b) new email, identity number already held — by any profile, verified or not, or by an
 *        open claim — : the registration is ACCEPTED the same way and gets the IDENTICAL
 *        verification email (same template and wording; only the token differs). The number
 *        is stored encrypted as usual, but its hash goes into claimed_identity_hash (with
 *        claimed_identity_kind), identity_conflict_profile_id names the holder's profile and
 *        identity_conflict_status is 'open'. The platform administrator resolves the conflict
 *        at the identity review (IdentityReviewService: reject the claim, or resolve it for
 *        the registrant once the holder no longer holds the number); until then nothing the
 *        registrant sees differs from (a). The holder is alerted only when an administrator
 *        has already checked the holder's identity (and the number is not being tried
 *        unusually often): alerting an unchecked holder would tell whoever registered that
 *        number first (possibly the prober, from another address) that it was tried again.
 *        (a) and (b) are both audited tenant.register (success); the context records
 *        identity_conflict and holder_alert (the audit log is not visible to the registrant);
 *     c) email already registered: nothing is created; that address alone is told someone
 *        tried to register with it (sign in / reset password, or finish a pending registration
 *        with a new link); audited tenant.register denied, reason duplicate_identifier (digest
 *        only). This tells only the email's owner about their own address.
 *   A concurrent registration that wins a unique key (email, identity number, reference) makes
 *   the handler look again, so a lost race ends as (b) or (c), never as an error.
 *
 * Symmetric outcomes: EVERY outcome — (a), (b) whoever holds the number, (c) — queues EXACTLY
 *   TWO messages (Mailer::queue, recipient and both bodies encrypted, in the transaction of the
 *   outcome audit) and sends none:
 *     1. at once, the registrant's message to the typed address: the verification link
 *        (purpose registration.verify) in (a) and (b), the "address already registered" notice
 *        (registration.address_taken) in (c);
 *     2. due a random SECOND_MESSAGE_MIN_SECONDS–SECOND_MESSAGE_MAX_SECONDS (5–30 minutes,
 *        Random\Randomizer) later: the holder alert (registration.holder_alert) when (b)'s
 *        holder is identity-checked, otherwise a DECOY (Mailer::queueDecoy(): suppressed by its
 *        delivery child, never sent).
 *   So a registration puts the same number of messages into the delivery pool at the same
 *   moments whatever exists: neither the registrant's own email (nobody's second message is
 *   due when it is delivered) nor anyone else's can arrive measurably later because a typed
 *   number belongs to an identity-checked holder, and one registration never adds more than
 *   one message to the immediate pool (OutboxDispatcher's sizing invariant). Each message is
 *   delivered in a process of its own (OutboxDispatcher::dispatchIsolated) and retried by the
 *   outbox with the same content, so the same link.
 *   No email ever carries another person's identity data or registrant-typed text.
 * - Following the link activates the account and records email_verified_at in one
 *   transaction audited as tenant.email_verified — identically for (a) and (b). Landlord
 *   invitations waiting for the national ID are linked only when an administrator marks the
 *   identity checked (IdentityReviewService), never at registration or verification.
 *   An unknown, expired or used link gets one neutral answer.
 * - A registrant can ask for a new link (neutral answer); it closes every older link. Like
 *   password recovery, the request (resend) does EXACTLY the same work whatever the address:
 *   the 'register' rate-limit counters, one deferred action (DeferredActions, kind
 *   registration.resend) and one audit entry (tenant.verification_resend_request, success,
 *   {deferred: true}). The lookup, the new link and the queued email happen off-request in
 *   completeResend(), audited as tenant.verification_resend_processed (success, no_match or
 *   denied), and every outcome queues exactly ONE message due at once — the new link, or a
 *   decoy when there is none to send (coalesced, no_match, denied) — delivered in a process of
 *   its own. A resend within RESEND_COALESCE_MINUTES of the last link (the registration's own
 *   included) is coalesced against it: that link's email is in the outbox, which retries it
 *   until it is delivered (see completeResend()).
 * - Registrations never verified — conflicted ones included — are deleted by
 *   PurgeUnverifiedRegistrationsJob once they are older than the verification window and
 *   hold no usable link, so the same email or identity number can register again.
 */
final class RegistrationService
{
    public const DUPLICATE_IDENTIFIER = 'duplicate_identifier';

    /** mail_outbox purpose of the alert queued for an identity number's existing holder. */
    public const HOLDER_ALERT = 'registration.holder_alert';

    /** mail_outbox purpose of the verification link a registration queues, cases (a) and (b). */
    public const VERIFY_MAIL = 'registration.verify';

    /** mail_outbox purpose of the notice a registration queues for an address already registered, case (c). */
    public const ADDRESS_TAKEN_MAIL = 'registration.address_taken';

    /** A resend creates a new link and email at most once per registration in this many minutes. */
    public const RESEND_COALESCE_MINUTES = 5;

    /** mail_outbox purpose of a new verification link a resend queues (completeResend). */
    public const RESEND_MAIL = 'registration.resend';

    /** Earliest a registration's second message (holder alert or decoy) becomes due, in seconds. */
    public const SECOND_MESSAGE_MIN_SECONDS = 5 * 60;

    /** Latest a registration's second message (holder alert or decoy) becomes due, in seconds. */
    public const SECOND_MESSAGE_MAX_SECONDS = 30 * 60;

    private const BACK = '/register';

    /** Tries at creating the account when a concurrent registration wins a unique key. */
    private const CREATE_ATTEMPTS = 3;

    public function __construct(
        private readonly UserRepository $users,
        private readonly TenantProfileRepository $profiles,
        private readonly EmailVerificationRepository $verifications,
        private readonly Mailer $mailer,
        private readonly Settings $settings,
        private readonly Audit $audit,
        private readonly Database $db,
        private readonly Crypto $crypto,
        private readonly Hasher $hasher,
        private readonly RequestContext $context,
        private readonly RateLimiter $limiter,
        private readonly Config $config,
        private readonly DeferredActions $deferred,
    ) {
    }

    /**
     * Hours a verification link stays valid (Settings 'registration_verify_hours').
     */
    public function verificationHours(): int
    {
        return $this->settings->int('registration_verify_hours');
    }

    /**
     * Register a tenant: the same work for every valid submission (see the class docblock) —
     * format checks, rate limits, the password hash, one deferred action, one audit entry.
     * completeRegistration() does the rest off-request. Whatever happens, the caller shows the
     * same neutral answer: only the normalised email address typed is returned.
     *
     * @param array{display_name: string, email: string, password: string, full_name: string,
     *              id_type: string, national_id: string|null, passport: string|null} $data
     * @return array{email: string, hours: int}
     * @throws ValidationException when the form itself is invalid (format only, never existence)
     * @throws HttpException 429 when the email or the IP has used up its attempts (never because of the identity number)
     */
    public function register(array $data, string $ip): array
    {
        $email = self::normaliseEmail($data['email']);
        if ($email === null) {
            throw ValidationException::withMessage(
                'identifier',
                'Enter a valid email address. POTVMS emails you a link to finish registering.',
                self::BACK,
            );
        }
        $policy = Password::policyErrors($data['password']);
        if ($policy !== []) {
            throw new ValidationException(['password' => $policy], self::BACK);
        }
        [$idType, $idValue, $idHash] = $this->identity($data);

        // Every valid submission counts in every bucket and costs the same password hash.
        $identityBusy = $this->throttle($ip, $email, $idHash);
        $passwordHash = Password::hash($data['password']);
        $hours = $this->verificationHours();

        $this->db->transaction(function () use ($data, $email, $idType, $idValue, $idHash, $identityBusy, $passwordHash, $ip): void {
            $actionId = $this->deferred->enqueue(DeferredActions::KIND_REGISTRATION_SUBMIT, [
                'email' => $email,
                'display_name' => (string) $data['display_name'],
                'full_name' => (string) $data['full_name'],
                'id_type' => $idType,
                'id_value' => $idValue,
                'password_hash' => $passwordHash,
                'identity_attempts_high' => $identityBusy,
                'requested_at' => date('Y-m-d H:i:s'),
                'ip' => $ip,
            ]);
            $this->audit->record(
                'tenant.register_request',
                queryDigest: $this->hasher->digest(['identifier' => $email]),
                context: [
                    'deferred' => true,
                    'action_id' => $actionId,
                    'identity_digest' => $this->hasher->digest(['identity_hash' => $idHash]),
                ],
            );
        });

        return ['email' => $email, 'hours' => $hours];
    }

    /**
     * The deferred part of a registration (DeferredActions handler, never inside an HTTP
     * request): case (a), (b) or (c) of the class docblock, each queuing exactly two messages —
     * the registrant's own at once, then the holder alert or a decoy 5–30 minutes later — in the
     * transaction of its tenant.register audit entry. The verification link's expiry counts from
     * now. A concurrent registration that wins a unique key (email, identity number, reference)
     * makes it look again (up to CREATE_ATTEMPTS times); any other exception makes
     * DeferredActions run the whole action again later.
     *
     * @param array<string, mixed> $payload from register(): email, display_name, full_name,
     *        id_type, id_value, password_hash, identity_attempts_high, requested_at, ip
     */
    public function completeRegistration(array $payload): void
    {
        $email = self::normaliseEmail((string) ($payload['email'] ?? ''));
        $idType = ($payload['id_type'] ?? '') === 'passport' ? 'passport' : 'national_id';
        $idValue = (string) ($payload['id_value'] ?? '');
        $passwordHash = (string) ($payload['password_hash'] ?? '');
        if ($email === null || $idValue === '' || $passwordHash === '') {
            throw new DeferredActionFailed('invalid_payload');
        }
        $registrant = [
            'email' => $email,
            'display_name' => (string) ($payload['display_name'] ?? ''),
            'full_name' => (string) ($payload['full_name'] ?? ''),
            'password_hash' => $passwordHash,
            'id_type' => $idType,
            'id_value' => $idValue,
            'id_hash' => $this->hasher->lookup($idValue, $idType === 'passport' ? Hasher::KIND_PASSPORT : Hasher::KIND_NATIONAL_ID),
            'identity_busy' => (bool) ($payload['identity_attempts_high'] ?? false),
            'requested_at' => (string) ($payload['requested_at'] ?? ''),
        ];

        for ($attempt = 1;; $attempt++) {
            $account = $this->users->findByIdentifier($email);
            if ($account !== null) {
                $this->refuseDuplicateIdentifier($registrant, $account);

                return;
            }
            try {
                $this->create($registrant);

                return;
            } catch (\PDOException $e) {
                // A concurrent registration won a unique key (email, identity number or
                // reference): look again; a taken number now makes this registration a claim.
                if ((string) $e->getCode() !== '23000' || $attempt >= self::CREATE_ATTEMPTS) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Follow a verification link: activate the account and record the verified email — the
     * same for every registration, identity conflict or not. Returns null (audited) for an
     * unknown, expired or used link.
     *
     * @return array{tvms_reference: string, verified_at: string}|null
     */
    public function verify(string $token): ?array
    {
        $hash = $this->hasher->lookup($token, Hasher::KIND_TOKEN);
        $link = $this->verifications->findByHash($hash);
        if ($link === null) {
            $this->db->transaction(fn () => $this->audit->record(
                'tenant.email_verified',
                outcome: Audit::OUTCOME_NO_MATCH,
                context: ['reason' => 'unknown_link'],
            ));

            return null;
        }
        $userId = (string) $link['user_id'];

        try {
            return $this->db->transaction(function () use ($hash, $userId): ?array {
                // Account first, then the link: the same lock order as the purge job.
                $account = $this->users->findForUpdate($userId);
                $link = $this->verifications->findByHash($hash, true);
                $reason = match (true) {
                    $link === null || $account === null => 'unknown_link',
                    (int) $link['usable'] !== 1 => $link['used_at'] !== null ? 'used_link' : 'expired_link',
                    $account['role'] !== AuthUser::ROLE_TENANT || $account['status'] !== 'pending'
                        || $account['email_verified_at'] !== null => 'account_not_pending',
                    default => null,
                };
                if ($reason !== null || $link === null) {
                    $this->audit->record(
                        'tenant.email_verified',
                        'user',
                        $userId,
                        Audit::OUTCOME_FAILED,
                        context: ['reason' => $reason ?? 'unknown_link'],
                    );

                    return null;
                }

                $this->verifications->markUsed((string) $link['id']);
                $this->verifications->closeOutstanding($userId);
                $this->users->activateVerifiedEmail($userId);
                $profile = $this->profiles->findByUserId($userId);
                $authRow = $this->users->findAuthRow($userId);
                if ($authRow !== null) {
                    // Attributed to the tenant in the audit trail.
                    $this->context->setUser(AuthUser::fromRow($authRow));
                }
                $this->audit->record(
                    'tenant.email_verified',
                    'user',
                    $userId,
                    context: ['tenant_profile_id' => $profile['id'] ?? null],
                );

                return [
                    'tvms_reference' => (string) ($profile['tvms_reference'] ?? ''),
                    'verified_at' => $this->db->now(),
                ];
            });
        } finally {
            $this->context->setUser(null);
        }
    }

    /**
     * Ask for a fresh verification link: the same work whatever the address (see the class
     * docblock); completeResend() does the rest off-request. The caller shows the same answer
     * whatever happens.
     *
     * @return array{email: string, hours: int}
     */
    public function resend(string $rawEmail, string $ip): array
    {
        $email = self::normaliseEmail($rawEmail) ?? Hasher::normalise($rawEmail, Hasher::KIND_IDENTIFIER);
        $this->limiter->hitFailure('register', $ip, $email);
        $digest = $this->hasher->digest(['identifier' => $email]);
        $hours = $this->verificationHours();

        $this->db->transaction(function () use ($email, $ip, $digest): void {
            $actionId = $this->deferred->enqueue(DeferredActions::KIND_REGISTRATION_RESEND, [
                'email' => $email,
                'ip' => $ip,
                'requested_at' => date('Y-m-d H:i:s'),
            ]);
            $this->audit->record(
                'tenant.verification_resend_request',
                queryDigest: $digest,
                context: ['deferred' => true, 'action_id' => $actionId],
            );
        });

        return ['email' => $email, 'hours' => $hours];
    }

    /**
     * The deferred part of a resend (DeferredActions handler, never inside an HTTP request):
     * when the email belongs to a registration still waiting for verification, close its older
     * links, create a new one (valid for Settings 'registration_verify_hours' from now) and queue
     * the verification email (Mailer::queue, purpose registration.resend) — all in the
     * transaction of the outcome, audited as tenant.verification_resend_processed: success with
     * {mail: queued, outbox_id}, denied or no_match. Every outcome queues exactly ONE message due
     * at once: that email, or a decoy (Mailer::queueDecoy(), named decoy_outbox_id in the audit
     * context) when there is nothing to send — no_match, denied, coalesced — so the delivery
     * pool gets the same work whatever the address (DeferredActions). It never sends: each
     * queued message is delivered in its own process (OutboxDispatcher::dispatchIsolated), and
     * the delivery outcome is recorded on the mail_outbox row (mail.delivery_failed if the
     * outbox gives up).
     *
     * A failed delivery is retried by the outbox with the SAME message, so the same link. A
     * registrant whose email arrives after the link has expired simply asks for a new one. An
     * exception here makes DeferredActions run the whole action again later.
     *
     * Coalescing: while the account's newest usable link is younger than
     * RESEND_COALESCE_MINUTES, a resend creates no link and queues no real email (audited
     * success, {mail: coalesced}; a decoy instead). That is safe also against the registration's
     * own link, because every link's email is in the outbox: completeRegistration() queues its
     * verification email and the outbox retries a failed delivery of that same message — so a
     * registrant asking again straight away is not left without a link, the first one still
     * arrives and still works. After the window a resend closes the older links and sends a new
     * one. The account row is locked (FOR UPDATE) before the check, so two resends processed at
     * once produce one link and one email.
     *
     * @param array<string, mixed> $payload {email, ip, requested_at} from resend()
     */
    public function completeResend(array $payload): void
    {
        $raw = (string) ($payload['email'] ?? '');
        $email = self::normaliseEmail($raw) ?? Hasher::normalise($raw, Hasher::KIND_IDENTIFIER);
        $digest = $this->hasher->digest(['identifier' => $email]);
        $requested = ['requested_at' => (string) ($payload['requested_at'] ?? '')];
        $hours = $this->verificationHours();
        $account = $email === '' ? null : $this->users->findByIdentifier($email);

        $this->db->transaction(function () use ($account, $email, $digest, $hours, $requested): void {
            if ($account === null) {
                $this->audit->record(
                    'tenant.verification_resend_processed',
                    outcome: Audit::OUTCOME_NO_MATCH,
                    queryDigest: $digest,
                    context: ['decoy_outbox_id' => $this->mailer->queueDecoy()] + $requested,
                );

                return;
            }
            $userId = (string) $account['id'];
            $locked = $this->users->findForUpdate($userId);
            if ($locked === null || !self::awaitsVerification($locked)) {
                $this->audit->record(
                    'tenant.verification_resend_processed',
                    'user',
                    $userId,
                    Audit::OUTCOME_DENIED,
                    queryDigest: $digest,
                    context: ['reason' => 'not_awaiting_verification', 'decoy_outbox_id' => $this->mailer->queueDecoy()] + $requested,
                );

                return;
            }
            // Coalescing: one resend email per pending registration per window (see RecoveryService).
            if ($this->verifications->recentUsableLinkExists($userId, self::RESEND_COALESCE_MINUTES)) {
                $this->audit->record(
                    'tenant.verification_resend_processed',
                    'user',
                    $userId,
                    queryDigest: $digest,
                    context: ['mail' => 'coalesced', 'decoy_outbox_id' => $this->mailer->queueDecoy()] + $requested,
                );

                return;
            }
            $closed = $this->verifications->closeOutstanding($userId);
            $link = $this->createLink($userId, $hours);
            // Queued with the link, in its transaction: the message exists only if the link does.
            [$subject, $heading, $paragraphs, $label] = self::verificationMessage($hours);
            $outboxId = $this->mailer->queue(self::RESEND_MAIL, $email, $subject, $heading, $paragraphs, $link['url'], $label);
            $this->audit->record(
                'tenant.verification_resend_processed',
                'user',
                $userId,
                queryDigest: $digest,
                context: [
                    'previous_links_closed' => $closed,
                    'expires_at' => $link['expires_at'],
                    'mail' => 'queued',
                    'outbox_id' => $outboxId,
                ] + $requested,
            );
        });
    }

    /**
     * Normalise an email address for self-registration; null when it is not one.
     */
    public static function normaliseEmail(string $raw): ?string
    {
        $value = Hasher::normalise($raw, Hasher::KIND_IDENTIFIER);

        return filter_var($value, FILTER_VALIDATE_EMAIL) !== false && strlen($value) <= 190 ? $value : null;
    }

    /**
     * Normalise an email or phone identifier; null when it is neither (administrator-created
     * accounts may still sign in with a phone number).
     */
    public static function normaliseIdentifier(string $raw): ?string
    {
        $email = self::normaliseEmail($raw);
        if ($email !== null) {
            return $email;
        }
        $phone = (string) preg_replace('/[\s\-()]/', '', Hasher::normalise($raw, Hasher::KIND_IDENTIFIER));
        if (preg_match('/^\+?\d{9,15}$/', $phone) === 1) {
            return $phone;
        }

        return null;
    }

    /**
     * Whether an account row is a self-registration still waiting for its email verification.
     *
     * @param array<string, mixed> $account users row
     */
    public static function awaitsVerification(array $account): bool
    {
        return $account['role'] === AuthUser::ROLE_TENANT
            && $account['status'] === 'pending'
            && $account['email_verified_at'] === null
            && $account['created_by'] === null;
    }

    /**
     * Seconds until a registration's second message is due: uniformly random (CSPRNG) between
     * SECOND_MESSAGE_MIN_SECONDS and SECOND_MESSAGE_MAX_SECONDS, the same distribution for a
     * holder alert and a decoy.
     */
    public static function secondMessageDelay(): int
    {
        return (new Randomizer())->getInt(self::SECOND_MESSAGE_MIN_SECONDS, self::SECOND_MESSAGE_MAX_SECONDS);
    }

    /**
     * Refuse (429) when this IP or this email address (from this IP or from anywhere) has used
     * up its registration attempts; otherwise count this attempt. Those buckets are keyed only
     * on values the registrant controls, so the answer never depends on what is registered.
     * The response is the throttle middleware's; the bucket is only audited (security.throttled).
     *
     * The identity number's volume is counted too but never refused (see the class docblock).
     *
     * @return bool true when the identity number has been tried unusually often (flag only)
     */
    private function throttle(string $ip, string $email, string $idHash): bool
    {
        $buckets = [
            'register_ip' => $this->limiter->key($ip),
            'register' => $this->limiter->key($ip, $email),
            'register_email' => $this->limiter->keyGlobal($email),
        ];
        foreach ($buckets as $bucket => $key) {
            if ($this->limiter->tooManyAttempts($bucket, $key)) {
                $retry = $this->limiter->retryAfter($bucket, $key);
                throw new HttpException(
                    429,
                    'Too many attempts. Please wait ' . (int) ceil($retry / 60) . ' minute(s) and try again.',
                    ['Retry-After' => (string) $retry, 'X-Throttle-Bucket' => $bucket],
                );
            }
        }
        foreach ($buckets as $bucket => $key) {
            $this->limiter->hit($bucket, $key, $ip);
        }

        $identityKey = $this->limiter->keyGlobal($idHash);
        $busy = $this->limiter->tooManyAttempts('register_identity', $identityKey);
        $this->limiter->hit('register_identity', $identityKey, $ip);

        return $busy;
    }

    /**
     * @param array<string, mixed> $data
     * @return array{0: string, 1: string, 2: string} [id type, raw value, lookup hash]
     */
    private function identity(array $data): array
    {
        if ($data['id_type'] === 'passport') {
            $value = trim((string) ($data['passport'] ?? ''));
            if ($value === '' || !TenantProfileService::isValidPassport($value)) {
                throw ValidationException::withMessage('passport', 'Enter a passport number of 6 to 12 letters and digits.', self::BACK);
            }

            return ['passport', $value, $this->hasher->lookup($value, Hasher::KIND_PASSPORT)];
        }
        $value = trim((string) ($data['national_id'] ?? ''));
        if ($value === '' || !TenantProfileService::isValidNationalId($value)) {
            throw ValidationException::withMessage('national_id', 'Enter a national ID in the format 63-123456 A 42.', self::BACK);
        }

        return ['national_id', $value, $this->hasher->lookup($value, Hasher::KIND_NATIONAL_ID)];
    }

    /**
     * Case (a) or, when the identity number is already held or openly claimed, case (b): create
     * the pending account, its identity profile and the first verification link, and queue the
     * two messages — the verification email at once, then the holder alert or a decoy after
     * secondMessageDelay() — in the transaction of the tenant.register audit entry.
     *
     * @param array{email: string, display_name: string, full_name: string, password_hash: string,
     *              id_type: string, id_value: string, id_hash: string, identity_busy: bool,
     *              requested_at: string} $registrant
     */
    private function create(array $registrant): void
    {
        $userId = Uuid::v4();
        $profileId = Uuid::v4();
        $hours = $this->verificationHours();
        ['email' => $email, 'id_type' => $idType, 'id_hash' => $idHash] = $registrant;

        try {
            $this->db->transaction(function () use ($registrant, $email, $idType, $idHash, $userId, $profileId, $hours): void {
                $holder = $this->profiles->findHolderOfIdentity($idType, $idHash)
                    ?? $this->profiles->findOpenClaimOfIdentity($idType, $idHash);
                $claim = $holder !== null;
                $encryptedId = $this->crypto->encrypt($registrant['id_value']);

                $this->users->insert([
                    'id' => $userId,
                    'identifier' => $email,
                    'display_name' => $registrant['display_name'],
                    'password_hash' => $registrant['password_hash'],
                    'role' => AuthUser::ROLE_TENANT,
                    'status' => 'pending',
                    'password_changed_at' => $this->db->now(),
                ]);
                $this->profiles->insert([
                    'id' => $profileId,
                    'user_id' => $userId,
                    'tvms_reference' => $this->newReference(),
                    'full_name_encrypted' => $this->crypto->encrypt($registrant['full_name']),
                    'national_id_encrypted' => $idType === 'national_id' ? $encryptedId : null,
                    'national_id_hash' => !$claim && $idType === 'national_id' ? $idHash : null,
                    'passport_encrypted' => $idType === 'passport' ? $encryptedId : null,
                    'passport_hash' => !$claim && $idType === 'passport' ? $idHash : null,
                    'claimed_identity_hash' => $claim ? $idHash : null,
                    'claimed_identity_kind' => $claim ? $idType : null,
                    'identity_conflict_profile_id' => $holder['id'] ?? null,
                    'identity_conflict_status' => $claim ? 'open' : null,
                    'trust_tier' => 'pending',
                ]);
                $link = $this->createLink($userId, $hours);
                // Message 1, at once: the registrant's verification email, queued with the link
                // in its transaction (the message exists only if the account does).
                [$subject, $heading, $paragraphs, $label] = self::verificationMessage($hours);
                $outboxId = $this->mailer->queue(self::VERIFY_MAIL, $email, $subject, $heading, $paragraphs, $link['url'], $label);
                // Message 2, 5–30 minutes later: the holder alert, or a decoy in its place.
                $holderAlert = match (true) {
                    $holder === null => 'none',
                    $registrant['identity_busy'] => 'suppressed_repeat',
                    $holder['trust_tier'] === 'pending' => 'holder_unchecked',
                    self::normaliseEmail((string) $holder['identifier']) === null => 'no_email',
                    default => 'queued',
                };
                $second = $holderAlert === 'queued' && $holder !== null
                    ? ['holder_alert_outbox_id' => $this->queueHolderAlert($holder, $idType, $registrant['requested_at'])]
                    : ['decoy_outbox_id' => $this->mailer->queueDecoy(self::secondMessageDelay())];

                $authRow = $this->users->findAuthRow($userId);
                if ($authRow !== null) {
                    // Attributed to the new (still pending) tenant in the audit trail.
                    $this->context->setUser(AuthUser::fromRow($authRow));
                }
                $this->audit->record(
                    'tenant.register',
                    'tenant_profile',
                    $profileId,
                    queryDigest: $this->hasher->digest(['identity_hash' => $idHash]),
                    context: [
                        'user_id' => $userId,
                        'id_type' => $idType,
                        'verification_expires_at' => $link['expires_at'],
                        'identity_conflict' => $claim,
                        'identity_attempts_high' => $registrant['identity_busy'],
                        'holder_alert' => $holderAlert,
                        'mail' => 'queued',
                        'outbox_id' => $outboxId,
                        'requested_at' => $registrant['requested_at'],
                    ] + $second,
                );
            });
        } finally {
            $this->context->setUser(null);
        }
    }

    /**
     * Case (b): queue (never send) the alert to the profile that holds — or openly claims — the
     * identity number, due after secondMessageDelay() like the decoy it replaces. Only called for
     * a holder whose identity an administrator has checked and who signs in with an email
     * address: the first registrant of a number that nobody has checked may be the very person
     * probing it from another address. The message names neither the registrant nor their
     * details. Call inside the registration transaction.
     *
     * @param array<string, mixed> $holder row from findHolderOfIdentity / findOpenClaimOfIdentity
     * @param string $requestedAt when the registration was submitted ('Y-m-d H:i:s')
     * @return string the mail_outbox id
     */
    private function queueHolderAlert(array $holder, string $idType, string $requestedAt): string
    {
        $when = $this->when($requestedAt);
        $document = $idType === 'passport' ? 'passport number' : 'national ID number';

        return $this->mailer->queue(
            self::HOLDER_ALERT,
            (string) self::normaliseEmail((string) $holder['identifier']),
            'Someone registered with your identity number',
            'Registration with your identity number',
            [
                "Someone registered a new POTVMS tenant account on {$when} and gave your {$document}. Your account and "
                . 'your details have not changed.',
                'The new account cannot use your identity number: it stays unconfirmed until the platform administrator '
                . 'has checked its identity document, and the administrator can see that the number is already registered.',
                'If this was you (for example, you forgot you already had an account), there is nothing to do: sign in '
                . 'with your existing account, or reset your password if you have forgotten it.',
                'If it was not you, tell the platform administrator by replying to this email.',
            ],
            $this->absoluteUrl('/login'),
            'Sign in',
            self::secondMessageDelay(),
        );
    }

    /**
     * Store a new verification link (hash only) and return its one-time URL. Call inside a transaction.
     *
     * @return array{url: string, expires_at: string}
     */
    private function createLink(string $userId, int $hours): array
    {
        $token = Hasher::randomToken();
        $expiresAt = date('Y-m-d H:i:s', (int) strtotime($this->db->now()) + $hours * 3600);
        $this->verifications->insert([
            'id' => Uuid::v4(),
            'user_id' => $userId,
            'token_hash' => $this->hasher->lookup($token, Hasher::KIND_TOKEN),
            'expires_at' => $expiresAt,
        ]);

        return ['url' => $this->absoluteUrl('/register/verify/' . $token), 'expires_at' => $expiresAt];
    }

    private function newReference(): string
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $reference = Reference::make('TV');
            if (!$this->profiles->referenceExists($reference)) {
                return $reference;
            }
        }

        throw new \RuntimeException('Could not allocate a unique TVMS reference.');
    }

    /**
     * Case (c): the email already belongs to an account. Create nothing; queue the two messages
     * every outcome queues — at once, that address's notice that someone tried to register with
     * it (purpose registration.address_taken), then a decoy after secondMessageDelay() — in the
     * transaction of the tenant.register (denied) audit entry.
     *
     * @param array{email: string, requested_at: string} $registrant
     * @param array<string, mixed> $account users row (findByIdentifier)
     */
    private function refuseDuplicateIdentifier(array $registrant, array $account): void
    {
        $email = $registrant['email'];
        $when = $this->when($registrant['requested_at']);
        [$subject, $heading, $paragraphs, $url, $label] = self::awaitsVerification($account) ? [
            'Your POTVMS registration is not finished yet',
            'You have already started registering',
            [
                "Someone (hopefully you) tried to register a POTVMS tenant account with this email address on {$when}. "
                . 'This address already has a registration waiting for its email confirmation, so no new account was created.',
                'To finish registering, open the link in the first email we sent you. If you cannot find it (check your '
                . 'spam folder) or it has expired, ask for a new link below.',
                'If this was not you, you can ignore this message.',
            ],
            $this->absoluteUrl('/register/resend'),
            'Send me a new link',
        ] : [
            'Someone tried to register with your email address',
            'Registration attempt with your email address',
            [
                "Someone tried to register a new POTVMS tenant account with this email address on {$when}. This address "
                . 'already belongs to a POTVMS account, so no new account was created and your account has not changed.',
                'If it was you: you already have an account. Sign in with it, or reset your password if you have forgotten it.',
                'If it was not you, you can ignore this message. If you are worried, reply to this email to reach the '
                . 'platform administrator.',
            ],
            $this->absoluteUrl('/recover'),
            'Reset my password',
        ];

        $this->db->transaction(function () use ($registrant, $email, $subject, $heading, $paragraphs, $url, $label): void {
            $outboxId = $this->mailer->queue(self::ADDRESS_TAKEN_MAIL, $email, $subject, $heading, $paragraphs, $url, $label);
            $decoyId = $this->mailer->queueDecoy(self::secondMessageDelay());
            $this->audit->record(
                'tenant.register',
                outcome: Audit::OUTCOME_DENIED,
                queryDigest: $this->hasher->digest(['identifier' => $email]),
                context: [
                    'reason' => self::DUPLICATE_IDENTIFIER,
                    'address_notice' => 'queued',
                    'outbox_id' => $outboxId,
                    'decoy_outbox_id' => $decoyId,
                    'requested_at' => $registrant['requested_at'],
                ],
            );
        });
    }

    /**
     * The verification-link email: queued by completeRegistration() (purpose
     * registration.verify) and, word for word, by completeResend() (purpose
     * registration.resend). It carries nothing the registrant typed except the address itself,
     * so it cannot be used to send someone else arbitrary text.
     *
     * @return array{0: string, 1: string, 2: list<string>, 3: string} [subject, heading, paragraphs, action label]
     */
    private static function verificationMessage(int $hours): array
    {
        return [
            'Confirm your email to finish registering with POTVMS',
            'Confirm your email address',
            [
                'Thank you for registering as a tenant with POTVMS. To finish, confirm that this email address is yours by '
                . "opening the link below within {$hours} hours. Until then your account cannot be used.",
                'After you confirm, sign in and upload your identity document so an administrator can check it.',
                'If you did not register, ignore this message: the registration is deleted automatically when the link expires.',
            ],
            'Confirm my email address',
        ];
    }

    /**
     * When the registration was submitted, for the notices: the request time from the payload
     * (the handler may run a little later), or now when it is missing.
     */
    private function when(string $requestedAt = ''): string
    {
        $at = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $requestedAt);

        return ($at !== false ? $at : new \DateTimeImmutable($this->db->now()))->format('j F Y \a\t H:i');
    }

    private function absoluteUrl(string $path): string
    {
        return rtrim((string) $this->config->get('app.url', ''), '/') . $path;
    }
}
