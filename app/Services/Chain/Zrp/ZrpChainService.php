<?php

declare(strict_types=1);

namespace App\Services\Chain\Zrp;

use App\Core\AuthUser;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Uuid;
use App\Core\ValidationException;
use App\Repositories\ChainAccountRepository;
use App\Repositories\InvestigativeAccessRepository;
use App\Repositories\InvestigativeChainRepository;
use App\Services\Audit;
use App\Services\Chain\AbiException;
use App\Services\Chain\AnchorLifecycleService;
use App\Services\Chain\AnchorRefusedException;
use App\Services\Chain\AnchorRequest;
use App\Services\Chain\AnchorService;
use App\Services\Chain\ChainActions;
use App\Services\Chain\ChainClients;
use App\Services\Chain\ChainDeployment;
use App\Services\Chain\ChainDeploymentException;
use App\Services\Chain\ChainKeys;
use App\Services\Chain\ChainMode;
use App\Services\Chain\ChainRpcException;
use App\Services\Chain\ChainUnavailableException;
use App\Services\Chain\ReasonCodes;
use App\Services\Guards\InvestigativeAccessGuard;
use App\Services\InvestigativeAccessService;

/**
 * ZRP investigative access on chain (docs/CHAIN-ZRP.md): the chain hooks of InvestigativeAccessService and what
 * the ZRP pages show about the chain. With the chain layer off every method is a no-op (null, [] or "not
 * prepared") and nothing is read from a chain.
 *
 * Who signs what (all Path A, InvestigativeAccess):
 *   officer     requestAccess(key, docketHash = the request's salted commitment, scope bits, expiry ≤ 30 days):
 *               offered as soon as POTVMS has stored the pending request (attachRequest, same transaction);
 *   supervisor  decide(key, the pinned request digest, approved, narrowed scope, narrowed expiry)
 *               (prepareDecision), extend(key, expiry) (prepareExtension), revoke(key) (attachRevocation).
 *
 * The request row changes for a decision or an extension ONLY when ChainSyncService applies the confirmed
 * anchor (DecideAccessEffect, ExtendAccessEffect), never on a posted hash; what the chain does not carry (the
 * supervisor's written reason or note) waits in investigative_chain_steps. A revocation is protective, so it
 * takes effect in POTVMS at once and is ALSO signed on chain for the public record (RevokeAccessEffect then
 * finds it done); data release needs both POTVMS and the chain to say yes (ZrpChainGate), so either one saying
 * no is enough.
 *
 * Separation of duties is enforced twice: the guard and the CHECK constraints in MySQL, and the contract,
 * which reverts a decision, extension or revocation by the requesting officer's wallet (SelfDecision, TC32).
 * Before offering a step this service refuses it when the supervisor's linked wallet IS the wallet that made
 * the request on chain, then preflights the exact prepared call with eth_call from the signer's wallet, so a
 * transaction the contract would revert is never offered (and the E2E stage can assert the real contract's
 * answer through preflight()).
 *
 * No personal data leaves MySQL: on chain and in the calldata only keys, the salted commitment, scope bits and
 * times; audit context holds ids, codes, keys and times.
 */
final class ZrpChainService
{
    /** InvestigativeAccess.MAX_GRANT_DURATION: at most 30 days from a request, a decision or an extension. */
    public const MAX_CHAIN_DAYS = 30;

    public const AUDIT_PREPARE = 'zrp.chain.prepare';
    public const AUDIT_REFUSED = 'zrp.chain.refused';

    private const STEP_ACTIONS = [
        ChainActions::REQUEST_ACCESS, ChainActions::DECIDE_ACCESS, ChainActions::EXTEND_ACCESS, ChainActions::REVOKE_ACCESS,
    ];

    public function __construct(
        private readonly Database $db,
        private readonly ChainMode $mode,
        private readonly ChainClients $clients,
        private readonly AnchorService $anchors,
        private readonly InvestigativeChainRepository $chain,
        private readonly InvestigativeAccessRepository $requests,
        private readonly ChainAccountRepository $accounts,
        private readonly InvestigativeAccessGuard $guard,
        private readonly Audit $audit,
        private readonly Crypto $crypto,
    ) {
    }

    public function enabled(): bool
    {
        return $this->mode->enabled();
    }

    /**
     * The access-window cap in days: the configured one, and never more than the contract allows while the chain
     * layer is on (a longer request would revert with InvalidExpiry).
     */
    public function capDays(int $days): int
    {
        return $this->enabled() ? min($days, self::MAX_CHAIN_DAYS) : $days;
    }

