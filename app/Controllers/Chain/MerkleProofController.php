<?php

declare(strict_types=1);

namespace App\Controllers\Chain;

use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\Chain\MerkleVisualiserService;

/**
 * GET /audit/proofs/{id}: the Merkle visualiser (docs/CHAIN-INTEGRITY.md §7; TC33). One audit entry's proof as an
 * SVG tree that the page's script recomputes step by step from the entry, for whoever may read the audit log (the
 * platform admin and oversight auditors; MerkleVisualiserService's guard). Read-only.
 */
final class MerkleProofController
{
    public function __construct(private readonly MerkleVisualiserService $visualiser, private readonly View $view)
    {
    }

    public function show(Request $request): Response
    {
        return $this->view->render('chain/proofs/audit', $this->visualiser->page($request->user(), $request->param('id')), 'Audit entry proof');
    }
}
