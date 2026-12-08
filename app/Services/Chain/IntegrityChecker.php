<?php

declare(strict_types=1);

namespace App\Services\Chain;

use App\Core\AuthUser;
use App\Core\Database;
use App\Core\Uuid;
use App\Repositories\ChainRecordRepository;
use App\Repositories\IntegrityRepository;
use App\Services\Audit;

/**
 * The integrity checker (docs/CHAIN-ARCHITECTURE.md §9, §12, §15 F1): proves, or disproves, that the POTVMS
 * register still says what was anchored on chain. It never trusts a stored hash: every commitment is recomputed
 * from the row as it is now.
 *
 * For every record whose content is committed on chain (property, tenancy, certificate, ZRP request,
 * institution), the current commitment is the record's latest CONFIRMED committing anchor. The checker:
 *   1. recomputes the RCS-1 commitment from the current row (encrypted columns decrypted) with that anchor's salt
 *      and compares it with the anchored content_hash. A difference is tampering, unless a newer commitment of
 *      the record that is still on its way (a legitimate edit, recommitted and not mined yet) hashes to the row:
 *      then the record is "awaiting anchor". A row that breaks an RCS-1 rule (ChainEncodingException) is a
 *      mismatch too, never an error;
 *   2. reads what the chain holds under the record's key (recordOf / propertyOf / tenancyOf / grantOf /
 *      institutionCommitment) and compares it with the anchor: a register whose anchor table was rewritten to
 *      match an edited row still disagrees with the chain;
 *   3. compares the chain's derived status with the database's (a certificate's VALID / EXPIRED / REVOKED, a
 *      tenancy's state, an endorsement, a ZRP grant), and a tenancy's property and space keys with its row
 *      (§12 F3). A status difference while an anchor that settles it is still unsettled is "pending", not a
 *      mismatch;
 * then, for the whole register:
 *   4. recomputes every anchored audit batch's root from ALL its leaves in seq order, with the count, and
 *      compares range and count with AuditAnchor.batchOf (§12: a proof shows membership, not position);
 *   5. flags anomalies: a role granted on chain to a wallet POTVMS cannot attribute (no binding, §15 F1), an
 *      event on a record contract that no POTVMS anchor sent, a sender other than the one the anchor expected,
 *      an event whose space key is not the tenancy's (§12 F3), and anchors confirmed on chain that could not be
 *      applied to POTVMS.
 *
 * run() records the result in integrity_checks (the nightly heartbeat, a manual run, or the demo): report_json
 * holds record types, ids, keys, fixed finding codes and field NAMES only, never a value. When the chain cannot
 * be read, the database half still runs and the run says so honestly (status 'error'); a mismatch found without
 * the chain is still a mismatch.
 *
 * overview() and inspect() are the admin views' live answers (no write). None of this checks authorisation: the
 * admin panel (IntegrityPanelService) and the job call it.
 */
final class IntegrityChecker
{
    public const MATCH = 'match';
    public const PENDING = 'pending';
    public const MISMATCH = 'mismatch';
    public const FAILED = 'failed';

    public const TRIGGERS = ['cron', 'manual', 'demo'];

    /** Around a certificate's expiry the node's block time and this clock may briefly disagree. */
    public const EXPIRY_GRACE_SECONDS = 300;

    /** A tenancy's inclusive last day stays active for one more day on chain (§12 "Time"). */
    private const DAY = 86400;

    public const CERTIFICATE_STATUS = [0 => 'unknown', 1 => 'valid', 2 => 'expired', 3 => 'revoked'];
    public const TENANCY_STATUS = [0 => 'none', 1 => 'proposed', 2 => 'active', 3 => 'rejected', 4 => 'ended'];
    public const ZRP_STATUS = [0 => 'none', 1 => 'pending', 2 => 'approved', 3 => 'denied', 4 => 'revoked', 5 => 'expired'];

    public function __construct(
        private readonly Database $db,
        private readonly ChainClients $clients,
        private readonly ChainRecordRepository $records,
        private readonly ChainRecordBuilder $builder,
        private readonly IntegrityRepository $repo,
        private readonly AuditBatchService $batches,
        private readonly Audit $audit,
        private readonly StandHasher $stands,
    ) {
    }

    // ------------------------------------------------------------------ the full run

