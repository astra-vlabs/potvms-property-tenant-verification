<?php

declare(strict_types=1);

namespace App\Services\Chain;

use App\Core\AuthUser;
use App\Core\Database;
use App\Core\Uuid;
use App\Repositories\ChainAccountRepository;
use App\Repositories\ChainAnchorRepository;
use App\Services\Audit;

/**
 * The single entry point a domain service calls to request a chain write (docs/CHAIN-ARCHITECTURE.md §16).
 *
 *   $request = $anchors->prepare(ChainActions::CONFIRM_TENANCY, $tenancyRow, $user);   // inside YOUR transaction
 *
 * prepare() creates the pending chain_anchors row for $action about the record and audits it
 * (chain.anchor.prepare) in the caller's transaction, and returns an AnchorRequest:
 *  - the record key, and for an action that commits content the salted commitment with its salt and the
 *    encrypted canonical JSON (ChainRecordBuilder), or the pinned commitment for an attestation (§12 F1);
 *  - the attestation digest the signer pins (expected_digest), when there is one;
 *  - the calldata, encoded here by PHP from POTVMS's own rows (§15 F5: every anchor records it; the indexer
 *    confirms only a transaction that carried exactly these bytes);
 *  - the signing path from ChainActions: Path A (the person's wallet) records the acting user and, as the
 *    expected sender, the wallet that user linked (§15 F6: the indexer checks the real sender against that
 *    binding); Path B (the bridge) is queued at once (next_attempt_at) for the anchor-chain job.
 *
 * A newer prepare() of the same Path A action on the same record by the same user closes the older one if it
 * was never sent (failed 'superseded'), so a page never offers two transactions for one step.
 *
 * Nothing changes on the domain record here. Path B records have already saved in MySQL (TC35); a Path A
 * attestation changes the domain row only when ChainSyncService applies the CONFIRMED anchor (TC29).
 *
 * prepare() refuses with AnchorRefusedException (nothing written): chain layer off, no deployment, no linked
 * wallet for a Path A action, a counterparty without a wallet, a pinned commitment not on chain or no longer
 * matching the row, a bad option. Callers catch it and show the honest state (its userMessage()).
 */
final class AnchorService
{
    public function __construct(
        private readonly Database $db,
        private readonly ChainMode $mode,
        private readonly ChainClients $clients,
        private readonly AnchorCalls $calls,
        private readonly ChainAnchorRepository $anchors,
        private readonly ChainAccountRepository $accounts,
        private readonly ChainRecordBuilder $builder,
        private readonly Audit $audit,
        private readonly ChainAutostart $autostart,
    ) {
    }

    /**
     * @param array<string, mixed> $recordRow the record (at least 'id'; it is re-read by id); for the account
     *                                        actions (grant_role, revoke_role, seal_imports) the chain_accounts row
     * @param array<string, mixed> $opts per action, see AnchorCalls
     * @throws AnchorRefusedException
     */
    public function prepare(string $action, array $recordRow, ?AuthUser $actor, array $opts = []): AnchorRequest
    {
        $spec = ChainActions::describe($action);
        if ($action === ChainActions::ANCHOR_AUDIT_BATCH) {
            throw new AnchorRefusedException('unsupported', 'Audit batches are anchored by AuditBatchService.');
        }
        $deployment = $this->deployment();
        $wallet = null;
        if ($spec['signing_path'] === 'A') {
            if ($actor === null) {
                throw new AnchorRefusedException('actor_required');
            }
            $binding = $this->accounts->findByUser($actor->id);
            if ($binding === null) {
                throw new AnchorRefusedException('wallet_unbound');
            }
            if ($binding['chain_role'] === null) {
                throw new AnchorRefusedException('role_pending');
            }
            $wallet = strtolower((string) $binding['address']);
        }

        return $this->db->transaction(function () use ($action, $spec, $recordRow, $actor, $opts, $deployment, $wallet): AnchorRequest {
            $draft = $this->calls->build($action, $recordRow, $wallet, $opts);
            $superseded = $spec['signing_path'] === 'A' && $actor !== null
                ? $this->anchors->supersedeUnsent($action, $draft['record_type'], $draft['record_id'], $actor->id)
                : [];
            $row = [
                'id' => Uuid::v4(),
                'record_type' => $draft['record_type'],
                'record_id' => $draft['record_id'],
                'action' => $action,
                'record_key' => $draft['record_key'],
                'content_hash' => $draft['content_hash'],
                'salt' => $draft['salt'],
                'canonical_encrypted' => $draft['canonical'] === null ? null : $this->builder->encryptCanonical($draft['canonical']),
                'schema_version' => RecordCanonicaliser::versionOf($draft['record_type']),
                'signing_path' => $spec['signing_path'],
                'contract_name' => $spec['contract'],
                'function_name' => $spec['function'],
                'calldata' => $deployment->encodeCall($spec['contract'], $spec['function'], $draft['args']),
                'expected_digest' => $draft['expected_digest'],
                'signer_address' => $wallet,
                'actor_user_id' => $actor?->id,
                'chain_id' => $deployment->chainId(),
                'genesis_hash' => $deployment->genesisHash(),
                'status' => 'pending',
                'attempts' => 0,
                'next_attempt_at' => $spec['signing_path'] === 'B' ? $this->db->now() : null,
            ];
            $this->anchors->insert($row);
            $this->audit->record('chain.anchor.prepare', 'chain_anchor', $row['id'], context: [
                'action' => $action,
                'path' => $spec['signing_path'],
                'record_type' => $draft['record_type'],
                'record_id' => $draft['record_id'],
                'record_key' => $draft['record_key'],
                'content_hash' => $draft['content_hash'],
                'expected_digest' => $draft['expected_digest'],
                'chain_id' => $deployment->chainId(),
                'superseded' => count($superseded),
            ]);

            return AnchorRequest::fromRow($this->anchors->find($row['id']) ?? $row, $deployment);
        });
    }

