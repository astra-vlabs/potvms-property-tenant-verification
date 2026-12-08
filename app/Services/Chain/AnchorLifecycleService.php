<?php

declare(strict_types=1);

namespace App\Services\Chain;

use App\Core\AuthUser;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\RequestContext;
use App\Repositories\ChainAccountRepository;
use App\Repositories\ChainAnchorRepository;
use App\Repositories\ChainStateRepository;
use App\Services\Audit;
use App\Services\Guards\ChainAnchorGuard;
use App\Services\RateLimiter;

/**
 * The Transaction Lifecycle Indicator's server side (docs/CHAIN-ARCHITECTURE.md §16, prompt feature 5):
 *
 *   status($user, $id)            GET /chain/anchors/{id}: the anchor as the indicator shows it (the acting
 *                                 user or the platform admin only)
 *   recordTransaction($user, …)   POST /chain/anchors/{id}/tx: the acting user's browser reports the hash of
 *                                 the transaction their wallet sent (Path A only, rate-limited per user)
 *
 * A posted hash proves nothing (TC29): the anchor becomes 'submitted', and only the indexer, from the mined
 * receipt and event, moves it on (sender = the linked wallet, exact calldata, content, digest, event). The
 * expected sender stays the wallet the user linked (signer_address); whatever the browser claims is never
 * stored (review F6). A hash posted twice for the same anchor is answered as it stands; a failed or reverted
 * attempt may be retried with a new transaction unless it can never succeed (superseded, a reset chain).
 *
 * Before a hash is recorded (or another chain instance's row gives it up), the node must know it as this step's
 * own transaction: from the user's linked wallet, to the anchor's contract, with exactly its calldata
 * (CHAIN-ARCHITECTURE.md §18, the review's transaction-hash squatting). A hash of anyone else's transaction is
 * refused (422 tx_mismatch), one the node does not know yet is 409 tx_unknown (the page tries again), and a node
 * that does not answer is 503.
 *
 * Stages (what the indicator draws): signing (Path A pending: waiting for the wallet), queued (Path B pending),
 * pending (submitted: mining, n confirmations), confirmed (the chain has it; POTVMS is applying it), applied
 * (done), failed (failed, reverted or orphaned, with the decoded reason).
 *
 * The acting user's status also carries the `offer` while a transaction may be sent: the {to, data, from,
 * chain_id} their wallet is asked to sign, the same values the page renders for wallet.js (data-chain-to, -data,
 * -from). A wallet without the page (the wallet simulator, contracts/scripts/wallet-sim.js) reads it here.
 */
final class AnchorLifecycleService
{
    /** last_error codes after which a Path A anchor cannot be sent again: prepare a new one instead. */
    public const NOT_RETRYABLE = ['superseded', 'already_done_untraced', 'already_anchored', 'chain_reset', 'chain_redeployed', 'chain_reorg'];

    public function __construct(
        private readonly Database $db,
        private readonly ChainMode $mode,
        private readonly ChainClients $clients,
        private readonly ChainAnchorRepository $anchors,
        private readonly ChainAccountRepository $accounts,
        private readonly ChainStateRepository $state,
        private readonly ChainAnchorGuard $guard,
        private readonly RateLimiter $limiter,
        private readonly RequestContext $context,
        private readonly Audit $audit,
    ) {
    }

    /**
     * @return array<string, mixed> the indicator's JSON
     * @throws HttpException 404 unknown anchor, 403 someone else's
     */
    public function status(AuthUser $user, string $anchorId): array
    {
        $anchor = $this->anchors->find($anchorId) ?? throw HttpException::notFound();
        $this->guard->authorize($user, 'view', $anchor);

        return $this->present($anchor, $user);
    }

