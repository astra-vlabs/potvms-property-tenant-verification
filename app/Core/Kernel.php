<?php

declare(strict_types=1);

namespace App\Core;

use App\Middleware\ActiveAccountMiddleware;
use App\Middleware\AuthMiddleware;
use App\Middleware\CsrfMiddleware;
use App\Middleware\GuestMiddleware;
use App\Middleware\Middleware;
use App\Middleware\RoleMiddleware;
use App\Middleware\ThrottleMiddleware;
use App\Services\Audit;

/**
 * The request lifecycle (POTVMS.md §8.2):
 *
 *   session → route → Throttle → Csrf → Auth → ActiveAccount → Role → controller → response
 *
 * Middleware always runs in that canonical order regardless of how a route lists it, CSRF
 * is applied to every state-changing request, and security rejections (403, 419, 429) are
 * audited here, after any failed transaction has rolled back.
 */
final class Kernel
{
    /** Canonical middleware order. */
    private const ORDER = ['throttle' => 0, 'csrf' => 1, 'guest' => 2, 'auth' => 3, 'active' => 4, 'role' => 5];

    private const ALIASES = [
        'throttle' => ThrottleMiddleware::class,
        'csrf' => CsrfMiddleware::class,
        'guest' => GuestMiddleware::class,
        'auth' => AuthMiddleware::class,
        'active' => ActiveAccountMiddleware::class,
        'role' => RoleMiddleware::class,
    ];

    /**
     * Input names never flashed back as old input: credentials, identity numbers, consent
     * codes, ZRP purposes/subjects, free-text lookups of people and the free-text purpose of a
     * stakeholder lookup (lookup_reason, new-upgrade/LOOKUPS-PLAN.md).
     */
    private const NEVER_FLASH = '/password|national_id|passport|consent|token|_identifier$|^query$|^new_value$'
        . '|lawful_purpose|authorisation_basis|docket|^full_name$|^subject_|identity_number|date_of_birth|^lookup_reason$/i';

    public function __construct(private readonly Container $container)
    {
    }

    public function handle(Request $request): Response
    {
        $context = $this->container->get(RequestContext::class);
        $context->setRequest($request);
        $session = $this->container->get(Session::class);

        try {
            if (!$session->start()) {
                $session->flash('error', 'Your session expired. Please sign in again.');
            }
            $route = $this->container->get(Router::class)->match($request->method(), $request->path());
            $request->setRouteParams($route['params']);

            $response = $this->pipeline($this->middlewareFor($route['middleware']), function (Request $request) use ($route): Response {
                [$class, $method] = $route['handler'];
                $controller = $this->container->get($class);

                return $controller->{$method}($request);
            })($request);
        } catch (ValidationException $e) {
            $response = $this->validationFailed($request, $e);
        } catch (HttpException $e) {
            $response = $this->httpError($request, $e);
        } catch (\Throwable $e) {
            $response = $this->serverError($e);
        }

        return $this->finalise($request, $response);
    }

    /**
     * Expand route middleware declarations into ordered [instance, args] pairs.
     *
     * @param list<string> $declared
     * @return list<array{0: Middleware, 1: list<string>}>
     */
    private function middlewareFor(array $declared): array
    {
        $entries = [['csrf', []]];
        foreach ($declared as $declaration) {
            [$name, $argString] = array_pad(explode(':', $declaration, 2), 2, null);
            if (!isset(self::ALIASES[$name]) || $name === 'csrf' || $name === 'active') {
                throw new \LogicException("Unknown or implicit middleware in route table: {$declaration}");
            }
            $entries[] = [$name, $argString === null ? [] : explode(',', $argString)];
            if ($name === 'auth') {
                $entries[] = ['active', []];
            }
        }
        usort($entries, static fn (array $a, array $b): int => self::ORDER[$a[0]] <=> self::ORDER[$b[0]]);

        return array_map(fn (array $entry): array => [$this->container->get(self::ALIASES[$entry[0]]), $entry[1]], $entries);
    }

