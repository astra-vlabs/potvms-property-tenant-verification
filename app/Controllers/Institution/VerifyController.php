<?php

declare(strict_types=1);

namespace App\Controllers\Institution;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Core\View;
use App\Services\InstitutionVerificationService;

/**
 * Institution verifier: verify a certificate by reference or QR link, within the
 * institution's access level (FR7, FR8, FR9, TC07, TC15).
 */
final class VerifyController
{
    public function __construct(
        private readonly InstitutionVerificationService $verification,
        private readonly Validator $validator,
        private readonly View $view,
    ) {
    }

    /**
     * GET /institution/verify — the verification form.
     */
    public function form(Request $request): Response
    {
        return $this->view->render('institution/verify/form', $this->verification->form($request->user()), 'Verify a certificate');
    }

    /**
     * POST /institution/verify — run the check and show the result (with its verification reference).
     */
    public function verify(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'certificate' => 'required|string|max:300',
            'purpose_code' => 'required|string|max:32',
            'purpose_text' => 'nullable|string|max:255',
            'national_id' => 'nullable|string|max:40',
            'consent_code' => 'nullable|string|max:20',
        ], [
            'certificate' => 'certificate reference or QR link',
            'purpose_code' => 'purpose',
            'purpose_text' => 'stated purpose',
            'national_id' => "customer's national ID",
            'consent_code' => 'consent code',
        ], '/institution/verify');

        $result = $this->verification->verify($request->user(), [
            'certificate' => (string) $data['certificate'],
            'purpose_code' => (string) $data['purpose_code'],
            'purpose_text' => $data['purpose_text'] === null ? null : (string) $data['purpose_text'],
            'national_id' => $data['national_id'] === null ? null : (string) $data['national_id'],
            'consent_code' => $data['consent_code'] === null ? null : (string) $data['consent_code'],
        ]);

        return $this->view->render('institution/verify/result', ['result' => $result], 'Verification ' . $result['reference']);
    }
}
