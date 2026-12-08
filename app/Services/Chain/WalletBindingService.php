<?php

declare(strict_types=1);

namespace App\Services\Chain;

use App\Core\AuthUser;
use App\Core\Config;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\RequestContext;
use App\Core\Uuid;
use App\Repositories\ChainAccountRepository;
use App\Repositories\ChainAnchorRepository;
use App\Repositories\ChainBindingNonceRepository;
use App\Services\Audit;
use App\Services\Guards\WalletGuard;
use App\Services\RateLimiter;

/**
 * Wallet binding for every POTVMS account (docs/CHAIN-ARCHITECTURE.md §2 C8, §15 F1, §16): a user proves they
 * hold a wallet's key by personal_sign-ing a one-time challenge, and POTVMS maps that address to the account
 * in MySQL (chain_accounts). The chain only ever sees the address and a role, never who it is.
 *
 *   issueNonce($user, $address)   a challenge (chain_binding_nonces, ten minutes, one use, for that one address)
 *                                 and the exact message to sign, in the §15 format:
 *                                     POTVMS wallet binding
 *                                     Address: 0x<lowercase address>
 *                                     Chain ID: <chain id>
 *                                     Nonce: <64 lowercase hex digits>
 *                                     URI: <the site's address>          (§18: where the signature is used)
 *                                     Account: <AC-XXXX-XXXX>            (§18: which POTVMS account it links to)
 *                                     Issued: …  Expires: …  (and one plain sentence)
 *   bind($user, $address, $nonce, $signature)
 *                                 the BRIDGE recovers the signer (§2 C8: no secp256k1 in this PHP) and the
 *                                 binding is made only when it is the claimed address: the browser's claim
 *                                 is never trusted. The nonce is used up by any verified attempt, and a replay
 *                                 finds it gone. Then the role the account fits (ChainRoles) is queued as a
 *                                 Path B grant_role anchor carrying this binding (§15 F1: /grant-role checks the
 *                                 wallet's own signature).
 *   unbind($user)                 removes the binding; a wallet that holds (or is about to hold) a role gets a
 *                                 Path B revoke_role anchor
 *   status($user)                 what /account/wallet shows
 *   reconcileRoles()              (anchor-chain job) grants the role a linked wallet now fits (a tenant whose
 *                                 identity was checked since), and revokes a role its account no longer fits
 *                                 (suspended, deactivated, moved to another role)
 *
 * Rules: one wallet per user and one user per wallet (the unique keys of chain_accounts); linking another
 * wallet replaces the old one and revokes its role (rebinding); the platform admin's on-chain identity is the
 * deployer wallet, so the admin's binding never gets a grant and is never revoked. Every step is audited
 * (chain.wallet.challenge, chain.wallet.bind, chain.wallet.unbind; failures as denied with a reason code) with
 * the address, never the signature. Rate limits per user: wallet_nonce (every challenge) and wallet_bind (every
 * failed attempt).
 */
final class WalletBindingService
{
    public const NONCE_TTL_SECONDS = 600;
    public const MESSAGE_TITLE = 'POTVMS wallet binding';

    /** The site a binding without a configured APP_URL names (the message must be the same at issue and at bind). */
    public const DEFAULT_URI = 'POTVMS';

    private const BRIDGE_DOWN = 'The chain service cannot check the signature right now. Try again in a moment.';

    /** The role writes of one wallet (its grants and revocations, keyed by the address). */
    private const ROLE_ACTIONS = [ChainActions::GRANT_ROLE, ChainActions::REVOKE_ROLE];

    public function __construct(
        private readonly Database $db,
        private readonly ChainMode $mode,
        private readonly ChainClients $clients,
        private readonly ChainAccountRepository $accounts,
        private readonly ChainBindingNonceRepository $nonces,
        private readonly ChainAnchorRepository $anchors,
        private readonly AnchorService $anchorService,
        private readonly WalletGuard $guard,
        private readonly RateLimiter $limiter,
        private readonly RequestContext $context,
        private readonly Audit $audit,
        private readonly Config $config,
    ) {
    }

