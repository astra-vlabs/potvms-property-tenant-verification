<?php

declare(strict_types=1);

use App\Core\Container;

require_once __DIR__ . '/DemoSeed.php';
require_once __DIR__ . '/DemoHistory.php';

/*
 * Demo HISTORY (dashboards and charts), on top of every earlier seed: 18 months of portfolio,
 * tenancy and certificate activity and 180 days of institutional verifications, generated
 * relative to the day it runs. See DemoHistory.php for what exists and why.
 *
 * Deterministic (fixed PRNG seed per section) and idempotent: every row has a stable reference
 * or natural key and is skipped when it already exists, so a second run inserts nothing.
 * No audit_logs, mail_outbox or deferred_actions rows are written: the audit log only ever
 * holds events that really happened on this installation.
 */

return static function (Container $c): void {
    (new DemoHistory($c))->run();
};
