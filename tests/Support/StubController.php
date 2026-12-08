<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Request;
use App\Core\Response;

/**
 * Trivial controller for tests that exercise middleware through test-only routes.
 */
final class StubController
{
    public function ok(Request $request): Response
    {
        $user = $request->userOrNull();

        return Response::html('stub-ok ' . ($user?->roleKey() ?? 'guest'));
    }
}
