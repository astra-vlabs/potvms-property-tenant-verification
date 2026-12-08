<?php

declare(strict_types=1);

namespace App\Controllers\Chain;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\View;
use App\Services\Chain\ChainRequestException;
use App\Services\Chain\WalletBindingService;

/**
 * /account/wallet (docs/CHAIN-ARCHITECTURE.md §16): every signed-in user links the one wallet they sign
 * attestations with. wallet.js drives it with JSON (Accept: application/json); without JavaScript the same
 * endpoints work as forms: the challenge comes back on the page, to be signed in any wallet and pasted.
 */
final class WalletController
{
    public function __construct(
        private readonly WalletBindingService $wallets,
        private readonly View $view,
        private readonly Session $session,
    ) {
    }

    public function show(Request $request): Response
    {
        $challenge = $this->session->getFlash('_wallet_challenge');

        return $this->view->render('account/wallet', [
            'wallet' => $this->wallets->status($request->user()),
            'challenge' => is_array($challenge) ? $challenge : null,
        ], 'Wallet');
    }

    /**
     * POST address: a one-time challenge to sign (JSON), or, as a form, the same challenge shown on the page.
     */
    public function nonce(Request $request): Response
    {
        try {
            $challenge = $this->wallets->issueNonce($request->user(), (string) $request->string('address'));
        } catch (ChainRequestException $e) {
            return $this->failure($request, $e);
        }
        if (self::wantsJson($request)) {
            return Response::json($challenge);
        }
        $this->session->flash('_wallet_challenge', $challenge);

        return Response::redirect('/account/wallet');
    }

    /**
     * POST address, nonce, signature: the bridge recovers the signer; the wallet is linked only when it is
     * the address claimed.
     */
    public function bind(Request $request): Response
    {
        try {
            $result = $this->wallets->bind(
                $request->user(),
                (string) $request->string('address'),
                (string) $request->string('nonce'),
                (string) $request->string('signature'),
            );
        } catch (ChainRequestException $e) {
            return $this->failure($request, $e);
        }
        $message = match ($result['outcome']) {
            'rebound' => 'Your new wallet is linked. The old one no longer acts for you.',
            'reproved' => 'Your wallet is confirmed again with a fresh signature.',
            default => 'Your wallet is linked to your account.',
        };
        $this->session->flash('success', $message);
        if (self::wantsJson($request)) {
            return Response::json(['ok' => true, 'outcome' => $result['outcome'], 'message' => $message, 'redirect' => url('/account/wallet')]);
        }

        return Response::redirect('/account/wallet');
    }

    public function unbind(Request $request): Response
    {
        try {
            $this->wallets->unbind($request->user());
        } catch (ChainRequestException $e) {
            return $this->failure($request, $e);
        }
        $this->session->flash('success', 'Your wallet is unlinked. Any role it held on chain is being revoked.');
        if (self::wantsJson($request)) {
            return Response::json(['ok' => true, 'redirect' => url('/account/wallet')]);
        }

        return Response::redirect('/account/wallet');
    }

    private function failure(Request $request, ChainRequestException $e): Response
    {
        if (self::wantsJson($request)) {
            return Response::json(['error' => $e->reason, 'message' => $e->getMessage()], $e->status);
        }
        $this->session->flash('error', $e->getMessage());

        return Response::redirect('/account/wallet');
    }

    private static function wantsJson(Request $request): bool
    {
        return str_contains(strtolower((string) $request->header('Accept')), 'application/json');
    }
}
