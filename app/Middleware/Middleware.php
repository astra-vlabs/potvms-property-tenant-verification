<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Request;
use App\Core\Response;

/**
 * A layer in the request pipeline. Either returns a response itself (stop) or calls $next.
 */
interface Middleware
{
    /**
     * @param callable(Request): Response $next
     * @param list<string> $args arguments from the route declaration, e.g. role:tenant → ['tenant']
     */
    public function handle(Request $request, callable $next, array $args = []): Response;
}
