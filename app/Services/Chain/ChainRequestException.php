<?php

declare(strict_types=1);

namespace App\Services\Chain;

/**
 * A browser request to the chain endpoints (wallet binding, a Path A post-back) that cannot be honoured, with
 * the HTTP status the JSON answer carries and a stable $reason code for wallet.js (docs/CHAIN-ARCHITECTURE.md
 * §16). The message is plain words for the page; it never holds a signature, a nonce or personal data.
 *
 * Authorisation failures are not this exception: guards throw HttpException 403 (audited by the kernel), and
 * rate limits HttpException 429 (audited as security.throttled).
 */
final class ChainRequestException extends \RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $reason, string $message)
    {
        parent::__construct($message, $status);
    }
}
