<?php

declare(strict_types=1);

namespace App\Services\Chain;

use App\Core\AuthUser;
use App\Core\HttpException;
use App\Core\Session;
use App\Core\ValidationException;
use App\Repositories\ChainAccountRepository;
use App\Services\Chain\Zrp\ZrpChainRefusedException;

/**
 * Saving a record leads straight into its on-chain step (docs/CHAIN-ARCHITECTURE.md §20). With the chain layer on,
 * a save that has a Path A counterpart saves in MySQL first (unchanged, TC35), then prepares the step in the same
 * request, and the redirect to the record's page carries the prepared step marked for auto-start: wallet.js opens
 * MetaMask with the transaction as the page loads (partials/chain-action.php, data-chain-autostart).
 *
 * The mark is a flash value naming ONE anchor id. It is honoured once, on the next page, only for that anchor, only
 * for its acting user (the signed-in user must be the anchor's actor), only for a Path A step and only while it
 * still awaits a signature (claim()). A reload finds no mark; wallet.js also keeps a per-anchor sessionStorage guard.
 *
 * When the step cannot be prepared the record stays saved and the page says why (flash 'chain_notice', rendered by
 * partials/flash.php): with no linked wallet it is a call to action linking /account/wallet, never an error.
 * With the layer off nothing here does anything.
 */
final class ChainAutostart
{
    public const FLASH_KEY = 'chain_autostart';
    public const NOTICE_KEY = 'chain_notice';

    public const WALLET_MESSAGE = 'Saved. To record it on chain too, link your wallet: this step is signed with your own wallet, in MetaMask.';

    /** @var array<string, true> anchor ids claimed during this request (a page may render the same step twice) */
    private array $claimed = [];

    public function __construct(
        private readonly ChainMode $mode,
        private readonly Session $session,
        private readonly ChainAccountRepository $accounts,
    ) {
    }

    public function enabled(): bool
    {
        return $this->mode->enabled();
    }

    /**
     * Marks a prepared Path A step to start by itself on the next page. A null id (nothing prepared) is ignored.
     */
    public function mark(?string $anchorId): void
    {
        if ($anchorId !== null && $anchorId !== '' && $this->enabled()) {
            $this->session->flash(self::FLASH_KEY, $anchorId);
        }
    }

    /**
     * Runs one chain step after a save: $prepare returns the prepared step (an AnchorRequest, an anchor id, or null
     * when the step does not apply to this record now). The step is marked for auto-start; a refusal becomes the
     * page's honest notice and never undoes the save.
     *
     * @param callable(): (AnchorRequest|string|null) $prepare
     * @return bool whether a step was prepared and marked
     */
    public function follow(AuthUser $user, callable $prepare): bool
    {
        if (!$this->enabled()) {
            return false;
        }
        try {
            $step = $prepare();
        } catch (ValidationException $e) {
            $this->refused($user, self::firstMessage($e));

            return false;
        } catch (ZrpChainRefusedException | AnchorRefusedException $e) {
            $this->refused($user, $e instanceof AnchorRefusedException ? $e->userMessage() : $e->getMessage());

            return false;
        } catch (HttpException $e) {
            if ($e->status >= 500) {
                throw $e;
            }
            $this->refused($user, 'The record is saved, but its chain step is not available to you here.');

            return false;
        } catch (ChainUnavailableException | ChainRpcException | ChainBridgeException | ChainDeploymentException) {
            $this->refused($user, 'The blockchain is not answering right now, so the chain step could not be prepared. '
                . 'Open the record again in a moment.');

            return false;
        }
        $id = $step instanceof AnchorRequest ? $step->id : $step;
        $this->mark($id);

        return $id !== null;
    }

    /**
     * The page's notice after a save whose chain step was not prepared: $message says why. When the user has no
     * linked wallet, the notice is the call to action to link one instead.
     */
    public function refused(AuthUser $user, ?string $message): void
    {
        if (!$this->enabled()) {
            return;
        }
        if ($this->accounts->findByUser($user->id) === null) {
            $this->session->flash(self::NOTICE_KEY, ['text' => self::WALLET_MESSAGE, 'wallet' => true]);

            return;
        }
        if ($message !== null && $message !== '') {
            $this->session->flash(self::NOTICE_KEY, ['text' => 'Saved, but not on chain yet: ' . $message, 'wallet' => false]);
        }
    }

    /**
     * A step that exists only on chain (e.g. a ZRP decision) was refused, so nothing was saved: when the user has no
     * linked wallet, the page adds the call to action to link one next to the refusal.
     */
    public function walletHint(AuthUser $user): void
    {
        if ($this->enabled() && $this->accounts->findByUser($user->id) === null) {
            $this->session->flash(self::NOTICE_KEY, [
                'text' => 'This step is signed with your own wallet, in MetaMask. Link a wallet to your account, then try again.',
                'wallet' => true,
            ]);
        }
    }

    /**
     * Whether this rendering of $request should start by itself (AnchorService::viewData): the flash names it, it is
     * a Path A step the signed-in user is the actor of, and it still awaits a signature. Claiming consumes the mark.
     */
    public function claim(AnchorRequest $request, string $stage): bool
    {
        if (isset($this->claimed[$request->id])) {
            return true;
        }
        if (!$this->enabled() || !$request->isUserSigned() || $stage !== 'signing' || $request->actorUserId === null) {
            return false;
        }
        if ($this->session->getFlash(self::FLASH_KEY) !== $request->id || $this->session->userId() !== $request->actorUserId) {
            return false;
        }
        $this->session->pullFlash(self::FLASH_KEY);
        $this->claimed[$request->id] = true;

        return true;
    }

    private static function firstMessage(ValidationException $e): ?string
    {
        foreach ($e->errors as $messages) {
            foreach ((array) $messages as $message) {
                return (string) $message;
            }
        }

        return null;
    }
}
