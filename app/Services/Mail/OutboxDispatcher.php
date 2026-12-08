<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Core\Config;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Logger;
use App\Repositories\MailOutboxRepository;
use App\Services\Audit;
use App\Services\Mailer;
use Random\Randomizer;

/**
 * Delivers rows of mail_outbox (migration 011) queued with Mailer::queue(): what the
 * DeferredActions handlers queue — a registration's two messages (the registrant's own, at once;
 * a holder alert or a decoy 5–30 minutes later), a password reset or new registration link, or
 * a decoy in their place — and any other queued mail.
 *
 * Each row is claimed first (attempt counted, held for a lease so a parallel sender cannot
 * send it too), decrypted and delivered through Mailer::send() with its purpose — so reserved
 * domains and phone numbers are suppressed exactly as for direct mail, and a decoy never
 * reaches the transport — and its outcome recorded: 'sent', 'suppressed', or on a delivery
 * failure queued again after a back-off until MAX_ATTEMPTS attempts have failed, then
 * 'failed'. Giving up on a message (after the last attempt, or at once when it cannot be
 * decrypted) is audited as mail.delivery_failed with the outbox id and purpose — never the
 * recipient.
 *
 * Decoys (Mailer::queueDecoy()) take exactly the same path — claim, decrypt, send(), record —
 * and their row ends 'suppressed'; but they are not mail to anyone, so the counts dispatch()
 * and dispatchIsolated() return (the worker's and the cron jobs' summaries, audited as
 * cron.run) leave them out: a decoy's child exits CHILD_EXIT['decoy'] and is counted only in
 * 'started' (it is a delivery process like any other).
 *
 * Two ways to deliver:
 *   - dispatchIsolated() — bin/worker.php, SendQueuedMailJob, ProcessDeferredActionsJob: every
 *     row in its OWN child process (`php bin/worker.php --deliver=<id>`, DeliveryLauncher), up
 *     to 'mail.concurrency' at once; the parent only starts and polls children. Why: a message
 *     to an existing account costs an SMTP session (seconds). Delivered one after another, every
 *     later message — an attacker's own reset email included — would arrive later when an
 *     earlier request named an existing account. With one process per message, no request's
 *     email ever waits for another request's SMTP session.
 *     Children are started in a RANDOM order (a CSPRNG shuffle of each batch of new rows):
 *     starting a child costs the parent a process spawn (tens of milliseconds on Windows), so
 *     with a fixed order one message would delay the start of every message behind it — an
 *     attacker's own included — by one spawn. Shuffled, no requester's message is
 *     deterministically started after another's. Batches keep their order among themselves
 *     (rows $more adds join after those already waiting), so no row waits behind a stream of
 *     newer ones.
 *     Equal work per outcome: the handlers queue the SAME number of messages, due at the same
 *     times, whatever they found (a decoy where there is no real message), so the number of
 *     children a batch starts — and so the spawns ahead of anyone's own message — never depends
 *     on whether an account exists or an identity number is held.
 *     Residual: the pool is finite. When more than 'mail.concurrency' deliveries are in flight
 *     at once (the pool is saturated), later ones wait for a free slot. The NUMBER of messages
 *     no longer depends on what exists, but how long a message holds its slot still does (a
 *     real message's SMTP session against a decoy suppressed at once), so size the pool above
 *     what the rate limits let one client queue for immediate delivery: mail.concurrency >
 *     recovery_ip + register_ip (tests/Unit/MailPoolSizingTest). A registration's second
 *     message is spread over the next 5–30 minutes.
 *   - dispatch() — in this process, one row after another, in the order given: the child
 *     itself (deliverOne()), and on PHP-FPM the request that queued the rows (public/index.php
 *     passes Mailer::queuedIds(), the requester's own message first; each FPM request is its
 *     own process, so there is no cross-request queue to wait in). A row queued with a delay is
 *     not due yet and is skipped: the worker or the cron job delivers it when it is.
 *
 * Retention: prune() deletes finished rows RETENTION_DAYS after their outcome (the
 * 'send-queued-mail' job), decoys included.
 *
 * Privacy: nothing here logs or returns a recipient or a body. last_error holds a fixed code
 * and the application log names the outbox row id only.
 */
final class OutboxDispatcher
{
    /** Delivery attempts before a message is marked 'failed'. */
    public const MAX_ATTEMPTS = 5;

    /** Minutes to wait after the Nth failed attempt before the next one. */
    public const BACKOFF_MINUTES = [1 => 5, 2 => 15, 3 => 60, 4 => 240];

    /**
     * Child processes delivering at once when config 'mail.concurrency' is not set: the shipped
     * value, above recovery_ip + register_ip (tests/Unit/MailPoolSizingTest).
     */
    public const DEFAULT_CONCURRENCY = 32;

    /**
     * Exit codes of a delivery child (`bin/worker.php --deliver=<id>`, deliverOne()): the outcome
     * of its one row. 'skipped': nothing to do — the row was already handled, is not due, or
     * another sender claimed it. 'decoy': the row was a decoy, delivered (suppressed) like any
     * other and recorded 'suppressed', but counted in no outcome. Any other code (1 = exception,
     * 255 = PHP fatal error) means the child failed; a row it had claimed becomes due again when
     * its lease ends.
     */
    public const CHILD_EXIT = ['sent' => 0, 'suppressed' => 10, 'retrying' => 11, 'failed' => 12, 'skipped' => 13, 'decoy' => 14];

