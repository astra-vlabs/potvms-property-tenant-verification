<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\DeferredActions;
use App\Services\Mail\OutboxDispatcher;

/**
 * Run the deferred actions that are due (migration 012, App\Services\DeferredActions):
 * registrations, password recovery requests and registration link resends that a public form
 * queued instead of doing the work in its request. Then deliver the mail that is due — the
 * messages those actions just queued among it, decoys included (a registration's second
 * message waits 5–30 minutes) — each message in its own child process
 * (OutboxDispatcher::dispatchIsolated), so no email waits for another's SMTP session.
 * bin/worker.php does the same every few seconds; this job covers installations that run only
 * cron (then a request is handled within a minute or so). It also deletes finished actions
 * older than DeferredActions::RETENTION_DAYS. The summary audited as cron.run is counts only.
 */
final class ProcessDeferredActionsJob implements Job
{
    /** Actions (and then messages) handled per run (the scheduler runs again later). */
    private const BATCH = 100;

    public function __construct(
        private readonly DeferredActions $actions,
        private readonly OutboxDispatcher $dispatcher,
    ) {
    }

    /**
     * CLI name used by bin/cron.php.
     */
    public function name(): string
    {
        return 'process-deferred-actions';
    }

    /**
     * One-line description for `php bin/cron.php --list`.
     */
    public function description(): string
    {
        return 'Run queued registrations / recovery / registration-link requests (deferred actions), then deliver their mail';
    }

    /**
     * Run every due action (fast database work only: handlers queue their mail), then deliver
     * the due mail in isolated child processes, then prune old finished actions.
     */
    public function run(): string
    {
        $counts = $this->actions->processDue(self::BATCH);
        $mail = $this->dispatcher->dispatchIsolated($this->dispatcher->dueIds(self::BATCH), $this->dispatcher->concurrency());
        $pruned = $this->actions->prune();

        return sprintf(
            '%s; %s; pruned %d',
            self::summary($counts),
            SendQueuedMailJob::summary($mail),
            $pruned,
        );
    }

    /**
     * The 'actions: ...' part of a worker or cron summary.
     *
     * @param array{done: int, retrying: int, failed: int} $counts
     */
    public static function summary(array $counts): string
    {
        return sprintf('actions: done %d, retry %d, failed %d', $counts['done'], $counts['retrying'], $counts['failed']);
    }
}
