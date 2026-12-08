<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\HouseholdPorService;

/**
 * Public household proof of residence check — no login (plan §1 A8, TC43). Rate-limited by
 * route middleware; the answer carries no personal data.
 */
final class PublicHouseholdVerifyController
{
    public function __construct(private readonly HouseholdPorService $proofs, private readonly View $view)
    {
    }

    /**
     * GET /verify/household/{token} — the page a household proof's QR code opens.
     */
    public function show(Request $request): Response
    {
        return $this->view->render(
            'verify/household',
            ['result' => $this->proofs->lookup($request->param('token'))],
            'Household proof check',
            200,
            'layouts/public',
        );
    }
}