    /**
     * @return array<string, mixed> the indicator's JSON after recording the hash
     * @throws HttpException 404, 403 (not the acting user, or not Path A), 429 (the chain_tx bucket)
     * @throws ChainRequestException 422 malformed hash; 409 not in a state that takes one, stale chain, wallet
     *                               changed, hash already held by another anchor, layer off
     */
    public function recordTransaction(AuthUser $user, string $anchorId, string $txHash): array
    {
        $this->throttle($user);
        $anchor = $this->anchors->find($anchorId) ?? throw HttpException::notFound();
        $this->guard->authorize($user, 'post_tx', $anchor);
        if (preg_match('/^0x[0-9a-fA-F]{64}$/D', $txHash) !== 1) {
            throw new ChainRequestException(422, 'invalid_tx_hash', 'A transaction hash is 0x followed by 64 hexadecimal digits.');
        }
        $txHash = strtolower($txHash);
        if (!$this->mode->enabled()) {
            throw new ChainRequestException(409, 'chain_disabled', AnchorRefusedException::MESSAGES['chain_disabled']);
        }
        try {
            $deployment = $this->clients->deployment();
        } catch (ChainDeploymentException) {
            throw new ChainRequestException(409, 'deployment_missing', AnchorRefusedException::MESSAGES['deployment_missing']);
        }

        // Cheap state checks first (they are repeated under the lock below), then the node is asked whether the
        // hash really is this step's transaction, before anything is recorded or released.
        if ($anchor['status'] === 'submitted' && $anchor['tx_hash'] === $txHash) {
            return $this->present($anchor);
        }
        $wallet = $this->assertPostable($anchor, $user, $deployment);
        $this->assertSentByTheWallet($anchor, $wallet, $txHash, $deployment);

        return $this->db->transaction(function () use ($user, $anchorId, $txHash, $deployment, $wallet): array {
            $anchor = $this->anchors->lock($anchorId) ?? throw HttpException::notFound();
            if ($anchor['status'] === 'submitted' && $anchor['tx_hash'] === $txHash) {
                return $this->present($anchor);
            }
            if ($this->assertPostable($anchor, $user, $deployment) !== $wallet) {
                throw new ChainRequestException(409, 'wallet_changed', 'Your linked wallet changed since this step was prepared. Prepare it again.');
            }
            // Verified above as this user's own transaction of this step on the running chain: a hash an anchor of an
            // earlier chain instance still holds can be released (Ganache -d replays identical transactions).
            $this->anchors->releaseTxHashFromOtherChains($txHash, $deployment->genesisHash());
            $holder = $this->anchors->findByTxHash($txHash);
            if ($holder !== null && $holder['id'] !== $anchorId) {
                throw new ChainRequestException(409, 'tx_in_use', 'That transaction is already recorded for another step.');
            }
            $previous = (string) $anchor['status'];
            $changed = $previous === 'pending'
                ? $this->anchors->markSubmitted($anchorId, $txHash, null, $deployment->chainId(), $deployment->genesisHash())
                : $this->anchors->markResubmitted($anchorId, $txHash, null, $deployment->chainId(), $deployment->genesisHash());
            if ($changed !== 1) {
                throw new ChainRequestException(409, 'not_retryable', 'This step already has a transaction, or can no longer take one.');
            }
            $this->audit->record('chain.anchor.submit', 'chain_anchor', $anchorId, context: [
                'action' => (string) $anchor['action'],
                'path' => 'A',
                'tx_hash' => $txHash,
                'chain_id' => $deployment->chainId(),
                'previous_status' => $previous,
                'previous_error' => $previous === 'pending' ? null : self::code($anchor['last_error']),
            ]);

            return $this->present($this->anchors->find($anchorId) ?? $anchor);
        });
    }

