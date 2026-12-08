<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Container;
use App\Services\Mail\DeliveryLauncher;
use App\Services\Mail\OutboxDispatcher;

/**
 * Feature-test stand-in for ProcessDeliveryLauncher. A feature test's rows live in its
 * uncommitted transaction, which a child process can neither see nor wait out (it would block
 * on the row lock), so each "child" runs here, at launch, through the same
 * OutboxDispatcher::deliverOne() that `bin/worker.php --deliver=<id>` calls — in the test's
 * container, so its transport, Mailer::sent() and logger see the delivery. The isolation itself
 * (real processes, concurrently) is tested by tests/Integration/IsolatedMailDeliveryTest.
 *
 * $launched records the ids in launch order.
 */
final class InProcessDeliveryLauncher implements DeliveryLauncher
{
    /** @var list<string> */
    public array $launched = [];

    public function __construct(private readonly Container $container)
    {
    }

    public function launch(string $outboxId): \Closure
    {
        $this->launched[] = $outboxId;
        $exitCode = $this->container->get(OutboxDispatcher::class)->deliverOne($outboxId);

        return static fn (): int => $exitCode;
    }
}
