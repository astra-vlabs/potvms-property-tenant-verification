<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Container;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Logger;
use App\Core\RequestContext;
use App\Core\Uuid;
use App\Repositories\DeferredActionRepository;
use Random\Randomizer;

/**
 * Work a public form must not do inside its request (migration 012).
 *
 * A form whose work depends on what exists — password recovery, a new registration link, a
 * registration itself — does the SAME synchronous work for every submission: its rate-limit
 * counters, one enqueue() and one audit entry (a registration also hashes the password, which
 * never leaves the request). Everything that depends on what exists (the account lookup, the
 * eligibility checks, the new account or link, the queued email) runs later in a handler,
 * outside any HTTP request:
 *   - on PHP-FPM, public/index.php releases the client with fastcgi_finish_request() and then
 *     runs process(enqueuedIds()) in the same process, then delivers the mail this process
 *     queued, Mailer::queuedIds() (each FPM request is its own process, so there is no
 *     cross-request queue);
 *   - on every other SAPI (Apache mod_php, php -S) nothing runs after the response — a busy
 *     worker would keep the connection, and so the next request, waiting — and bin/worker.php
 *     (every few seconds) or the 'process-deferred-actions' cron job runs processDue() and then
 *     delivers the due mail with OutboxDispatcher::dispatchIsolated().
 *
 * Symmetric outcomes. Every handler outcome does the same work and yields the same NUMBER of
 * messages at the same TIMES, whatever it found — a real message where there is one, a decoy
 * (Mailer::queueDecoy(): an outbox row to a reserved '.invalid' address, suppressed by its
 * delivery child) where there is none:
 *   - auth.recovery (RecoveryService::completeRequest) and registration.resend
 *     (RegistrationService::completeResend): EXACTLY ONE message, due at once, in every
 *     outcome — queued (the link), coalesced, no_match, denied;
 *   - registration.submit (RegistrationService::completeRegistration): EXACTLY TWO messages in
 *     every outcome — (a) new, (b) identity-number claim, (c) address already registered: the
 *     registrant's own message to the typed address, due at once, and a second one due a random
 *     5–30 minutes later: the alert to the number's holder when (b)'s holder is identity-checked,
 *     otherwise a decoy.
 * So each action puts the same number of messages into the delivery pool at the same moments,
 * and a batch starts the same number of delivery children, whatever exists: the arrival time of
 * one's own email cannot tell whether an earlier request named an existing account or a held
 * identity number (the pool's residual: OutboxDispatcher).
 *
 * Handlers never send mail: they only do database work and queue their messages (Mailer::queue)
 * in the transaction of their outcome audit. A processor runs actions one after another, so a
 * handler that talked to the SMTP server (seconds, and only for an existing account) would
 * delay every later action in the same pass. Instead every action takes the same short time,
 * and each queued message is delivered in its own child process (OutboxDispatcher::
 * dispatchIsolated): no request's email ever waits for another request's SMTP session.
 * Delivery failures are retried by the outbox, not by re-running the action.
 *
 * Constant-time processing slots. Even without SMTP, a handler that finds an account does more
 * database work than one that finds nothing (the lock, the link or the new account, the rendered
 * and encrypted email: measured at about 20–60 ms more). In a sequential pass every later
 * action — an attacker's own request included — would start that much later. So a processor
 * gives every action it claims a minimum SLOT (config 'deferred_actions.slot_ms', default
 * DEFAULT_SLOT_MS): after the action's outcome is recorded it sleeps for the rest of the slot,
 * so an action that found an account and one that found nothing take the same wall time. An
 * action that overruns its slot is logged (raise slot_ms if that happens routinely). The
 * worker, the cron job and the PHP-FPM branch of public/index.php use the configured slot
 * (fromContainer()); tests build processors with slot 0 so they stay fast. Throughput cost:
 * one processor runs at most 1000 / slot_ms actions per second.
 *
 * Random order. processDue() runs the due actions in a random order (a CSPRNG shuffle), so no
 * requester's action is deterministically behind another's: whatever difference the slot does
 * not hide (an overrun) is no longer paid by the same requester every time. process() keeps
 * the order it is given (PHP-FPM passes the request's own action(s) only).
 *
 * Each action is claimed with a lease (attempt counted, held so a parallel processor cannot run
 * it too), its payload decrypted and passed to the handler registered for its kind, and its
 * outcome recorded: 'done', or after a handler exception queued again after a back-off until
 * MAX_ATTEMPTS attempts have failed, then 'failed'. A handler runs in the name of the request
 * that queued it (RequestContext::runDeferred: no user, the requester's IP), so the audit
 * entries it writes are attributed like the request.
 *
 * Handlers are a plain map kind => callable (handlers() below; tests may pass their own). The
 * application's handlers resolve their service from the container only when an action runs,
 * through a WeakReference: the container holds this processor, so closures holding the
 * container itself would form a reference cycle that keeps the container — and its database
 * connection — alive after its last use (bin/worker.php builds a container per pass).
 * Privacy: the payload is stored encrypted (key rotation re-encrypts it with every other
 * *_encrypted column) and is never logged or returned; last_error holds a fixed code and the
 * application log names the action id and kind only. Finished rows are deleted after
 * RETENTION_DAYS by the 'process-deferred-actions' job.
 */
