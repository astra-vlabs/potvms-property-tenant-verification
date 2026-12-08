<?php

declare(strict_types=1);

namespace App\Controllers\Chain;

use App\Core\Request;
use App\Core\Response;
use App\Services\Chain\ProofService;

/**
 * GET /chain/proofs/audit/{id}: the Merkle proof of one audit entry as JSON (docs/CHAIN-ARCHITECTURE.md §8; TC33),
 * for the Merkle visualiser: leaf, path, each recomputation step, root, batch, anchoring transaction and block,
 * and AuditAnchor.verifyEntry's answer. The platform admin and oversight auditors (ProofService's guard).
 */
final class ProofController
{
    public function __construct(private readonly ProofService $proofs)
    {
    }

    public function audit(Request $request): Response
    {
        return Response::json($this->proofs->forAuditEntry($request->user(), $request->param('id')));
    }
}