    /** Days a finished message (sent, suppressed, failed; decoys too) is kept before prune() deletes it. */
    public const RETENTION_DAYS = 30;

    /** How long a claimed message is held before another sender may try it (a sender that died). */
    private const LEASE_SECONDS = 900;

    /** Pause between two looks at the running children. */
    private const POLL_MICROSECONDS = 20_000;

    public function __construct(
        private readonly MailOutboxRepository $outbox,
        private readonly Mailer $mailer,
        private readonly Crypto $crypto,
        private readonly Database $db,
        private readonly Logger $logger,
        private readonly Audit $audit,
        private readonly Config $config,
        private readonly DeliveryLauncher $launcher,
    ) {
    }

    /**
     * Deliver the given outbox rows now, in this process, one after another (those still
     * queued and due; others are skipped). Decoys are delivered too but not counted.
     *
     * @param list<string> $ids
     * @return array{sent: int, suppressed: int, retrying: int, failed: int}
     */
    public function dispatch(array $ids): array
    {
        $counts = ['sent' => 0, 'suppressed' => 0, 'retrying' => 0, 'failed' => 0];
        foreach ($this->deliverEach($ids) as $outcome) {
            if (isset($counts[$outcome])) {
                $counts[$outcome]++;
            }
        }

        return $counts;
    }

    /**
     * Deliver exactly one row in this process — the work of a delivery child
     * (`bin/worker.php --deliver=<id>`) — and return the exit code that reports its outcome.
     */
    public function deliverOne(string $id): int
    {
        $outcomes = $this->deliverEach([$id]);

        return self::CHILD_EXIT[$outcomes[0] ?? 'skipped'];
    }

    /**
     * Deliver each row in its own child process (DeliveryLauncher), at most $maxProcesses at
     * once: start children while slots are free, poll them without blocking, start the next row
     * as soon as one finishes, and return when every child has finished. The parent never
     * delivers anything itself. A child that fails is logged (outbox id and exit code only) and
     * its row left for a later pass (lease expiry). Rows are started in a random order within
     * each batch (see the class docblock).
     *
     * $more, if given, is called between polls and may return further ids to deliver in the
     * same pool (ids already handed over are ignored): bin/worker.php uses it to keep running
     * newly due actions and starting their mail while a slow delivery is still in flight. Its
     * rows are shuffled too and queue behind the rows already waiting.
     *
     * @param list<string> $ids
     * @param (callable(): list<string>)|null $more
     * @return array{sent: int, suppressed: int, retrying: int, failed: int, started: int}
     */
    public function dispatchIsolated(array $ids, int $maxProcesses, ?callable $more = null): array
    {
        $maxProcesses = max(1, $maxProcesses);
        $counts = ['sent' => 0, 'suppressed' => 0, 'retrying' => 0, 'failed' => 0, 'started' => 0];
        $pending = [];
        $seen = [];
        $randomizer = new Randomizer();
        $add = static function (array $ids) use (&$pending, &$seen, $randomizer): void {
            $fresh = [];
            foreach ($ids as $id) {
                if (!isset($seen[$id])) {
                    $seen[$id] = true;
                    $fresh[] = (string) $id;
                }
            }
            if ($fresh !== []) {
                array_push($pending, ...$randomizer->shuffleArray($fresh));
            }
        };
        $add($ids);
        /** @var array<string, \Closure(): ?int> $running outbox id => poll */
        $running = [];

        try {
            while (true) {
                while ($pending !== [] && count($running) < $maxProcesses) {
                    $id = array_shift($pending);
                    try {
                        $running[$id] = $this->launcher->launch($id);
                        $counts['started']++;
                    } catch (\RuntimeException $e) {
                        $this->logger->error('Could not start a mail delivery process', ['outbox_id' => $id, 'exception' => $e::class]);
                    }
                }
                foreach ($running as $id => $poll) {
                    $code = $poll();
                    if ($code === null) {
                        continue;
                    }
                    unset($running[$id]);
                    $outcome = array_search($code, self::CHILD_EXIT, true);
                    if ($outcome === false) {
                        $this->logger->warning('Mail delivery process failed; the message stays queued', [
                            'outbox_id' => $id,
                            'exit_code' => $code,
                        ]);
                    } elseif (isset($counts[$outcome])) {
                        $counts[$outcome]++; // 'skipped' and 'decoy' count in 'started' only
                    }
                }
                if ($more !== null) {
                    $add($more());
                }
                if ($running === [] && $pending === []) {
                    return $counts;
                }
                if ($pending === [] || count($running) >= $maxProcesses) {
                    usleep(self::POLL_MICROSECONDS); // nothing to start until a child finishes
                }
            }
        } finally {
            // Children are still running only when something above threw (e.g. $more lost the
            // database): let them finish — each records its own outcome — so none is left unreaped.
            foreach ($running as $poll) {
                while ($poll() === null) {
                    usleep(self::POLL_MICROSECONDS);
                }
            }
        }
    }

