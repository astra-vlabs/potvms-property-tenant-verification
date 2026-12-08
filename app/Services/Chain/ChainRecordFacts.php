<?php

declare(strict_types=1);

namespace App\Services\Chain;

use App\Repositories\ChainAccountRepository;
use App\Repositories\ChainRecordRepository;
use App\Repositories\ChainRecordStateRepository;

/**
 * What the chain holds about a property or a tenancy, as POTVMS knows it from its anchors (chain-tenancy;
 * docs/CHAIN-ARCHITECTURE.md §5.2, §5.3, §12, §16). Read-only: pages, services and effects ask it where a
 * record stands on chain; nothing here calls the node (the indexer's confirmations are the source, §13).
 *
 *   $facts->property($id)   ['stage' => none|anchoring|anchored|changed|endorsing|endorsed|endorsed_changed,
 *                            'manager' => the wallet the contract holds as manager, …]
 *   $facts->tenancy($id)    ['stage' => none|proposed|active|rejected|ended, 'two_party' => bool, …]
 *
 * "Confirmed" always means the indexer saw the event in a mined block (never a posted hash, TC29). A step "in
 * flight" is an anchor that is pending (prepared, not sent) or submitted (sent, not settled). `matches` says
 * whether the row as stored now still hashes to the commitment the chain holds (recomputed with that
 * commitment's salt): false after a legitimate edit that is not re-committed yet, or after tampering; null when
 * nothing is committed. Status fields are never part of a commitment (§4).
 *
 * Every summary carries keys, hashes, block numbers, codes and pseudonymous addresses only, never personal data.
 */
final class ChainRecordFacts
{
    /** Actions that put a property's content on chain. */
    public const PROPERTY_COMMITS = [ChainActions::ANCHOR_PROPERTY, ChainActions::IMPORT_PROPERTY, ChainActions::RECOMMIT_PROPERTY];

    /** Actions that put a tenancy's content on chain. */
    public const TENANCY_COMMITS = [ChainActions::PROPOSE_TENANCY, ChainActions::IMPORT_TENANCY, ChainActions::RENEW_TENANCY];

    /** Every Path A tenancy step a person signs. */
    public const TENANCY_STEPS = [
        ChainActions::PROPOSE_TENANCY, ChainActions::CONFIRM_TENANCY, ChainActions::REJECT_TENANCY,
        ChainActions::END_TENANCY, ChainActions::RENEW_TENANCY,
    ];

    private const IN_FLIGHT = ['pending', 'submitted'];

    public function __construct(
        private readonly ChainMode $mode,
        private readonly ChainRecordStateRepository $state,
        private readonly ChainRecordRepository $records,
        private readonly ChainRecordBuilder $builder,
        private readonly ChainAccountRepository $accounts,
    ) {
    }

    public function enabled(): bool
    {
        return $this->mode->enabled();
    }

    // ------------------------------------------------------------------ properties

    /**
     * @return array<string, mixed>
     */
    public function property(string $propertyId): array
    {
        return $this->properties([$propertyId])[$propertyId];
    }

