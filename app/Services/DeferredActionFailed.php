<?php

declare(strict_types=1);

namespace App\Services;

/**
 * May be thrown by a deferred-action handler (DeferredActions) whose work did not complete and
 * should be tried again later, to record why: $reason is a short fixed code stored in
 * deferred_actions.last_error — never payload data. (Any other exception is retried the same
 * way and recorded as 'handler_error'.) Mail is never a reason: handlers only queue it, and
 * failed deliveries are retried by the outbox (OutboxDispatcher), not by re-running the action.
 */
final class DeferredActionFailed extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('Deferred action failed: ' . $reason);
    }
}