    /**
     * Ids of the rows that are due (status queued, available_at <= NOW()), oldest first, up to $limit.
     *
     * @return list<string>
     */
    public function dueIds(int $limit): array
    {
        return $this->outbox->dueIds($limit);
    }

    /**
     * Delivery children allowed at once (config 'mail.concurrency', at least 1).
     */
    public function concurrency(): int
    {
        return max(1, (int) $this->config->get('mail.concurrency', self::DEFAULT_CONCURRENCY));
    }

    /**
     * Minutes to wait after $attempts failed attempts.
     */
    public static function backoffMinutes(int $attempts): int
    {
        return self::BACKOFF_MINUTES[$attempts] ?? (int) max(self::BACKOFF_MINUTES);
    }

    /**
     * Delete finished messages (sent, suppressed, failed — decoys included) older than
     * RETENTION_DAYS: their encrypted recipient and bodies are not kept longer than needed.
     *
     * @return int rows deleted
     */
    public function prune(): int
    {
        return $this->db->transaction(fn (): int => $this->outbox->deleteFinishedBefore(self::RETENTION_DAYS));
    }

    /**
     * Claim and deliver each row that is still queued and due, in the given order.
     *
     * @param list<string> $ids
     * @return list<'sent'|'suppressed'|'retrying'|'failed'|'decoy'> one outcome per row actually claimed
     */
    private function deliverEach(array $ids): array
    {
        $outcomes = [];
        foreach ($ids as $id) {
            $row = $this->db->transaction(fn (): ?array => $this->outbox->claim($id, self::LEASE_SECONDS));
            if ($row === null) {
                continue; // already delivered, not due yet, or claimed by another sender
            }
            $outcomes[] = $this->deliver($id, $row);
        }

        return $outcomes;
    }

    /**
     * Deliver one claimed row and record the outcome.
     *
     * @param array<string, mixed> $row mail_outbox row (encrypted columns as stored)
     * @return 'sent'|'suppressed'|'retrying'|'failed'|'decoy' ('decoy': a decoy, recorded 'suppressed')
     */
    private function deliver(string $id, array $row): string
    {
        $attempts = (int) $row['attempts'];
        $purpose = (string) $row['purpose'];
        try {
            $to = $this->crypto->decrypt((string) $row['recipient_encrypted']);
            $text = $this->crypto->decrypt((string) $row['text_encrypted']);
            $html = $row['html_encrypted'] !== null ? $this->crypto->decrypt((string) $row['html_encrypted']) : null;
        } catch (\RuntimeException) {
            if ($purpose === Mailer::DECOY_PURPOSE) {
                // A decoy is never counted, audited or logged, even when it cannot be decrypted.
                $this->db->transaction(fn () => $this->outbox->finish($id, MailOutboxRepository::STATUS_SUPPRESSED));

                return 'decoy';
            }
            $this->db->transaction(function () use ($id, $purpose, $attempts): void {
                $this->outbox->finish($id, MailOutboxRepository::STATUS_FAILED, 'undecryptable');
                $this->auditGaveUp($id, $purpose, 'undecryptable', $attempts);
            });
            $this->logger->error('Queued mail could not be decrypted', ['outbox_id' => $id]);

            return 'failed';
        }

        // The purpose goes along so that Mailer::send() refuses a decoy outright.
        $status = $this->mailer->send($to, (string) $row['subject'], $text, $html, $purpose);
        $decoy = Mailer::isDecoy($purpose, $to);

        return $this->db->transaction(function () use ($id, $status, $attempts, $purpose, $decoy): string {
            if ($status === Mailer::STATUS_SENT || $status === Mailer::STATUS_SUPPRESSED) {
                $this->outbox->finish($id, $status);

                return $decoy ? 'decoy' : $status;
            }
            if ($attempts >= self::MAX_ATTEMPTS) {
                $this->outbox->finish($id, MailOutboxRepository::STATUS_FAILED, 'delivery_failed');
                $this->auditGaveUp($id, $purpose, 'delivery_failed', $attempts);
                $this->logger->warning('Queued mail gave up after repeated delivery failures', [
                    'outbox_id' => $id,
                    'attempts' => $attempts,
                ]);

                return 'failed';
            }
            $this->outbox->retryLater($id, self::backoffMinutes($attempts) * 60, 'delivery_failed');

            return 'retrying';
        });
    }

    /**
     * mail.delivery_failed: the message will never be delivered. The outbox id and purpose let
     * an administrator find what it was (e.g. the auth.recovery_processed entry that names the
     * same outbox_id); the recipient is never recorded. Call inside the finish() transaction.
     */
    private function auditGaveUp(string $id, string $purpose, string $reason, int $attempts): void
    {
        $this->audit->record(
            'mail.delivery_failed',
            'mail_outbox',
            $id,
            Audit::OUTCOME_FAILED,
            context: ['outbox_id' => $id, 'purpose' => $purpose, 'reason' => $reason, 'attempts' => $attempts],
        );
    }
}
