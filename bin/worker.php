<?php

declare(strict_types=1);

/*
 * Background worker (docs/operations.md). Each pass runs the deferred actions that are due
 * (App\Services\DeferredActions: registrations, password recovery requests and registration
 * link resends that public forms queue instead of doing the work in the request — fast
 * database work only, their handlers just queue their messages, decoys included), in a random
 * order and each in a minimum processing slot (config 'deferred_actions.slot_ms'), then
 * delivers the queued mail that is due (mail_outbox: those messages, including a
 * registration's second message once its 5–30 minutes are up), each message in its OWN child
 * process, up to 'mail.concurrency' at once, started in a random order
 * (OutboxDispatcher::dispatchIsolated). So no email ever waits for another's SMTP session.
 * While deliveries are still in flight the pass keeps its rhythm: every --interval seconds it
 * runs the actions that have become due and starts their mail as slots free up.
 *
 *   php bin/worker.php                 run until stopped (Ctrl+C / SIGTERM), a pass every 5 s
 *   php bin/worker.php --interval=2    a pass every 2 seconds (1–3600)
 *   php bin/worker.php --once          one pass, then exit (cron, tests)
 *   php bin/worker.php --max-passes=N  stop after N passes (tests, diagnostics); only with it
 *                                      may --interval be 0 (passes back to back)
 *   php bin/worker.php --deliver=<id>  deliver one mail_outbox row and exit — the child process
 *                                      a pass starts per message; its exit code is the outcome
 *                                      (OutboxDispatcher::CHILD_EXIT), it prints nothing
 *
 * When the blockchain layer is on (config chain.enabled, docs/CHAIN-ARCHITECTURE.md §16), each pass then
 * applies the anchors the indexer confirmed (the chain-sync job's work: ChainSyncService) and sends the queued
 * system anchors through the bridge with the next audit batch and wallet roles (the anchor-chain job's work),
 * printing a "chain:" line only when something happened.
 *
 * Every pass builds a fresh container, so it reads config/env.php and the keys again. When the
 * pass ends its database connection is closed explicitly (Database::disconnect()) and any
 * reference cycle among the pass's objects is collected (gc_collect_cycles()), so a worker left
 * running holds at most one connection between passes however long it runs — the
 * deferred-action handlers reach the container through a WeakReference for the same reason
 * (tests/Integration/WorkerLoopConnectionsTest). Only the last pass's (disconnected) container
 * stays referenced (App::container()) until the next pass replaces it.
 * Output is counts only — never recipients, identifiers or payloads. An exception in a pass is
 * logged (storage/logs) and the loop carries on with the next pass; with --once it makes the
 * exit code 1. Actions and mail that fail are retried with back-off by their own rules.
 */

use App\Core\Bootstrap;
use App\Core\Config;
use App\Core\Database;
use App\Core\Logger;
use App\Core\RequestContext;
use App\Jobs\AnchorChainJob;
use App\Jobs\ChainSyncJob;
use App\Jobs\ProcessDeferredActionsJob;
use App\Jobs\SendQueuedMailJob;
use App\Services\Chain\AnchorQueueService;
use App\Services\Chain\ChainClients;
use App\Services\Chain\ChainDeploymentException;
use App\Services\Chain\ChainMode;
use App\Services\Chain\ChainSyncService;
use App\Services\Chain\WalletBindingService;
use App\Services\DeferredActions;
use App\Services\Mail\MailMessage;
use App\Services\Mail\MailTransport;
use App\Services\Mail\OutboxDispatcher;

$basePath = dirname(__DIR__);
require $basePath . '/vendor/autoload.php';

$options = getopt('', ['once', 'interval:', 'max-passes:', 'deliver:', 'help']);
if (isset($options['help'])) {
    echo "Usage: php bin/worker.php [--once] [--interval=SECONDS] [--max-passes=N] | --deliver=OUTBOX_ID\n";
    exit(0);
}

$logFailure = static function (string $message, \Throwable $e) use ($basePath): void {
    // Class and location only: a message may quote data (e.g. a database error).
    (new Logger($basePath . '/storage/logs'))->error($message, [
        'exception' => $e::class,
        'at' => basename($e->getFile()) . ':' . $e->getLine(),
    ]);
};

