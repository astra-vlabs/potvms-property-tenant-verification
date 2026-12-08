<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Immutable-ish view of the incoming HTTP request.
 *
 * Built from PHP superglobals in production and constructed directly in tests.
 */
final class Request
{
    /** @var array<string, string> */
    private array $routeParams = [];

    /** @var array<string, mixed> */
    private array $attributes = [];

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     * @param array<string, string> $server
     * @param array<string, string> $cookies
     * @param array<string, mixed> $files
     */
    public function __construct(
        private readonly string $method,
        private readonly string $path,
        private readonly array $query = [],
        private readonly array $body = [],
        private readonly array $server = [],
        private readonly array $cookies = [],
        private readonly array $files = [],
    ) {
    }

    /**
     * Build the request from PHP superglobals.
     */
    public static function fromGlobals(): self
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = (string) (parse_url($uri, PHP_URL_PATH) ?: '/');

        /** @var array<string, string> $server */
        $server = array_map(static fn ($v) => is_scalar($v) ? (string) $v : '', $_SERVER);

        return new self(
            (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            $path,
            $_GET,
            $_POST,
            $server,
            array_map('strval', $_COOKIE),
            $_FILES,
        );
    }

    /**
     * HTTP method, honouring a `_method` override on POST forms (PUT, PATCH, DELETE).
     */
    public function method(): string
    {
        $method = strtoupper($this->method);
        if ($method === 'POST') {
            $override = strtoupper((string) ($this->body['_method'] ?? ''));
            if (in_array($override, ['PUT', 'PATCH', 'DELETE'], true)) {
                return $override;
            }
        }

        return $method;
    }

    /**
     * Whether the request can change state and therefore needs a CSRF token.
     */
    public function isStateChanging(): bool
    {
        return !in_array($this->method(), ['GET', 'HEAD', 'OPTIONS'], true);
    }

    /**
     * Normalised path without trailing slash (except root).
     */
    public function path(): string
    {
        $path = '/' . trim($this->path, '/');

        return $path === '/' ? '/' : rtrim($path, '/');
    }

    /**
     * Single input value from the body (for writes) or query string.
     */
    public function input(string $key, mixed $default = null): mixed
    {
        return $this->body[$key] ?? $this->query[$key] ?? $default;
    }

    /**
     * Trimmed string input; null when missing or empty.
     */
    public function string(string $key): ?string
    {
        $value = $this->input($key);
        if (!is_scalar($value)) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /**
     * All input (query merged with body), excluding framework-reserved keys.
     *
     * @return array<string, mixed>
     */
    public function all(): array
    {
        $all = array_merge($this->query, $this->body);
        unset($all['_token'], $all['_method']);

        return $all;
    }

    /**
     * Only the listed input keys.
     *
     * @param list<string> $keys
     * @return array<string, mixed>
     */
    public function only(array $keys): array
    {
        return array_intersect_key($this->all(), array_flip($keys));
    }

    /**
     * Query-string value (GET parameters only).
     */
    public function query(string $key, mixed $default = null): mixed
    {
        return $this->query[$key] ?? $default;
    }

    /**
     * Uploaded file entry as PHP provides it in $_FILES, or null.
     *
     * @return array{name: string, type: string, tmp_name: string, error: int, size: int}|null
     */
    public function file(string $key): ?array
    {
        $file = $this->files[$key] ?? null;

        return is_array($file) && isset($file['tmp_name']) ? $file : null;
    }

    /**
     * Route parameter captured from the path, e.g. {id}.
     */
    public function param(string $key): string
    {
        if (!array_key_exists($key, $this->routeParams)) {
            throw new \LogicException("Route parameter {$key} is not defined.");
        }

        return $this->routeParams[$key];
    }

    /**
     * @param array<string, string> $params
     */
    public function setRouteParams(array $params): void
    {
        $this->routeParams = $params;
    }

    /**
     * Attach per-request data (e.g. the authenticated user) for later layers.
     */
    public function setAttribute(string $key, mixed $value): void
    {
        $this->attributes[$key] = $value;
    }

    public function attribute(string $key, mixed $default = null): mixed
    {
        return $this->attributes[$key] ?? $default;
    }

    /**
     * The authenticated user, set by AuthMiddleware. Throws if called on an unauthenticated route.
     */
    public function user(): AuthUser
    {
        $user = $this->attributes['user'] ?? null;
        if (!$user instanceof AuthUser) {
            throw new \LogicException('No authenticated user on this request; is the route missing auth middleware?');
        }

        return $user;
    }

    /**
     * The authenticated user, or null on public routes.
     */
    public function userOrNull(): ?AuthUser
    {
        $user = $this->attributes['user'] ?? null;

        return $user instanceof AuthUser ? $user : null;
    }

    public function header(string $name): ?string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));

        return $this->server[$key] ?? null;
    }

    public function cookie(string $name): ?string
    {
        return $this->cookies[$name] ?? null;
    }

    /**
     * Client IP address. REMOTE_ADDR only: X-Forwarded-For is spoofable unless a trusted proxy is configured.
     */
    public function ip(): string
    {
        return $this->server['REMOTE_ADDR'] ?? '0.0.0.0';
    }

    /**
     * The User-Agent header as at most 255 characters of valid UTF-8; bytes that are not UTF-8 become
     * "?". The header is attacker-controlled and goes into the append-only audit_logs, where MariaDB's
     * utf8mb4 would refuse some such bytes (the audit write fails, so the request goes unrecorded) and
     * store others, like CESU surrogates (ED A0 80), verbatim.
     */
    public function userAgent(): string
    {
        return mb_substr(mb_scrub($this->server['HTTP_USER_AGENT'] ?? '', 'UTF-8'), 0, 255, 'UTF-8');
    }

    public function isSecure(): bool
    {
        $https = strtolower($this->server['HTTPS'] ?? '');

        return $https !== '' && $https !== 'off';
    }
}
