<?php

declare(strict_types=1);

namespace App\Controllers\Council;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\View;
use App\Services\Chain\ChainAutostart;
use App\Services\Chain\ProvenanceService;
use App\Services\CouncilEndorsementService;
use App\Services\Dashboards\LandlordPropertyName;

/**
 * One property as the council attests it, and the endorsement the endorser signs on chain with its own wallet
 * (docs/CHAIN-ARCHITECTURE.md §2 C9, §12 F1). Record-level checks live in CouncilEndorsementService.
 */
final class PropertyController
{
    public function __construct(
        private readonly CouncilEndorsementService $council,
        private readonly ProvenanceService $provenance,
        private readonly View $view,
        private readonly Session $session,
        private readonly ChainAutostart $autostart,
    ) {
    }

    /**
     * GET /council/properties/{id}
     */
    public function show(Request $request): Response
    {
        $data = $this->council->property($request->user(), $request->param('id'));
        // The property's chain of custody (this page answers 404 anyway while the chain layer is off).
        $data['provenance'] = $this->provenance->property($request->user(), (string) $data['property']['id']);

        return $this->view->render('council/property', $data, 'Endorse ' . LandlordPropertyName::display($data['property']['stand_number']));
    }

    /**
     * POST /council/properties/{id}/endorse: prepare the on-chain endorsement for the endorser's wallet to sign.
     */
    public function endorse(Request $request): Response
    {
        $id = $request->param('id');
        $step = $this->council->endorse($request->user(), $id);
        // The property page opens MetaMask with the endorsement at once (ChainAutostart, §20).
        $this->autostart->mark($step->id);
        $this->session->flash(
            'success',
            'The endorsement is ready. Sign it with your council wallet below; it is recorded once the chain confirms it.',
        );

        return Response::redirect('/council/properties/' . $id);
    }
}