    // ------------------------------------------------------------------ officer: the request on chain

    /**
     * Offers the officer's requestAccess for a pending request POTVMS has just stored, in the caller's
     * transaction. Never throws for a refusal: the request is saved whatever the chain says, the refusal is
     * audited (zrp.chain.refused), and the request page says why it is not on chain yet and offers to prepare
     * it again.
     *
     * @return array{prepared: bool, anchor_id: string|null, reason: string|null, message: string|null}
     */
    public function attachRequest(AuthUser $officer, string $requestId): array
    {
        if (!$this->enabled()) {
            return self::notPrepared('chain_disabled', null);
        }
        try {
            $request = $this->prepareStep(ChainActions::REQUEST_ACCESS, $requestId, $officer, []);
        } catch (ZrpChainRefusedException $e) {
            $this->auditRefusal('request', $requestId, $e);

            return self::notPrepared($e->reason, $e->getMessage());
        }
        $this->audit->record(self::AUDIT_PREPARE, InvestigativeAccessService::AUDIT_SUBJECT, $requestId, context: [
            'step' => 'request',
            'anchor_id' => $request->id,
            'record_key' => $request->recordKey,
        ]);

        return ['prepared' => true, 'anchor_id' => $request->id, 'reason' => null, 'message' => null];
    }

    /**
     * POST /zrp/requests/{id}/chain/request: the officer prepares the on-chain request again (e.g. after
     * linking a wallet, or after the chain was unreachable).
     *
     * @return array{reference: string, prepared: bool, message: string|null, anchor_id: string|null}
     */
    public function prepareRequest(AuthUser $officer, string $requestId): array
    {
        $row = $this->findOrFail($requestId);
        $this->guard->authorize($officer, 'manage', $row);
        $back = '/zrp/requests/' . $requestId;
        $this->assertEnabled($back);
        if (($row['display_status'] ?? $row['status']) !== 'pending') {
            throw ValidationException::withMessage('chain', 'Only a request awaiting a decision can be recorded on chain.', $back);
        }
        $derived = $this->derive($requestId);
        if ($derived['state'] !== 'not_on_chain') {
            throw ValidationException::withMessage('chain', 'The chain already holds this request.', $back);
        }
        $result = $this->db->transaction(fn (): array => $this->attachRequest($officer, $requestId));
        if (!$result['prepared']) {
            throw ValidationException::withMessage('chain', (string) $result['message'], $back);
        }

        return ['reference' => (string) $row['reference'], 'prepared' => true, 'message' => null, 'anchor_id' => $result['anchor_id']];
    }

    // ------------------------------------------------------------------ supervisor: decision, extension, revocation

    /**
     * The decision on chain, in the caller's transaction (InvestigativeAccessService::decide has locked the row,
     * authorised the supervisor and validated the decision). Null when this decision is a plain POTVMS one: a
     * denial of a request the chain does not hold (denying grants nothing, and the officer may never have
     * signed it). An approval always needs the request on chain.
     *
     * @param array<string, mixed> $row the locked investigative_access_requests row
     * @param list<string> $approvedScope
     * @return array{anchor_id: string}|null
     * @throws ZrpChainRefusedException
     */
    public function prepareDecision(
        AuthUser $supervisor,
        array $row,
        string $decision,
        array $approvedScope,
        ?string $expiresAt,
        string $reason,
    ): ?array {
        $id = (string) $row['id'];
        try {
            $derived = $this->derive($id);
        } catch (ZrpChainRefusedException $e) {
            // No usable deployment: nothing can be granted on chain, but a denial grants nothing either.
            if ($decision === 'deny') {
                return null;
            }
            throw $e;
        }
        if ($derived['state'] === 'not_on_chain') {
            if ($decision === 'deny') {
                return null;
            }
            throw ZrpChainRefusedException::notOnChain(in_array(ChainActions::REQUEST_ACCESS, $derived['in_flight'], true)
                ? 'The officer\'s request is still on its way to the chain. It can be approved once the chain has confirmed it;'
                    . ' try again in a moment.'
                : 'The officer has not recorded this request on chain yet, so it cannot be approved: with the blockchain layer on,'
                    . ' a grant exists only once the chain holds the request. You can still deny it.');
        }
        if ($derived['state'] !== 'pending') {
            throw new ZrpChainRefusedException(
                'already_decided',
                'The chain already holds a decision on this request (' . ZrpChainRecord::stateWords($derived['state'])
                . '). POTVMS records it as soon as it has been applied.',
            );
        }
        $this->assertNotRequestingWallet($supervisor, $derived);
        $opts = $decision === 'approve'
            ? ['approved' => true, 'approved_scope' => $approvedScope, 'expires_at' => $expiresAt]
            : ['approved' => false];
        $request = $this->prepareStep(ChainActions::DECIDE_ACCESS, $id, $supervisor, $opts);
        $this->chain->insertStep([
            'id' => Uuid::v4(),
            'request_id' => $id,
            'anchor_id' => $request->id,
            'step' => 'decide',
            'decision' => $decision,
            'approved_scope' => $decision === 'approve' ? implode(',', $approvedScope) : null,
            'expires_at' => $decision === 'approve' ? $expiresAt : null,
            'note_encrypted' => $reason === '' ? null : $this->crypto->encrypt($reason),
            'created_by' => $supervisor->id,
        ]);
        $this->audit->record(self::AUDIT_PREPARE, InvestigativeAccessService::AUDIT_SUBJECT, $id, context: [
            'step' => 'decide',
            'decision' => $decision,
            'anchor_id' => $request->id,
            'approved_scope' => $decision === 'approve' ? implode(',', $approvedScope) : null,
            'expires_at' => $decision === 'approve' ? $expiresAt : null,
        ]);

        return ['anchor_id' => $request->id];
    }

