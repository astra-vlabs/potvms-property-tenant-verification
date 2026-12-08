<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;
use App\Services\Dashboards\AdminAccountSummary;
use App\Services\RecoveryService;
use App\Services\UserAdminService;

/**
 * Account management and the periodic access review (FR2, §5.2).
 */
final class UserController
{
    public function __construct(
        private readonly UserAdminService $accounts,
        private readonly RecoveryService $recovery,
        private readonly Validator $validator,
        private readonly View $view,
        private readonly Session $session,
        private readonly AdminAccountSummary $summary,
    ) {
    }

    /**
     * GET /admin/users — filter by role, status and search term.
     */
    public function index(Request $request): Response
    {
        $filters = $this->validator->validate($request->all(), [
            'role' => 'nullable|in:tenant,landlord,institution,platform_admin',
            'status' => 'nullable|in:pending,active,suspended,deactivated',
            'q' => 'nullable|string|max:100',
            'page' => 'nullable|integer|min:1',
        ], [], '/admin/users');

        $result = $this->accounts->list($request->user(), $filters['role'], $filters['status'], $filters['q'], (int) ($filters['page'] ?? 1));

        return $this->view->render('admin/users/index', $result + [
            'filters' => $filters,
            // Status counts (and access-review flags) for the role in view, for the stat tiles.
            'summary' => $this->summary->forRole($request->user(), $filters['role']),
        ], 'Accounts');
    }

    /**
     * GET /admin/users/new
     */
    public function create(Request $request): Response
    {
        return $this->view->render('admin/users/create', [
            'institutions' => $this->accounts->institutionOptions($request->user()),
            'roles' => UserAdminService::CREATABLE_ROLES,
        ], 'New account');
    }

