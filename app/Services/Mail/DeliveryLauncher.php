<?php

declare(strict_types=1);

namespace App\Services\Mail;

/**
 * Starts the separate process that delivers ONE mail_outbox row for
 * OutboxDispatcher::dispatchIsolated(), and returns at once.
 *
 * The application's launcher is ProcessDeliveryLauncher (`php bin/worker.php --deliver=<id>`).
 * Feature tests, whose data lives in an uncommitted transaction that no other process can see,
 * bind an in-process stand-in (tests/Support/InProcessDeliveryLauncher); the isolation itself is
 * tested with real processes in tests/Integration/IsolatedMailDeliveryTest.
 */
interface DeliveryLauncher
{
    /**
     * Start delivering one row. The returned poll function reports null while the child runs and
     * its exit code (OutboxDispatcher::CHILD_EXIT) once it has finished; call it until it does.
     *
     * @return \Closure(): ?int
     * @throws \RuntimeException when the process cannot be started (the row stays queued)
     */
    public function launch(string $outboxId): \Closure;
}