    /**
     * An approved extension on chain, in the caller's transaction (InvestigativeAccessService::decideExtension
     * has locked the extension, authorised the supervisor and validated the new expiry).
     *
     * @param array<string, mixed> $extension the locked extension row (findExtensionForUpdate)
     * @return array{anchor_id: string}
     * @throws ZrpChainRefusedException
     */
    public function prepareExtension(AuthUser $supervisor, array $extension, string $newExpiry, ?string $note): array
    {
        $requestId = (string) $extension['request_id'];
        $derived = $this->derive($requestId);
        if ($derived['state'] !== 'active') {
            throw ZrpChainRefusedException::notOnChain(
                'This grant is not active on chain (' . ZrpChainRecord::stateWords($derived['state']) . '), so it cannot be'
                . ' extended there. With the blockchain layer on, an extension exists only once the chain holds it.',
            );
        }
        $this->assertNotRequestingWallet($supervisor, $derived);
        $request = $this->prepareStep(ChainActions::EXTEND_ACCESS, $requestId, $supervisor, ['expires_at' => $newExpiry]);
        $note = $note === null ? '' : trim($note);
        $this->chain->insertStep([
            'id' => Uuid::v4(),
            'request_id' => $requestId,
            'anchor_id' => $request->id,
            'step' => 'extend',
            'extension_id' => (string) $extension['id'],
            'expires_at' => $newExpiry,
            'note_encrypted' => $note === '' ? null : $this->crypto->encrypt($note),
            'created_by' => $supervisor->id,
        ]);
        $this->audit->record(self::AUDIT_PREPARE, InvestigativeAccessService::AUDIT_SUBJECT, $requestId, context: [
            'step' => 'extend',
            'extension_id' => (string) $extension['id'],
            'anchor_id' => $request->id,
            'expires_at' => $newExpiry,
        ]);

        return ['anchor_id' => $request->id];
    }

    /**
     * After POTVMS revoked a grant (in the caller's transaction): the same revocation offered for signing on
     * chain when the chain holds the grant as active. Never throws: the revocation in POTVMS stands, and a
     * refusal is audited and shown.
     *
     * @return array{prepared: bool, anchor_id: string|null, reason: string|null, message: string|null}
     */
    public function attachRevocation(AuthUser $supervisor, string $requestId): array
    {
        if (!$this->enabled()) {
            return self::notPrepared('chain_disabled', null);
        }
        try {
            $derived = $this->derive($requestId);
            if ($derived['state'] !== 'active') {
                return self::notPrepared('not_on_chain', null);
            }
            $this->assertNotRequestingWallet($supervisor, $derived);
            $request = $this->prepareStep(ChainActions::REVOKE_ACCESS, $requestId, $supervisor, []);
        } catch (ZrpChainRefusedException $e) {
            $this->auditRefusal('revoke', $requestId, $e);

            return self::notPrepared($e->reason, $e->getMessage());
        }
        $this->audit->record(self::AUDIT_PREPARE, InvestigativeAccessService::AUDIT_SUBJECT, $requestId, context: [
            'step' => 'revoke',
            'anchor_id' => $request->id,
        ]);

        return ['prepared' => true, 'anchor_id' => $request->id, 'reason' => null, 'message' => null];
    }

