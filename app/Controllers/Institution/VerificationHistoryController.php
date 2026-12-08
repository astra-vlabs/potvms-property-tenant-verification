<?php

declare(strict_types=1);

namespace App\Controllers\Institution;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Core\View;
use App\Repositories\VerificationRecordRepository;
use App\Services\InstitutionVerificationService;

/**
 * Institution verifier: this institution's own verification history (FR9).
 */
final class VerificationHistoryController
{
    public function __construct(
        private readonly InstitutionVerificationService $verification,
        private readonly Validator $validator,
        private readonly View $view,
    ) {
    }

    /**
     * GET /institution/verifications
     */
    public function index(Request $request): Response
    {
        $data = $this->validator->validate($request->all(), [
            'outcome' => 'nullable|in:' . implode(',', VerificationRecordRepository::OUTCOMES),
            'page' => 'nullable|integer|min:1',
        ], [], '/institution/verifications');

        $history = $this->verification->history(
            $request->user(),
            $data['outcome'] === null ? null : (string) $data['outcome'],
            (int) ($data['page'] ?? 1),
        );

        return $this->view->render(
            'institution/verifications/index',
            $history + ['outcomes' => VerificationRecordRepository::OUTCOMES],
            'Verification history',
        );
    }
}
