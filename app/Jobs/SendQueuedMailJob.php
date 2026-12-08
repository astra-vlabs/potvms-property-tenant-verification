<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Mail\OutboxDispatcher;

/**
 * Deliver the mail queued in mail_outbox (migration 011): what the deferred-action handlers
 * queue for the public forms — a registration's two messages (the registrant's own at once, a
 * holder alert or a decoy 5–30 minutes later), reset and verification links, and the decoys
 * that stand in for a message an outcome does not have (Mailer::queueDecoy()). bin/worker.php
 * drains the same queue every few seconds; this job covers installations that run only cron.
 * Every message is delivered in its own child process, up to 'mail.concurrency' at once
 * (OutboxDispatcher::dispatchIsolated), so a slow SMTP session never delays another message.
 * Retries with back-off and privacy rules live in OutboxDispatcher; the summary audited as
 * cron.run is counts only (decoys are in no count but 'started').
 *
 * It also deletes finished messages (sent, suppressed, failed; decoys included) older than
 * OutboxDispatcher::RETENTION_DAYS.
 */
final class SendQueuedMailJob implements Job
{
    /** Delivery attempts before a message is marked 'failed'. */
    public const MAX_ATTEMPTS = OutboxDispatcher::MAX_ATTEMPTS;

    /** Minutes to wait after the Nth failed attempt before the next one. */
    public const BACKOFF_MINUTES = OutboxDispatcher::BACKOFF_MINUTES;

    /** Messages handled per run (the scheduler runs again later). */
    private const BATCH = 100;

    public function __construct(private readonly OutboxDispatcher $dispatcher)
    {
    }

    /**
     * CLI name used by bin/cron.php.
     */
    public function name(): string
    {
        return 'send-queued-mail';
    }

    /**
     * One-line description for `php bin/cron.php --list`.
     */
    public function description(): string
    {
        return 'Deliver queued mail (links, holder alerts), one process per message, retrying failures with back-off; prune old mail';
    }

    /**
     * Deliver every due message, each in its own child process (one claim and one outcome per
     * row), then delete finished messages past the retention period.
     */
    public function run(): string
    {
        $counts = $this->dispatcher->dispatchIsolated($this->dispatcher->dueIds(self::BATCH), $this->dispatcher->concurrency());
        $pruned = $this->dispatcher->prune();

        return sprintf('%s; pruned %d', self::summary($counts), $pruned);
    }

    /**
     * The 'outbox mail: ...' part of a worker or cron summary. 'started' counts delivery
     * processes; one that finds its message already taken, delivers a decoy, or fails is in no
     * other count (a failure is logged, and the message stays queued for a later run).
     *
     * @param array{sent: int, suppressed: int, retrying: int, failed: int, started: int} $counts
     */
    public static function summary(array $counts): string
    {
        return sprintf(
            'outbox mail: sent %d, suppressed %d, retrying %d, failed %d, started %d',
            $counts['sent'],
            $counts['suppressed'],
            $counts['retrying'],
            $counts['failed'],
            $counts['started'],
        );
    }

    /**
     * Minutes to wait after $attempts failed attempts.
     */
    public static function backoffMinutes(int $attempts): int
    {
        return OutboxDispatcher::backoffMinutes($attempts);
    }
}