    /**
     * @param list<array{0: Middleware, 1: list<string>}> $middleware
     * @param callable(Request): Response $core
     * @return callable(Request): Response
     */
    private function pipeline(array $middleware, callable $core): callable
    {
        $next = $core;
        foreach (array_reverse($middleware) as [$instance, $args]) {
            $next = static fn (Request $request): Response => $instance->handle($request, $next, $args);
        }

        return $next;
    }

    private function validationFailed(Request $request, ValidationException $e): Response
    {
        $session = $this->container->get(Session::class);
        $session->flash('_errors', $e->errors);
        // Sessions are files on disk: never re-flash secrets or identity numbers as old input
        // (§9.3). Such fields must be re-entered after a validation error.
        $old = $request->all();
        foreach (array_keys($old) as $key) {
            $key = (string) $key;
            if (is_array($old[$key]) || str_starts_with($key, '_') || preg_match(self::NEVER_FLASH, $key) === 1) {
                unset($old[$key]);
            }
        }
        $session->flash('_old_input', $old);
        $errors = $e->errors;
        $first = reset($errors);
        $session->flash('error', is_array($first) && $first !== [] ? (string) $first[0] : 'Please correct the highlighted fields.');

        $target = $e->redirectTo ?? (string) $session->get('_previous_url', '/');

        return Response::redirect($target);
    }

    private function httpError(Request $request, HttpException $e): Response
    {
        $action = match ($e->status) {
            403 => 'security.access_denied',
            419 => 'security.csrf_rejected',
            429 => 'security.throttled',
            default => null,
        };
        if ($action !== null) {
            try {
                $this->container->get(Database::class)->transaction(fn () => $this->container->get(Audit::class)->record(
                    $action,
                    outcome: Audit::OUTCOME_DENIED,
                    context: array_filter([
                        'method' => $request->method(),
                        'path' => $request->path(),
                        'bucket' => $e->headers['X-Throttle-Bucket'] ?? null,
                    ]),
                ));
            } catch (\Throwable $auditFailure) {
                $this->container->get(Logger::class)->exception($auditFailure, 'Failed to audit HTTP rejection');
            }
        }

        $headers = $e->headers;
        unset($headers['X-Throttle-Bucket']);
        $response = $this->errorPage($e->status, $e->getMessage());
        foreach ($headers as $name => $value) {
            $response = $response->withHeader($name, $value);
        }

        return $response;
    }

    private function serverError(\Throwable $e): Response
    {
        $this->container->get(Logger::class)->exception($e);
        $debug = (bool) $this->container->get(Config::class)->get('app.debug', false);
        $message = $debug ? $e::class . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine() : '';

        return $this->errorPage(500, $message);
    }

    private function errorPage(int $status, string $message): Response
    {
        $titles = [
            403 => 'Access denied',
            404 => 'Page not found',
            405 => 'Method not allowed',
            419 => 'Page expired',
            429 => 'Too many attempts',
            500 => 'Something went wrong',
        ];
        try {
            return $this->container->get(View::class)->render(
                'errors/error',
                ['status' => $status, 'message' => $message, 'heading' => $titles[$status] ?? 'Error'],
                $titles[$status] ?? 'Error',
                $status,
            );
        } catch (\Throwable $e) {
            $this->container->get(Logger::class)->exception($e, 'Error page failed to render');

            return new Response(($titles[$status] ?? 'Error') . "\n", $status, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }
    }

    /**
     * Security headers on every response; remember the last page for "redirect back".
     */
    private function finalise(Request $request, Response $response): Response
    {
        $session = $this->container->get(Session::class);
        $contentType = $response->header('Content-Type') ?? '';
        if ($request->method() === 'GET' && $response->status() === 200 && str_starts_with($contentType, 'text/html')) {
            $session->put('_previous_url', $request->path() . ($request->query('page') !== null ? '?page=' . (int) $request->query('page') : ''));
        }

        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'same-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
            'Content-Security-Policy' => "default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; "
                . "frame-ancestors 'none'; form-action 'self'; base-uri 'none'; object-src 'none'",
            // Authenticated pages must not be served from cache after logout or session expiry.
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
            'Pragma' => 'no-cache',
        ];
        if ($request->isSecure()) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }
        foreach ($headers as $name => $value) {
            if ($response->header($name) === null) {
                $response = $response->withHeader($name, $value);
            }
        }

        return $response;
    }
}
