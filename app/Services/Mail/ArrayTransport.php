<?php

declare(strict_types=1);

namespace App\Services\Mail;

/**
 * Test driver: keeps delivered messages in memory for assertions. Never touches the network.
 */
final class ArrayTransport implements MailTransport
{
    /** @var list<MailMessage> */
    public array $delivered = [];

    public function name(): string
    {
        return 'array';
    }

    public function deliver(MailMessage $message): void
    {
        $this->delivered[] = $message;
    }
}