    /**
     * POST /zrp/requests/{id}/chain/revoke: a grant that has ended in POTVMS (revoked, or the case closed) but is
     * still active on chain, revoked there too so the public record matches.
     *
     * @return array{reference: string, anchor_id: string|null}
     */
    public function prepareChainRevocation(AuthUser $supervisor, string $requestId): array
    {
        $row = $this->findOrFail($requestId);
        $this->guard->authorize($supervisor, 'revoke', $row);
        $back = '/zrp/requests/' . $requestId;
        $this->assertEnabled($back);
        if (!in_array($row['display_status'] ?? null, ['revoked', 'closed'], true)) {
            throw ValidationException::withMessage(
                'chain',
                'Only a grant that has already ended in POTVMS is revoked on chain here. Revoke an active grant itself:'
                . ' that ends it in POTVMS and on chain together.',
                $back,
            );
        }
        if ($this->derive($requestId)['state'] !== 'active') {
            throw ValidationException::withMessage('chain', 'The grant is not active on chain; there is nothing to revoke there.', $back);
        }
        $result = $this->db->transaction(fn (): array => $this->attachRevocation($supervisor, $requestId));
        if (!$result['prepared']) {
            throw ValidationException::withMessage('chain', (string) ($result['message'] ?? 'The revocation cannot be prepared.'), $back);
        }

        return ['reference' => (string) $row['reference'], 'anchor_id' => $result['anchor_id']];
    }

    /**
     * Audits a refusal in its own transaction (after the caller's work was rolled back).
     */
    public function recordRefusal(string $step, string $requestId, ZrpChainRefusedException $e): void
    {
        $this->db->transaction(fn () => $this->auditRefusal($step, $requestId, $e));
    }

    /**
     * Would the contract accept this prepared call from its signer's wallet right now? An eth_call of exactly
     * the prepared calldata, from the signer. Throws the refusal (with the decoded contract error, e.g.
     * SelfDecision), or returns normally. Public so the end-to-end stage can assert what the real contract says.
     *
     * @throws ZrpChainRefusedException
     */
    public function preflight(AnchorRequest $request): void
    {
        $call = ['to' => $request->to, 'data' => $request->data];
        if ($request->from !== null) {
            $call = ['from' => $request->from] + $call;
        }
        try {
            $this->clients->reader()->request('eth_call', [$call, 'latest']);
        } catch (ChainRpcException $e) {
            if ($e->data === null && !str_contains(strtolower($e->getMessage()), 'revert')) {
                throw ZrpChainRefusedException::chainError();
            }
            $name = null;
            if ($e->data !== null) {
                try {
                    $name = $this->clients->deployment()->decodeRevert($e->data)['name'] ?? null;
                } catch (AbiException | ChainDeploymentException) {
                    $name = null;
                }
            }
            throw ZrpChainRefusedException::reverted(is_string($name) ? $name : null);
        } catch (ChainUnavailableException) {
            throw ZrpChainRefusedException::unreachable();
        }
    }

    // ------------------------------------------------------------------ what the pages show

