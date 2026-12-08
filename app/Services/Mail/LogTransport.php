<?php

declare(strict_types=1);

namespace App\Services\Mail;

/**
 * Development driver: delivers nothing. The Mailer's log line (with the body in local and
 * testing environments) is the only trace, so a developer can still follow links.
 */
final class LogTransport implements MailTransport
{
    public function name(): string
    {
        return 'log';
    }

    public function deliver(MailMessage $message): void
    {
        // Intentionally empty: Mailer::send() writes the log entry for every driver.
    }
}
