<?php

declare(strict_types=1);

namespace App\Controllers\Council;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Core\View;
use App\Services\CouncilEndorsementService;

/**
 * The council endorser's workspace home (docs/CHAIN-ARCHITECTURE.md §2 C9): the queue of properties awaiting
 * endorsement with their chain readiness, and what this council endorsed lately.
 */
final class DashboardController
{
    public function __construct(
        private readonly CouncilEndorsementService $council,
        private readonly Validator $validator,
        private readonly View $view,
    ) {
    }

    /**
     * GET /council
     */
    public function index(Request $request): Response
    {
        $filters = $this->validator->validate($request->all(), ['page' => 'nullable|integer|min:1'], [], '/council');
        $data = $this->council->dashboard($request->user(), (int) ($filters['page'] ?? 1));

        return $this->view->render('council/dashboard', $data, 'Council endorsement');
    }
}