    /**
     * POST /admin/users — create the account; the first credential is shown once on this response.
     */
    public function store(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'display_name' => 'required|string|min:2|max:150',
            'identifier' => 'required|string|max:190',
            'role_key' => 'required|in:' . implode(',', array_keys(UserAdminService::CREATABLE_ROLES)),
            'institution_code' => 'nullable|string|max:20',
            'registry_number' => 'nullable|string|regex:/^[A-Za-z0-9][A-Za-z0-9\-]{1,39}$/',
            'delivery' => 'required|in:password,reset_link',
        ], [
            'display_name' => 'name',
            'identifier' => 'email or phone number',
            'role_key' => 'role',
            'institution_code' => 'institution',
            'delivery' => 'first sign-in method',
        ], '/admin/users/new');

        $created = $this->accounts->create($request->user(), [
            'display_name' => (string) $data['display_name'],
            'identifier' => (string) $data['identifier'],
            'role_key' => (string) $data['role_key'],
            'institution_code' => $data['institution_code'],
            'registry_number' => $data['registry_number'],
            'delivery' => (string) $data['delivery'],
        ]);

        return $this->view->render('admin/users/credentials', [
            'account' => $created,
            'roles' => UserAdminService::CREATABLE_ROLES,
            'heading' => 'Account created',
        ], 'Account created');
    }

    /**
     * GET /admin/users/review — accounts flagged by the inactive-account job.
     */
    public function review(Request $request): Response
    {
        $page = $this->validator->validate($request->all(), ['page' => 'nullable|integer|min:1'], [], '/admin/users/review');
        $result = $this->accounts->reviewQueue($request->user(), (int) ($page['page'] ?? 1));

        return $this->view->render('admin/users/review', $result, 'Access review');
    }

    /**
     * GET /admin/users/{id}
     */
    public function show(Request $request): Response
    {
        $account = $this->accounts->show($request->user(), $request->param('id'));

        return $this->view->render('admin/users/show', [
            'account' => $account,
            'institutionRoles' => UserAdminService::INSTITUTION_ROLES,
        ], (string) $account['display_name']);
    }

    /**
     * POST /admin/users/{id}/institution-role
     */
    public function changeRole(Request $request): Response
    {
        $id = $request->param('id');
        $data = $this->validator->validate($request->all(), [
            'institution_role' => 'required|in:' . implode(',', UserAdminService::INSTITUTION_ROLES),
            'reason' => 'required|string|min:5|max:255',
        ], ['institution_role' => 'institution role'], '/admin/users/' . $id);

        $this->accounts->changeInstitutionRole($request->user(), $id, (string) $data['institution_role'], (string) $data['reason']);
        $this->session->flash('success', 'Institution role changed to ' . $data['institution_role'] . '. The account\'s sessions have been ended.');

        return Response::redirect('/admin/users/' . $id);
    }

    /**
     * POST /admin/users/{id}/suspend
     */
    public function suspend(Request $request): Response
    {
        return $this->status($request, 'suspend', 'Account suspended. Its sessions ended immediately.');
    }

    /**
     * POST /admin/users/{id}/deactivate
     */
    public function deactivate(Request $request): Response
    {
        return $this->status($request, 'deactivate', 'Account deactivated. Its sessions ended immediately.');
    }

    /**
     * POST /admin/users/{id}/reactivate
     */
    public function reactivate(Request $request): Response
    {
        return $this->status($request, 'reactivate', 'Account reactivated.');
    }

    /**
     * POST /admin/users/{id}/reset-link — issue a reset link, shown once on this response.
     */
    public function issueResetLink(Request $request): Response
    {
        $id = $request->param('id');
        $data = $this->validator->validate($request->all(), [
            'reason' => 'required|string|min:5|max:255',
        ], [], '/admin/users/' . $id);

        $link = $this->recovery->issueByAdmin($request->user(), $id, (string) $data['reason']);

        return $this->view->render('admin/users/credentials', [
            'account' => [
                'id' => $id,
                'display_name' => $link['display_name'],
                'identifier' => $link['identifier'],
                'role_key' => null,
                'institution' => null,
                'password' => null,
                'link' => ['url' => $link['url'], 'expires_at' => $link['expires_at']],
                'created_at' => $link['issued_at'],
            ],
            'roles' => UserAdminService::CREATABLE_ROLES,
            'heading' => 'Reset link issued',
        ], 'Reset link issued');
    }

    /**
     * POST /admin/users/{id}/reset-mfa — remove another account's second factor (lost phone
     * and recovery codes); it sets up a new authenticator at its next sign-in.
     */
    public function resetMfa(Request $request): Response
    {
        $id = $request->param('id');
        $data = $this->validator->validate($request->all(), [
            'reason' => 'required|string|min:5|max:255',
        ], [], '/admin/users/' . $id);

        $this->accounts->resetMfa($request->user(), $id, (string) $data['reason']);
        $this->session->flash(
            'success',
            'Two-step sign-in reset. The account\'s sessions have ended; it will link a new authenticator app at its next sign-in.',
        );

        return Response::redirect('/admin/users/' . $id);
    }

    /**
     * POST /admin/users/{id}/confirm-access — the flagged account is still needed.
     */
    public function confirmAccess(Request $request): Response
    {
        $id = $request->param('id');
        $data = $this->validator->validate($request->all(), [
            'reason' => 'required|string|min:5|max:255',
        ], [], '/admin/users/review');

        $this->accounts->confirmAccess($request->user(), $id, (string) $data['reason']);
        $this->session->flash('success', 'Access confirmed; the account was removed from the review list.');

        return Response::redirect('/admin/users/review');
    }

    private function status(Request $request, string $action, string $message): Response
    {
        $id = $request->param('id');
        $data = $this->validator->validate($request->all(), [
            'reason' => 'required|string|min:5|max:255',
        ], [], '/admin/users/' . $id);

        $this->accounts->changeStatus($request->user(), $id, $action, (string) $data['reason']);
        $this->session->flash('success', $message);

        return Response::redirect('/admin/users/' . $id);
    }
}