    /**
     * The AnchorRequest of an existing anchor, or null (unknown id, or no usable deployment to address it).
     * No authorisation here: callers show it only to whoever their own guard allows.
     */
    public function request(string $anchorId): ?AnchorRequest
    {
        $anchor = $this->anchors->find($anchorId);

        return $anchor === null ? null : $this->toRequest($anchor);
    }

    /**
     * The newest anchor of a record (optionally of one action and one acting user) as an AnchorRequest, e.g.
     * for a page that shows the pending signature step again after a reload. Null when there is none.
     */
    public function latestFor(string $recordType, string $recordId, ?string $action = null, ?string $actorUserId = null): ?AnchorRequest
    {
        $anchor = $this->anchors->latestFor($recordType, $recordId, $action, $actorUserId);

        return $anchor === null ? null : $this->toRequest($anchor);
    }

    /**
     * Everything partials/chain-action.php renders for one request (controllers pass it to the view as
     * $chainAction). $options: title, lead, button (the primary label), done_url (where to go once applied),
     * return_url (where the no-JavaScript form comes back to). 'autostart' in the result is true once, on the page a
     * save led to, for the step's own actor while it awaits a signature (ChainAutostart::claim).
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function viewData(AnchorRequest $request, array $options = []): array
    {
        $network = $this->mode->walletNetwork();
        try {
            $errors = ChainErrorText::selectorMap($this->clients->deployment(), $request->contract);
        } catch (ChainDeploymentException) {
            $errors = [];
        }
        $anchor = $this->anchors->find($request->id) ?? [];
        $stage = AnchorLifecycleService::stageOf($anchor + ['status' => $request->status, 'signing_path' => $request->path]);

        return [
            'id' => $request->id,
            'action' => $request->action,
            'path' => $request->path,
            'contract' => $request->contract,
            'function' => $request->function,
            'to' => $request->to,
            'data' => $request->data,
            'chain_id' => $request->chainId,
            'chain_hex' => $request->chainHex(),
            'from' => $request->from,
            'status' => $request->status,
            'stage' => $stage,
            'tx_hash' => $request->txHash,
            'block_number' => isset($anchor['block_number']) ? (int) $anchor['block_number'] : null,
            'last_error' => $request->lastError,
            'error_text' => ChainErrorText::for($request->lastError),
            'retryable' => AnchorLifecycleService::isRetryable($anchor + ['status' => $request->status, 'last_error' => $request->lastError]),
            'applied' => $request->applied,
            'status_url' => $request->statusPath(),
            'post_url' => $request->postPath(),
            'wallet_url' => '/account/wallet',
            'network' => $network,
            'errors' => $errors,
            'title' => (string) ($options['title'] ?? 'Sign on chain'),
            'lead' => (string) ($options['lead'] ?? 'This step is signed with your own wallet, so it is attributable to you and to no one else.'),
            'button' => (string) ($options['button'] ?? 'Sign with MetaMask'),
            'done_url' => isset($options['done_url']) ? (string) $options['done_url'] : null,
            'return_url' => isset($options['return_url']) ? (string) $options['return_url'] : null,
            // Saving the record led here (ChainAutostart, §20): wallet.js opens MetaMask by itself, once.
            'autostart' => empty($options['static']) && $this->autostart->claim($request, $stage),
        ];
    }

    private function deployment(): ChainDeployment
    {
        if (!$this->mode->enabled()) {
            throw new AnchorRefusedException('chain_disabled');
        }
        try {
            return $this->clients->deployment();
        } catch (ChainDeploymentException) {
            throw new AnchorRefusedException('deployment_missing');
        }
    }

    /**
     * @param array<string, mixed> $anchor
     */
    private function toRequest(array $anchor): ?AnchorRequest
    {
        try {
            return AnchorRequest::fromRow($anchor, $this->clients->deployment());
        } catch (ChainDeploymentException) {
            return null;
        }
    }
}
