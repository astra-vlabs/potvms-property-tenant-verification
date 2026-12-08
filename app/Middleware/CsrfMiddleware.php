<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Csrf;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;

/**
 * Reject every state-changing request (POST/PUT/PATCH/DELETE) whose `_token` field or
 * X-CSRF-Token header does not match the session token. Applied globally by the kernel,
 * not per route, so no route can forget it (TC23). The kernel audits every 419.
 */
final class CsrfMiddleware implements Middleware
{
    public function __construct(private readonly Csrf $csrf)
    {
    }

    public function handle(Request $request, callable $next, array $args = []): Response
    {
        if ($request->isStateChanging()) {
            $submitted = $request->input('_token');
            $token = is_string($submitted) ? $submitted : $request->header('X-CSRF-Token');
            if (!$this->csrf->isValid($token)) {
                throw new HttpException(419, 'Your session has expired or the form is invalid. Please reload the page and try again.');
            }
        }

        return $next($request);
    }
}
