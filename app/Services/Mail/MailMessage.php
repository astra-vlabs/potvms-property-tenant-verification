<?php

declare(strict_types=1);

namespace App\Services\Mail;

/**
 * One outgoing message: plain-text body always (every mail client and SMS gateway can show
 * it), optional HTML alternative.
 */
final class MailMessage
{
    public function __construct(
        public readonly string $to,
        public readonly string $subject,
        public readonly string $text,
        public readonly ?string $html = null,
    ) {
    }

    public function isEmail(): bool
    {
        return filter_var($this->to, FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * Domain part of an email recipient, lowercase ('' for phone numbers).
     */
    public function domain(): string
    {
        $at = strrpos($this->to, '@');

        return $at === false ? '' : strtolower(substr($this->to, $at + 1));
    }
}
