<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Thrown when input fails server-side validation or a business rule.
 *
 * The kernel redirects back to the form with the errors and old input flashed.
 */
final class ValidationException extends \RuntimeException
{
    /**
     * @param array<string, list<string>> $errors field => messages
     * @param string|null $redirectTo path to return to; defaults to the previous page
     */
    public function __construct(
        public readonly array $errors,
        public readonly ?string $redirectTo = null,
    ) {
        parent::__construct('The given data was invalid.');
    }

    /**
     * Shortcut for a single-field business-rule failure.
     */
    public static function withMessage(string $field, string $message, ?string $redirectTo = null): self
    {
        return new self([$field => [$message]], $redirectTo);
    }
}
