<?php

declare(strict_types=1);

namespace App\Services\Chain;

use App\Core\Config;
use App\Core\Database;
use App\Repositories\AuditMerkleRepository;
use App\Repositories\ChainAccountRepository;
use App\Repositories\ChainAnchorRepository;
use App\Repositories\ChainRecordRepository;
use App\Services\Audit;

/**
 * The anchor-chain job's work (App\Jobs\AnchorChainJob; docs/CHAIN-ARCHITECTURE.md §7, §15 F2, §16): Path B
 * (system-signed) anchors leave the queue here, through the bridge.
 *
 * run() does, in order:
 *  1. the next audit Merkle batch (scheduleAuditBatch): at most one batch anchor unsettled at a time, batches
 *     a reset chain has not anchored yet re-anchored first (in seq order, where the chain's AuditAnchor.nextSeq
 *     says), and a new batch at most every config('chain.audit_batch_seconds');
 *  2. every due Path B anchor (submitDue), each handled by the §15 F2 order when the bridge refuses:
 *       mayBeMined()    → submitted with that hash; the indexer settles it, and requeues it if the node never
 *                         saw it; it is never sent again as a new transaction
 *       isTransient()   → stays pending, next attempt after a back-off (BACKOFF_SECONDS); a bridge that does not
 *                         answer at all is transient too, and the rest of this run's anchors wait with it
 *       ahead of the chain's clock → stays pending too ('chain_clock_behind'): a certificate issue refused with
 *                         InvalidValidity while its issuedAt is later than the latest block's timestamp. The
 *                         bridge's preflight runs on the latest block, which a live chain replaces within
 *                         seconds (an idle development chain: its guard mines one on the next simulation), so
 *                         the issue succeeds on a later attempt; it is never a permanent failure (E2E finding)
 *       behind the tenancy's renewal → stays pending too ('tenancy_term_behind', §18): a certificate issue refused
 *                         with CertificateOutlivesTenancy while its tenancy's renewal, saved in MySQL first, is not
 *                         on chain yet; when the renewal is applied, failed issues are queued again
 *                         (CertificateAnchoring::requeueAfterRenewal)
 *       isAlreadyDone() → the chain is asked (AnchorReconciler; audit batches: AuditBatchService) and the landed
 *                         transaction recorded as submitted, or the anchor failed with why
 *       anything else   → failed with the decoded revert name or the bridge's code
 *
 * Writes about one record key go out in the order they were made (an earlier unsettled Path B anchor of the
 * same key defers the later one), so a revocation never overtakes its issue. Anchors prepared for another
 * chain instance (a reset since) are closed as failed 'stale_chain'. Nothing here reaches a domain row:
 * ChainSyncService applies confirmed anchors.
 */
final class AnchorQueueService
{
    /** Seconds before the Nth retry of a transient failure (the last value repeats). */
    public const BACKOFF_SECONDS = [15, 30, 60, 120, 300, 600, 1800, 3600];

    /** How long an anchor waits for an earlier write about the same record before it is looked at again. */
    public const DEFER_SECONDS = 15;

    /** Revert names that mean "already on chain" for one action, beyond ChainBridgeException::ALREADY_DONE_REVERTS. */
    public const ALREADY_DONE_BY_ACTION = [
        ChainActions::REVOKE_CERTIFICATE => ['CertificateNotValid'],
        ChainActions::REVOKE_ROLE => ['NoRoleAssigned'],
    ];

    /** Actions whose issuedAt the contract checks against block.timestamp (InvalidValidity when it is later). */
    private const CLOCK_BOUND_ACTIONS = [ChainActions::ISSUE_CERTIFICATE, ChainActions::IMPORT_CERTIFICATE];

