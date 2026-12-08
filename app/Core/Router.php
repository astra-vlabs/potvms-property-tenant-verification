<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Explicit route table: method + path pattern → controller action + middleware list.
 *
 *   $router->group(['prefix' => '/tenant', 'middleware' => ['auth', 'role:tenant']], function (Router $r) {
 *       $r->get('/tenancies', [TenancyController::class, 'index']);
 *       $r->post('/tenancies/{id}/confirm', [TenancyController::class, 'confirm']);
 *   });
 *
 * Middleware aliases: throttle:<bucket>, auth, role:<roleKey>[,<roleKey>...], guest.
 * CSRF is not declared per route: the kernel enforces it on every state-changing request.
 */
final class Router
{
    /** @var list<array{method: string, pattern: string, regex: string, handler: array{0: class-string, 1: string}, middleware: list<string>}> */
    private array $routes = [];

    /** @var list<array{prefix: string, middleware: list<string>}> */
    private array $groupStack = [];

    /**
     * @param array{0: class-string, 1: string} $handler
     * @param list<string> $middleware
     */
    public function get(string $path, array $handler, array $middleware = []): void
    {
        $this->add('GET', $path, $handler, $middleware);
    }

    /**
     * @param array{0: class-string, 1: string} $handler
     * @param list<string> $middleware
     */
    public function post(string $path, array $handler, array $middleware = []): void
    {
        $this->add('POST', $path, $handler, $middleware);
    }

    /**
     * @param array{0: class-string, 1: string} $handler
     * @param list<string> $middleware
     */
    public function put(string $path, array $handler, array $middleware = []): void
    {
        $this->add('PUT', $path, $handler, $middleware);
    }

    /**
     * @param array{0: class-string, 1: string} $handler
     * @param list<string> $middleware
     */
    public function delete(string $path, array $handler, array $middleware = []): void
    {
        $this->add('DELETE', $path, $handler, $middleware);
    }

    /**
     * Apply a shared prefix and middleware to the routes registered inside the callback.
     *
     * @param array{prefix?: string, middleware?: list<string>} $attributes
     * @param callable(Router): void $routes
     */
    public function group(array $attributes, callable $routes): void
    {
        $this->groupStack[] = [
            'prefix' => rtrim($attributes['prefix'] ?? '', '/'),
            'middleware' => $attributes['middleware'] ?? [],
        ];
        try {
            $routes($this);
        } finally {
            array_pop($this->groupStack);
        }
    }

    /**
     * @param array{0: class-string, 1: string} $handler
     * @param list<string> $middleware
     */
    public function add(string $method, string $path, array $handler, array $middleware = []): void
    {
        $prefix = '';
        $groupMiddleware = [];
        foreach ($this->groupStack as $group) {
            $prefix .= $group['prefix'];
            $groupMiddleware = array_merge($groupMiddleware, $group['middleware']);
        }
        $full = '/' . trim($prefix . '/' . trim($path, '/'), '/');

        foreach ($this->routes as $existing) {
            if ($existing['method'] === $method && $existing['pattern'] === $full) {
                throw new \LogicException("Duplicate route: {$method} {$full}");
            }
        }

        $regex = '#^' . preg_replace('#\{([a-z_][a-z0-9_]*)\}#i', '(?P<$1>[^/]+)', $full) . '$#';
        $this->routes[] = [
            'method' => $method,
            'pattern' => $full,
            'regex' => $regex,
            'handler' => $handler,
            'middleware' => array_values(array_unique(array_merge($groupMiddleware, $middleware))),
        ];
    }

    /**
     * Find the route for a method + path.
     *
     * @return array{handler: array{0: class-string, 1: string}, params: array<string, string>, middleware: list<string>}
     * @throws HttpException 404 when no route matches, 405 when only the method is wrong
     */
    public function match(string $method, string $path): array
    {
        $method = $method === 'HEAD' ? 'GET' : $method;
        $pathMatched = false;
        foreach ($this->routes as $route) {
            if (!preg_match($route['regex'], $path, $matches)) {
                continue;
            }
            $pathMatched = true;
            if ($route['method'] !== $method) {
                continue;
            }
            $params = array_map(
                'rawurldecode',
                array_filter($matches, static fn ($key): bool => is_string($key), ARRAY_FILTER_USE_KEY),
            );

            return ['handler' => $route['handler'], 'params' => $params, 'middleware' => $route['middleware']];
        }

        throw $pathMatched ? new HttpException(405, 'Method not allowed.') : HttpException::notFound();
    }

    /**
     * All registered routes (for tests that sweep every route, e.g. the CSRF test TC23).
     *
     * @return list<array{method: string, pattern: string, handler: array{0: class-string, 1: string}, middleware: list<string>}>
     */
    public function routes(): array
    {
        return array_map(static function (array $r): array {
            unset($r['regex']);

            return $r;
        }, $this->routes);
    }
}
