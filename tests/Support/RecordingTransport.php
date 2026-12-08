<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Services\Mail\MailMessage;
use App\Services\Mail\MailTransport;

/**
 * Test mail transport: keeps delivered messages in memory, and can simulate a slow SMTP
 * server ($delaySeconds per message) or a failing one ($fail). Never touches the network.
 */
final class RecordingTransport implements MailTransport
{
    /** @var list<MailMessage> */
    public array $delivered = [];

    public function __construct(public float $delaySeconds = 0.0, public bool $fail = false)
    {
    }

    public function name(): string
    {
        return 'recording-sim';
    }

    public function deliver(MailMessage $message): void
    {
        if ($this->delaySeconds > 0) {
            usleep((int) ($this->delaySeconds * 1_000_000));
        }
        if ($this->fail) {
            throw new \RuntimeException('SMTP Error: could not connect to the server (simulated)');
        }
        $this->delivered[] = $message;
    }
}