    /**
     * The request's on-chain record for its detail and review pages (the viewer is already authorised for the
     * row by the caller's guard): the chain's state as the indexer last saw it, where it disagrees with POTVMS,
     * the history of on-chain steps, and the viewer's own step to sign, if any. Null when the layer is off.
     *
     * @param array<string, mixed> $row the request row (InvestigativeAccessRepository::find: display_status)
     * @return array<string, mixed>|null
     */
    public function panel(AuthUser $viewer, array $row, string $dbStatus): ?array
    {
        if (!$this->enabled()) {
            return null;
        }
        $id = (string) $row['id'];
        try {
            $deployment = $this->clients->deployment();
        } catch (ChainDeploymentException) {
            return ['available' => false, 'message' => AnchorRefusedException::MESSAGES['deployment_missing']];
        }
        $anchors = $this->chain->anchorsFor([$id], $deployment->genesisHash());
        $derived = ZrpChainRecord::derive($anchors, time());
        $compact = $this->compact($viewer, $row, $dbStatus, $derived, $anchors, $deployment);
        $binding = $this->accounts->findByUser($viewer->id);
        $isOwner = ($row['officer_user_id'] ?? null) === $viewer->id;
        $isSupervisor = $viewer->isInstitution(AuthUser::INSTITUTION_SUPERVISOR);
        $step = $this->viewerStep($viewer, $row, $dbStatus, $derived, $anchors);

        return $compact + [
            'available' => true,
            'contract' => $deployment->address('InvestigativeAccess'),
            'chain_id' => $deployment->chainId(),
            'summary' => $this->summary($compact['state'], $derived, $dbStatus, $isOwner),
            'officer_address' => $derived['officer'],
            'officer_name' => $derived['officer'] === null ? null : ($this->chain->bindingOfAddress($derived['officer'])['display_name'] ?? null),
            'supervisor_address' => $derived['supervisor'],
            'requested_scope_mask' => $derived['requested_scope_mask'],
            'requested_expires_at' => self::datetime($derived['requested_expires']),
            'expires_at' => self::datetime($derived['expires']),
            'revoked_at' => self::datetime($derived['revoked_at']),
            'extended' => $derived['extended'],
            'history' => array_reverse($derived['history']),
            'step' => $step,
            'wallet' => [
                'linked' => $binding !== null,
                'address' => $binding === null ? null : strtolower((string) $binding['address']),
                'role_ok' => $binding !== null && $binding['chain_role'] !== null,
            ],
            'can' => [
                // Only when the viewer has no step of their own on the page already, and nothing is on its way.
                'record_request' => $isOwner && $step === null && $dbStatus === 'pending' && $derived['state'] === 'not_on_chain'
                    && !in_array(ChainActions::REQUEST_ACCESS, $derived['in_flight'], true),
                'revoke_on_chain' => $isSupervisor && $step === null && in_array($dbStatus, ['revoked', 'closed'], true)
                    && $derived['state'] === 'active' && $this->guard->can($viewer, 'revoke', $row)
                    && !in_array(ChainActions::REVOKE_ACCESS, $derived['in_flight'], true),
            ],
        ];
    }

    /**
     * The chain state of each row of a list (review queue, grants, the officer's requests), keyed by request id,
     * from one query of the indexed anchors. Empty when the layer is off (or not deployed).
     *
     * @param list<array<string, mixed>> $rows repository rows (display_status) or presented rows (status), each with id,
     *                                        approved_scope and expires_at
     * @return array<string, array<string, mixed>>
     */
    public function states(AuthUser $viewer, array $rows): array
    {
        if (!$this->enabled() || $rows === []) {
            return [];
        }
        try {
            $deployment = $this->clients->deployment();
        } catch (ChainDeploymentException) {
            return [];
        }
        $ids = array_values(array_map(static fn (array $r): string => (string) $r['id'], $rows));
        $byRequest = [];
        foreach ($this->chain->anchorsFor($ids, $deployment->genesisHash()) as $anchor) {
            $byRequest[(string) $anchor['record_id']][] = $anchor;
        }
        $now = time();
        $out = [];
        foreach ($rows as $row) {
            $id = (string) $row['id'];
            $anchors = $byRequest[$id] ?? [];
            $dbStatus = (string) ($row['display_status'] ?? $row['status'] ?? '');
            $out[$id] = $this->compact($viewer, $row, $dbStatus, ZrpChainRecord::derive($anchors, $now), $anchors, $deployment);
        }

        return $out;
    }

    /**
     * The viewer's own ZRP steps that were prepared but never sent (newest first): "awaiting your signature".
     *
     * @return list<array{request_id: string, reference: string, action: string, label: string, created_at: string}>
     */
    public function awaitingSignature(AuthUser $viewer): array
    {
        if (!$this->enabled() || $viewer->institutionId === null) {
            return [];
        }
        try {
            $genesis = $this->clients->deployment()->genesisHash();
        } catch (ChainDeploymentException) {
            return [];
        }
        $labels = [
            ChainActions::REQUEST_ACCESS => 'Request',
            ChainActions::DECIDE_ACCESS => 'Decision',
            ChainActions::EXTEND_ACCESS => 'Extension',
            ChainActions::REVOKE_ACCESS => 'Revocation',
        ];
        $out = [];
        foreach ($this->chain->unsentStepsOf($viewer->id, $viewer->institutionId, $genesis) as $step) {
            $action = (string) $step['action'];
            // Only steps that still make sense for the request as POTVMS holds it now (a decision another
            // supervisor has since made leaves this one unsent for good).
            $status = (string) $step['request_status'];
            $open = match ($action) {
                ChainActions::REQUEST_ACCESS, ChainActions::DECIDE_ACCESS => $status === 'pending',
                ChainActions::EXTEND_ACCESS => $status === 'approved' && $step['request_closed_at'] === null,
                ChainActions::REVOKE_ACCESS => in_array($status, ['approved', 'revoked'], true),
                default => false,
            };
            if (!isset($labels[$action]) || !$open) {
                continue;
            }
            $out[] = [
                'request_id' => (string) $step['record_id'],
                'reference' => (string) $step['reference'],
                'action' => $action,
                'label' => $labels[$action],
                'created_at' => (string) $step['created_at'],
            ];
        }

        return $out;
    }

