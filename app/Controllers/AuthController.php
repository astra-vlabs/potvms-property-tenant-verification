<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;
use App\Services\AuthService;

/**
 * Sign in / sign out (FR1). A correct password for a role that requires MFA leads to the
 * second-factor pages (MfaController) instead of the workspace.
 */
final class AuthController
{
    private const ROLES = [
        'tenant' => 'Tenant',
        'landlord' => 'Landlord / managing agent',
        'institution' => 'Institution (bank, ZIMRA, council, ZRP, audit)',
        'platform_admin' => 'Platform administrator',
    ];

    public function __construct(
        private readonly AuthService $auth,
        private readonly Validator $validator,
        private readonly View $view,
        private readonly Session $session,
    ) {
    }

    public function showLogin(Request $request): Response
    {
        return $this->view->render('auth/login', ['roles' => self::ROLES], 'Sign in');
    }

    public function login(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'identifier' => 'required|string|max:190',
            'password' => 'required|string|raw|max:200',
            'role' => 'required|in:' . implode(',', array_keys(self::ROLES)),
        ], ['identifier' => 'email, phone, username or registry number'], '/login');

        // Read before the attempt: Session::login starts the signed-in session from clean data.
        // With a pending second factor the value stays in the session for MfaController.
        $intended = $this->session->get('_intended');
        $result = $this->auth->attempt((string) $data['identifier'], (string) $data['password'], (string) $data['role'], $request->ip());
        if ($result['mfa_path'] !== null) {
            return Response::redirect($result['mfa_path']);
        }

        return Response::redirect(AuthService::landingPath($result['user'], $intended));
    }

    public function logout(Request $request): Response
    {
        $this->auth->logout($request->user());
        $this->session->flash('success', 'You have been signed out.');

        return Response::redirect('/login');
    }

    /**
     * Signed-in users land on their workspace; guests on the login page.
     */
    public function dashboard(Request $request): Response
    {
        return Response::redirect($request->user()->homePath());
    }
}
