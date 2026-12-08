<?php

declare(strict_types=1);

namespace App\Services\Mail;

/**
 * Delivers a message. Implementations: SmtpTransport (PHPMailer over SMTPS/STARTTLS),
 * LogTransport (writes nothing anywhere but the mail log — development without a server),
 * ArrayTransport (tests).
 */
interface MailTransport
{
    /**
     * @throws \RuntimeException when delivery fails (the Mailer logs it; callers never reveal it)
     */
    public function deliver(MailMessage $message): void;

    /**
     * Short name for the mail log ('smtp', 'log', 'array').
     */
    public function name(): string;
}
