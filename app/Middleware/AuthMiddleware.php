<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\AuthUser;
use App\Core\Request;
use App\Core\RequestContext;
use App\Core\Response;
use App\Core\Session;
use App\Repositories\UserRepository;

/**
 * Require a logged-in session. Loads the user fresh from the database on every request so
 * role, institution and status changes take effect immediately.
 *
 * Guests are redirected to the login page. ActiveAccountMiddleware (which always runs
 * next) decides whether the loaded account may continue.
 */
final class AuthMiddleware implements Middleware
{
    public function __construct(
        private readonly Session $session,
        private readonly UserRepository $users,
        private readonly RequestContext $context,
    ) {
    }

    public function handle(Request $request, callable $next, array $args = []): Response
    {
        $userId = $this->session->userId();
        $row = $userId !== null ? $this->users->findAuthRow($userId) : null;
        if ($row === null) {
            if ($userId !== null) {
                $this->session->invalidate();
            }
            if (!$request->isStateChanging()) {
                $this->session->put('_intended', $request->path());
            }
            $this->session->flash('error', 'Please sign in to continue.');

            return Response::redirect('/login');
        }

        $request->setAttribute('user_row', $row);
        $user = AuthUser::fromRow($row);
        $request->setAttribute('user', $user);
        $this->context->setUser($user);

        return $next($request);
    }
}
