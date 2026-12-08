<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Who is making the current request and from where. Set by the kernel and AuthMiddleware;
 * read by the audit writer (actor, IP, user agent) and the layout (navigation).
 *
 * CLI jobs set a system actor instead of a user.
 */
final class RequestContext
{
    private ?AuthUser $user = null;
    private string $ip = '0.0.0.0';
    private string $userAgent = '';
    private string $channel = 'web';
    private string $path = '/';

    public function setRequest(Request $request): void
    {
        $this->ip = $request->ip();
        $this->userAgent = $request->userAgent();
        $this->path = $request->path();
        $this->channel = 'web';
        $this->user = null;
    }

    public function setUser(?AuthUser $user): void
    {
        $this->user = $user;
    }

    /**
     * Mark the context as a scheduled/CLI job (audited with actor "system").
     */
    public function setCli(string $name): void
    {
        $this->ip = '127.0.0.1';
        $this->userAgent = 'cli:' . $name;
        $this->channel = 'cli';
        $this->user = null;
    }

    /**
     * Run work that an anonymous public request deferred (App\Services\DeferredActions) in that
     * request's name, whichever process runs it (PHP-FPM after the response, bin/worker.php, a
     * cron job): no user, the requester's IP, user agent "deferred:<kind>". Audit entries the
     * work writes are therefore attributed like the request itself. The previous context is
     * restored afterwards.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function runDeferred(string $kind, string $ip, callable $work): mixed
    {
        $saved = [$this->user, $this->ip, $this->userAgent, $this->channel];
        $this->user = null;
        $this->ip = filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : '0.0.0.0';
        $this->userAgent = 'deferred:' . $kind;
        $this->channel = 'web';
        try {
            return $work();
        } finally {
            [$this->user, $this->ip, $this->userAgent, $this->channel] = $saved;
        }
    }

    public function user(): ?AuthUser
    {
        return $this->user;
    }

    public function ip(): string
    {
        return $this->ip;
    }

    public function userAgent(): string
    {
        return $this->userAgent;
    }

    public function channel(): string
    {
        return $this->channel;
    }

    /**
     * Path of the current request (for highlighting the active menu item).
     */
    public function path(): string
    {
        return $this->path;
    }
}
