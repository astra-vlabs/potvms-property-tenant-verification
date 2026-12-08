<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;

/**
 * role:<key>[,<key>...] — allow only users whose role key matches one of the arguments.
 *
 * Role keys: tenant, landlord, platform_admin, institution (any institution role), or
 * institution.<verifier|officer|supervisor|auditor|endorser>. A mismatch is a 403; the kernel audits it.
 */
final class RoleMiddleware implements Middleware
{
    public function handle(Request $request, callable $next, array $args = []): Response
    {
        if ($args === []) {
            throw new \LogicException('role middleware needs at least one role key.');
        }
        $user = $request->user();
        $key = $user->roleKey();
        foreach ($args as $allowed) {
            if ($allowed === $key || ($allowed === 'institution' && $user->isInstitution())) {
                return $next($request);
            }
        }

        throw HttpException::forbidden('Your role does not have access to this page.');
    }
}
