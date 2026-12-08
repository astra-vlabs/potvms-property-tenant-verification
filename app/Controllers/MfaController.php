<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;
use App\Services\AuthService;
use App\Services\MfaService;

/**
 * Two-step sign-in (§5.1 MFA, phase 2): the second-factor pages after a correct password for
 * a required role (guest routes: the session is not signed in yet), and the signed-in user's
 * own status and recovery codes under /account/mfa.
 */
final class MfaController
{
    public function __construct(
        private readonly MfaService $mfa,
        private readonly Validator $validator,
        private readonly View $view,
        private readonly Session $session,
        private readonly Config $config,
    ) {
    }

    /**
     * GET /login/mfa — ask for the authenticator (or recovery) code.
     */
    public function showVerify(Request $request): Response
    {
        return match ($this->mfa->pendingStep()) {
            null => $this->expired(),
            'setup' => Response::redirect(AuthService::MFA_SETUP_PATH),
            default => $this->view->render('auth/mfa', [], 'Two-step sign-in'),
        };
    }

    /**
     * POST /login/mfa — complete the sign-in.
     */
    public function verify(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'one_time_password' => 'required|string|max:20',
        ], ['one_time_password' => 'code'], AuthService::MFA_VERIFY_PATH);

        // Read before the sign-in: Session::login starts the signed-in session from clean data.
        $intended = $this->session->get('_intended');
        $result = $this->mfa->completeLogin((string) $data['one_time_password'], $request->ip());
        if ($result['method'] === MfaService::METHOD_RECOVERY_CODE) {
            $left = (int) $result['remaining'];
            $this->session->flash(
                $left > 0 ? 'success' : 'error',
                'You signed in with a recovery code, which cannot be used again. '
                . ($left > 0 ? 'Recovery codes left: ' . $left . '.' : 'You have no recovery codes left.')
                . ' You can generate new ones under Two-step sign-in (/account/mfa).',
            );
        }

        return Response::redirect(AuthService::landingPath($result['user'], $intended));
    }

    /**
     * GET /login/mfa/setup — first sign-in of a required role: add the key to an authenticator app.
     */
    public function showSetup(Request $request): Response
    {
        return match ($this->mfa->pendingStep()) {
            null => $this->expired(),
            'verify' => Response::redirect(AuthService::MFA_VERIFY_PATH),
            default => $this->view->render('auth/mfa_setup', $this->mfa->setupDetails(), 'Set up two-step sign-in'),
        };
    }

    /**
     * POST /login/mfa/setup — confirm with the first code; recovery codes are shown once on this response.
     */
    public function confirmSetup(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'one_time_password' => 'required|string|max:20',
        ], ['one_time_password' => 'code'], AuthService::MFA_SETUP_PATH);

        $intended = $this->session->get('_intended');
        $result = $this->mfa->enrolPending((string) $data['one_time_password'], $request->ip());

        return $this->view->render('auth/mfa_recovery_codes', [
            'codes' => $result['codes'],
            'heading' => 'Two-step sign-in is on',
            'intro' => 'Your authenticator app is now linked to your account and you are signed in.',
            'continuePath' => AuthService::landingPath($result['user'], $intended),
            'continueLabel' => 'Continue to your workspace',
        ], 'Recovery codes');
    }

    /**
     * GET /account/mfa — own second-factor status.
     */
    public function showAccount(Request $request): Response
    {
        return $this->view->render('account/mfa', [
            'status' => $this->mfa->accountStatus($request->user()),
            'codeSetSize' => max(1, (int) $this->config->get('mfa.recovery_codes', 10)),
        ], 'Two-step sign-in');
    }

    /**
     * POST /account/mfa/recovery-codes — replace the recovery codes; shown once on this response.
     */
    public function regenerateCodes(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'one_time_password' => 'required|string|max:20',
        ], ['one_time_password' => 'code'], '/account/mfa');

        $codes = $this->mfa->regenerateRecoveryCodes($request->user(), (string) $data['one_time_password'], $request->ip());

        return $this->view->render('auth/mfa_recovery_codes', [
            'codes' => $codes,
            'heading' => 'New recovery codes',
            'intro' => 'Your previous recovery codes no longer work.',
            'continuePath' => '/account/mfa',
            'continueLabel' => 'Back to two-step sign-in',
        ], 'New recovery codes');
    }

    private function expired(): Response
    {
        $this->session->flash('error', MfaService::EXPIRED);

        return Response::redirect('/login');
    }
}