// ---------------------------------------------------------------------------------------------
// Child mode: deliver exactly one outbox row (started by OutboxDispatcher::dispatchIsolated).
// ---------------------------------------------------------------------------------------------
if (isset($options['deliver'])) {
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
    ini_set('error_log', $basePath . '/storage/logs/php-errors.log');
    $id = is_string($options['deliver']) ? $options['deliver'] : '';
    if (preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i', $id) !== 1) {
        fwrite(STDERR, "--deliver needs one mail_outbox id.\n");
        exit(2);
    }
    try {
        $container = Bootstrap::createContainer($basePath);
        $container->get(RequestContext::class)->setCli('worker');

        // Test hook, honoured only when APP_ENV=testing (the transport is then the in-memory
        // ArrayTransport, never the network): MAIL_TEST_SLEEP_MS makes a delivery wait first, like
        // a slow SMTP server — either "<ms>" for every message or "<address>=<ms>,..." per
        // recipient. tests/Integration/IsolatedMailDeliveryTest uses it.
        $sleep = (string) getenv('MAIL_TEST_SLEEP_MS');
        $testConfig = $container->get(Config::class);
        if ($sleep !== '' && $testConfig->get('app.env') === 'testing' && $testConfig->get('mail.driver') === 'array') {
            $delays = [];
            foreach (explode(',', $sleep) as $entry) {
                [$address, $ms] = str_contains($entry, '=') ? explode('=', $entry, 2) : ['*', $entry];
                $delays[strtolower(trim($address))] = (int) $ms;
            }
            $container->instance(MailTransport::class, new class ($container->get(MailTransport::class), $delays) implements MailTransport {
                /**
                 * @param array<string, int> $delays recipient (or '*') => milliseconds
                 */
                public function __construct(private readonly MailTransport $inner, private readonly array $delays)
                {
                }

                public function name(): string
                {
                    return $this->inner->name();
                }

                public function deliver(MailMessage $message): void
                {
                    $ms = $this->delays[strtolower($message->to)] ?? $this->delays['*'] ?? 0;
                    if ($ms > 0) {
                        usleep($ms * 1000);
                    }
                    $this->inner->deliver($message);
                }
            });
        }

        exit($container->get(OutboxDispatcher::class)->deliverOne($id));
    } catch (\Throwable $e) {
        $logFailure('Mail delivery process failed', $e);
        exit(1);
    }
}

// ---------------------------------------------------------------------------------------------
// Worker mode.
// ---------------------------------------------------------------------------------------------
$once = isset($options['once']);
$interval = isset($options['interval']) ? (int) $options['interval'] : 5;
$maxPasses = isset($options['max-passes']) ? (int) $options['max-passes'] : null;
if ($maxPasses !== null && $maxPasses < 1) {
    fwrite(STDERR, "--max-passes must be at least 1.\n");
    exit(2);
}
// 0 (passes back to back) only for a bounded run, never for a worker left running.
if ($interval < ($maxPasses === null ? 1 : 0) || $interval > 3600) {
    fwrite(STDERR, "--interval must be between 1 and 3600 seconds (0 is allowed with --max-passes).\n");
    exit(2);
}
$batch = 100;

// Stop cleanly between passes on SIGTERM/SIGINT (systemd, Ctrl+C) or a Windows console Ctrl+C.
$stop = false;
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, static function () use (&$stop): void {
        $stop = true;
    });
    pcntl_signal(SIGINT, static function () use (&$stop): void {
        $stop = true;
    });
} elseif (function_exists('sapi_windows_set_ctrl_handler') && PHP_SAPI === 'cli') {
    sapi_windows_set_ctrl_handler(static function () use (&$stop): void {
        $stop = true;
    });
}

