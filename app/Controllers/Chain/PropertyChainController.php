<?php

declare(strict_types=1);

namespace App\Controllers\Chain;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Services\Chain\ChainActions;
use App\Services\Chain\ChainAutostart;
use App\Services\PropertyChainService;

/**
 * The landlord anchors a property on chain, or re-commits it after an edit (chain-tenancy; docs/CHAIN-ARCHITECTURE.md
 * §5.2, §12). The step is prepared here and signed on the property page with the landlord's own wallet.
 */
final class PropertyChainController
{
    public function __construct(
        private readonly PropertyChainService $properties,
        private readonly Session $session,
        private readonly ChainAutostart $autostart,
    ) {
    }

    /**
     * POST /landlord/properties/{id}/chain/anchor
     */
    public function anchor(Request $request): Response
    {
        $id = $request->param('id');
        $step = $this->properties->commit($request->user(), $id);
        $this->session->flash('success', $step->action === ChainActions::RECOMMIT_PROPERTY
            ? 'The re-commit is ready. Sign it with your wallet below.'
            : 'The anchor is ready. Sign it with your wallet below; the property counts as anchored once the chain confirms it.');
        // The property page opens MetaMask with it at once (ChainAutostart, §20).
        $this->autostart->mark($step->id);

        return Response::redirect('/landlord/properties/' . $id);
    }
}
