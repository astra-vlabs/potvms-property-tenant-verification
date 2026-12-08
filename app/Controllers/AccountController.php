<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;
use App\Services\AccountService;

/**
 * Signed-in user's own account: change password (any role).
 */
final class AccountController
{
    public function __construct(
        private readonly AccountService $accounts,
        private readonly Validator $validator,
        private readonly View $view,
        private readonly Session $session,
    ) {
    }

    public function showPassword(Request $request): Response
    {
        /** @var array<string, mixed> $row */
        $row = $request->attribute('user_row', []);

        return $this->view->render('account/password', [
            'mustChange' => (int) ($row['must_change_password'] ?? 0) === 1,
        ], 'Change password');
    }

    public function updatePassword(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'current_password' => 'required|string|raw|max:200',
            'password' => 'required|string|raw|max:200|confirmed',
        ], ['current_password' => 'current password', 'password' => 'new password'], '/account/password');

        $user = $request->user();
        $this->accounts->changePassword($user, (string) $data['current_password'], (string) $data['password'], $request->ip());
        $this->session->flash('success', 'Your password has been changed. Any other signed-in sessions have been ended.');

        return Response::redirect($user->homePath());
    }
}