final class DeferredActions
{
    /** Self-service password recovery request → RecoveryService::completeRequest(). */
    public const KIND_RECOVERY = 'auth.recovery';

    /** Registration verification-link resend → RegistrationService::completeResend(). */
    public const KIND_REGISTRATION_RESEND = 'registration.resend';

    /** Tenant self-registration → RegistrationService::completeRegistration(). */
    public const KIND_REGISTRATION_SUBMIT = 'registration.submit';

    /** Attempts before an action is marked 'failed'. */
    public const MAX_ATTEMPTS = 5;

    /** Minutes to wait after the Nth failed attempt before the next one. */
    public const BACKOFF_MINUTES = [1 => 1, 2 => 5, 3 => 15, 4 => 60];

    /** Days a finished (done or failed) action is kept before the job deletes it. */
    public const RETENTION_DAYS = 30;

    /** Minimum milliseconds per claimed action when config 'deferred_actions.slot_ms' is not set. */
    public const DEFAULT_SLOT_MS = 250;

    /** How long a claimed action is held before another processor may try it (one that died). */
    private const LEASE_SECONDS = 300;

    /** @var list<string> ids enqueued by this process (this request) */
    private array $enqueued = [];

    /**
     * @param array<string, callable(array<string, mixed>): void> $handlers kind => handler
     * @param int $slotMilliseconds minimum wall time of each claimed action in process() (0: none, as in tests)
     */
    public function __construct(
        private readonly DeferredActionRepository $actions,
        private readonly Crypto $crypto,
        private readonly Database $db,
        private readonly Logger $logger,
        private readonly RequestContext $context,
        private readonly array $handlers,
        private readonly int $slotMilliseconds = 0,
    ) {
    }

    /**
     * The application's processor (Bootstrap): the handlers() map and the slot from config
     * 'deferred_actions.slot_ms' (default DEFAULT_SLOT_MS) unless $slotMilliseconds is given
     * (tests pass 0).
     */
    public static function fromContainer(Container $c, ?int $slotMilliseconds = null): self
    {
        return new self(
            $c->get(DeferredActionRepository::class),
            $c->get(Crypto::class),
            $c->get(Database::class),
            $c->get(Logger::class),
            $c->get(RequestContext::class),
            self::handlers($c),
            $slotMilliseconds ?? (int) $c->get(Config::class)->get('deferred_actions.slot_ms', self::DEFAULT_SLOT_MS),
        );
    }

