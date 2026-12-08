<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Database;
use App\Core\Request;
use App\Core\RequestContext;
use App\Core\Response;
use App\Core\Session;
use App\Services\Audit;

/**
 * End the session of a suspended/deactivated account, or of an account whose institution
 * is suspended, or whose session_version was bumped (forced logout after deactivation or
 * password change). Audited as auth.session_terminated.
 *
 * An account still on an admin-issued initial password (must_change_password) can reach
 * only /account/password and /logout until it chooses its own password.
 */
final class ActiveAccountMiddleware implements Middleware
{
    private const INITIAL_PASSWORD_PATHS = ['/account/password', '/logout'];

    public function __construct(
        private readonly Session $session,
        private readonly Audit $audit,
        private readonly Database $db,
        private readonly RequestContext $context,
    ) {
    }

    public function handle(Request $request, callable $next, array $args = []): Response
    {
        /** @var array<string, mixed> $row */
        $row = $request->attribute('user_row', []);

        $reason = null;
        if (($row['status'] ?? null) !== 'active') {
            $reason = 'account_' . (string) ($row['status'] ?? 'unknown');
        } elseif (isset($row['institution_id']) && ($row['institution_status'] ?? null) !== 'active') {
            $reason = 'institution_' . (string) ($row['institution_status'] ?? 'unknown');
        } elseif ((int) ($row['session_version'] ?? 0) !== $this->session->sessionVersion()) {
            $reason = 'session_revoked';
        }

        if ($reason !== null) {
            $this->db->transaction(fn () => $this->audit->record(
                'auth.session_terminated',
                'user',
                (string) ($row['id'] ?? ''),
                Audit::OUTCOME_DENIED,
                context: ['reason' => $reason, 'path' => $request->path()],
            ));
            $this->context->setUser(null);
            $this->session->invalidate();
            $this->session->flash('error', 'Your session has ended. Please contact your administrator if you believe this is a mistake.');

            return Response::redirect('/login');
        }

        if ((int) ($row['must_change_password'] ?? 0) === 1 && !in_array($request->path(), self::INITIAL_PASSWORD_PATHS, true)) {
            $this->session->flash('error', 'Choose your own password before continuing.');

            return Response::redirect('/account/password');
        }

        return $next($request);
    }
}