    /**
     * The anchor can take a hash from this user now: prepared for the running chain instance, the user's linked
     * wallet still the one it was prepared for, and pending or retryable. Returns that wallet (lowercase).
     *
     * @param array<string, mixed> $anchor
     * @throws ChainRequestException 409 stale_chain, wallet_changed, not_retryable
     */
    private function assertPostable(array $anchor, AuthUser $user, ChainDeployment $deployment): string
    {
        if (strtolower((string) $anchor['genesis_hash']) !== $deployment->genesisHash()) {
            throw new ChainRequestException(409, 'stale_chain', (string) ChainErrorText::for('stale_chain'));
        }
        $binding = $this->accounts->findByUser($user->id);
        $expected = $anchor['signer_address'] === null ? null : strtolower((string) $anchor['signer_address']);
        if ($binding === null || ($expected !== null && strtolower((string) $binding['address']) !== $expected)) {
            throw new ChainRequestException(409, 'wallet_changed', 'Your linked wallet changed since this step was prepared. Prepare it again.');
        }
        if (!self::isRetryable($anchor)) {
            throw new ChainRequestException(409, 'not_retryable', 'This step already has a transaction, or can no longer take one.');
        }

        return strtolower((string) $binding['address']);
    }

    /**
     * Review finding (tx-hash squatting): a posted hash is recorded only when the node knows it as THIS step's
     * transaction, sent by the user's linked wallet to the anchor's contract with exactly the anchor's calldata
     * (pending in the mempool or mined). Anyone else's transaction (another wallet's, or the user's own for
     * another call) is refused, so no user can claim, and block, a hash that belongs to another party's step or
     * to a system anchor. The indexer still decides from the mined receipt and event (TC29).
     *
     * @param array<string, mixed> $anchor
     * @throws ChainRequestException 503 chain_unreachable, 409 tx_unknown, 422 tx_mismatch
     */
    private function assertSentByTheWallet(array $anchor, string $wallet, string $txHash, ChainDeployment $deployment): void
    {
        try {
            $tx = $this->clients->reader()->transaction($txHash);
        } catch (ChainUnavailableException | ChainRpcException) {
            throw new ChainRequestException(
                503,
                'chain_unreachable',
                'POTVMS cannot reach the blockchain to check this transaction. Try again in a moment.',
            );
        }
        if ($tx === null) {
            throw new ChainRequestException(409, 'tx_unknown', (string) ChainErrorText::for('tx_unknown'));
        }
        try {
            $to = strtolower($deployment->address((string) $anchor['contract_name']));
        } catch (ChainDeploymentException) {
            throw new ChainRequestException(409, 'deployment_missing', AnchorRefusedException::MESSAGES['deployment_missing']);
        }
        $input = $tx['input'] ?? ($tx['data'] ?? null);
        $matches = strtolower((string) ($tx['from'] ?? '')) === $wallet
            && strtolower((string) ($tx['to'] ?? '')) === $to
            && is_string($input) && is_string($anchor['calldata'] ?? null)
            && strtolower($input) === strtolower((string) $anchor['calldata']);
        if (!$matches) {
            throw new ChainRequestException(422, 'tx_mismatch', (string) ChainErrorText::for('tx_mismatch'));
        }
    }

    /**
     * The indicator's stage of an anchor row (needs status, signing_path, applied_at).
     *
     * @param array<string, mixed> $anchor
     */
    public static function stageOf(array $anchor): string
    {
        return match ($anchor['status'] ?? null) {
            'pending' => ($anchor['signing_path'] ?? 'A') === 'A' ? 'signing' : 'queued',
            'submitted' => 'pending',
            'confirmed' => ($anchor['applied_at'] ?? null) !== null ? 'applied' : 'confirmed',
            default => 'failed',
        };
    }

    /**
     * Whether the acting user may send (again) a transaction for this Path A anchor.
     *
     * @param array<string, mixed> $anchor needs status, signing_path, last_error
     */
    public static function isRetryable(array $anchor): bool
    {
        if (($anchor['signing_path'] ?? 'A') !== 'A') {
            return false;
        }
        $status = $anchor['status'] ?? null;
        if ($status === 'pending') {
            return true;
        }

        return in_array($status, ['failed', 'reverted'], true)
            && !in_array((string) ($anchor['last_error'] ?? ''), self::NOT_RETRYABLE, true);
    }