    /**
     * Minimum wall time, in milliseconds, of each action process() claims.
     */
    public function slotMilliseconds(): int
    {
        return max(0, $this->slotMilliseconds);
    }

    /**
     * The application's handlers. Services are resolved only when an action runs, so a service
     * that enqueues (and therefore depends on this class) can also be a handler. The closures
     * hold the container through a WeakReference only (see the class docblock): the container
     * owns this processor, and a strong reference back would keep both — and the database
     * connection — alive after the container's last use.
     *
     * @return array<string, callable(array<string, mixed>): void>
     */
    public static function handlers(Container $c): array
    {
        $container = \WeakReference::create($c);
        $service = static function (string $class) use ($container): object {
            $c = $container->get();
            if ($c === null) {
                throw new \LogicException('The container of this deferred-action processor has been released.');
            }

            return $c->get($class);
        };
        $recovery = static fn (): RecoveryService => $service(RecoveryService::class);
        $registration = static fn (): RegistrationService => $service(RegistrationService::class);

        return [
            self::KIND_RECOVERY => static function (array $payload) use ($recovery): void {
                $recovery()->completeRequest($payload);
            },
            self::KIND_REGISTRATION_RESEND => static function (array $payload) use ($registration): void {
                $registration()->completeResend($payload);
            },
            self::KIND_REGISTRATION_SUBMIT => static function (array $payload) use ($registration): void {
                $registration()->completeRegistration($payload);
            },
        ];
    }

