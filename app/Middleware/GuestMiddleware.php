<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;

/**
 * guest — pages for signed-out users only (login, registration, recovery). A signed-in
 * user is sent to their dashboard instead.
 */
final class GuestMiddleware implements Middleware
{
    public function __construct(private readonly Session $session)
    {
    }

    public function handle(Request $request, callable $next, array $args = []): Response
    {
        if ($this->session->userId() !== null) {
            return Response::redirect('/dashboard');
        }

        return $next($request);
    }
}