    /** Actions sent through the bridge's generic allow-listed /call endpoint. */
    private const CALL_ACTIONS = [
        ChainActions::COMMIT_INSTITUTION, ChainActions::SEAL_IMPORTS, ChainActions::IMPORT_PROPERTY,
        ChainActions::IMPORT_TENANCY, ChainActions::IMPORT_CERTIFICATE, ChainActions::EXPIRE_ACCESS,
    ];

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        private readonly ChainClients $clients,
        private readonly ChainAnchorRepository $anchors,
        private readonly ChainAccountRepository $accounts,
        private readonly AuditMerkleRepository $merkle,
        private readonly AuditBatchService $batches,
        private readonly AnchorReconciler $reconciler,
        private readonly Audit $audit,
        private readonly ChainRecordRepository $records,
        private readonly ChainRecordFacts $facts,
    ) {
    }

    /**
     * @return array{batch: string, submitted: int, rescheduled: int, deferred: int, failed: int, reconciled: int}
     */
    public function run(ChainDeployment $deployment, int $limit = 50): array
    {
        return ['batch' => $this->scheduleAuditBatch($deployment)] + $this->submitDue($deployment, $limit);
    }

    /**
     * Queues the next audit batch anchor, when one is due. Returns what happened (a fixed word for the summary):
     * waiting (a batch is still settling), reanchor, built, nothing (every audit row is in a batch), interval,
     * chain_unreachable, seq_mismatch (this chain and the database disagree), voided_gap.
     */
    public function scheduleAuditBatch(ChainDeployment $deployment): string
    {
        $unsettled = $this->anchors->unsettledOf(ChainActions::ANCHOR_AUDIT_BATCH, $deployment->genesisHash());
        if ($unsettled !== []) {
            // One built by bridge-check (or with queue: false) that nobody sent: this job takes it over.
            foreach ($unsettled as $anchor) {
                if ($anchor['status'] === 'pending' && $anchor['next_attempt_at'] === null) {
                    $this->anchors->scheduleNow((string) $anchor['id']);
                }
            }

            return 'waiting';
        }
        try {
            $next = (int) $this->clients->reader()->view($deployment, 'AuditAnchor', 'nextSeq')[0];
        } catch (ChainUnavailableException | ChainRpcException) {
            return 'chain_unreachable';
        }
        $batch = $this->merkle->batchStartingAt($next);
        if ($batch !== null) {
            if ($batch['status'] === 'voided') {
                return 'voided_gap';
            }
            $this->batches->anchorExisting($deployment, $batch, true);

            return 'reanchor';
        }
        if ($this->merkle->lastSeq() + 1 !== $next) {
            return 'seq_mismatch';
        }
        $since = $this->merkle->secondsSinceLastBuild();
        if ($since !== null && $since < (int) $this->config->get('chain.audit_batch_seconds', 300)) {
            return 'interval';
        }
        $max = max(1, min(AuditBatchService::MAX_BATCH_SIZE, (int) $this->config->get('chain.audit_batch_max', 2000)));

        return $this->batches->buildNext($deployment, $max, true) === null ? 'nothing' : 'built';
    }

    /**
     * Sends every due Path B anchor (at most $limit) through the bridge.
     *
     * @return array{submitted: int, rescheduled: int, deferred: int, failed: int, reconciled: int}
     */
    public function submitDue(ChainDeployment $deployment, int $limit = 50): array
    {
        $counts = ['submitted' => 0, 'rescheduled' => 0, 'deferred' => 0, 'failed' => 0, 'reconciled' => 0];
        $bridgeDown = null;
        foreach ($this->anchors->dueForSubmission($limit) as $anchor) {
            $id = (string) $anchor['id'];
            if ($anchor['genesis_hash'] !== null && strtolower((string) $anchor['genesis_hash']) !== $deployment->genesisHash()) {
                $counts['failed'] += $this->fail($anchor, 'stale_chain');
                continue;
            }
            if ($this->anchors->hasEarlierUnsettled($anchor)) {
                $counts['deferred'] += $this->anchors->deferBy($id, self::DEFER_SECONDS);
                continue;
            }
            if ($bridgeDown !== null) {
                $counts['rescheduled'] += $this->anchors->reschedule($id, self::backoff((int) $anchor['attempts']), $bridgeDown);
                continue;
            }
            try {
                $sent = $this->send($deployment, $anchor);
            } catch (ChainBridgeException $e) {
                $counts[$this->bridgeFailure($deployment, $anchor, $e)]++;
                if ($e->isTransient()) {
                    $bridgeDown = self::transientCode($e); // the chain is down or paused: the rest wait too
                }
                continue;
            } catch (ChainUnavailableException) {
                $bridgeDown = 'bridge_unavailable';
                $counts['rescheduled'] += $this->anchors->reschedule($id, self::backoff((int) $anchor['attempts']), $bridgeDown);
                continue;
            } catch (AnchorRefusedException $e) {
                $counts['failed'] += $this->fail($anchor, $e->reason);
                continue;
            }
            $from = is_string($sent['from'] ?? null) && Abi::isAddress($sent['from']) ? $sent['from'] : null;
            $counts['submitted'] += $this->recordSubmitted($deployment, $anchor, (string) $sent['txHash'], $from) ? 1 : 0;
        }

        return $counts;
    }

    /**
     * One anchor's bridge call, with the arguments decoded from the calldata PHP recorded (so the bridge sends
     * exactly the anchored call; the indexer then compares the mined input byte for byte).
     *
     * @param array<string, mixed> $anchor
     * @return array<string, mixed> the bridge's answer ({txHash, from, …})
     */
    private function send(ChainDeployment $deployment, array $anchor): array
    {
        $bridge = $this->clients->bridge();
        $action = (string) $anchor['action'];
        $contract = (string) $anchor['contract_name'];
        $function = (string) $anchor['function_name'];
        $args = Abi::decodeFunctionCall($deployment->function($contract, $function), (string) $anchor['calldata']);

        return match (true) {
            $action === ChainActions::ANCHOR_AUDIT_BATCH => $bridge->anchorBatch(
                (string) $args['root'],
                (int) $args['fromSeq'],
                (int) $args['toSeq'],
                (int) $args['count'],
            ),
            $action === ChainActions::ISSUE_CERTIFICATE => $bridge->issueCertificate(
                (string) $args['key'],
                (string) $args['tenancyKey'],
                (string) $args['contentHash'],
                (int) $args['issuedAt'],
                (int) $args['expiresAt'],
            ),
            $action === ChainActions::REVOKE_CERTIFICATE => $bridge->revokeCertificate((string) $args['key'], (int) $args['reasonCode']),
            $action === ChainActions::GRANT_ROLE => $this->grant($anchor, $args, $bridge),
            $action === ChainActions::REVOKE_ROLE => $bridge->revokeRole((string) $args['account']),
            in_array($action, self::CALL_ACTIONS, true) => $bridge->call($contract, $function, array_values($args)),
            default => throw new AnchorRefusedException('unsupported'),
        };
    }

    /**
     * A role grant carries the wallet's own signed binding (§15 F1), from the binding the anchor was made for.
     *
     * @param array<string, mixed> $anchor
     * @param array<array-key, mixed> $args
     * @return array<string, mixed>
     */
    private function grant(array $anchor, array $args, ChainBridgeClient $bridge): array
    {
        $binding = $this->accounts->findByAddress((string) $args['account']);
        $actor = $anchor['actor_user_id'] ?? null;
        if ($binding === null || ($actor !== null && $binding['user_id'] !== $actor)) {
            throw new AnchorRefusedException('binding_changed');
        }
        if (!is_string($binding['binding_message']) || !is_string($binding['signature_proof'])) {
            throw new AnchorRefusedException('binding_missing');
        }

        return $bridge->grantRole(
            (string) $args['account'],
            (int) $args['role'],
            (string) $args['institutionKey'],
            (int) $args['accessLevel'],
            $binding['binding_message'],
            $binding['signature_proof'],
        );
    }

    /**
     * The §15 F2 order. Returns the counts key the anchor lands in.
     *
     * @param array<string, mixed> $anchor
     */
    private function bridgeFailure(ChainDeployment $deployment, array $anchor, ChainBridgeException $e): string
    {
        $id = (string) $anchor['id'];
        $action = (string) $anchor['action'];
        if ($action === ChainActions::ANCHOR_AUDIT_BATCH) {
            $batch = $this->merkle->batch((string) $anchor['record_id']);
            if ($batch === null) {
                return $this->fail($anchor, 'batch_missing') === 1 ? 'failed' : 'rescheduled';
            }
            $outcome = $this->batches->recordBridgeFailure($id, $batch, $e, $deployment, $this->clients->reader());

            return match ($outcome) {
                AuditBatchService::OUTCOME_SUBMITTED => 'submitted',
                AuditBatchService::OUTCOME_ALREADY_ANCHORED => 'reconciled',
                AuditBatchService::OUTCOME_FAILED => 'failed',
                default => $this->anchors->reschedule($id, self::backoff((int) $anchor['attempts']), self::transientCode($e)) === 1
                    ? 'rescheduled' : 'deferred',
            };
        }
        // 1. The transaction may be on its way: record it, never resend it.
        if ($e->mayBeMined()) {
            return $this->recordSubmitted($deployment, $anchor, (string) $e->txHash, $e->from) ? 'submitted' : 'deferred';
        }
        // 2. Nothing was sent: try again later. The same when the call is only ahead of the chain's clock.
        if ($e->isTransient()) {
            $this->anchors->reschedule($id, self::backoff((int) $anchor['attempts']), self::transientCode($e));

            return 'rescheduled';
        }
        if ($this->aheadOfChainClock($deployment, $anchor, $e)) {
            $this->anchors->reschedule($id, self::backoff((int) $anchor['attempts']), 'chain_clock_behind');

            return 'rescheduled';
        }
        if ($this->tenancyTermBehind($anchor, $e)) {
            $this->anchors->reschedule($id, self::backoff((int) $anchor['attempts']), 'tenancy_term_behind');

            return 'rescheduled';
        }
        // 3. Already on chain: find the transaction that did it before calling anything failed.
        $alreadyDone = $e->isAlreadyDone()
            || ($e->errorCode === 'CONTRACT_REVERT' && in_array($e->revertName, self::ALREADY_DONE_BY_ACTION[$action] ?? [], true));
        if ($alreadyDone) {
            $found = $this->reconciler->reconcile($anchor, (string) $e->revertName, $deployment, $this->clients->reader());
            if ($found['outcome'] === 'submitted') {
                return $this->recordSubmitted($deployment, $anchor, (string) $found['tx_hash'], $found['from'] ?? null) ? 'reconciled' : 'deferred';
            }
            if ($found['outcome'] === 'pending') {
                $this->anchors->reschedule($id, self::backoff((int) $anchor['attempts']), 'reconcile_pending');

                return 'rescheduled';
            }

            return $this->fail($anchor, (string) ($found['code'] ?? $e->revertName)) === 1 ? 'failed' : 'deferred';
        }

        // 4. Anything else is a permanent failure of this anchor.
        return $this->fail($anchor, $e->revertName ?? strtolower($e->errorCode)) === 1 ? 'failed' : 'deferred';
    }

    /**
     * Whether a refused certificate issue (or import) is only ahead of the chain's clock: InvalidValidity while
     * its issuedAt is later than the latest block's timestamp. The contract's other InvalidValidity cases (an
     * expiry already past, an expiry not after the issue) are permanent and stay failures. When the chain cannot
     * be read the answer is no: the refusal stands as the bridge gave it.
     *
     * @param array<string, mixed> $anchor
     */
    private function aheadOfChainClock(ChainDeployment $deployment, array $anchor, ChainBridgeException $e): bool
    {
        if ($e->revertName !== 'InvalidValidity' || !in_array((string) $anchor['action'], self::CLOCK_BOUND_ACTIONS, true)) {
            return false;
        }
        try {
            $args = Abi::decodeFunctionCall(
                $deployment->function((string) $anchor['contract_name'], (string) $anchor['function_name']),
                (string) $anchor['calldata'],
            );
            $issuedAt = (int) ($args['issuedAt'] ?? 0);
            $latest = $this->clients->reader()->block('latest');
        } catch (\Throwable) {
            return false;
        }
        $timestamp = is_string($latest['timestamp'] ?? null) ? (int) hexdec((string) $latest['timestamp']) : null;
        $expiresAt = (int) ($args['expiresAt'] ?? 0);

        return $timestamp !== null && $issuedAt > $timestamp && ($expiresAt === 0 || $expiresAt > $issuedAt);
    }

    /**
     * Whether a refused certificate issue only runs past the term the chain holds for its tenancy because the chain
     * is behind MySQL (CHAIN-ARCHITECTURE.md §18): CertificateOutlivesTenancy while the tenancy as stored no longer
     * matches its confirmed commitment (a renewal saved first and not re-committed yet) or a renewal is on its way
     * to the chain. The issue then waits ('tenancy_term_behind', with back-off) instead of failing for good; once
     * the renewal is on chain the next attempt goes through. Otherwise the refusal stands.
     *
     * @param array<string, mixed> $anchor
     */
    private function tenancyTermBehind(array $anchor, ChainBridgeException $e): bool
    {
        if ($e->revertName !== 'CertificateOutlivesTenancy' || (string) $anchor['action'] !== ChainActions::ISSUE_CERTIFICATE) {
            return false;
        }
        $tenancyId = $this->records->certificate((string) $anchor['record_id'])['tenancy_id'] ?? null;
        if (!is_string($tenancyId)) {
            return false;
        }
        $tenancy = $this->facts->tenancy($tenancyId);

        return $tenancy['matches'] === false || ($tenancy['in_flight'][ChainActions::RENEW_TENANCY] ?? null) !== null;
    }

    /**
     * pending → submitted with the bridge's hash and signer (Path B: the indexer checks the sender against it).
     *
     * @param array<string, mixed> $anchor
     */
    private function recordSubmitted(ChainDeployment $deployment, array $anchor, string $txHash, ?string $from): bool
    {
        if (!Abi::isBytes32($txHash)) {
            return false;
        }
        $txHash = strtolower($txHash);

        return $this->db->transaction(function () use ($deployment, $anchor, $txHash, $from): bool {
            $this->anchors->releaseTxHashFromOtherChains($txHash, $deployment->genesisHash());
            // The bridge's own transaction: a user-signed (Path A) anchor holding its hash can only have been given it
            // by a post-back (the review's transaction-hash squatting; post-backs are verified since §18). That claim
            // is released, audited, and never costs the system anchor its transaction.
            $released = $this->anchors->releaseTxHashFromUnconfirmedPathA($txHash, (string) $anchor['id']);
            foreach ($released as $squatter) {
                $this->audit->record('chain.anchor.release', 'chain_anchor', $squatter, Audit::OUTCOME_DENIED, context: [
                    'reason' => 'tx_released',
                    'tx_hash' => $txHash,
                    'holder_of' => (string) $anchor['id'],
                ]);
            }
            $holder = $this->anchors->findByTxHash($txHash);
            if ($holder !== null && $holder['id'] !== $anchor['id']) {
                $this->fail($anchor, 'already_anchored');

                return false;
            }
            $id = (string) $anchor['id'];
            $changed = $this->anchors->markSubmitted($id, $txHash, $from, $deployment->chainId(), $deployment->genesisHash()) === 1;
            if ($changed) {
                $this->audit->record('chain.anchor.submit', 'chain_anchor', (string) $anchor['id'], context: [
                    'action' => (string) $anchor['action'],
                    'path' => 'B',
                    'tx_hash' => $txHash,
                    'chain_id' => $deployment->chainId(),
                ]);
            }

            return $changed;
        });
    }

    /**
     * pending → failed with a fixed code or a decoded revert name (never free text), audited.
     *
     * @param array<string, mixed> $anchor
     * @return int 1 when the anchor changed
     */
    private function fail(array $anchor, string $code): int
    {
        $code = preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/D', $code) === 1 ? $code : 'bridge_failed';

        return $this->db->transaction(function () use ($anchor, $code): int {
            $changed = $this->anchors->markFailed((string) $anchor['id'], $code);
            if ($changed === 1) {
                $this->audit->record('chain.anchor.submit', 'chain_anchor', (string) $anchor['id'], Audit::OUTCOME_FAILED, context: [
                    'action' => (string) $anchor['action'],
                    'path' => (string) $anchor['signing_path'],
                    'error' => $code,
                ]);
            }

            return $changed;
        });
    }

    public static function backoff(int $attempts): int
    {
        return self::BACKOFF_SECONDS[min(max(0, $attempts), count(self::BACKOFF_SECONDS) - 1)];
    }

    private static function transientCode(ChainBridgeException $e): string
    {
        return $e->revertName === 'Paused' ? 'Paused' : 'bridge_unavailable';
    }
}