    /**
     * Whether a wallet still holds the ZRP_OFFICER role, as the indexer last saw it (chain_accounts.chain_role):
     * the contract suspends every grant of an officer whose role was revoked.
     */
    public function officerActive(?string $address): bool
    {
        if ($address === null) {
            return false;
        }
        $binding = $this->chain->bindingOfAddress($address);

        return $binding !== null && $binding['chain_role'] === ReasonCodes::ROLE_ZRP_OFFICER;
    }

    /**
     * The scope bits of a mask, highest first (tenancy history, current residence, identity summary), for the
     * bitmask badge.
     *
     * @return list<array{bit: int, on: bool, scope: string}>
     */
    public static function scopeBits(?int $mask): array
    {
        $out = [];
        foreach (array_reverse(ChainKeys::SCOPE_BITS, true) as $scope => $bit) {
            $out[] = ['bit' => $bit, 'on' => $mask !== null && ($mask & $bit) !== 0, 'scope' => $scope];
        }

        return $out;
    }

    // ------------------------------------------------------------------ internals

    /**
     * Prepares one Path A step and preflights it, in its own savepoint: a refusal leaves nothing behind.
     *
     * @param array<string, mixed> $opts
     * @throws ZrpChainRefusedException
     */
    private function prepareStep(string $action, string $requestId, AuthUser $actor, array $opts): AnchorRequest
    {
        return $this->db->transaction(function () use ($action, $requestId, $actor, $opts): AnchorRequest {
            try {
                $request = $this->anchors->prepare($action, ['id' => $requestId], $actor, $opts);
            } catch (AnchorRefusedException $e) {
                throw ZrpChainRefusedException::fromAnchor($e);
            }
            $this->preflight($request);

            return $request;
        });
    }

    /**
     * The on-chain record of one request as the indexer last saw it.
     *
     * @return array<string, mixed> ZrpChainRecord::derive
     * @throws ZrpChainRefusedException no usable deployment
     */
    private function derive(string $requestId): array
    {
        try {
            $genesis = $this->clients->deployment()->genesisHash();
        } catch (ChainDeploymentException) {
            throw new ZrpChainRefusedException('deployment_missing', AnchorRefusedException::MESSAGES['deployment_missing'], 'failed');
        }

        return ZrpChainRecord::derive($this->chain->anchorsFor([$requestId], $genesis), time());
    }

    /**
     * TC32 in POTVMS terms: the supervisor's linked wallet must not be the wallet that made the request on chain
     * (the contract reverts SelfDecision whoever holds that wallet now).
     *
     * @param array<string, mixed> $derived
     */
    private function assertNotRequestingWallet(AuthUser $supervisor, array $derived): void
    {
        $binding = $this->accounts->findByUser($supervisor->id);
        if ($binding !== null && $derived['officer'] !== null && strtolower((string) $binding['address']) === $derived['officer']) {
            throw ZrpChainRefusedException::selfDecision();
        }
    }