    /**
     * Queue an action: the payload is JSON-encoded and stored encrypted. Call it inside the
     * transaction of the request's audit entry, so the action exists only if that commits.
     *
     * @param array<string, scalar|null> $payload
     * @return string the deferred_actions id
     */
    public function enqueue(string $kind, array $payload): string
    {
        if (!isset($this->handlers[$kind])) {
            throw new \LogicException("No handler for deferred action kind '{$kind}'.");
        }
        $id = Uuid::v4();
        $this->actions->insert([
            'id' => $id,
            'kind' => $kind,
            'payload_encrypted' => $this->crypto->encrypt(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
            'status' => DeferredActionRepository::STATUS_QUEUED,
        ]);
        $this->enqueued[] = $id;

        return $id;
    }

    /**
     * Ids this process enqueued (public/index.php processes them after the response on PHP-FPM).
     *
     * @return list<string>
     */
    public function enqueuedIds(): array
    {
        return $this->enqueued;
    }

    /**
     * Run the given actions now, in the given order (those still queued and due; others are
     * skipped). Each action claimed takes at least the slot (see the class docblock): after its
     * outcome is recorded, the processor sleeps for the rest of it. A skipped id costs no slot:
     * whether it is skipped never depends on what its handler would find.
     *
     * @param list<string> $ids
     * @return array{done: int, retrying: int, failed: int}
     */
    public function process(array $ids): array
    {
        $counts = ['done' => 0, 'retrying' => 0, 'failed' => 0];
        foreach ($ids as $id) {
            $started = hrtime(true);
            $row = $this->db->transaction(fn (): ?array => $this->actions->claim($id, self::LEASE_SECONDS));
            if ($row === null) {
                continue; // already processed, not due yet, or claimed by another processor
            }
            $counts[$this->run($id, $row)]++;
            $this->finishSlot($started, $id, (string) $row['kind']);
        }

        return $counts;
    }

    /**
     * Run every due action (status queued, available_at <= NOW()), up to $limit (the oldest
     * first), in a RANDOM order: no requester's action is deterministically processed after
     * another's (see the class docblock).
     *
     * @return array{done: int, retrying: int, failed: int}
     */
    public function processDue(int $limit): array
    {
        return $this->process((new Randomizer())->shuffleArray($this->actions->dueIds($limit)));
    }

    /**
     * Delete finished actions older than RETENTION_DAYS.
     */
    public function prune(): int
    {
        return $this->db->transaction(fn (): int => $this->actions->deleteFinishedBefore(self::RETENTION_DAYS));
    }

    /**
     * Minutes to wait after $attempts failed attempts.
     */
    public static function backoffMinutes(int $attempts): int
    {
        return self::BACKOFF_MINUTES[$attempts] ?? (int) max(self::BACKOFF_MINUTES);
    }

    /**
     * Run one claimed action and record the outcome.
     *
     * @param array<string, mixed> $row deferred_actions row (payload encrypted as stored)
     * @return 'done'|'retrying'|'failed'
     */
    private function run(string $id, array $row): string
    {
        $kind = (string) $row['kind'];
        $attempts = (int) $row['attempts'];
        $handler = $this->handlers[$kind] ?? null;
        if ($handler === null) {
            return $this->fail($id, $kind, 'unknown_kind');
        }
        try {
            $payload = json_decode($this->crypto->decrypt((string) $row['payload_encrypted']), true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($payload)) {
                throw new \UnexpectedValueException('payload is not an object');
            }
        } catch (\Throwable) {
            return $this->fail($id, $kind, 'undecryptable');
        }

        try {
            $this->context->runDeferred($kind, (string) ($payload['ip'] ?? ''), static fn () => $handler($payload));
        } catch (\Throwable $e) {
            $error = $e instanceof DeferredActionFailed ? $e->reason : 'handler_error';
            $details = [
                'action_id' => $id,
                'kind' => $kind,
                'attempts' => $attempts,
                'error' => $error,
                // Class and location only: an exception message may quote payload data.
                'exception' => $e::class,
                'at' => basename($e->getFile()) . ':' . $e->getLine(),
            ];
            if ($attempts >= self::MAX_ATTEMPTS) {
                $this->logger->warning('Deferred action gave up after repeated failures', $details);

                return $this->fail($id, $kind, $error, false);
            }
            $this->logger->warning('Deferred action failed; it will be retried', $details);
            $this->db->transaction(fn () => $this->actions->retryLater($id, self::backoffMinutes($attempts) * 60, $error));

            return 'retrying';
        }

        $this->db->transaction(fn () => $this->actions->finish($id, DeferredActionRepository::STATUS_DONE, $this->scrubbed()));

        return 'done';
    }

    /**
     * Sleep for what is left of the action's slot, measured from before its claim, so every
     * claimed action takes the same wall time whatever its handler found. An action that took
     * longer than the slot is logged (id, kind and timings only) so the slot can be raised.
     */
    private function finishSlot(int $startedNs, string $id, string $kind): void
    {
        $slotMicroseconds = $this->slotMilliseconds() * 1000;
        if ($slotMicroseconds === 0) {
            return;
        }
        $elapsedMicroseconds = intdiv(hrtime(true) - $startedNs, 1000);
        if ($elapsedMicroseconds < $slotMicroseconds) {
            usleep($slotMicroseconds - $elapsedMicroseconds);

            return;
        }
        $this->logger->warning('Deferred action took longer than its processing slot', [
            'action_id' => $id,
            'kind' => $kind,
            'elapsed_ms' => intdiv($elapsedMicroseconds, 1000),
            'slot_ms' => $this->slotMilliseconds(),
        ]);
    }

    /**
     * The payload a finished action keeps: an encrypted empty object. Nothing personal (identity
     * number, name, password hash, identifier, IP) survives the action's final state.
     */
    private function scrubbed(): string
    {
        return $this->crypto->encrypt('{}');
    }

    /**
     * @return 'failed'
     */
    private function fail(string $id, string $kind, string $error, bool $log = true): string
    {
        $this->db->transaction(fn () => $this->actions->finish($id, DeferredActionRepository::STATUS_FAILED, $this->scrubbed(), $error));
        if ($log) {
            $this->logger->error('Deferred action could not be run', ['action_id' => $id, 'kind' => $kind, 'error' => $error]);
        }

        return 'failed';
    }
}
