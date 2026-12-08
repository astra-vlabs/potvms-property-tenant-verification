<?php

declare(strict_types=1);

namespace App\Core;

/**
 * An exception that maps directly to an HTTP status (403, 404, 419, 429 ...).
 *
 * The kernel renders it with the matching error view and, for security-relevant
 * statuses, writes an audit entry.
 */
class HttpException extends \RuntimeException
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly int $status,
        string $message = '',
        public readonly array $headers = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $status, $previous);
    }

    public static function notFound(string $message = 'Not found.'): self
    {
        return new self(404, $message);
    }

    public static function forbidden(string $message = 'You are not allowed to do that.'): self
    {
        return new self(403, $message);
    }
}