    /**
     * The compact chain state of one request for lists and cards (and the head of the panel).
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $derived
     * @param list<array<string, mixed>> $anchors
     * @return array<string, mixed>
     */
    private function compact(AuthUser $viewer, array $row, string $dbStatus, array $derived, array $anchors, ChainDeployment $deployment): array
    {
        $officerActive = $derived['state'] !== 'active' || $this->officerActive($derived['officer']);
        $state = $derived['state'] === 'active' && !$officerActive ? 'suspended' : $derived['state'];
        $dbMask = null;
        try {
            $dbMask = ($row['approved_scope'] ?? null) === null || $row['approved_scope'] === [] ? null
                : ChainKeys::scopeMask(is_array($row['approved_scope']) ? $row['approved_scope'] : (string) $row['approved_scope']);
        } catch (\Throwable) {
            $dbMask = null;
        }
        $dbExpires = ($row['expires_at'] ?? null) === null ? null : ChainKeys::datetimeToChain(substr((string) $row['expires_at'], 0, 19));
        $awaiting = false;
        foreach ($anchors as $anchor) {
            if (
                ($anchor['actor_user_id'] ?? null) === $viewer->id && $anchor['status'] === 'pending' && $anchor['tx_hash'] === null
                && in_array($anchor['action'], self::STEP_ACTIONS, true)
            ) {
                $awaiting = true;
            }
        }
        $mask = $derived['scope_mask'] ?? $derived['requested_scope_mask'];

        return [
            'state' => $state,
            'badge' => ZrpChainRecord::badge($state),
            'record_key' => ChainKeys::zrpRequestKey((string) $row['id']),
            'scope_mask' => $mask,
            'scope_bits' => self::scopeBits($mask),
            'expires_unix' => $derived['expires'],
            'start_unix' => $derived['decided_at'],
            'now_unix' => time(),
            'decided_block' => $derived['decided_block'],
            'requested_block' => $derived['requested_block'],
            'in_flight' => $derived['in_flight'] !== [],
            'awaiting_me' => $awaiting,
            'mismatch' => ZrpChainRecord::compare($dbStatus, $dbMask, $dbExpires, $derived, $officerActive),
            'explorer_contract' => $deployment->address('InvestigativeAccess'),
        ];
    }

    /**
     * The one step the viewer has to sign (or is signing) on this request, as partials/chain-action.php renders
     * it; null when there is none. Only steps that still make sense for the request's state are offered.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $derived
     * @param list<array<string, mixed>> $anchors
     * @return array<string, mixed>|null
     */
    private function viewerStep(AuthUser $viewer, array $row, string $dbStatus, array $derived, array $anchors): ?array
    {
        $id = (string) $row['id'];
        $isOwner = ($row['officer_user_id'] ?? null) === $viewer->id;
        $relevant = [];
        if ($isOwner && $dbStatus === 'pending') {
            $relevant[] = ChainActions::REQUEST_ACCESS;
        }
        if ($viewer->isInstitution(AuthUser::INSTITUTION_SUPERVISOR) && !$isOwner) {
            if ($dbStatus === 'pending') {
                $relevant[] = ChainActions::DECIDE_ACCESS;
            }
            if ($dbStatus === 'approved') {
                $relevant[] = ChainActions::EXTEND_ACCESS;
            }
            if (
                $derived['state'] === 'active' || in_array(ChainActions::REVOKE_ACCESS, $derived['in_flight'], true)
                || in_array(ChainActions::REVOKE_ACCESS, $derived['unsigned'], true)
            ) {
                $relevant[] = ChainActions::REVOKE_ACCESS;
            }
        }
        // Replaced attempts never come back (a newer prepare closed them), whatever their order in time.
        $mine = array_values(array_filter(
            $anchors,
            static fn (array $a): bool => ($a['actor_user_id'] ?? null) === $viewer->id && ($a['signing_path'] ?? '') === 'A'
                && in_array($a['action'], self::STEP_ACTIONS, true)
                && !in_array((string) ($a['last_error'] ?? ''), AnchorLifecycleService::NOT_RETRYABLE, true),
        ));
        $latest = $mine === [] ? null : $mine[count($mine) - 1];
        if ($latest === null || !in_array($latest['action'], $relevant, true) || $latest['applied_at'] !== null) {
            return null;
        }
        $status = (string) $latest['status'];
        $open = in_array($status, ['pending', 'submitted', 'confirmed'], true)
            || (in_array($status, ['failed', 'reverted'], true) && AnchorLifecycleService::isRetryable($latest));
        if (!$open) {
            return null;
        }
        $request = $this->anchors->request((string) $latest['id']);
        if ($request === null) {
            return null;
        }
        $step = $latest['action'] === ChainActions::DECIDE_ACCESS ? $this->chain->stepForAnchor((string) $latest['id']) : null;
        [$title, $lead, $button] = match ($latest['action']) {
            ChainActions::REQUEST_ACCESS => [
                'Record this request on chain',
                'Sign the request with your own wallet. A supervisor can decide it on chain only once the chain holds it. Only the'
                    . ' request key, a salted commitment, the scope bits and the expiry go on chain: the docket, the purpose and the'
                    . ' subjects stay in POTVMS.',
                'Sign the request',
            ],
            ChainActions::DECIDE_ACCESS => ($step['decision'] ?? 'approve') === 'deny'
                ? [
                    'Sign your denial on chain',
                    'Your denial is recorded once the chain confirms your signature. Your written reason stays in POTVMS.',
                    'Sign the denial',
                ]
                : [
                    'Sign your approval on chain',
                    'Access starts only once the chain confirms your signature. The contract checks separation of duties again: it'
                        . ' refuses a decision by the requesting officer\'s wallet.',
                    'Sign the approval',
                ],
            ChainActions::EXTEND_ACCESS => [
                'Sign the extension on chain',
                'The new expiry takes effect once the chain confirms your signature, and never more than 30 days from now.',
                'Sign the extension',
            ],
            default => [
                'Sign the revocation on chain',
                'Access has already ended in POTVMS. Signing records the revocation on chain too, so the public record matches.',
                'Sign the revocation',
            ],
        };

        return $this->anchors->viewData($request, [
            'title' => $title,
            'lead' => $lead,
            'button' => $button,
            'done_url' => url('/zrp/requests/' . $id),
            'return_url' => '/zrp/requests/' . $id,
        ]);
    }

