<?php

declare(strict_types=1);

namespace App\Services\Chain;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\Logger;
use App\Core\RequestContext;
use App\Repositories\ChainAnchorRepository;
use App\Repositories\ChainEventRepository;
use App\Repositories\UserRepository;
use App\Core\AuthUser;
use App\Services\Audit;
use App\Services\Chain\Effects\ChainEffectException;
use App\Services\Chain\Effects\ChainEffectRegistry;

/**
 * Applies CONFIRMED anchors to POTVMS (docs/CHAIN-ARCHITECTURE.md §13 "Who changes what", §16), run by the
 * chain-sync job (App\Jobs\ChainSyncJob) and every worker pass while the layer is on.
 *
 * The indexer only ever moves chain_anchors rows (submitted → confirmed, from the mined receipt and event);
 * it never touches a domain row. This service takes each confirmed anchor with applied_at NULL, in chain order
 * (block, then the event's position), and in ONE transaction: locks it, runs the effect registered for its
 * action (ChainEffects: the domain change through the normal service, with its guard and its audit entry),
 * sets applied_at and writes chain.anchor.apply. So an attestation changes MySQL exactly once, and only once
 * the chain holds it (TC29): never on a posted hash, never on a reverted transaction.
 *
 * Idempotent: a second run finds nothing (applied_at is set in the same transaction), and two runs at once
 * cannot both apply one anchor (the row lock, and the applied_at IS NULL condition). An action with no
 * registered effect is marked applied as it is. The effect runs with the anchor's acting user as the request
 * context's user (its domain audit entries name that person, with the job's channel and address).
 *
 * Failures: ChainEffectException (and a guard's HttpException) are permanent: the anchor stays "confirmed, not
 * applied" with apply_error, never retried. Any other exception is retried after RETRY_SECONDS, at most
 * MAX_APPLY_ATTEMPTS times. Each failure is audited (outcome failed) and logged without its message.
 */
final class ChainSyncService
{
    public const MAX_APPLY_ATTEMPTS = 5;

    /** Seconds before the Nth retry of a failed effect. */
    public const RETRY_SECONDS = [30, 120, 600, 1800];

    public function __construct(
        private readonly Database $db,
        private readonly ChainAnchorRepository $anchors,
        private readonly ChainEventRepository $events,
        private readonly ChainEffectRegistry $effects,
        private readonly UserRepository $users,
        private readonly RequestContext $context,
        private readonly Audit $audit,
        private readonly Logger $logger,
    ) {
    }

    /**
     * @return array{applied: int, unchanged: int, retrying: int, failed: int}
     */
    public function run(int $limit = 100): array
    {
        $counts = ['applied' => 0, 'unchanged' => 0, 'retrying' => 0, 'failed' => 0];
        foreach ($this->anchors->dueForApply($limit) as $candidate) {
            $counts[$this->applyOne($candidate)]++;
        }

        return $counts;
    }

    /**
     * Applies one confirmed anchor. Returns applied (its effect ran, or it has none), unchanged (someone else
     * applied it meanwhile), retrying or failed.
     *
     * @param array<string, mixed> $candidate the chain_anchors row as dueForApply() returned it
     */
    public function applyOne(array $candidate): string
    {
        $id = (string) $candidate['id'];
        try {
            return $this->db->transaction(function () use ($id): string {
                $anchor = $this->anchors->lockForApply($id);
                if ($anchor === null) {
                    return 'unchanged';
                }
                $event = $anchor['event_id'] === null ? null : $this->events->find((int) $anchor['event_id']);
                $effect = $this->effects->for((string) $anchor['action']);
                if ($effect !== null) {
                    $this->asActor($anchor, fn () => $effect->apply($anchor, $event ?? []));
                }
                $this->anchors->markApplied($id);
                $this->audit->record('chain.anchor.apply', 'chain_anchor', $id, context: [
                    'action' => (string) $anchor['action'],
                    'record_type' => (string) $anchor['record_type'],
                    'record_id' => (string) $anchor['record_id'],
                    'effect' => $effect === null ? null : (new \ReflectionClass($effect))->getShortName(),
                    'tx_hash' => $anchor['tx_hash'],
                    'block_number' => $anchor['block_number'] === null ? null : (int) $anchor['block_number'],
                ]);

                return 'applied';
            });
        } catch (ChainEffectException | HttpException $e) {
            $reason = $e instanceof ChainEffectException ? $e->reason : 'forbidden';

            return $this->failed($candidate, $reason, null, $e);
        } catch (\Throwable $e) {
            $attempts = (int) ($candidate['apply_attempts'] ?? 0) + 1;
            $retry = $attempts >= self::MAX_APPLY_ATTEMPTS ? null : self::RETRY_SECONDS[min($attempts - 1, count(self::RETRY_SECONDS) - 1)];

            return $this->failed($candidate, 'effect_error', $retry, $e);
        }
    }

    /**
     * Runs $work with the anchor's acting user as the context's user (restored afterwards).
     *
     * @param array<string, mixed> $anchor
     */
    private function asActor(array $anchor, callable $work): void
    {
        $saved = $this->context->user();
        $actor = null;
        if (is_string($anchor['actor_user_id'] ?? null)) {
            $row = $this->users->findAuthRow((string) $anchor['actor_user_id']);
            $actor = $row === null ? null : AuthUser::fromRow($row);
        }
        $this->context->setUser($actor);
        try {
            $work();
        } finally {
            $this->context->setUser($saved);
        }
    }

    /**
     * @param array<string, mixed> $candidate
     */
    private function failed(array $candidate, string $reason, ?int $retryInSeconds, \Throwable $e): string
    {
        $reason = preg_match('/^[a-z_][a-z0-9_]{0,63}$/D', $reason) === 1 ? $reason : 'effect_error';
        $this->logger->error('Chain effect failed', [
            'anchor' => (string) $candidate['id'],
            'action' => (string) $candidate['action'],
            'reason' => $reason,
            'exception' => $e::class,
            'at' => basename($e->getFile()) . ':' . $e->getLine(),
        ]);
        $this->db->transaction(function () use ($candidate, $reason, $retryInSeconds): void {
            if ($this->anchors->recordApplyFailure((string) $candidate['id'], $reason, $retryInSeconds) === 1) {
                $this->audit->record('chain.anchor.apply', 'chain_anchor', (string) $candidate['id'], Audit::OUTCOME_FAILED, context: [
                    'action' => (string) $candidate['action'],
                    'error' => $reason,
                    'retry' => $retryInSeconds !== null,
                ]);
            }
        });

        return $retryInSeconds === null ? 'failed' : 'retrying';
    }
}