    /**
     * @param array<string, mixed> $anchor
     * @param AuthUser|null $viewer the offer is shown to the acting user only
     * @return array<string, mixed>
     */
    public function present(array $anchor, ?AuthUser $viewer = null): array
    {
        $head = null;
        try {
            $state = $this->state->current();
            $head = $state['head_block'] ?? null;
        } catch (\Throwable) {
            $head = null;
        }
        $block = $anchor['block_number'] === null ? null : (int) $anchor['block_number'];
        $error = self::code($anchor['last_error']);

        return [
            'id' => (string) $anchor['id'],
            'action' => (string) $anchor['action'],
            'path' => (string) $anchor['signing_path'],
            'status' => (string) $anchor['status'],
            'stage' => self::stageOf($anchor),
            'tx_hash' => $anchor['tx_hash'] === null ? null : strtolower((string) $anchor['tx_hash']),
            'block_number' => $block,
            'head_block' => $head,
            'confirmations' => $block !== null && $head !== null ? max(0, $head - $block) : null,
            'error' => $error,
            'error_text' => ChainErrorText::for($error),
            'retryable' => self::isRetryable($anchor),
            'applied' => $anchor['applied_at'] !== null,
            'apply_error' => self::code($anchor['apply_error'] ?? null),
            'chain_id' => $anchor['chain_id'] === null ? null : (int) $anchor['chain_id'],
            'updated_at' => (string) $anchor['updated_at'],
            'offer' => $this->offer($anchor, $viewer),
        ];
    }

    /**
     * What the acting user's wallet is asked to send while it may send one (pending, or failed and retryable) on
     * the running chain instance: the contract, the exact calldata PHP encoded, the linked wallet the indexer
     * will accept as the sender, and the chain. Null for anyone else (the admin sees the status, never an offer)
     * and when nothing can be sent. Keys, commitments, codes and addresses only: the calldata is what the chain
     * will hold anyway, and the page already shows it to the same user.
     *
     * @param array<string, mixed> $anchor
     * @return array{contract: string, function: string, to: string, data: string, value: string, from: string|null,
     *     chain_id: int, chain_hex: string}|null
     */
    private function offer(array $anchor, ?AuthUser $viewer): ?array
    {
        if (
            $viewer === null || ($anchor['actor_user_id'] ?? null) !== $viewer->id || !self::isRetryable($anchor)
            || !is_string($anchor['calldata'] ?? null) || !$this->mode->enabled()
        ) {
            return null;
        }
        try {
            $deployment = $this->clients->deployment();
            $to = $deployment->address((string) $anchor['contract_name']);
        } catch (ChainDeploymentException) {
            return null;
        }
        if (strtolower((string) $anchor['genesis_hash']) !== $deployment->genesisHash()) {
            return null;
        }

        return [
            'contract' => (string) $anchor['contract_name'],
            'function' => (string) $anchor['function_name'],
            'to' => strtolower($to),
            'data' => strtolower((string) $anchor['calldata']),
            'value' => '0x0',
            'from' => $anchor['signer_address'] === null ? null : strtolower((string) $anchor['signer_address']),
            'chain_id' => $deployment->chainId(),
            'chain_hex' => '0x' . dechex($deployment->chainId()),
        ];
    }

    /**
     * Every post-back counts against the user's chain_tx bucket, from any IP (review F7).
     */
    private function throttle(AuthUser $user): void
    {
        $key = $this->limiter->keyGlobal('chain_tx:' . $user->id);
        if ($this->limiter->tooManyAttempts('chain_tx', $key)) {
            $retry = $this->limiter->retryAfter('chain_tx', $key);
            throw new HttpException(
                429,
                'Too many transactions reported. Please wait ' . (int) ceil($retry / 60) . ' minute(s) and try again.',
                ['Retry-After' => (string) $retry, 'X-Throttle-Bucket' => 'chain_tx'],
            );
        }
        $this->limiter->hit('chain_tx', $key, $this->context->ip());
    }

    /**
     * A stored code as shown: fixed codes and revert names only (anything else is not repeated).
     */
    private static function code(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/D', $value) === 1 ? $value : null;
    }
}