    /**
     * The exact text the wallet signs (the bridge checks the first four fields again before a grant).
     *
     * Second review (§18, a phishing page could have a victim sign a challenge its author requested for the victim's
     * wallet): the message also names the site (URI, the configured APP_URL) and the POTVMS account it links the
     * wallet to (Account: accountCode(), which the wallet page shows the user next to the challenge), and the
     * challenge is issued for, and only usable with, the one address it names.
     */
    public static function message(
        string $address,
        int $chainId,
        string $nonce,
        string $issuedAt,
        string $expiresAt,
        string $uri,
        string $accountCode,
    ): string {
        return implode("\n", [
            self::MESSAGE_TITLE,
            'Address: ' . strtolower($address),
            'Chain ID: ' . $chainId,
            'Nonce: ' . strtolower($nonce),
            'URI: ' . $uri,
            'Account: ' . $accountCode,
            'Issued: ' . $issuedAt . ' (Africa/Harare)',
            'Expires: ' . $expiresAt . ' (Africa/Harare)',
            'Signing links this wallet to the POTVMS account above, on the site above. Sign it only there, and only if the'
                . ' account code is the one your wallet page shows. It costs nothing and sends no transaction.',
        ]);
    }

    /**
     * The account reference a binding message names: "AC-" and 8 hex digits derived from the user's id. It
     * identifies nobody outside POTVMS (no name, no e-mail) and is shown on the user's own wallet page.
     */
    public static function accountCode(string $userId): string
    {
        $hash = strtoupper(hash('sha256', 'potvms:wallet-account:' . strtolower($userId)));

        return 'AC-' . substr($hash, 0, 4) . '-' . substr($hash, 4, 4);
    }

    /**
     * The site the binding message names: the configured APP_URL, or DEFAULT_URI.
     */
    private function uri(): string
    {
        $url = rtrim((string) $this->config->get('app.url', ''), '/');

        return $url !== '' ? $url : self::DEFAULT_URI;
    }

    /**
     * @return array<string, mixed> what the wallet page shows
     */
    public function status(AuthUser $user): array
    {
        $binding = $this->accounts->findByUser($user->id);
        $this->guard->authorize($user, 'view', $binding ?? ['user_id' => $user->id]);
        $derived = ChainRoles::derive($this->accounts->accountFacts($user->id) ?? []);
        $deployment = null;
        if ($this->mode->enabled()) {
            try {
                $deployment = $this->clients->deployment();
            } catch (ChainDeploymentException) {
                $deployment = null;
            }
        }
        $roleAnchor = $binding === null ? null
            : $this->latestRoleAnchor((string) $binding['address']);
        $isDeployer = $binding !== null && $deployment !== null && strtolower((string) $binding['address']) === $deployment->deployer();

        return [
            'enabled' => $this->mode->enabled(),
            'configured' => $this->mode->configured(),
            'guard_problem' => $user->isPlatformAdmin() ? $this->mode->guardProblem() : null,
            'dev_chain' => $this->mode->devChain(),
            'deployed' => $deployment !== null,
            'network' => $this->mode->walletNetwork(),
            'binding' => $binding === null ? null : [
                'address' => strtolower((string) $binding['address']),
                'source' => (string) $binding['source'],
                'verified_at' => (string) $binding['verified_at'],
                'chain_role' => $binding['chain_role'] === null ? null : (int) $binding['chain_role'],
                'role_name' => ChainRoles::name($binding['chain_role'] === null ? null : (int) $binding['chain_role']),
                'role_label' => ChainRoles::label($binding['chain_role'] === null ? null : (int) $binding['chain_role']),
            ],
            'derived' => $derived + ['name' => ChainRoles::name($derived['role']), 'label' => ChainRoles::label($derived['role'])],
            'is_admin' => $user->isPlatformAdmin(),
            'account_code' => self::accountCode($user->id),
            'is_deployer' => $isDeployer,
            'role_state' => $this->roleState($user, $binding, $derived, $roleAnchor, $isDeployer),
            'role_anchor' => $roleAnchor === null ? null : $this->presentAnchor($roleAnchor),
            'demo_wallet' => $this->mode->enabled() && $this->mode->devChain() ? $this->demoWalletFor($user) : null,
        ];
    }

