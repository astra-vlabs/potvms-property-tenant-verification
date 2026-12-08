<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\RateLimiter;

/**
 * throttle:<bucket> — reject with 429 while the caller is over the bucket's limit.
 *
 * "failures" buckets (login, recovery) are keyed by identifier + IP and only checked here
 * on POST; the auth service records failures. "requests" buckets (public verify) are keyed
 * by IP and every request is counted here. The kernel audits every 429.
 */
final class ThrottleMiddleware implements Middleware
{
    public function __construct(private readonly RateLimiter $limiter)
    {
    }

    public function handle(Request $request, callable $next, array $args = []): Response
    {
        $bucket = $args[0] ?? throw new \LogicException('throttle middleware needs a bucket name.');

        if ($this->limiter->mode($bucket) === 'requests') {
            $key = $this->limiter->key($request->ip());
            if ($this->limiter->tooManyAttempts($bucket, $key)) {
                throw $this->tooMany($bucket, $key);
            }
            $this->limiter->hit($bucket, $key, $request->ip());

            return $next($request);
        }

        if ($request->isStateChanging()) {
            $identifier = $request->string('identifier');
            $keys = [$this->limiter->key($request->ip())];
            if ($identifier !== null) {
                $keys[] = $this->limiter->key($request->ip(), $identifier);
            }
            foreach ($keys as $key) {
                $ipOnly = $key === $keys[0];
                $bucketName = $ipOnly ? $bucket . '_ip' : $bucket;
                if ($this->limiter->tooManyAttempts($bucketName, $key)) {
                    throw $this->tooMany($bucketName, $key);
                }
            }
        }

        return $next($request);
    }

    private function tooMany(string $bucket, string $key): HttpException
    {
        $retry = $this->limiter->retryAfter($bucket, $key);

        return new HttpException(
            429,
            'Too many attempts. Please wait ' . (int) ceil($retry / 60) . ' minute(s) and try again.',
            ['Retry-After' => (string) $retry, 'X-Throttle-Bucket' => $bucket],
        );
    }
}
