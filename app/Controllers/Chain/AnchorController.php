<?php

declare(strict_types=1);

namespace App\Controllers\Chain;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Services\Chain\AnchorLifecycleService;
use App\Services\Chain\ChainRequestException;

/**
 * The Transaction Lifecycle Indicator's endpoints (docs/CHAIN-ARCHITECTURE.md §16):
 *
 *   GET  /chain/anchors/{id}      JSON status (the acting user or the platform admin)
 *   POST /chain/anchors/{id}/tx   tx_hash: the acting user's browser reports the transaction its wallet sent
 *                                 (JSON for wallet.js; as a form, back to the page with a message)
 */
final class AnchorController
{
    public function __construct(
        private readonly AnchorLifecycleService $lifecycle,
        private readonly Session $session,
    ) {
    }

    public function status(Request $request): Response
    {
        return Response::json($this->lifecycle->status($request->user(), $request->param('id')));
    }

    public function postTx(Request $request): Response
    {
        $json = str_contains(strtolower((string) $request->header('Accept')), 'application/json');
        try {
            $status = $this->lifecycle->recordTransaction($request->user(), $request->param('id'), (string) $request->string('tx_hash'));
        } catch (ChainRequestException $e) {
            if ($json) {
                return Response::json(['error' => $e->reason, 'message' => $e->getMessage()], $e->status);
            }
            $this->session->flash('error', $e->getMessage());

            return Response::redirect($this->back($request));
        }
        if ($json) {
            return Response::json($status);
        }
        $this->session->flash('success', 'Transaction recorded. It counts once the chain has confirmed it.');

        return Response::redirect($this->back($request));
    }

    /**
     * Where the no-JavaScript form returns to: its return field when it is an application path, otherwise the
     * last page shown.
     */
    private function back(Request $request): string
    {
        $return = (string) $request->string('return');
        if (str_starts_with($return, '/') && !str_starts_with($return, '//')) {
            return $return;
        }

        return (string) $this->session->get('_previous_url', '/dashboard');
    }
}