    /**
     * Checks the whole register (or, with $only = [type, id], one record) and records the run in integrity_checks.
     *
     * @param array{0: string, 1: string}|null $only one record: the demo's targeted check (no batches, no anomalies)
     * @return array<string, mixed> the finished integrity_checks row with 'report' (decoded)
     */
    public function run(string $trigger, ?AuthUser $actor = null, ?array $only = null): array
    {
        if (!in_array($trigger, self::TRIGGERS, true)) {
            throw new \InvalidArgumentException('Unknown integrity check trigger.');
        }
        $id = Uuid::v4();
        $this->repo->insertCheck([
            'id' => $id,
            'run_at' => $this->db->now(),
            'trigger_source' => $trigger,
            'status' => 'running',
        ]);
        try {
            $report = $this->report($trigger, $only);
        } catch (\Throwable $e) {
            $this->db->transaction(function () use ($id, $trigger, $e): void {
                $this->repo->updateCheck($id, [
                    'finished_at' => $this->db->now(),
                    'status' => 'error',
                    'report_json' => json_encode(['version' => 1, 'trigger' => $trigger, 'error' => (new \ReflectionClass($e))->getShortName()]),
                ]);
                $this->audit->record('chain.integrity.check', 'integrity_check', $id, Audit::OUTCOME_FAILED, context: [
                    'trigger' => $trigger,
                    'error' => (new \ReflectionClass($e))->getShortName(),
                ]);
            });
            throw $e;
        }

        return $this->db->transaction(function () use ($id, $trigger, $report, $actor, $only): array {
            $counts = $report['counts'];
            $mismatches = $counts['mismatch'] + $counts['batch_problems'] + $counts['anomalies'];
            $status = match (true) {
                $mismatches > 0 => 'mismatch',
                !$report['chain']['complete'] => 'error',
                $counts['pending'] > 0 || $counts['pending_anchors'] > 0 => 'pending',
                default => 'clean',
            };
            $this->repo->updateCheck($id, [
                'finished_at' => $this->db->now(),
                'records_checked' => $counts['records'],
                'mismatches_found' => $mismatches,
                'pending_anchors' => $counts['pending_anchors'],
                'status' => $status,
                'report_json' => json_encode($report, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            ]);
            $this->audit->record('chain.integrity.check', 'integrity_check', $id, context: [
                'trigger' => $trigger,
                'status' => $status,
                'scope' => $only === null ? 'register' : $only[0],
                'record_id' => $only[1] ?? null,
                'records' => $counts['records'],
                'mismatches' => $mismatches,
                'pending' => $counts['pending'],
                'pending_anchors' => $counts['pending_anchors'],
                'chain_complete' => $report['chain']['complete'],
            ], actorUserId: $actor?->id);
            $row = $this->repo->findCheck($id) ?? [];
            $row['report'] = $report;

            return $row;
        });
    }

    /**
     * @param array{0: string, 1: string}|null $only
     * @return array<string, mixed>
     */
    private function report(string $trigger, ?array $only): array
    {
        [$deployment, $problem] = $this->deployment();
        $genesis = $deployment?->genesisHash();
        $chain = new ChainProbe($deployment, $deployment === null ? null : $this->clients->reader(), $problem);
        $chain->probe();

        $unsettled = $this->unsettledByRecord($genesis);
        $results = [];
        foreach ($this->currentCommitments($genesis, $only) as $anchor) {
            $result = $this->checkDatabase($anchor, $unsettled);
            if ($result['row'] !== null) {
                $this->checkChain($result, $anchor, $result['row'], $chain, $unsettled);
            }
            unset($result['row']);
            $results[] = $result;
        }

        $batches = [];
        $anomalies = [];
        if ($only === null) {
            $batches = $this->checkBatches($genesis, $chain);
            $anomalies = $this->anomalies($deployment, $genesis);
        }
        $pendingAnchors = $this->repo->anchorStatusCounts($genesis);
        $states = array_count_values(array_column($results, 'state'));

        return [
            'version' => 1,
            'trigger' => $trigger,
            'scope' => $only === null ? 'register' : ['type' => $only[0], 'id' => $only[1]],
            'chain' => $chain->summary(),
            'counts' => [
                'records' => count($results),
                'match' => $states[self::MATCH] ?? 0,
                'pending' => $states[self::PENDING] ?? 0,
                'mismatch' => $states[self::MISMATCH] ?? 0,
                'unverified' => count(array_filter($results, static fn (array $r): bool => !$r['on_chain']['checked'])),
                'batches' => count($batches),
                'batch_problems' => count(array_filter($batches, static fn (array $b): bool => $b['problems'] !== [])),
                'anomalies' => count($anomalies),
                'pending_anchors' => $pendingAnchors['pending'] + $pendingAnchors['submitted'],
            ],
            // Only what is not a plain match, and never a value: codes, keys and field names.
            'records' => array_values(array_map(
                static fn (array $r): array => [
                    'type' => $r['type'],
                    'id' => $r['id'],
                    'key' => $r['key'],
                    'state' => $r['state'],
                    'findings' => $r['findings'],
                ],
                array_filter($results, static fn (array $r): bool => $r['state'] !== self::MATCH),
            )),
            'batches' => array_values(array_filter($batches, static fn (array $b): bool => $b['problems'] !== [])),
            'anomalies' => $anomalies,
        ];
    }

    // ------------------------------------------------------------------ live views (no writes)

    /**
     * Every record with a commitment anchor, checked against the database only (fast; no chain call): the
     * admin panel's list. Records not anchored yet are 'pending'; those whose only attempts failed are 'failed'.
     *
     * @return list<array<string, mixed>>
     */
    public function overview(): array
    {
        [$deployment] = $this->deployment();
        $genesis = $deployment?->genesisHash();
        $unsettled = $this->unsettledByRecord($genesis);
        $results = [];
        $confirmed = [];
        foreach ($this->currentCommitments($genesis, null) as $anchor) {
            $result = $this->checkDatabase($anchor, $unsettled);
            unset($result['row']);
            $results[] = $result;
            $confirmed[$result['type'] . ':' . $result['id']] = true;
        }
        // Commitments that never reached the chain (yet): honest "awaiting anchor" or "could not be anchored".
        foreach ($this->repo->unsettled($genesis) as $anchor) {
            $ref = $anchor['record_type'] . ':' . $anchor['record_id'];
            if (isset($confirmed[$ref]) || $anchor['salt'] === null || !in_array($anchor['record_type'], IntegrityRepository::RECORD_TYPES, true)) {
                continue;
            }
            $confirmed[$ref] = true;
            $results[] = self::blank($anchor) + [
                'state' => self::PENDING,
                'findings' => [['code' => 'not_anchored_yet', 'action' => (string) $anchor['action']]],
            ];
        }
        foreach ($this->repo->failedCommitments(self::committingActions(), $genesis) as $anchor) {
            $ref = $anchor['record_type'] . ':' . $anchor['record_id'];
            if (isset($confirmed[$ref])) {
                continue;
            }
            $confirmed[$ref] = true;
            $results[] = self::blank($anchor) + ['state' => self::FAILED, 'findings' => [[
                'code' => 'anchor_failed',
                'action' => (string) $anchor['action'],
                'error' => self::code($anchor['last_error'] ?? null),
            ]]];
        }

        return $results;
    }

    /**
     * One record, in full: the database comparison, the chain's answer (when $onChain and the chain can be read)
     * and its anchors. Null when the record has no commitment anchor at all.
     *
     * @return array<string, mixed>|null
     */
    public function inspect(string $type, string $id, bool $onChain = true): ?array
    {
        if (!in_array($type, IntegrityRepository::RECORD_TYPES, true)) {
            return null;
        }
        [$deployment, $problem] = $this->deployment();
        $genesis = $deployment?->genesisHash();
        $unsettled = $this->unsettledByRecord($genesis);
        $history = $this->repo->anchorsOf($type, $id);
        $confirmed = $this->repo->confirmedCommitmentsOf($type, $id, self::committingActions());
        $current = null;
        foreach ($confirmed as $anchor) {
            if ($genesis === null || strtolower((string) $anchor['genesis_hash']) === $genesis) {
                $current = $anchor;
            }
        }
        if ($current === null) {
            if ($history === []) {
                return null;
            }
            $latest = $history[0];
            $open = $unsettled[$type . ':' . $id] ?? [];

            return self::blank(['record_type' => $type, 'record_id' => $id] + $latest) + [
                'state' => $open !== [] ? self::PENDING : self::FAILED,
                'findings' => [[
                    'code' => $open !== [] ? 'not_anchored_yet' : 'anchor_failed',
                    'action' => (string) $latest['action'],
                    'error' => $open !== [] ? null : self::code($latest['last_error'] ?? null),
                ]],
                'anchors' => $history,
                'diff' => null,
                'chain' => null,
            ];
        }
        $result = $this->checkDatabase($current, $unsettled);
        $row = $result['row'];
        unset($result['row']);
        $result['chain'] = null;
        if ($onChain && $row !== null) {
            $chain = new ChainProbe($deployment, $deployment === null ? null : $this->clients->reader(), $problem);
            if ($deployment !== null) {
                $chain->probe();
            }
            $this->checkChain($result, $current, $row, $chain, $unsettled);
            $result['chain'] = $chain->summary();
        }
        $result['anchors'] = $history;
        $result['diff'] = $row === null ? null : $this->diffValues($current, $row);

        return $result;
    }

    /**
     * The field-level diff of a record against its committed snapshot (chain_anchors.canonical_encrypted):
     * each field whose value changed, with the committed and the current value. ADVISORY (the proof is the hash)
     * and it carries personal data in clear: only the authorised admin view shows it. Null when the snapshot is
     * missing or cannot be decrypted.
     *
     * A ZRP request's values are never shown (withheld: true, both values null): the platform admin has no access to
     * investigative records (docs/CHAIN-ZRP.md §7), and a v2 request commits the people it covers (§18).
     *
     * @param array<string, mixed> $anchor the committing anchor (salt, canonical_encrypted)
     * @param array<string, mixed> $row the record row as ChainRecordRepository returns it
     * @return list<array{field: string, committed: mixed, current: mixed, withheld?: bool}>|null
     */
    public function diffValues(array $anchor, array $row): ?array
    {
        $withheld = (string) $anchor['record_type'] === 'zrp_request';
        $committed = $this->snapshot($anchor);
        if ($committed === null) {
            return null;
        }
        try {
            $current = $this->recordOf((string) $anchor['record_type'], $row, (string) $anchor['salt']);
        } catch (ChainEncodingException) {
            $current = [];
        }
        $diff = [];
        $older = ($committed['v'] ?? null) !== RecordCanonicaliser::versionOf((string) $anchor['record_type']);
        foreach (RecordCanonicaliser::fields((string) $anchor['record_type']) as $field) {
            if ($field === 'salt' || ($older && !array_key_exists($field, $committed))) {
                // A field an older schema did not commit (a v1 ZRP request's subjects) cannot have changed from it.
                continue;
            }
            $was = $committed[$field] ?? null;
            $now = array_key_exists($field, $current) ? $current[$field] : null;
            if ($was !== $now) {
                $diff[] = $withheld
                    ? ['field' => $field, 'committed' => null, 'current' => null, 'withheld' => true]
                    : ['field' => $field, 'committed' => $was, 'current' => $now];
            }
        }

        return $diff;
    }

    /**
     * The names of the committed fields whose value differs now (names only: safe for reports and audit).
     *
     * @param array<string, mixed> $anchor
     * @param array<string, mixed> $row
     * @return list<string>|null null when the snapshot is unavailable
     */
    public function changedFields(array $anchor, array $row): ?array
    {
        $diff = $this->diffValues($anchor, $row);

        return $diff === null ? null : array_column($diff, 'field');
    }

    /**
     * The committed record (decrypted canonical JSON) of a committing anchor, or null.
     *
     * @param array<string, mixed> $anchor
     * @return array<string, mixed>|null
     */
    public function snapshot(array $anchor): ?array
    {
        $encrypted = $anchor['canonical_encrypted'] ?? null;
        if (!is_string($encrypted) || $encrypted === '') {
            return null;
        }
        try {
            $record = json_decode($this->builder->decryptCanonical($encrypted), true, 64, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }

        return is_array($record) ? $record : null;
    }

    /**
     * The row of a committed record as the chain layer reads it (ChainRecordRepository), or null.
     *
     * @return array<string, mixed>|null
     */
    public function row(string $type, string $id): ?array
    {
        return match ($type) {
            'property' => $this->records->property($id),
            'tenancy' => $this->records->tenancy($id),
            'certificate' => $this->records->certificate($id),
            'zrp_request' => $this->records->zrpRequest($id),
            'institution' => $this->records->institution($id),
            default => null,
        };
    }

    /**
     * The RCS-1 commitment of a row with a given salt, under the schema version its anchor recorded (the current
     * one when null). A zrp_request anchored under v1 (before §18 pinned the people it covers) is recomputed as v1:
     * an old commitment is re-checked for what it covered, never reported as tampering because the schema grew.
     *
     * @param array<string, mixed> $row
     */
    public function commitment(string $type, array $row, string $salt, ?int $version = null): string
    {
        if ($type === RecordCanonicaliser::TYPE_ZRP_REQUEST && $version === 1) {
            return $this->builder->zrpRequestV1Commitment($row, $salt);
        }

        return ChainRecordBuilder::commit($this->recordOf($type, $row, $salt))['content_hash'];
    }

    /**
     * The schema version an anchor recorded (chain_anchors.schema_version).
     *
     * @param array<string, mixed> $anchor
     */
    private static function versionOf(array $anchor): int
    {
        return (int) ($anchor['schema_version'] ?? RecordCanonicaliser::versionOf((string) $anchor['record_type']));
    }

    /**
     * Every action that commits a record's content (AnchorCalls::COMMITTING).
     *
     * @return list<string>
     */
    public static function committingActions(): array
    {
        return array_values(array_merge(...array_values(AnchorCalls::COMMITTING)));
    }

    // ------------------------------------------------------------------ one record

    /**
     * The current commitment per record: its latest confirmed committing anchor (on this chain instance).
     *
     * @param array{0: string, 1: string}|null $only
     * @return list<array<string, mixed>>
     */
    private function currentCommitments(?string $genesis, ?array $only): array
    {
        $anchors = $only === null
            ? $this->repo->confirmedCommitments(self::committingActions(), $genesis)
            : array_values(array_filter(
                $this->repo->confirmedCommitmentsOf($only[0], $only[1], self::committingActions()),
                static fn (array $a): bool => $genesis === null || strtolower((string) $a['genesis_hash']) === $genesis,
            ));
        $current = [];
        foreach ($anchors as $anchor) {
            $current[$anchor['record_type'] . ':' . $anchor['record_id']] = $anchor;
        }

        return array_values($current);
    }

    /**
     * @return array<string, list<array<string, mixed>>> "type:id" => unsettled anchors, oldest first
     */
    private function unsettledByRecord(?string $genesis): array
    {
        $out = [];
        foreach ($this->repo->unsettled($genesis) as $anchor) {
            $out[$anchor['record_type'] . ':' . $anchor['record_id']][] = $anchor;
        }

        return $out;
    }

    /**
     * Step 1: the row against its confirmed commitment. The result keeps the row under 'row' for step 2.
     *
     * @param array<string, mixed> $anchor
     * @param array<string, list<array<string, mixed>>> $unsettled
     * @return array<string, mixed>
     */
    private function checkDatabase(array $anchor, array $unsettled): array
    {
        $type = (string) $anchor['record_type'];
        $id = (string) $anchor['record_id'];
        $result = self::blank($anchor) + ['state' => self::MATCH, 'findings' => [], 'recomputed' => null, 'row' => null];
        $row = $this->row($type, $id);
        if ($row === null) {
            $result['state'] = self::MISMATCH;
            $result['findings'][] = ['code' => 'record_missing'];

            return $result;
        }
        $result['row'] = $row;
        try {
            $result['recomputed'] = $this->commitment($type, $row, (string) $anchor['salt'], self::versionOf($anchor));
        } catch (ChainEncodingException $e) {
            // A stored row that breaks an RCS-1 rule cannot be what was anchored (§12): a mismatch, not an error.
            $result['state'] = self::MISMATCH;
            $result['findings'][] = ['code' => 'unencodable', 'reason' => $e->reason, 'fields' => $this->changedFields($anchor, $row) ?? []];

            return $result;
        }
        if ($result['recomputed'] === $result['content_hash']) {
            if (self::versionOf($anchor) < RecordCanonicaliser::versionOf($type)) {
                // Matches what it committed, which is less than the current schema pins (a v1 ZRP request: not its people).
                $result['findings'][] = ['code' => 'older_schema', 'schema_version' => self::versionOf($anchor)];
            }

            return $result;
        }
        // A newer commitment of this record still on its way (a legitimate edit that is recommitted but not mined,
        // or not signed yet) that the row hashes to: awaiting its anchor, not tampered with.
        foreach (array_reverse($unsettled[$type . ':' . $id] ?? []) as $newer) {
            if ($newer['content_hash'] === null || $newer['salt'] === null) {
                continue;
            }
            try {
                $recomputed = $this->commitment($type, $row, (string) $newer['salt'], self::versionOf($newer));
                $matches = $recomputed === strtolower((string) $newer['content_hash']);
            } catch (ChainEncodingException) {
                $matches = false;
            }
            if ($matches) {
                $result['state'] = self::PENDING;
                $result['findings'][] = [
                    'code' => 'awaiting_anchor',
                    'action' => (string) $newer['action'],
                    'fields' => $this->changedFields($anchor, $row) ?? [],
                ];

                return $result;
            }
        }
        $result['state'] = self::MISMATCH;
        $result['findings'][] = ['code' => 'commitment_mismatch', 'fields' => $this->changedFields($anchor, $row) ?? []];

        return $result;
    }

    /**
     * Steps 2 and 3: what the chain holds under the record's key, and its status.
     *
     * @param array<string, mixed> $result updated in place ('on_chain', 'findings', 'state')
     * @param array<string, mixed> $anchor
     * @param array<string, mixed> $row
     * @param array<string, list<array<string, mixed>>> $unsettled
     */
    private function checkChain(array &$result, array $anchor, array $row, ChainProbe $chain, array $unsettled): void
    {
        $type = (string) $anchor['record_type'];
        $key = strtolower((string) $anchor['record_key']);
        $findings = [];
        $onChain = ['checked' => false, 'content_hash' => null, 'status' => null];
        try {
            $view = match ($type) {
                'property' => $this->chainProperty($chain, $key, $row),
                'tenancy' => $this->chainTenancy($chain, $key, $row),
                'certificate' => $this->chainCertificate($chain, $key, $row),
                'zrp_request' => $this->chainZrp($chain, $key, $row),
                'institution' => $this->chainInstitution($chain, $key),
                default => null,
            };
        } catch (ChainUnavailableException | ChainRpcException | ChainDeploymentException | AbiException) {
            $view = null;
        }
        if ($view === null) {
            $result['on_chain'] = $onChain;

            return;
        }
        $onChain = ['checked' => true, 'content_hash' => $view['content_hash'], 'status' => $view['status']];
        if ($view['content_hash'] === null) {
            $findings[] = ['code' => 'not_on_chain'];
        } elseif ($view['content_hash'] !== $result['content_hash']) {
            $findings[] = ['code' => 'chain_commitment_mismatch'];
        }
        foreach ($view['key_problems'] as $code) {
            $findings[] = ['code' => $code];
        }
        if ($view['status_problem'] !== null) {
            // A status change still on its way (a revocation queued, an end awaiting its signature) is pending.
            $related = $unsettled[$type . ':' . $result['id']] ?? [];
            foreach ($view['related'] as [$relatedType, $relatedId]) {
                $related = array_merge($related, $unsettled[$relatedType . ':' . $relatedId] ?? []);
            }
            $findings[] = ['code' => $related === [] ? 'status_mismatch' : 'status_pending'] + $view['status_problem'];
        }
        $result['on_chain'] = $onChain;
        $result['findings'] = array_merge($result['findings'], $findings);
        foreach ($findings as $finding) {
            if ($finding['code'] === 'status_pending') {
                $result['state'] = $result['state'] === self::MATCH ? self::PENDING : $result['state'];
                continue;
            }
            if ($finding['code'] === 'stand_hash_unblinded') {
                continue; // what the register holds, in the older form (§18.3): not tampering, reported for re-anchoring
            }
            $result['state'] = self::MISMATCH;
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array{content_hash: string|null, status: string|null, key_problems: list<string>,
     *     status_problem: array<string, string>|null, related: list<array{0: string, 1: string}>}|null
     */
    private function chainProperty(ChainProbe $chain, string $key, array $row): ?array
    {
        $property = $chain->view('PropertyAnchor', 'propertyOf', [$key]);
        if ($property === null) {
            return null;
        }
        $p = $property[0];
        $exists = (int) $p['anchoredAt'] !== 0;
        $problems = [];
        if ($exists) {
            try {
                $onChainStand = strtolower((string) $p['standHash']);
                if ($onChainStand !== $this->stands->forRow($row)) {
                    // Anchored before §18.3 with the unsalted C4 hash of the same stand: an older form, not tampering.
                    $problems[] = $onChainStand === ChainKeys::standHash((string) ($row['stand_number'] ?? ''))
                        ? 'stand_hash_unblinded'
                        : 'stand_mismatch';
                }
            } catch (ChainEncodingException) {
                $problems[] = 'stand_mismatch';
            }
        }
        $chainEndorsed = (int) $p['endorsedAt'] !== 0;
        $dbEndorsed = ($row['endorsement_status'] ?? null) === 'endorsed';

        return [
            'content_hash' => $exists ? strtolower((string) $p['contentHash']) : null,
            'status' => $exists ? ($chainEndorsed ? 'endorsed' : 'not_endorsed') : null,
            'key_problems' => $problems,
            'status_problem' => $exists && $chainEndorsed !== $dbEndorsed
                ? ['db' => (string) ($row['endorsement_status'] ?? 'none'), 'chain' => $chainEndorsed ? 'endorsed' : 'not_endorsed']
                : null,
            'related' => [],
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function chainTenancy(ChainProbe $chain, string $key, array $row): ?array
    {
        $tenancy = $chain->view('TenancyAttestation', 'tenancyOf', [$key]);
        if ($tenancy === null) {
            return null;
        }
        $t = $tenancy[0];
        $status = (int) $t['status'];
        $exists = $status !== 0;
        $problems = [];
        if ($exists) {
            try {
                if (strtolower((string) $t['propertyKey']) !== ChainKeys::propertyKey((string) $row['property_id'])) {
                    $problems[] = 'property_key_mismatch';
                }
                if (strtolower((string) $t['spaceKey']) !== ChainRecordBuilder::spaceKey($row)) {
                    $problems[] = 'space_key_mismatch';
                }
            } catch (ChainEncodingException) {
                $problems[] = 'space_key_mismatch';
            }
        }
        $end = (int) $t['endDate'];
        $lapsed = $end !== 0 && time() >= $end + self::DAY;
        $chainState = match ($status) {
            1 => 'proposed',
            2 => $lapsed ? 'lapsed' : 'active',
            3 => 'rejected',
            4 => 'ended',
            default => 'none',
        };
        $db = (string) ($row['status'] ?? '');
        $dbState = match ($db) {
            'awaiting_tenant_confirmation' => 'proposed',
            'active', 'disputed' => 'active',
            'ended', 'terminated' => 'ended',
            default => $db,
        };
        $dbLapsed = is_string($row['end_date'] ?? null) && (string) $row['end_date'] < date('Y-m-d');
        $agrees = $chainState === $dbState
            || ($chainState === 'lapsed' && ($dbState === 'ended' || ($dbState === 'active' && $dbLapsed)));

        return [
            'content_hash' => $exists ? strtolower((string) $t['contentHash']) : null,
            'status' => $exists ? $chainState : null,
            'key_problems' => $problems,
            'status_problem' => $exists && !$agrees ? ['db' => $db, 'chain' => $chainState] : null,
            'related' => [],
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function chainCertificate(ChainProbe $chain, string $key, array $row): ?array
    {
        $record = $chain->view('CertificateRegistry', 'recordOf', [$key]);
        $verify = $record === null ? null : $chain->view('CertificateRegistry', 'verify', [$key]);
        if ($record === null || $verify === null) {
            return null;
        }
        $content = strtolower((string) $record['contentHash']);
        $exists = $content !== AnchorCalls::ZERO_BYTES32;
        $problems = [];
        if ($exists && strtolower((string) $record['tenancyKey']) !== ChainKeys::tenancyKey((string) $row['tenancy_id'])) {
            $problems[] = 'tenancy_key_mismatch';
        }
        $chainStatus = self::CERTIFICATE_STATUS[(int) $verify['status']] ?? 'unknown';
        $dbStatus = self::liveCertificateStatus($row);
        $expiresAt = strtotime((string) $row['expires_at']);
        $settling = is_int($expiresAt) && abs($expiresAt - time()) <= self::EXPIRY_GRACE_SECONDS
            && in_array($chainStatus, ['valid', 'expired'], true) && in_array($dbStatus, ['valid', 'expired'], true);

        return [
            'content_hash' => $exists ? $content : null,
            'status' => $exists ? $chainStatus : null,
            'key_problems' => $problems,
            'status_problem' => $exists && $chainStatus !== $dbStatus && !$settling ? ['db' => $dbStatus, 'chain' => $chainStatus] : null,
            // A tenancy end still to be attested on chain explains a certificate the chain still reads as valid.
            'related' => [['tenancy', (string) $row['tenancy_id']]],
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function chainZrp(ChainProbe $chain, string $key, array $row): ?array
    {
        $grant = $chain->view('InvestigativeAccess', 'grantOf', [$key]);
        $status = $grant === null ? null : $chain->view('InvestigativeAccess', 'statusOf', [$key]);
        if ($grant === null || $status === null) {
            return null;
        }
        $g = $grant[0];
        $exists = (int) $g['status'] !== 0;
        $chainStatus = self::ZRP_STATUS[(int) $status[0]] ?? 'none';
        $db = (string) ($row['status'] ?? '');
        $expiresAt = is_string($row['expires_at'] ?? null) ? strtotime((string) $row['expires_at']) : false;
        $nearExpiry = is_int($expiresAt) && abs($expiresAt - time()) <= self::EXPIRY_GRACE_SECONDS;
        $agrees = $chainStatus === $db
            || ($db === 'closed' && in_array($chainStatus, ['approved', 'expired', 'revoked'], true))
            || ($nearExpiry && in_array($db, ['approved', 'expired'], true) && in_array($chainStatus, ['approved', 'expired'], true));

        return [
            'content_hash' => $exists ? strtolower((string) $g['docketHash']) : null,
            'status' => $exists ? $chainStatus : null,
            'key_problems' => [],
            'status_problem' => $exists && !$agrees ? ['db' => $db, 'chain' => $chainStatus] : null,
            'related' => [],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function chainInstitution(ChainProbe $chain, string $key): ?array
    {
        $commitment = $chain->view('POTVMSRegistry', 'institutionCommitment', [$key]);
        if ($commitment === null) {
            return null;
        }
        $value = strtolower((string) $commitment[0]);

        return [
            'content_hash' => $value === AnchorCalls::ZERO_BYTES32 ? null : $value,
            'status' => null,
            'key_problems' => [],
            'status_problem' => null,
            'related' => [],
        ];
    }

    // ------------------------------------------------------------------ the register

    /**
     * Step 4: every anchored audit batch recomputed from all its leaves, and compared with AuditAnchor.batchOf.
     *
     * @return list<array{id: string, root: string, from_seq: int, to_seq: int, count: int, problems: list<string>}>
     */
    private function checkBatches(?string $genesis, ChainProbe $chain): array
    {
        $out = [];
        foreach ($this->repo->anchoredBatches($genesis) as $batch) {
            $problems = $this->batches->recheck($batch);
            $root = strtolower((string) $batch['merkle_root']);
            try {
                $onChain = $chain->view('AuditAnchor', 'batchOf', [$root]);
            } catch (ChainUnavailableException | ChainRpcException | ChainDeploymentException | AbiException) {
                $onChain = null;
            }
            if ($onChain !== null) {
                $b = $onChain[0];
                if ((int) $b['blockNumber'] === 0) {
                    $problems[] = 'root_not_on_chain';
                } elseif (
                    (int) $b['fromSeq'] !== (int) $batch['from_seq'] || (int) $b['toSeq'] !== (int) $batch['to_seq']
                    || (int) $b['count'] !== (int) $batch['leaf_count']
                ) {
                    $problems[] = 'root_range_mismatch';
                } elseif ((bool) $b['voided']) {
                    $problems[] = 'root_voided';
                }
            }
            $out[] = [
                'id' => (string) $batch['id'],
                'root' => $root,
                'from_seq' => (int) $batch['from_seq'],
                'to_seq' => (int) $batch['to_seq'],
                'count' => (int) $batch['leaf_count'],
                'problems' => $problems,
            ];
        }

        return $out;
    }

    /**
     * Step 5: what the chain shows that POTVMS cannot account for.
     *
     * @return list<array<string, mixed>>
     */
    private function anomalies(?ChainDeployment $deployment, ?string $genesis): array
    {
        $out = [];
        $deployer = $deployment?->deployer();
        // §15 F1: every role on chain must belong to a wallet POTVMS can attribute (a binding), except the deployer.
        foreach ($this->repo->latestRoleEvents() as $role) {
            if ($role['event'] === 'RoleGranted' && $role['binding'] === null && $role['account'] !== $deployer) {
                $out[] = [
                    'code' => 'unbound_role_grant',
                    'account' => $role['account'],
                    'role' => ChainRoles::name($role['role']),
                    'tx_hash' => $role['tx_hash'],
                    'block_number' => $role['block_number'],
                ];
            }
        }
        foreach ($this->repo->recordEvents() as $event) {
            $base = [
                'contract' => (string) $event['contract_name'],
                'event' => (string) $event['event_name'],
                'tx_hash' => strtolower((string) $event['tx_hash']),
                'block_number' => (int) $event['block_number'],
            ];
            if ($event['anchor_id'] === null) {
                if (!in_array($event['event_name'], IntegrityRepository::HOUSEKEEPING_EVENTS, true)) {
                    $out[] = ['code' => 'unanchored_event', 'record_key' => $event['record_key']] + $base;
                }
                continue;
            }
            $expected = is_string($event['anchor_signer']) ? strtolower($event['anchor_signer']) : null;
            $sender = is_string($event['tx_from']) ? strtolower($event['tx_from']) : null;
            if ($expected !== null && $sender !== null && $expected !== $sender) {
                $out[] = [
                    'code' => 'sender_mismatch',
                    'path' => (string) $event['anchor_path'],
                    'expected' => $expected,
                    'sender' => $sender,
                ] + $base;
            }
            if (in_array($event['event_name'], ['TenancyProposed', 'TenancyImported'], true) && $event['anchor_record_type'] === 'tenancy') {
                $row = $this->records->tenancy((string) $event['anchor_record_id']);
                $args = $event['args'];
                try {
                    $wrong = $row === null
                        || strtolower((string) ($args['spaceKey'] ?? '')) !== ChainRecordBuilder::spaceKey($row)
                        || strtolower((string) ($args['propertyKey'] ?? '')) !== ChainKeys::propertyKey((string) $row['property_id']);
                } catch (ChainEncodingException) {
                    $wrong = true;
                }
                if ($wrong) {
                    $out[] = ['code' => 'space_key_mismatch', 'record_id' => (string) $event['anchor_record_id']] + $base;
                }
            }
        }
        // Confirmed on chain, but POTVMS could not apply it (ChainSyncService gave up): chain and register disagree.
        foreach ($this->repo->unapplied() as $anchor) {
            $out[] = [
                'code' => 'unapplied_anchor',
                'record_type' => (string) $anchor['record_type'],
                'record_id' => (string) $anchor['record_id'],
                'action' => (string) $anchor['action'],
                'apply_error' => (string) $anchor['apply_error'],
                'tx_hash' => $anchor['tx_hash'] === null ? null : strtolower((string) $anchor['tx_hash']),
            ];
        }

        return $out;
    }

    // ------------------------------------------------------------------ helpers

    /**
     * @return array{0: ChainDeployment|null, 1: string|null} the deployment, or null and why
     */
    private function deployment(): array
    {
        try {
            return [$this->clients->deployment(), null];
        } catch (ChainDeploymentException) {
            return [null, 'deployment_missing'];
        } catch (\LogicException) {
            return [null, 'deployment_missing'];
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function recordOf(string $type, array $row, string $salt): array
    {
        return match ($type) {
            'property' => $this->builder->property($row, $salt),
            'tenancy' => $this->builder->tenancy($row, $salt),
            'certificate' => $this->builder->certificate($row, $salt),
            'zrp_request' => $this->builder->zrpRequest($row, $salt),
            'institution' => $this->builder->institution($row, $salt),
            default => throw new ChainEncodingException('schema_type', 'No record schema for this type.'),
        };
    }

    /**
     * A stored error code as shown: fixed codes and revert names only.
     */
    private static function code(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/D', $value) === 1 ? $value : null;
    }

    /**
     * A certificate's status as the outside world sees it now (CertificateRepository's live_status).
     *
     * @param array<string, mixed> $row
     */
    public static function liveCertificateStatus(array $row): string
    {
        $status = (string) ($row['status'] ?? '');
        if ($status === 'valid' && is_string($row['expires_at'] ?? null) && strtotime((string) $row['expires_at']) <= time()) {
            return 'expired';
        }

        return $status;
    }

    /**
     * The fields every result carries, from its anchor.
     *
     * @param array<string, mixed> $anchor
     * @return array<string, mixed>
     */
    private static function blank(array $anchor): array
    {
        return [
            'type' => (string) $anchor['record_type'],
            'id' => (string) $anchor['record_id'],
            'key' => strtolower((string) ($anchor['record_key'] ?? '')),
            'action' => (string) ($anchor['action'] ?? ''),
            'anchor_id' => (string) ($anchor['id'] ?? ''),
            'content_hash' => isset($anchor['content_hash']) ? strtolower((string) $anchor['content_hash']) : null,
            'block_number' => isset($anchor['block_number']) ? (int) $anchor['block_number'] : null,
            'tx_hash' => isset($anchor['tx_hash']) ? strtolower((string) $anchor['tx_hash']) : null,
            'confirmed_at' => $anchor['confirmed_at'] ?? null,
            'on_chain' => ['checked' => false, 'content_hash' => null, 'status' => null],
        ];
    }
}
