<?php

declare(strict_types=1);

namespace App\Controllers\Chain;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\Chain\ProvenanceService;

/**
 * The provenance timeline's live status (chain.css §5a; public/assets/js/chain/provenance.js):
 *
 *   GET /chain/provenance/{type}/{id}   JSON {signature, pending, html}: the timeline's live part rendered again, so a
 *                                       step that settles on chain settles on the page without a reload
 *
 * Who may ask is who may see the record (ProvenanceService → ProvenanceGuard). 404 while the chain layer is off.
 */
final class ProvenanceController
{
    public function __construct(
        private readonly ProvenanceService $provenance,
        private readonly View $view,
    ) {
    }

    public function status(Request $request): Response
    {
        $data = $this->provenance->forRecord($request->user(), $request->param('type'), $request->param('id'))
            ?? throw HttpException::notFound('The blockchain layer is switched off.');

        return Response::json([
            'signature' => $data['signature'],
            'pending' => $data['pending'],
            'html' => $this->view->partial('chain/provenance/_timeline-live', ['provenance' => $data]),
        ]);
    }
}
