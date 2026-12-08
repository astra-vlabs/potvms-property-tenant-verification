<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Core\View;
use App\Services\PublicVerificationService;

/**
 * Public certificate verification — no login (§5.8; O3, O4, TC22). Rate-limited by route middleware.
 */
final class PublicVerifyController
{
    public function __construct(
        private readonly PublicVerificationService $verification,
        private readonly Validator $validator,
        private readonly View $view,
    ) {
    }

    /**
     * GET /verify — form to paste a verify code or link; GET /verify?code=... checks it.
     */
    public function form(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'code' => 'nullable|string|max:300',
        ], ['code' => 'verification code or link'], '/verify');
        if ($data['code'] === null) {
            return $this->view->render('verify/form', [], 'Verify a certificate');
        }

        return $this->result($this->verification->lookup((string) $data['code']));
    }

    /**
     * GET /verify/{token} — the page a certificate's QR code opens.
     */
    public function show(Request $request): Response
    {
        return $this->result($this->verification->lookup($request->param('token')));
    }

    /**
     * The answer page, in the full-width public layout: the result is a full-bleed stage.
     *
     * @param array{status: string, reference: string|null, issued_at: string|null, expires_at: string|null, checked_at: string,
     *     chain?: array<string, mixed>|null} $result the register's answer, and the on-chain proof while the chain layer is on
     */
    private function result(array $result): Response
    {
        return $this->view->render('verify/result', ['result' => $result], 'Certificate check', 200, 'layouts/public');
    }
}
