<?php

declare(strict_types=1);

namespace App\Services\Chain\Effects;

use App\Core\Crypto;
use App\Repositories\ChainAnchorRepository;
use App\Repositories\ChainRecordRepository;
use App\Repositories\InvestigativeChainRepository;
use App\Repositories\UserRepository;
use App\Services\Chain\ChainActions;
use App\Services\Chain\ChainEncodingException;
use App\Services\Chain\ChainKeys;
use App\Services\Chain\ChainRecordBuilder;
use App\Services\InvestigativeAccessService;

/**
 * AccessDecided confirmed (decide_access): the supervisor's signed decision becomes the request's decision
 * (docs/CHAIN-ZRP.md). Approved: exactly the scope bits and the expiry the event carries (the contract has
 * already checked they narrow the request); denied: denied. As the supervisor who signed it (the indexer has
 * checked that the sender is their linked wallet), with the reason they wrote when they prepared it
 * (investigative_chain_steps), through InvestigativeAccessService::applyChainDecision: its guard, its audit
 * entry (zrp.request.decide, signed_on_chain), in ChainSyncService's transaction.
 *
 * Idempotent: a request already showing that decision (the demo seed re-enacts history) is left as it is.
 *
 * An approval is applied only while the request as stored, the people it covers included, still recomputes to
 * the commitment the officer signed (zrp_request v2, CHAIN-ARCHITECTURE.md §18): approving it also approves its
 * pending subjects, so a subject row that appeared since would otherwise be approved by a decision the chain
 * never made about it ('record_changed', never retried; the integrity views show the anchor).
 */
final class DecideAccessEffect extends AbstractChainEffect
{
    use ZrpEffectSupport;

    protected const ACTIONS = [ChainActions::DECIDE_ACCESS];

    public function __construct(
        UserRepository $users,
        private readonly InvestigativeAccessService $access,
        private readonly InvestigativeChainRepository $steps,
        private readonly Crypto $crypto,
        private readonly ChainAnchorRepository $anchors,
        private readonly ChainRecordRepository $records,
        private readonly ChainRecordBuilder $builder,
    ) {
        parent::__construct($users);
    }

    public function apply(array $anchor, array $event): void
    {
        $approved = $event['args']['approved'] ?? null;
        if (!is_bool($approved)) {
            throw new ChainEffectException('event_missing', 'The confirming event has no decision.');
        }
        $actor = $this->actor($anchor) ?? throw new ChainEffectException('actor_missing', 'The deciding supervisor is gone.');
        $scope = [];
        $expiresAt = null;
        if ($approved) {
            try {
                $scope = ChainKeys::scopeFromMask(self::uintArg($event, 'scopeMask'));
            } catch (ChainEncodingException) {
                throw new ChainEffectException('event_invalid', 'The confirming event carries unknown scope bits.');
            }
            $expiresAt = self::chainTime(self::uintArg($event, 'expiresAt'));
            $this->assertRequestAsSigned((string) $anchor['record_id']);
        }
        $step = $this->steps->stepForAnchor((string) $anchor['id']);
        // The written reason belongs to the decision it was written for.
        $reason = $step !== null && $step['decision'] === ($approved ? 'approve' : 'deny')
            ? $this->crypto->decryptNullable($step['note_encrypted'])
            : null;
        $decidedAt = $anchor['block_timestamp'] === null ? null : self::chainTime((int) $anchor['block_timestamp']);

        $result = $this->access->applyChainDecision(
            $actor,
            (string) $anchor['record_id'],
            $approved,
            $scope,
            $expiresAt,
            $reason,
            $decidedAt,
            self::chainMeta($anchor),
        );
        self::settle($result);
        if ($step !== null && $result === 'applied') {
            $this->steps->markStepApplied((string) $step['id']);
        }
    }

    /**
     * The request row, subjects included, still hashes to its confirmed requestAccess commitment.
     */
    private function assertRequestAsSigned(string $requestId): void
    {
        $request = $this->anchors->latestCommitmentOf('zrp_request', $requestId, [ChainActions::REQUEST_ACCESS]);
        $row = $this->records->zrpRequest($requestId);
        if ($request === null || $request['status'] !== 'confirmed' || $row === null) {
            throw new ChainEffectException('record_changed', 'The request the chain decided is not the one POTVMS holds.');
        }
        try {
            $recomputed = ChainRecordBuilder::commit($this->builder->zrpRequest($row, (string) $request['salt']))['content_hash'];
        } catch (ChainEncodingException | \RuntimeException) {
            $recomputed = null;
        }
        if ($recomputed !== strtolower((string) $request['content_hash'])) {
            throw new ChainEffectException('record_changed', 'The request, or the people it covers, changed since the officer signed it.');
        }
    }
}