    /**
     * @param list<string> $propertyIds
     * @return array<string, array<string, mixed>> property id => facts
     */
    public function properties(array $propertyIds): array
    {
        $anchors = $this->state->anchorsFor('property', $propertyIds);
        $args = $this->state->eventArgs(self::eventIds($anchors, [
            ChainActions::ANCHOR_PROPERTY, ChainActions::IMPORT_PROPERTY, ChainActions::RECOMMIT_PROPERTY, ChainActions::TRANSFER_MANAGEMENT,
        ]));
        $out = [];
        foreach ($propertyIds as $id) {
            $out[$id] = $this->propertyFacts($id, $anchors[$id] ?? [], $args);
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $anchors oldest first
     * @param array<int, array<string, mixed>> $args
     * @return array<string, mixed>
     */
    private function propertyFacts(string $id, array $anchors, array $args): array
    {
        $commit = self::latest($anchors, self::PROPERTY_COMMITS, ['confirmed']);
        $committing = self::after($commit, self::latest($anchors, [ChainActions::ANCHOR_PROPERTY, ChainActions::RECOMMIT_PROPERTY], self::IN_FLIGHT));
        $endorsement = self::latest($anchors, [ChainActions::ENDORSE_PROPERTY], ['confirmed']);
        $endorsing = self::after($endorsement, self::latest($anchors, [ChainActions::ENDORSE_PROPERTY], self::IN_FLIGHT));
        $imported = self::latest($anchors, [ChainActions::IMPORT_PROPERTY], ['confirmed']);

        // Endorsed on chain: the council endorsed it, or it was imported as endorsed; an (admin) re-commit that
        // reset the endorsement since returns it to "not endorsed".
        $endorsedAt = null;
        // In the order the chain applied them (block, then log), never by when they were prepared: an endorsement and
        // a re-commit prepared in the same second must not swap.
        $confirmed = array_values(array_filter($anchors, static fn (array $a): bool => $a['status'] === 'confirmed'));
        usort($confirmed, static fn (array $a, array $b): int => [(int) ($a['block_number'] ?? 0), (int) ($a['event_id'] ?? 0)]
            <=> [(int) ($b['block_number'] ?? 0), (int) ($b['event_id'] ?? 0)]);
        foreach ($confirmed as $anchor) {
            $eventArgs = $args[(int) ($anchor['event_id'] ?? 0)] ?? [];
            if (
                $anchor['action'] === ChainActions::ENDORSE_PROPERTY
                || ($anchor['action'] === ChainActions::IMPORT_PROPERTY && ($eventArgs['endorsed'] ?? false) === true)
            ) {
                $endorsedAt = $anchor;
            } elseif ($anchor['action'] === ChainActions::RECOMMIT_PROPERTY && ($eventArgs['endorsementReset'] ?? false) === true) {
                $endorsedAt = null;
            }
        }
        $matches = $commit === null ? null : $this->matches('property', $id, $commit);
        $endorsed = $endorsedAt !== null;

        // The manager the contract holds (the only wallet it lets propose tenancies): the anchoring landlord, the
        // imported manager, or the latest management transfer, as the indexed events name them (§18).
        $managing = self::latest(
            $anchors,
            [ChainActions::ANCHOR_PROPERTY, ChainActions::IMPORT_PROPERTY, ChainActions::TRANSFER_MANAGEMENT],
            ['confirmed'],
        );
        $manager = null;
        if ($managing !== null) {
            $managingArgs = $args[(int) ($managing['event_id'] ?? 0)] ?? [];
            $named = $managingArgs[$managing['action'] === ChainActions::TRANSFER_MANAGEMENT ? 'newManager' : 'manager'] ?? null;
            $manager = is_string($named) && strtolower($named) !== AnchorCalls::ZERO_ADDRESS ? strtolower($named) : null;
            // anchorProperty makes its sender the manager: the wallet the indexer checked the transaction came from.
            if ($manager === null && $managing['action'] === ChainActions::ANCHOR_PROPERTY && is_string($managing['signer_address'] ?? null)) {
                $manager = strtolower((string) $managing['signer_address']);
            }
        }
        $transferring = self::after($managing, self::latest($anchors, [ChainActions::TRANSFER_MANAGEMENT], self::IN_FLIGHT));

        $stage = match (true) {
            $commit === null => $committing !== null ? 'anchoring' : 'none',
            $endorsed => $matches === false ? 'endorsed_changed' : 'endorsed',
            $matches === false => 'changed',
            $endorsing !== null => 'endorsing',
            default => 'anchored',
        };

        return [
            'record_type' => 'property',
            'key' => ChainKeys::propertyKey($id),
            'stage' => $stage,
            'anchored' => $commit !== null,
            'imported' => $imported !== null,
            'commit' => $commit === null ? null : self::summary($commit),
            'first' => ($first = self::first($anchors, self::PROPERTY_COMMITS, ['confirmed'])) === null ? null : self::summary($first),
            'committing' => $committing === null ? null : self::summary($committing),
            'matches' => $matches,
            'endorsed' => $endorsed,
            'endorsement' => $endorsedAt === null ? null : self::summary($endorsedAt),
            'endorsing' => $endorsing === null ? null : self::summary($endorsing),
            'ready_to_endorse' => $commit !== null && $matches === true && !$endorsed && $committing === null,
            'manager' => $manager,
            'transferring' => $transferring === null ? null : self::summary($transferring),
        ];
    }

    // ------------------------------------------------------------------ tenancies

    /**
     * @return array<string, mixed>
     */
    public function tenancy(string $tenancyId): array
    {
        $anchors = $this->state->anchorsFor('tenancy', [$tenancyId])[$tenancyId] ?? [];
        $args = $this->state->eventArgs(self::eventIds([$anchors], [ChainActions::IMPORT_TENANCY, ChainActions::END_TENANCY]));

        $proposal = self::latest($anchors, [ChainActions::PROPOSE_TENANCY], ['confirmed']);
        $confirmation = self::latest($anchors, [ChainActions::CONFIRM_TENANCY], ['confirmed']);
        $rejection = self::latest($anchors, [ChainActions::REJECT_TENANCY], ['confirmed']);
        $end = self::latest($anchors, [ChainActions::END_TENANCY], ['confirmed']);
        $import = self::latest($anchors, [ChainActions::IMPORT_TENANCY], ['confirmed']);
        $renewal = self::latest($anchors, [ChainActions::RENEW_TENANCY], ['confirmed']);
        $commit = self::latest($anchors, self::TENANCY_COMMITS, ['confirmed']);
        $importArgs = $import === null ? [] : ($args[(int) ($import['event_id'] ?? 0)] ?? []);
        $importEnded = $import !== null && (string) ($importArgs['endedAt'] ?? '0') !== '0';

        $stage = match (true) {
            $end !== null || $importEnded => 'ended',
            $confirmation !== null || $import !== null => 'active',
            $rejection !== null => 'rejected',
            $proposal !== null => 'proposed',
            default => 'none',
        };
        $inFlight = [];
        foreach (self::TENANCY_STEPS as $action) {
            $latest = self::latest($anchors, [$action], self::IN_FLIGHT);
            $settled = self::latest($anchors, [$action], ['confirmed']);
            $inFlight[$action] = ($live = self::after($settled, $latest)) === null ? null : self::summary($live);
        }

        return [
            'record_type' => 'tenancy',
            'key' => ChainKeys::tenancyKey($tenancyId),
            'stage' => $stage,
            'on_chain' => $stage !== 'none',
            'active' => $stage === 'active',
            'imported' => $import !== null,
            'two_party' => $confirmation !== null,
            'proposal' => $proposal === null ? null : self::summary($proposal),
            'confirmation' => $confirmation === null ? null : self::summary($confirmation),
            'rejection' => $rejection === null ? null : self::summary($rejection),
            'end' => $end === null ? null : self::summary($end) + ['args' => $args[(int) ($end['event_id'] ?? 0)] ?? []],
            'import' => $import === null ? null : self::summary($import) + ['ended' => $importEnded],
            'renewal' => $renewal === null ? null : self::summary($renewal),
            'commit' => $commit === null ? null : self::summary($commit),
            'matches' => $commit === null ? null : $this->matches('tenancy', $tenancyId, $commit),
            'in_flight' => $inFlight,
            // A transaction is out for one of these steps: MySQL must wait for the chain before acting alone.
            'sent' => array_values(array_filter($inFlight, static fn (?array $a): bool => $a !== null && $a['tx_hash'] !== null)),
        ];
    }

    // ------------------------------------------------------------------ wallets

    /**
     * A user's linked wallet as a chain step needs it: state 'unbound' (no wallet), 'role_pending' (linked, its
     * role not on chain yet) or 'ready' (it holds $role on chain; any role when $role is null), or 'wrong_role'.
     *
     * @return array{state: string, address: string|null, role: int|null, source: string|null}
     */
    public function wallet(?string $userId, ?int $role = null): array
    {
        $binding = $userId === null ? null : $this->accounts->findByUser($userId);
        if ($binding === null) {
            return ['state' => 'unbound', 'address' => null, 'role' => null, 'source' => null];
        }
        $held = $binding['chain_role'] === null ? null : (int) $binding['chain_role'];
        $state = match (true) {
            $held === null => 'role_pending',
            $role !== null && $held !== $role => 'wrong_role',
            default => 'ready',
        };

        return ['state' => $state, 'address' => strtolower((string) $binding['address']), 'role' => $held, 'source' => (string) $binding['source']];
    }

    // ------------------------------------------------------------------ the viewer's own step

    /**
     * The step a user should see for a record: their newest Path A anchor of one of $actions that is still
     * going somewhere (prepared, sent, confirmed and not applied yet, or failed in a way a new transaction can
     * fix). Null when there is none, or when the newest one is done (applied) or can never be sent again
     * (superseded, a reset chain): the page then offers to prepare the step afresh.
     *
     * @param list<string> $actions
     * @return array<string, mixed>|null a summary()
     */
    public function viewerStep(string $recordType, string $recordId, array $actions, string $userId): ?array
    {
        $best = null;
        $bestKey = null;
        foreach ($this->state->anchorsFor($recordType, [$recordId])[$recordId] ?? [] as $anchor) {
            if (!in_array($anchor['action'], $actions, true) || $anchor['actor_user_id'] !== $userId || $anchor['signing_path'] !== 'A') {
                continue;
            }
            $rank = match (true) {
                in_array($anchor['status'], self::IN_FLIGHT, true) => 3,
                $anchor['status'] === 'confirmed' => 2,
                AnchorLifecycleService::isRetryable($anchor) => 1,
                default => 0,
            };
            $key = [(string) $anchor['created_at'], $rank];
            if ($bestKey === null || $key >= $bestKey) {
                [$best, $bestKey] = [$anchor, $key];
            }
        }
        if ($best === null || $bestKey[1] === 0 || ($bestKey[1] === 2 && $best['applied_at'] !== null)) {
            return null;
        }

        return self::summary($best);
    }

    // ------------------------------------------------------------------ helpers

    /**
     * One anchor as the pages and services see it: identifiers, hashes, block, codes (never calldata or the
     * canonical JSON).
     *
     * @param array<string, mixed> $a a chain_anchors row
     * @return array<string, mixed>
     */
    public static function summary(array $a): array
    {
        $lower = static fn (mixed $v): ?string => $v === null ? null : strtolower((string) $v);

        return [
            'id' => (string) $a['id'],
            'action' => (string) $a['action'],
            'status' => (string) $a['status'],
            'stage' => AnchorLifecycleService::stageOf($a),
            'retryable' => AnchorLifecycleService::isRetryable($a),
            'record_key' => $lower($a['record_key']),
            'content_hash' => $lower($a['content_hash'] ?? null),
            'digest' => $lower($a['expected_digest'] ?? null),
            'signer' => $lower($a['signer_address'] ?? null),
            'actor_user_id' => $a['actor_user_id'] === null ? null : (string) $a['actor_user_id'],
            'path' => (string) $a['signing_path'],
            'tx_hash' => $lower($a['tx_hash'] ?? null),
            'block_number' => ($a['block_number'] ?? null) === null ? null : (int) $a['block_number'],
            'block_time' => ($a['block_timestamp'] ?? null) === null ? null : date('Y-m-d H:i:s', (int) $a['block_timestamp']),
            'event_id' => ($a['event_id'] ?? null) === null ? null : (int) $a['event_id'],
            'error' => $a['last_error'] ?? null,
            'applied' => ($a['applied_at'] ?? null) !== null,
            'apply_error' => $a['apply_error'] ?? null,
            'created_at' => (string) $a['created_at'],
            'confirmed_at' => $a['confirmed_at'] ?? null,
        ];
    }

    /**
     * Whether the stored row still hashes to a confirmed commitment (null: it cannot be recomputed).
     *
     * @param array<string, mixed> $commit the committing anchor (with its salt)
     */
    private function matches(string $type, string $id, array $commit): ?bool
    {
        $salt = $commit['salt'] ?? null;
        if (!is_string($salt) || $salt === '') {
            return null;
        }
        $row = $type === 'property' ? $this->records->property($id) : $this->records->tenancy($id);
        if ($row === null) {
            return false;
        }
        try {
            $record = $type === 'property' ? $this->builder->property($row, $salt) : $this->builder->tenancy($row, $salt);
            $hash = ChainRecordBuilder::commit($record)['content_hash'];
        } catch (ChainEncodingException) {
            return false;
        }

        return $hash === strtolower((string) $commit['content_hash']);
    }

    /**
     * The newest anchor with one of $actions in one of $statuses.
     *
     * @param list<array<string, mixed>> $anchors oldest first
     * @param list<string> $actions
     * @param list<string> $statuses
     * @return array<string, mixed>|null
     */
    private static function latest(array $anchors, array $actions, array $statuses): ?array
    {
        $best = null;
        $bestKey = null;
        foreach ($anchors as $anchor) {
            if (!in_array($anchor['action'], $actions, true) || !in_array($anchor['status'], $statuses, true)) {
                continue;
            }
            // Confirmed anchors are ordered as the chain ordered them (block), others as they were prepared.
            $key = $anchor['status'] === 'confirmed' && $anchor['block_number'] !== null
                ? [1, (int) $anchor['block_number'], (string) $anchor['created_at']]
                : [0, 0, (string) $anchor['created_at']];
            if ($bestKey === null || $key >= $bestKey) {
                [$best, $bestKey] = [$anchor, $key];
            }
        }

        return $best;
    }

    /**
     * @param list<array<string, mixed>> $anchors oldest first
     * @param list<string> $actions
     * @param list<string> $statuses
     * @return array<string, mixed>|null
     */
    private static function first(array $anchors, array $actions, array $statuses): ?array
    {
        foreach ($anchors as $anchor) {
            if (in_array($anchor['action'], $actions, true) && in_array($anchor['status'], $statuses, true)) {
                return $anchor;
            }
        }

        return null;
    }

    /**
     * $candidate (a step in flight) unless $settled was prepared after it, else null. Anchors prepared in the same
     * second count the step in flight as the newer one: a step is prepared after the one it follows settled.
     *
     * @param array<string, mixed>|null $settled
     * @param array<string, mixed>|null $candidate
     * @return array<string, mixed>|null
     */
    private static function after(?array $settled, ?array $candidate): ?array
    {
        if ($candidate === null) {
            return null;
        }

        return $settled === null || (string) $settled['created_at'] <= (string) $candidate['created_at'] ? $candidate : null;
    }

    /**
     * @param array<array-key, list<array<string, mixed>>> $grouped
     * @param list<string> $actions
     * @return list<int>
     */
    private static function eventIds(array $grouped, array $actions): array
    {
        $ids = [];
        foreach ($grouped as $anchors) {
            foreach ($anchors as $anchor) {
                if ($anchor['status'] === 'confirmed' && $anchor['event_id'] !== null && in_array($anchor['action'], $actions, true)) {
                    $ids[] = (int) $anchor['event_id'];
                }
            }
        }

        return $ids;
    }
}