$pass = static function () use ($basePath, $batch, $interval, $once, &$stop): array {
    $container = Bootstrap::createContainer($basePath);
    try {
        $container->get(RequestContext::class)->setCli('worker');
        $deferred = $container->get(DeferredActions::class);
        $dispatcher = $container->get(OutboxDispatcher::class);

        // 1. The due actions: database work only (their handlers queue mail, never send it).
        $actions = $deferred->processDue($batch);
        // 2. The due mail, each message in its own child process.
        $nextCheck = microtime(true) + $interval;
        $more = $once ? null : static function () use (&$actions, &$nextCheck, &$stop, $deferred, $dispatcher, $batch, $interval): array {
            // While messages are still being delivered, keep the pass rhythm: a slow SMTP session
            // must not hold up the actions (and mail) of requests made in the meantime.
            if ($stop || microtime(true) < $nextCheck) {
                return [];
            }
            $nextCheck = microtime(true) + $interval;
            foreach ($deferred->processDue($batch) as $outcome => $count) {
                $actions[$outcome] += $count;
            }

            return $dispatcher->dueIds($batch);
        };
        $mail = $dispatcher->dispatchIsolated($dispatcher->dueIds($batch), $dispatcher->concurrency(), $more);

        // 3. The chain layer, when it is on (docs/CHAIN-ARCHITECTURE.md §16): apply what the indexer confirmed,
        // then send the queued system anchors. No cron.run entry per pass (as for the actions above); a chain
        // failure is logged and never stops the rest of the pass.
        $chain = null;
        if ($container->get(ChainMode::class)->enabled()) {
            try {
                $sync = $container->get(ChainSyncService::class)->run(100);
                $anchorLine = null;
                $deployment = $container->get(ChainClients::class)->deployment();
                $roles = $container->get(WalletBindingService::class)->reconcileRoles();
                $sent = $container->get(AnchorQueueService::class)->run($deployment, 50);
                if (AnchorChainJob::eventful($sent, $roles)) {
                    $anchorLine = AnchorChainJob::summary($sent, $roles);
                }
                if ($sync['applied'] + $sync['retrying'] + $sync['failed'] > 0 || $anchorLine !== null) {
                    $chain = ChainSyncJob::summary($sync) . ($anchorLine !== null ? '; ' . $anchorLine : '');
                }
            } catch (ChainDeploymentException) {
                $chain = null; // not deployed yet: nothing to send
            } catch (\Throwable $e) {
                (new Logger($basePath . '/storage/logs'))->error('Worker chain step failed', [
                    'exception' => $e::class,
                    'at' => basename($e->getFile()) . ':' . $e->getLine(),
                ]);
                $chain = 'chain step failed (' . $e::class . '); see storage/logs';
            }
        }

        return [$actions, $mail, $chain];
    } finally {
        // Close this pass's connection now, whatever still refers to its container (the next
        // pass opens its own). Database::transaction() has committed or rolled back by now.
        $database = $container->get(Database::class);
        if (!$database->inTransaction()) {
            $database->disconnect();
        }
    }
};
$stamp = static fn (): string => date('Y-m-d H:i:s');

if (!$once) {
    printf("[%s] worker started: a pass every %d s (Ctrl+C to stop)\n", $stamp(), $interval);
}
$passes = 0;
do {
    $started = microtime(true);
    $ok = true;
    try {
        [$actions, $mail, $chain] = $pass();
        if ($once || array_sum($actions) + $mail['started'] > 0) {
            printf("[%s] %s; %s\n", $stamp(), ProcessDeferredActionsJob::summary($actions), SendQueuedMailJob::summary($mail));
        }
        if ($chain !== null) {
            printf("[%s] chain: %s\n", $stamp(), $chain);
        }
    } catch (\Throwable $e) {
        $ok = false;
        $logFailure('Worker pass failed', $e);
        fwrite(STDERR, sprintf("[%s] pass failed (%s); see storage/logs\n", $stamp(), $e::class));
    }
    $passes++;
    if ($once) {
        exit($ok ? 0 : 1);
    }
    // The pass's objects are unreachable now; collect any reference cycle among them at once
    // rather than when PHP's collector next runs (hundreds of passes later).
    gc_collect_cycles();
    if ($maxPasses !== null && $passes >= $maxPasses) {
        break;
    }
    while (!$stop && microtime(true) < $started + $interval) {
        usleep(200_000);
    }
} while (!$stop);

printf("[%s] worker stopped after %d %s\n", $stamp(), $passes, $passes === 1 ? 'pass' : 'passes');
