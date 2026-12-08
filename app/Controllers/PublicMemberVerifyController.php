<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\HouseholdMemberPorService;

/**
 * Public individual (member) proof of residence check — no login (TC85). Rate-limited by route
 * middleware; the answer carries no personal data.
 */
final class PublicMemberVerifyController
{
    public function __construct(private readonly HouseholdMemberPorService $proofs, private readonly View $view)
    {
    }

    /**
     * GET /verify/member/{token} — the page an individual proof's QR code opens.
     */
    public function show(Request $request): Response
    {
        return $this->view->render(
            'verify/member',
            ['result' => $this->proofs->lookup($request->param('token'))],
            'Individual proof check',
            200,
            'layouts/public',
        );
    }
}
