<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;
use App\Services\RegistrationService;

/**
 * Tenant self-registration with email verification (FR2, FR5, §5.2).
 *
 * Every valid registration or "send a new link" request gets the same neutral answer, so
 * the form never reveals whether an email address or identity number is already registered;
 * a registration refused by a rate limit gets the same 429 whichever bucket was used up. Both
 * requests only queue a deferred action: the account, the link and the email are created
 * off-request (RegistrationService::completeRegistration / completeResend).
 */
final class RegistrationController
{
    /** Session flash key carrying the address typed to the "check your email" page. */
    private const EMAIL_FLASH = 'registration_email';

    public function __construct(
        private readonly RegistrationService $registration,
        private readonly Validator $validator,
        private readonly View $view,
        private readonly Session $session,
    ) {
    }

    /**
     * GET /register — the registration form.
     */
    public function show(Request $request): Response
    {
        return $this->view->render('register/form', [], 'Register as a tenant');
    }

    /**
     * POST /register — always the same redirect to the neutral "check your email" page.
     */
    public function register(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'display_name' => 'required|string|min:2|max:150',
            'identifier' => 'required|string|max:190',
            'password' => 'required|string|raw|max:200|confirmed',
            'full_name' => 'required|string|min:3|max:150',
            'id_type' => 'required|in:national_id,passport',
            'national_id' => 'nullable|string|max:30',
            'passport' => 'nullable|string|max:30',
            'consent' => 'accepted',
        ], [
            'display_name' => 'display name',
            'identifier' => 'email address',
            'full_name' => 'full name',
            'id_type' => 'identity document type',
            'national_id' => 'national ID',
            'consent' => 'consent to identity processing',
        ], '/register');

        $result = $this->registration->register([
            'display_name' => (string) $data['display_name'],
            'email' => (string) $data['identifier'],
            'password' => (string) $data['password'],
            'full_name' => (string) $data['full_name'],
            'id_type' => (string) $data['id_type'],
            'national_id' => $data['national_id'],
            'passport' => $data['passport'],
        ], $request->ip());
        $this->session->flash(self::EMAIL_FLASH, $result['email']);

        return Response::redirect('/register/check-email');
    }

    /**
     * GET /register/check-email — the neutral answer to a registration.
     */
    public function checkEmail(Request $request): Response
    {
        $email = $this->session->getFlash(self::EMAIL_FLASH);

        return $this->view->render('register/check_email', [
            'email' => is_string($email) ? $email : null,
            'hours' => $this->registration->verificationHours(),
        ], 'Check your email');
    }

    /**
     * GET /register/verify/{token} — follow the emailed link: activate the account, then sign in.
     */
    public function verify(Request $request): Response
    {
        $result = $this->registration->verify($request->param('token'));
        if ($result === null) {
            return $this->view->render('register/invalid', [], 'Link not valid');
        }

        // The same message for every registration: an identity conflict is revealed only by the
        // administrator's identity-document review (RegistrationService).
        $this->session->flash('success', sprintf(
            'Email address confirmed (%s). Your POTVMS reference is %s. Sign in as a tenant, then upload your identity '
            . 'document: an administrator will check it.',
            format_date($result['verified_at'], true),
            $result['tvms_reference'],
        ));

        return Response::redirect('/login');
    }

    /**
     * GET /register/resend — ask for a new verification link.
     */
    public function showResend(Request $request): Response
    {
        return $this->view->render('register/resend', ['hours' => $this->registration->verificationHours()], 'Send a new link');
    }

    /**
     * POST /register/resend — always the same answer, whether or not a registration is waiting.
     */
    public function resend(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'identifier' => 'required|string|email|max:190',
        ], ['identifier' => 'email address'], '/register/resend');

        $result = $this->registration->resend((string) $data['identifier'], $request->ip());
        $this->session->flash('success', sprintf(
            'If a registration for %s is waiting for its email confirmation, we have emailed a new link to that address. '
            . 'Check your inbox and spam folder. The link expires in %d hours; older links no longer work.',
            $result['email'],
            $result['hours'],
        ));

        return Response::redirect('/register/resend');
    }
}
