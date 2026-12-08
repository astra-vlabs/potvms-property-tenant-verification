<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Hasher;
use App\Repositories\LoginAttemptRepository;

/**
 * Sliding-window rate limiting backed by the login_attempts table.
 *
 * Buckets are configured under `throttle.<bucket>` in config.php:
 *   max     — attempts allowed within the window
 *   window  — window length in seconds
 *   mode    — "failures": only failed attempts count (login, recovery); the service calls hit()
 *             "requests": every request counts (public verify); ThrottleMiddleware calls hit()
 */
final class RateLimiter
{
    public function __construct(
        private readonly LoginAttemptRepository $attempts,
        private readonly Hasher $hasher,
        private readonly Config $config,
    ) {
    }

    /**
     * Key for a bucket: identifier + IP for credential buckets, IP alone otherwise.
     */
    public function key(string $ip, ?string $identifier = null): string
    {
        $raw = $identifier === null ? 'ip|' . $ip : 'id|' . Hasher::normalise($identifier, Hasher::KIND_IDENTIFIER) . '|' . $ip;

        return $this->hasher->lookup($raw, Hasher::KIND_GENERIC);
    }

    /**
     * Key for a global (IP-independent) bucket: how often one value (an email address, an
     * identity number's lookup hash) was tried from anywhere, e.g. 'register_email' and
     * 'register_identity'.
     */
    public function keyGlobal(string $identifier): string
    {
        return $this->hasher->lookup('global|' . Hasher::normalise($identifier, Hasher::KIND_IDENTIFIER), Hasher::KIND_GENERIC);
    }

    public function tooManyAttempts(string $bucket, string $key): bool
    {
        [$max, $window] = $this->limits($bucket);

        return $this->attempts->countSince($bucket, $key, $window) >= $max;
    }

    /**
     * Record an attempt.
     *
     * @return bool true when this attempt reached the limit (the caller audits the lockout)
     */
    public function hit(string $bucket, string $key, string $ip): bool
    {
        [$max, $window] = $this->limits($bucket);
        $this->attempts->add($bucket, $key, $ip);

        return $this->attempts->countSince($bucket, $key, $window) === $max;
    }

    public function clear(string $bucket, string $key): void
    {
        $this->attempts->clear($bucket, $key);
    }

    /**
     * Record a failed credential attempt against both the identifier+IP bucket and the
     * IP-only "<bucket>_ip" bucket (which stops password spraying across many identifiers).
     *
     * @return bool true when this failure caused a lockout on either bucket
     */
    public function hitFailure(string $bucket, string $ip, ?string $identifier): bool
    {
        $locked = $this->hit($bucket . '_ip', $this->key($ip), $ip);
        if ($identifier !== null && $identifier !== '') {
            $locked = $this->hit($bucket, $this->key($ip, $identifier), $ip) || $locked;
        }

        return $locked;
    }

    /**
     * After a successful login, forget failures for that identifier from that IP. The IP-only
     * bucket is left alone so one valid account cannot be used to reset a spraying lockout.
     */
    public function clearFailures(string $bucket, string $ip, string $identifier): void
    {
        $this->clear($bucket, $this->key($ip, $identifier));
    }

    public function retryAfter(string $bucket, string $key): int
    {
        [, $window] = $this->limits($bucket);

        return $this->attempts->secondsUntilRelease($bucket, $key, $window);
    }

    public function mode(string $bucket): string
    {
        return (string) $this->config->get("throttle.{$bucket}.mode", 'failures');
    }

    /**
     * @return array{0: int, 1: int} [max, windowSeconds]
     */
    private function limits(string $bucket): array
    {
        $max = $this->config->get("throttle.{$bucket}.max");
        $window = $this->config->get("throttle.{$bucket}.window");
        if ($max === null || $window === null) {
            throw new \LogicException("Throttle bucket '{$bucket}' is not configured.");
        }

        return [(int) $max, (int) $window];
    }
}