    /**
     * One honest sentence about the chain's side of the request.
     *
     * @param array<string, mixed> $derived
     */
    private function summary(string $state, array $derived, string $dbStatus, bool $isOwner): string
    {
        return match ($state) {
            'not_on_chain' => match (true) {
                in_array(ChainActions::REQUEST_ACCESS, $derived['in_flight'], true)
                    => 'The request has been sent and is waiting for the chain to confirm it.',
                $dbStatus !== 'pending' => 'This request was never recorded on chain.',
                $isOwner => in_array(ChainActions::REQUEST_ACCESS, $derived['unsigned'], true)
                    ? 'Not on chain yet. Sign the request above with your wallet: a supervisor can decide it on chain once the chain holds it.'
                    : 'Not on chain yet. Sign the request with your wallet so a supervisor can decide it on chain.',
                default => 'Not on chain yet. The officer has to sign the request with their wallet before it can be approved.',
            },
            'pending' => 'The chain holds the request. It is waiting for a supervisor\'s signed decision.',
            'active' => $dbStatus === 'approved'
                ? 'The chain holds this grant as active until ' . format_date(self::datetime($derived['expires']), true)
                    . '. Case data is released only while the contract confirms it.'
                : 'The chain still holds this grant as active, until ' . format_date(self::datetime($derived['expires']), true) . '.',
            'suspended' => 'The requesting officer\'s wallet no longer holds the officer role on chain, so the contract suspends this grant.',
            'denied' => 'The chain holds this request as denied.',
            'revoked' => 'The chain holds this grant as revoked.',
            'expired' => 'The grant has expired on chain: the contract stopped confirming it at '
                . format_date(self::datetime($derived['expires']), true) . ', with no transaction needed.',
            default => '',
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function findOrFail(string $id): array
    {
        if (!Uuid::isValid($id)) {
            throw HttpException::notFound('Request not found.');
        }

        return $this->requests->find($id) ?? throw HttpException::notFound('Request not found.');
    }

    private function assertEnabled(string $back): void
    {
        if (!$this->enabled()) {
            throw ValidationException::withMessage('chain', AnchorRefusedException::MESSAGES['chain_disabled'], $back);
        }
    }

    private function auditRefusal(string $step, string $requestId, ZrpChainRefusedException $e): void
    {
        $this->audit->record(
            self::AUDIT_REFUSED,
            InvestigativeAccessService::AUDIT_SUBJECT,
            $requestId,
            $e->outcome === 'failed' ? Audit::OUTCOME_FAILED : Audit::OUTCOME_DENIED,
            context: ['step' => $step, 'reason' => preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/D', $e->reason) === 1 ? $e->reason : 'refused'],
        );
    }

    /**
     * @return array{prepared: false, anchor_id: null, reason: string, message: string|null}
     */
    private static function notPrepared(string $reason, ?string $message): array
    {
        return ['prepared' => false, 'anchor_id' => null, 'reason' => $reason, 'message' => $message];
    }

    private static function datetime(?int $unix): ?string
    {
        return $unix === null || $unix === 0 ? null : ChainKeys::chainToDatetime($unix);
    }
}