    /**
     * On the development chain, which of the published Ganache accounts (§10) the demo seed gave this demo
     * account, so the page can say which one to select in MetaMask. Null for any other account.
     *
     * @return array{account_index: int, address: string, label: string}|null
     */
    private function demoWalletFor(AuthUser $user): ?array
    {
        try {
            foreach ($this->accounts->demoWalletMapping() as $wallet) {
                if (strcasecmp($wallet['identifier'], $user->identifier) === 0) {
                    return ['account_index' => $wallet['account_index'], 'address' => $wallet['address'], 'label' => $wallet['label']];
                }
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    /**
     * @return array{nonce: string, message: string, expires_at: string, address: string, chain_id: int}
     * @throws ChainRequestException 409 layer off, 422 malformed address
     * @throws HttpException 429 (wallet_nonce)
     */
    public function issueNonce(AuthUser $user, string $address): array
    {
        $this->guard->authorize($user, 'bind', ['user_id' => $user->id]);
        $this->requireEnabled();
        $address = $this->validAddress($address);
        $key = $this->limitKey($user);
        $this->assertNotThrottled('wallet_nonce', $key);
        $this->limiter->hit('wallet_nonce', $key, $this->context->ip());

        return $this->db->transaction(function () use ($user, $address): array {
            $this->nonces->pruneForUser($user->id);
            $now = $this->db->now();
            $expires = date('Y-m-d H:i:s', (int) strtotime($now) + self::NONCE_TTL_SECONDS);
            $nonce = bin2hex(random_bytes(32));
            $id = Uuid::v4();
            $this->nonces->insert([
                'id' => $id, 'user_id' => $user->id, 'nonce' => $nonce, 'address' => $address, 'expires_at' => $expires, 'created_at' => $now,
            ]);
            $this->audit->record('chain.wallet.challenge', 'user', $user->id, context: ['address' => $address, 'challenge_id' => $id]);

            return [
                'nonce' => $nonce,
                'message' => self::message($address, $this->mode->chainId(), $nonce, $now, $expires, $this->uri(), self::accountCode($user->id)),
                'expires_at' => $expires,
                'address' => $address,
                'chain_id' => $this->mode->chainId(),
            ];
        });
    }

    /**
     * @return array<string, mixed> status() after binding, plus 'outcome' (bound, rebound, reproved)
     * @throws ChainRequestException 409/422 (layer off, bad input, nonce used or expired, signature not the
     *                               address's, address linked to someone else), 503 (the bridge cannot verify now)
     * @throws HttpException 429 (wallet_bind)
     */
    public function bind(AuthUser $user, string $address, string $nonce, string $signature): array
    {
        $this->guard->authorize($user, 'bind', ['user_id' => $user->id]);
        $this->requireEnabled();
        $address = $this->validAddress($address);
        $nonce = strtolower(trim($nonce));
        if (preg_match('/^[0-9a-f]{64}$/D', $nonce) !== 1) {
            throw new ChainRequestException(422, 'invalid_nonce', 'The challenge is missing or malformed. Start again.');
        }
        if (preg_match('/^0x[0-9a-fA-F]{130}$/D', $signature) !== 1) {
            throw new ChainRequestException(422, 'invalid_signature', 'The signature is missing or malformed.');
        }
        $key = $this->limitKey($user);
        $this->assertNotThrottled('wallet_bind', $key);

        // The challenge must be this user's, unused and fresh (read without using it up: nothing is held
        // locked while the bridge is asked).
        $challenge = $this->db->transaction(fn (): ?array => $this->nonces->lockUnused($user->id, $nonce));
        if ($challenge === null || (int) $challenge['expired'] === 1) {
            $this->refuse($user, $key, $challenge === null ? 'nonce_invalid' : 'nonce_expired', $address, $challenge);
        }
        // A challenge links only the wallet it was issued for (§18): another address cannot use it.
        if (strtolower((string) ($challenge['address'] ?? '')) !== $address) {
            $this->refuse($user, $key, 'nonce_address_mismatch', $address, $challenge);
        }
        $message = self::message(
            $address,
            $this->mode->chainId(),
            $nonce,
            (string) $challenge['created_at'],
            (string) $challenge['expires_at'],
            $this->uri(),
            self::accountCode($user->id),
        );
        try {
            $signer = $this->clients->bridge()->recover($message, $signature);
        } catch (ChainBridgeException $e) {
            if ($e->httpStatus >= 500) {
                throw new ChainRequestException(503, 'bridge_unavailable', self::BRIDGE_DOWN);
            }
            $this->refuse($user, $key, 'signature_invalid', $address, $challenge);
        } catch (ChainUnavailableException) {
            throw new ChainRequestException(503, 'bridge_unavailable', self::BRIDGE_DOWN);
        }
        if ($signer !== $address) {
            $this->refuse($user, $key, 'signer_mismatch', $address, $challenge);
        }

        $result = $this->db->transaction(function () use ($user, $address, $nonce, $message, $signature): array {
            $challenge = $this->nonces->lockUnused($user->id, $nonce);
            if ($challenge === null || (int) $challenge['expired'] === 1) {
                return ['refused' => $challenge === null ? 'nonce_invalid' : 'nonce_expired'];
            }
            $this->nonces->markUsed((string) $challenge['id']);
            $holder = $this->accounts->findByAddress($address);
            if ($holder !== null && $holder['user_id'] !== $user->id) {
                $this->audit->record('chain.wallet.bind', 'user', $user->id, Audit::OUTCOME_DENIED, context: [
                    'reason' => 'address_taken', 'address' => $address,
                ]);

                return ['refused' => 'address_taken', 'counted' => true];
            }

            return $this->link($user, $address, $message, strtolower($signature));
        });
        if (isset($result['refused'])) {
            if (empty($result['counted'])) {
                $this->refuse($user, $key, (string) $result['refused'], $address, null);
            }
            $this->limiter->hit('wallet_bind', $key, $this->context->ip());
            throw self::refusal((string) $result['refused']);
        }

        return ['outcome' => $result['outcome']] + $this->status($user);
    }

    /**
     * @throws ChainRequestException 409 when there is no wallet to unlink or the layer is off
     */
    public function unbind(AuthUser $user): void
    {
        $this->requireEnabled();
        $this->db->transaction(function () use ($user): void {
            $binding = $this->accounts->lockByUser($user->id);
            if ($binding === null) {
                throw new ChainRequestException(409, 'not_bound', 'No wallet is linked to your account.');
            }
            $this->guard->authorize($user, 'unbind', $binding);
            $address = strtolower((string) $binding['address']);
            $superseded = $this->anchors->supersedeUnsentByKey(ChainActions::addressKey($address), [ChainActions::GRANT_ROLE]);
            $revoke = $this->needsRevoke($binding) ? $this->queue(ChainActions::REVOKE_ROLE, $binding, $user) : 'not_needed';
            $this->accounts->delete((string) $binding['id']);
            $this->audit->record('chain.wallet.unbind', 'user', $user->id, context: [
                'address' => $address,
                'source' => (string) $binding['source'],
                'revoke' => $revoke,
                'grants_superseded' => count($superseded),
            ]);
        });
    }

    /**
     * Grants and revocations the linked wallets need now (the anchor-chain job, every run). Skips a wallet
     * whose role write is still in flight, the admin's, and a grant that failed for good (a person must look).
     *
     * @return array{granted: int, revoked: int}
     */
    public function reconcileRoles(int $limit = 200): array
    {
        $counts = ['granted' => 0, 'revoked' => 0];
        if (!$this->mode->enabled()) {
            return $counts;
        }
        foreach (array_slice($this->accounts->bindings(), 0, $limit) as $binding) {
            $address = strtolower((string) $binding['address']);
            $chainRole = $binding['chain_role'] === null ? null : (int) $binding['chain_role'];
            if ($chainRole === ReasonCodes::ROLE_PLATFORM_ADMIN) {
                continue;
            }
            $latest = $this->latestRoleAnchor($address);
            if ($latest !== null && self::inFlight($latest)) {
                continue;
            }
            // A write that failed for good is not queued again every run: a person must look at it.
            $failedFor = $latest !== null && in_array($latest['status'], ['failed', 'reverted'], true) && $latest['last_error'] !== 'superseded'
                ? (string) $latest['action'] : null;
            $derived = ChainRoles::derive($binding);
            if ($chainRole !== null && $derived['role'] !== $chainRole) {
                if ($failedFor !== ChainActions::REVOKE_ROLE) {
                    $counts['revoked'] += $this->queue(ChainActions::REVOKE_ROLE, $binding, null) === 'queued' ? 1 : 0;
                }
                continue;
            }
            $signed = $binding['source'] === ChainAccountRepository::SOURCE_SIGNATURE;
            if ($chainRole === null && $derived['role'] !== 0 && $signed && $failedFor !== ChainActions::GRANT_ROLE) {
                $counts['granted'] += $this->queue(ChainActions::GRANT_ROLE, $binding, null, $derived) === 'queued' ? 1 : 0;
            }
        }

        return $counts;
    }

    // ------------------------------------------------------------------ internals

    /**
     * Makes or replaces the user's binding (inside bind()'s transaction) and queues the role writes.
     *
     * @return array{outcome: string}
     */
    private function link(AuthUser $user, string $address, string $message, string $signature): array
    {
        $current = $this->accounts->lockByUser($user->id);
        $now = $this->db->now();
        $proof = [
            'binding_message' => $message,
            'signature_proof' => $signature,
            'source' => ChainAccountRepository::SOURCE_SIGNATURE,
            'verified_at' => $now,
        ];
        $previous = null;
        $revoke = 'not_needed';
        if ($current === null) {
            $bindingId = Uuid::v4();
            $this->accounts->insert(['id' => $bindingId, 'user_id' => $user->id, 'address' => $address, 'chain_role' => null] + $proof);
            $outcome = 'bound';
        } elseif (strtolower((string) $current['address']) === $address) {
            $bindingId = (string) $current['id'];
            $this->accounts->update($bindingId, $proof);
            $outcome = 'reproved';
        } else {
            // Rebinding: the old wallet's unsent grant is dropped and any role it holds (or is about to hold) is
            // revoked through the bridge; the row keeps its id and takes the new wallet.
            $bindingId = (string) $current['id'];
            $previous = strtolower((string) $current['address']);
            $this->anchors->supersedeUnsentByKey(ChainActions::addressKey($previous), [ChainActions::GRANT_ROLE]);
            if ($this->needsRevoke($current)) {
                $revoke = $this->queue(ChainActions::REVOKE_ROLE, $current, $user);
            }
            $this->accounts->update($bindingId, ['address' => $address, 'chain_role' => null] + $proof);
            $outcome = 'rebound';
        }
        if ($user->isPlatformAdmin() && $this->holdsAdminOnChain($address)) {
            // The admin's own chain identity is the deployer (PLATFORM_ADMIN since deployment, never granted by POTVMS):
            // recorded so the administrator's own Path A steps can be prepared (§18: an endorsed property's re-commit).
            $this->accounts->updateChainRole($bindingId, ReasonCodes::ROLE_PLATFORM_ADMIN);
        }
        $binding = $this->accounts->find($bindingId) ?? [];
        $derived = ChainRoles::derive($this->accounts->accountFacts($user->id) ?? []);
        $grant = 'not_needed';
        if ($derived['role'] !== 0 && ($binding['chain_role'] === null || (int) $binding['chain_role'] !== $derived['role'])) {
            $latest = $this->latestRoleAnchor($address);
            $grant = $latest !== null && self::inFlight($latest) && $latest['action'] === ChainActions::GRANT_ROLE
                ? 'in_flight'
                : $this->queue(ChainActions::GRANT_ROLE, $binding, $user, $derived);
        }
        $this->audit->record('chain.wallet.bind', 'user', $user->id, context: [
            'outcome' => $outcome,
            'address' => $address,
            'previous_address' => $previous,
            'source' => ChainAccountRepository::SOURCE_SIGNATURE,
            'role' => ChainRoles::name($derived['role']),
            'grant' => $grant,
            'revoke' => $revoke,
        ]);

        return ['outcome' => $outcome];
    }

    /**
     * Queues a Path B role write. Returns 'queued', or why not ('not_queued:<reason>') when the chain layer
     * cannot take it now (e.g. no deployment yet: reconcileRoles() queues it later).
     *
     * @param array<string, mixed> $binding chain_accounts row (id, address)
     * @param array{role: int, institution_id: string|null, access_level: int, reason: string|null}|null $role
     */
    private function queue(string $action, array $binding, ?AuthUser $actor, ?array $role = null): string
    {
        $opts = $role === null ? [] : ['role' => $role['role'], 'institution_id' => $role['institution_id'], 'access_level' => $role['access_level']];
        try {
            $row = ['id' => (string) $binding['id'], 'address' => strtolower((string) $binding['address'])];
            $this->anchorService->prepare($action, $row, $actor, $opts);
        } catch (AnchorRefusedException $e) {
            return 'not_queued:' . $e->reason;
        }

        return 'queued';
    }

    /**
     * Whether a wallet holds, or is about to hold, a role that must be revoked when it is unlinked or replaced.
     *
     * @param array<string, mixed> $binding
     */
    private function needsRevoke(array $binding): bool
    {
        $role = $binding['chain_role'] === null ? null : (int) $binding['chain_role'];
        if ($role === ReasonCodes::ROLE_PLATFORM_ADMIN) {
            return false;
        }
        if ($role !== null) {
            return true;
        }
        $latest = $this->latestRoleAnchor((string) $binding['address']);

        return $latest !== null && $latest['action'] === ChainActions::GRANT_ROLE && in_array($latest['status'], ['submitted', 'confirmed'], true);
    }

    /**
     * The newest grant or revocation of a wallet's role (any state), or null.
     *
     * @return array<string, mixed>|null
     */
    private function latestRoleAnchor(string $address): ?array
    {
        return $this->anchors->latestByKey(ChainActions::addressKey($address), self::ROLE_ACTIONS);
    }

    /**
     * @param array<string, mixed> $anchor
     */
    private static function inFlight(array $anchor): bool
    {
        return in_array($anchor['status'], ['pending', 'submitted'], true)
            || ($anchor['status'] === 'confirmed' && $anchor['applied_at'] === null);
    }

    /**
     * @param array<string, mixed>|null $binding
     * @param array<string, mixed> $derived
     * @param array<string, mixed>|null $anchor
     */
    private function roleState(AuthUser $user, ?array $binding, array $derived, ?array $anchor, bool $isDeployer): string
    {
        if ($binding === null) {
            return 'unbound';
        }
        if ($user->isPlatformAdmin()) {
            return $isDeployer ? 'deployer' : 'not_applicable';
        }
        $chainRole = $binding['chain_role'] === null ? null : (int) $binding['chain_role'];
        if ($anchor !== null && self::inFlight($anchor)) {
            return $anchor['action'] === ChainActions::GRANT_ROLE ? 'granting' : 'revoking';
        }
        if ($chainRole !== null && $chainRole === $derived['role']) {
            return 'granted';
        }
        if ($derived['role'] === 0) {
            return 'not_eligible';
        }
        if ($anchor !== null && $anchor['action'] === ChainActions::GRANT_ROLE && $anchor['status'] !== 'confirmed') {
            return 'grant_failed';
        }

        return 'waiting';
    }

    /**
     * @param array<string, mixed> $anchor
     * @return array<string, mixed>
     */
    private function presentAnchor(array $anchor): array
    {
        $error = is_string($anchor['last_error']) && preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/D', $anchor['last_error']) === 1
            ? $anchor['last_error'] : null;

        return [
            'id' => (string) $anchor['id'],
            'action' => (string) $anchor['action'],
            'status' => (string) $anchor['status'],
            'stage' => AnchorLifecycleService::stageOf($anchor),
            'tx_hash' => $anchor['tx_hash'] === null ? null : strtolower((string) $anchor['tx_hash']),
            'block_number' => $anchor['block_number'] === null ? null : (int) $anchor['block_number'],
            'error' => $error,
            'error_text' => ChainErrorText::for($error),
            'created_at' => (string) $anchor['created_at'],
            'submitted_at' => $anchor['submitted_at'],
            'confirmed_at' => $anchor['confirmed_at'],
            'applied_at' => $anchor['applied_at'],
        ];
    }

    /**
     * Records a failed binding attempt (audited, counted against wallet_bind, the challenge used up) and throws.
     *
     * @param array<string, mixed>|null $challenge
     */
    private function refuse(AuthUser $user, string $key, string $reason, string $address, ?array $challenge): never
    {
        $this->db->transaction(function () use ($user, $reason, $address, $challenge): void {
            if ($challenge !== null) {
                $this->nonces->markUsed((string) $challenge['id']);
            }
            $this->audit->record('chain.wallet.bind', 'user', $user->id, Audit::OUTCOME_DENIED, context: [
                'reason' => $reason,
                'address' => $address,
            ]);
        });
        $this->limiter->hit('wallet_bind', $key, $this->context->ip());

        throw self::refusal($reason);
    }

    private static function refusal(string $reason): ChainRequestException
    {
        return match ($reason) {
            'nonce_invalid' => new ChainRequestException(409, $reason, 'This challenge was already used or is not yours. Start again.'),
            'nonce_expired' => new ChainRequestException(409, $reason, 'The challenge expired (it lasts ten minutes). Start again.'),
            'nonce_address_mismatch' => new ChainRequestException(
                409,
                $reason,
                'This challenge was issued for another wallet. Start again with this one.',
            ),
            'address_taken' => new ChainRequestException(409, $reason, 'This wallet is already linked to another account.'),
            'signature_invalid' => new ChainRequestException(422, $reason, 'The signature could not be read. Sign the message again.'),
            default => new ChainRequestException(
                422,
                'signer_mismatch',
                'The signature was not made by the wallet you connected. Nothing was linked.',
            ),
        };
    }

    /**
     * Whether the chain holds $address as PLATFORM_ADMIN right now (read live; false when it cannot be read).
     */
    private function holdsAdminOnChain(string $address): bool
    {
        try {
            $role = $this->clients->reader()->view($this->clients->deployment(), 'POTVMSRegistry', 'roleOf', [$address])[0] ?? 0;
        } catch (ChainUnavailableException | ChainRpcException | ChainDeploymentException | AbiException) {
            return false;
        }

        return (int) $role === ReasonCodes::ROLE_PLATFORM_ADMIN;
    }

    private function requireEnabled(): void
    {
        if (!$this->mode->enabled()) {
            throw new ChainRequestException(409, 'chain_disabled', AnchorRefusedException::MESSAGES['chain_disabled']);
        }
    }

    private function validAddress(string $address): string
    {
        $address = trim($address);
        if (!Abi::isAddress($address) || strtolower($address) === AnchorCalls::ZERO_ADDRESS) {
            throw new ChainRequestException(422, 'invalid_address', 'That is not a wallet address (0x followed by 40 hexadecimal digits).');
        }

        return strtolower($address);
    }

    private function limitKey(AuthUser $user): string
    {
        return $this->limiter->keyGlobal('wallet:' . $user->id);
    }

    private function assertNotThrottled(string $bucket, string $key): void
    {
        if ($this->limiter->tooManyAttempts($bucket, $key)) {
            $retry = $this->limiter->retryAfter($bucket, $key);
            throw new HttpException(
                429,
                'Too many attempts. Please wait ' . (int) ceil($retry / 60) . ' minute(s) and try again.',
                ['Retry-After' => (string) $retry, 'X-Throttle-Bucket' => $bucket],
            );
        }
    }
}
