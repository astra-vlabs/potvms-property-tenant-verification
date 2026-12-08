<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;
use App\Services\RecoveryService;

/**
 * Account recovery: request a password reset link, then set a new password (FR1, §5.1).
 */
final class RecoveryController
{
    public const SAME_ANSWER = 'If an account matches those details, we have emailed a reset link to its address. '
        . 'Check your email (and your spam folder). The link works once and expires in '
        . RecoveryService::SELF_SERVICE_MINUTES . ' minutes.';

    public function __construct(
        private readonly RecoveryService $recovery,
        private readonly Validator $validator,
        private readonly View $view,
        private readonly Session $session,
    ) {
    }

    /**
     * GET /recover — ask for the account identifier.
     */
    public function showRequest(Request $request): Response
    {
        return $this->view->render('recover/request', ['minutes' => RecoveryService::SELF_SERVICE_MINUTES], 'Reset your password');
    }

    /**
     * POST /recover — always the same answer, whether or not the identifier exists.
     */
    public function sendLink(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'identifier' => 'required|string|max:190',
        ], ['identifier' => 'email, phone, username or registry number'], '/recover');

        $this->recovery->requestReset((string) $data['identifier'], $request->ip());
        $this->session->flash('success', self::SAME_ANSWER);

        return Response::redirect('/recover');
    }

    /**
     * GET /recover/{token} — the new-password form, or an "invalid link" page.
     */
    public function showReset(Request $request): Response
    {
        $token = $request->param('token');
        if (!$this->recovery->linkIsUsable($token)) {
            return $this->view->render('recover/invalid', ['message' => RecoveryService::INVALID_LINK], 'Reset link not valid');
        }

        return $this->view->render('recover/reset', ['token' => $token], 'Choose a new password');
    }

    /**
     * POST /recover/{token} — set the new password; every existing session of the account ends.
     */
    public function reset(Request $request): Response
    {
        $token = $request->param('token');
        $data = $this->validator->validate($request->all(), [
            'password' => 'required|string|raw|max:200|confirmed',
        ], ['password' => 'new password'], '/recover/' . rawurlencode($token));

        $this->recovery->resetPassword($token, (string) $data['password'], $request->ip());
        $this->session->flash(
            'success',
            'Your password has been changed and every other session has been signed out. Sign in with your new password.',
        );

        return Response::redirect('/login');
    }
}
