<?php

declare(strict_types=1);

namespace App\Services\Mail;

/**
 * Delivers one mail_outbox row in a child process of its own: `PHP_BINARY bin/worker.php
 * --deliver=<id>`, started with proc_open and polled with proc_get_status, so the parent never
 * waits for the child and never delivers anything itself.
 *
 * - The child gets the parent's environment, with APP_ENV set to the running application's
 *   environment, so it reads the same config/env.php, database, keys and mail settings.
 * - It inherits no stdin, and its stdout and stderr go to the null device: it reports its outcome
 *   in its exit code only (OutboxDispatcher::CHILD_EXIT) and logs its own errors to storage/logs.
 *   Nothing it could print (never a recipient anyway) reaches the worker's or cron's output.
 * - The command is an argument list, so no shell is involved; the id is the only argument.
 */
final class ProcessDeliveryLauncher implements DeliveryLauncher
{
    public function __construct(private readonly string $basePath, private readonly string $appEnv)
    {
    }

    public function launch(string $outboxId): \Closure
    {
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $env = getenv();
        $env['APP_ENV'] = $this->appEnv;
        $process = proc_open(
            [PHP_BINARY, $this->basePath . '/bin/worker.php', '--deliver=' . $outboxId],
            [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']],
            $pipes,
            $this->basePath,
            $env,
        );
        if (!is_resource($process)) {
            throw new \RuntimeException('Could not start a mail delivery process.');
        }

        $exitCode = null;

        return static function () use ($process, &$exitCode): ?int {
            if ($exitCode !== null) {
                return $exitCode;
            }
            $status = proc_get_status($process);
            if ($status['running']) {
                return null;
            }
            // proc_get_status() reports the exit code once only: keep it, then release the handle.
            $exitCode = (int) $status['exitcode'];
            proc_close($process);

            return $exitCode;
        };
    }
}
