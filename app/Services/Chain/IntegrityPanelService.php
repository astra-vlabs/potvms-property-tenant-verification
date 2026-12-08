<?php

declare(strict_types=1);

namespace App\Services\Chain;

use App\Core\AuthUser;
use App\Core\Database;
use App\Core\HttpException;
use App\Repositories\IntegrityRepository;
use App\Services\Audit;
use App\Services\Guards\ChainIntegrityGuard;

/**
 * The admin integrity panel (/admin/chain/integrity; docs/CHAIN-ARCHITECTURE.md §9): every anchored record's live
 * comparison with its commitment, the recent integrity runs, one record's full comparison with the chain and its
 * field-level diff, and "Run the check now". Guarded (ChainIntegrityGuard) and audited: viewing a record's diff
 * is chain.integrity.inspect with the changed field NAMES, never the values it shows.
 */
final class IntegrityPanelService
{
    public const FILTERS = ['all', 'mismatch', 'pending', 'failed', 'match'];

    /** Findings about the register itself, which the live list re-checks (the others need the chain). */
    private const REGISTER_SIDE = ['commitment_mismatch', 'unencodable', 'record_missing'];
    public const PER_PAGE = 25;

    /** The seeded demo tenancies' reference prefix (database/seeds/30_tenancies.php). */
    public const DEMO_REFERENCE = 'TN-DEMO-';

    /** Severity order of the list: what needs a person first. */
    private const ORDER = [
        IntegrityChecker::MISMATCH => 0,
        IntegrityChecker::FAILED => 1,
        IntegrityChecker::PENDING => 2,
        IntegrityChecker::MATCH => 3,
    ];

    public function __construct(
        private readonly Database $db,
        private readonly ChainMode $mode,
        private readonly ChainIntegrityGuard $guard,
        private readonly IntegrityChecker $checker,
        private readonly IntegrityRepository $repo,
        private readonly Audit $audit,
        private readonly ChainExplorerService $explorer,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function overview(AuthUser $admin, string $filter, int $page, string $type = 'all'): array
    {
        $this->guard->authorize($admin, 'integrity.view', []);
        $filter = in_array($filter, self::FILTERS, true) ? $filter : 'all';
        $type = in_array($type, IntegrityRepository::RECORD_TYPES, true) ? $type : 'all';
        $page = max(1, $page);
        $base = [
            'enabled' => $this->mode->enabled(),
            'guard_problem' => $this->mode->configured() ? $this->mode->guardProblem() : null,
            'demo' => $this->mode->demoMode(),
            'checks' => $this->repo->recentChecks(7),
            // The last whole-register run (a demo check covers one record only).
            'latest' => self::withReport($this->repo->latestFinished(['cron', 'manual'])),
            'filter' => $filter,
            'type' => $type,
            'page' => $page,
            'per_page' => self::PER_PAGE,
            // The latest run of any kind (a demo check included): what the heartbeat said last.
            'latest_any' => $this->repo->latestFinished(),
        ];
        if (!$base['enabled']) {
            return $base + [
                'records' => [], 'total' => 0, 'counts' => array_fill_keys(self::FILTERS, 0),
                'filter_counts' => array_fill_keys(self::FILTERS, 0), 'mismatched' => [], 'anchors' => [],
                'types' => self::typeSummary([]), 'grid' => [], 'demo_record' => null, 'open' => self::noOpenFindings(),
            ];
        }

        $records = $this->checker->overview();
        foreach ($records as $i => $record) {
            $records[$i]['label'] = null;
        }
        $byType = [];
        foreach ($records as $i => $record) {
            $byType[$record['type']][$i] = $record['id'];
        }
        foreach ($byType as $recordType => $ids) {
            $labels = $this->repo->labels((string) $recordType, array_values($ids));
            foreach ($ids as $i => $id) {
                $records[$i]['label'] = $labels[$id] ?? null;
            }
        }
        usort($records, static fn (array $a, array $b): int => [self::ORDER[$a['state']] ?? 9, $a['type'], (string) $a['label']]
            <=> [self::ORDER[$b['state']] ?? 9, $b['type'], (string) $b['label']]);
        $counts = self::countStates($records);
        $typed = $type === 'all' ? $records : array_values(array_filter($records, static fn (array $r): bool => $r['type'] === $type));
        $shown = $filter === 'all' ? $typed : array_values(array_filter($typed, static fn (array $r): bool => $r['state'] === $filter));
        $mismatched = array_values(array_filter($records, static fn (array $r): bool => $r['state'] === IntegrityChecker::MISMATCH));

        $this->db->transaction(function () use ($counts, $filter): void {
            $this->audit->record('chain.integrity.view', context: [
                'filter' => $filter,
                'records' => $counts['all'],
                'mismatch' => $counts['mismatch'],
                'pending' => $counts['pending'],
            ]);
        });

        return $base + [
            'records' => array_slice($shown, ($page - 1) * self::PER_PAGE, self::PER_PAGE),
            'total' => count($shown),
            'counts' => $counts,
            'filter_counts' => self::countStates($typed),
            'mismatched' => array_slice($mismatched, 0, 3),
            'anchors' => $this->repo->anchorStatusCounts(null),
            'types' => self::typeSummary($records),
            'grid' => self::grid($records),
            'demo_record' => $this->mode->demoMode() ? self::demoRecord($records) : null,
            'open' => $this->openFindings($base['latest'], $records),
        ];
    }

    /**
     * One record's full comparison, with the field-level diff and its values (the admin's own register).
     *
     * @return array<string, mixed>
     */
    public function record(AuthUser $admin, string $type, string $id): array
    {
        $this->guard->authorize($admin, 'integrity.view', []);
        $this->guard->authorize($admin, 'integrity.diff', []);
        if (!$this->mode->enabled() || !in_array($type, IntegrityRepository::RECORD_TYPES, true)) {
            throw HttpException::notFound('No such anchored record.');
        }
        $panel = $this->panel($admin, $type, $id);

        return [
            'record' => $panel['record'],
            'panel' => $panel,
            'demo' => $panel['demo'],
            'demo_field' => TamperSimulationService::FIELD,
            'demo_days' => TamperSimulationService::BACKDATE_DAYS,
        ];
    }

    // ---- integrity-viz (stage 7): the live tamper-detection panel -------------------------------------------------

    /**
     * The live tamper-detection panel of one record (chain/integrity/_panel.php): the full comparison, the chain read
     * included, with the field-level diff and its values (the admin's own register), and the fingerprint the page's
     * live check compares (status()). Audited as chain.integrity.inspect with the changed field NAMES every time the
     * values are rendered: on the record page, and each time the live panel is refreshed after a change.
     *
     * @return array<string, mixed> 'record' (IntegrityChecker::inspect + label), 'mode' ('full'), 'demo', 'restorable',
     *     'fingerprint', 'checked_at', 'type', 'id'
     */
    public function panel(AuthUser $admin, string $type, string $id): array
    {
        $this->guard->authorize($admin, 'integrity.view', []);
        $this->guard->authorize($admin, 'integrity.diff', []);
        if (!$this->mode->enabled() || !in_array($type, IntegrityRepository::RECORD_TYPES, true)) {
            throw HttpException::notFound('No such anchored record.');
        }
        $result = $this->checker->inspect($type, $id) ?? throw HttpException::notFound('This record has never been anchored.');
        $result['label'] = $this->repo->labels($type, [$id])[$id] ?? null;
        // Who signed each write, named as the block explorer names wallets (review P2-13).
        $result['signers'] = array_map(
            static fn (array $actor): string => (string) $actor['text'],
            $this->explorer->describe(array_column((array) ($result['anchors'] ?? []), 'signer_address')),
        );
        $this->auditInspect($type, $id, $result, 'page');

        return $this->panelData($result, $this->fingerprint($this->checker->inspect($type, $id, false) ?? $result), 'full');
    }

    /**
     * The live check the record page polls (GET /admin/chain/integrity/{type}/{id}/check): the register recomputed
     * against the anchored commitment just now (no chain call, so a poll is quick even while the node is down), as
     * a state, the two hashes, the changed field NAMES and a fingerprint of all of it. The page fetches the panel
     * again (panel(), audited) only when the fingerprint changes. Hashes, codes and names only, never a value; not
     * audited per poll.
     *
     * @return array{state: string, fingerprint: string, checked_at: string, content_hash: string|null,
     *     recomputed: string|null, block_number: int|null, codes: list<string>, fields: list<string>}
     */
    public function status(AuthUser $admin, string $type, string $id): array
    {
        $this->guard->authorize($admin, 'integrity.view', []);
        if (!$this->mode->enabled() || !in_array($type, IntegrityRepository::RECORD_TYPES, true)) {
            throw HttpException::notFound('No such anchored record.');
        }
        $result = $this->checker->inspect($type, $id, false) ?? throw HttpException::notFound('This record has never been anchored.');
        $fields = [];
        foreach ($result['findings'] as $finding) {
            foreach ((array) ($finding['fields'] ?? []) as $field) {
                $fields[] = (string) $field;
            }
        }

        return [
            'state' => (string) $result['state'],
            'fingerprint' => $this->fingerprint($result),
            'checked_at' => $this->db->now(),
            'content_hash' => $result['content_hash'],
            'recomputed' => $result['recomputed'] ?? null,
            'block_number' => $result['block_number'],
            'codes' => array_values(array_map(static fn (array $f): string => (string) $f['code'], $result['findings'])),
            'fields' => array_values(array_unique($fields)),
        ];
    }

    /**
     * The same panel for embedding on a record's own admin page (a property's review page, a certificate's request
     * page): the register against the anchored commitment, without a chain call (the page stays fast; the full
     * comparison is one link away). Null when the layer is off, the viewer may not see it or the record was never
     * anchored, so the host page simply leaves it out. Audited as chain.integrity.inspect only when it shows values
     * (a changed record's diff).
     *
     * @return array<string, mixed>|null see panel(), with 'mode' 'embed'
     */
    public function embed(AuthUser $admin, string $type, string $id): ?array
    {
        if (
            !$this->mode->enabled() || !in_array($type, IntegrityRepository::RECORD_TYPES, true)
            || !$this->guard->can($admin, 'integrity.view', []) || !$this->guard->can($admin, 'integrity.diff', [])
        ) {
            return null;
        }
        $result = $this->checker->inspect($type, $id, false);
        if ($result === null) {
            return null;
        }
        $result['label'] = $this->repo->labels($type, [$id])[$id] ?? null;
        if (($result['diff'] ?? []) !== []) {
            $this->auditInspect($type, $id, $result, 'embed');
        }

        return $this->panelData($result, $this->fingerprint($result), 'embed');
    }

    /**
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function panelData(array $result, string $fingerprint, string $mode): array
    {
        $type = (string) $result['type'];
        $demo = $mode === 'full' && $this->mode->demoMode() && $type === 'tenancy'
            && ($result['content_hash'] ?? null) !== null && ($result['block_number'] ?? null) !== null;
        $changed = array_column((array) ($result['diff'] ?? []), 'field');

        return [
            'type' => $type,
            'id' => (string) $result['id'],
            'mode' => $mode,
            'record' => $result,
            'demo' => $demo,
            // Restore puts back only the field the demo edits; any other change stays for a person to look at.
            'restorable' => $demo && $result['state'] === IntegrityChecker::MISMATCH && in_array(TamperSimulationService::FIELD, $changed, true),
            'demo_field' => TamperSimulationService::FIELD,
            'demo_days' => TamperSimulationService::BACKDATE_DAYS,
            'fingerprint' => $fingerprint,
            'checked_at' => $this->db->now(),
        ];
    }

    /**
     * A short digest of what the register-side comparison found (state, anchor, both hashes, finding codes and field
     * names): equal digests mean nothing the panel shows from the register has changed.
     *
     * @param array<string, mixed> $result IntegrityChecker::inspect (without the chain, for a stable answer)
     */
    private function fingerprint(array $result): string
    {
        $findings = array_map(
            static fn (array $f): array => [(string) $f['code'], array_values((array) ($f['fields'] ?? []))],
            (array) $result['findings'],
        );

        return substr(hash('sha256', (string) json_encode([
            $result['state'], $result['anchor_id'] ?? null, $result['content_hash'] ?? null, $result['recomputed'] ?? null,
            $result['block_number'] ?? null, $findings,
        ])), 0, 24);
    }

    /**
     * @param array<string, mixed> $result
     */
    private function auditInspect(string $type, string $id, array $result, string $view): void
    {
        $this->db->transaction(function () use ($type, $id, $result, $view): void {
            $this->audit->record('chain.integrity.inspect', $type, $id, context: [
                'state' => $result['state'],
                'fields' => ($result['diff'] ?? null) === null ? null : array_column($result['diff'], 'field'),
                'chain_checked' => $result['on_chain']['checked'],
                'view' => $view,
            ]);
        });
    }

    /**
     * What the latest whole-register run found that the live list cannot re-check (it compares the register with the
     * anchors only): a record's disagreement with the chain itself (its status, the commitment or keys the chain
     * holds), the audit batches and the anomalies. They stand until the next full run. A record the run found altered
     * in the register (commitment_mismatch, unencodable, record_missing) is re-checked live, so it is left out here.
     *
     * @param array<string, mixed>|null $latest the latest cron/manual run with its report
     * @param list<array<string, mixed>> $records the live list
     * @return array{count: int, records: list<array<string, mixed>>, record_count: int, batches: int, anomalies: int, resolved: int}
     */
    private function openFindings(?array $latest, array $records): array
    {
        $report = $latest['report'] ?? null;
        if (!is_array($report) || ($latest['status'] ?? null) !== 'mismatch') {
            return self::noOpenFindings();
        }
        $live = [];
        foreach ($records as $record) {
            $live[$record['type'] . ':' . $record['id']] = $record['state'];
        }
        $open = [];
        $resolved = 0;
        foreach ((array) ($report['records'] ?? []) as $record) {
            if (!is_array($record) || ($record['state'] ?? null) !== IntegrityChecker::MISMATCH) {
                continue;
            }
            $chainSide = array_values(array_filter(
                (array) ($record['findings'] ?? []),
                static fn (mixed $f): bool => is_array($f) && !in_array($f['code'] ?? '', self::REGISTER_SIDE, true),
            ));
            if ($chainSide !== []) {
                $open[] = ['type' => (string) $record['type'], 'id' => (string) $record['id'], 'finding' => $chainSide[0], 'label' => null];
            } elseif (($live[$record['type'] . ':' . $record['id']] ?? null) === IntegrityChecker::MATCH) {
                $resolved++;
            }
        }
        foreach (array_slice($open, 0, 3, true) as $i => $item) {
            if (in_array($item['type'], IntegrityRepository::RECORD_TYPES, true)) {
                $open[$i]['label'] = $this->repo->labels($item['type'], [$item['id']])[$item['id']] ?? null;
            }
        }
        $batches = (int) ($report['counts']['batch_problems'] ?? 0);
        $anomalies = (int) ($report['counts']['anomalies'] ?? 0);

        return [
            'count' => count($open) + $batches + $anomalies,
            'records' => array_slice($open, 0, 3),
            'record_count' => count($open),
            'batches' => $batches,
            'anomalies' => $anomalies,
            'resolved' => $resolved,
        ];
    }

    /**
     * @return array{count: int, records: list<array<string, mixed>>, record_count: int, batches: int, anomalies: int, resolved: int}
     */
    private static function noOpenFindings(): array
    {
        return ['count' => 0, 'records' => [], 'record_count' => 0, 'batches' => 0, 'anomalies' => 0, 'resolved' => 0];
    }

    /**
     * @param list<array<string, mixed>> $records
     * @return array<string, int>
     */
    private static function countStates(array $records): array
    {
        $counts = array_fill_keys(self::FILTERS, 0);
        $counts['all'] = count($records);
        foreach ($records as $record) {
            $counts[$record['state']] = ($counts[$record['state']] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * Each record type's counts by state (every type listed, zeros included).
     *
     * @param list<array<string, mixed>> $records
     * @return array<string, array<string, int>>
     */
    private static function typeSummary(array $records): array
    {
        $out = [];
        foreach (IntegrityRepository::RECORD_TYPES as $type) {
            $out[$type] = self::countStates(array_values(array_filter($records, static fn (array $r): bool => $r['type'] === $type)));
        }

        return $out;
    }

    /**
     * One cell per record, grouped by type (the unit matrix on the panel): each record's state.
     *
     * @param list<array<string, mixed>> $records
     * @return list<array{type: string, cells: list<string>}>
     */
    private static function grid(array $records): array
    {
        $groups = [];
        foreach (IntegrityRepository::RECORD_TYPES as $type) {
            $cells = [];
            foreach ($records as $record) {
                if ($record['type'] === $type) {
                    $cells[] = (string) $record['state'];
                }
            }
            if ($cells !== []) {
                $groups[] = ['type' => $type, 'cells' => $cells];
            }
        }

        return $groups;
    }

    /**
     * The tenancy the demo spotlight offers: one the demo has already tampered with (so it can be restored), or else
     * one that matches the chain, a seeded demo tenancy first, then a two-party attestation.
     *
     * @param list<array<string, mixed>> $records
     * @return array{id: string, label: string|null, state: string}|null
     */
    private static function demoRecord(array $records): ?array
    {
        $pick = null;
        $rank = 9;
        foreach ($records as $record) {
            if ($record['type'] !== 'tenancy' || $record['block_number'] === null) {
                continue;
            }
            $fields = [];
            foreach ($record['findings'] as $finding) {
                $fields = array_merge($fields, (array) ($finding['fields'] ?? []));
            }
            // A seeded demo tenancy (TN-DEMO-…) before anything a rehearsal or bin/chain-e2e.php created (review P2-11).
            $seeded = str_contains((string) ($record['label'] ?? ''), self::DEMO_REFERENCE);
            $twoParty = $record['action'] !== ChainActions::IMPORT_TENANCY;
            $r = match (true) {
                $record['state'] === IntegrityChecker::MISMATCH && $fields === [TamperSimulationService::FIELD] => 0,
                $record['state'] !== IntegrityChecker::MATCH => 9,
                $seeded && $twoParty => 1,
                $seeded => 2,
                $twoParty => 3,
                default => 4,
            };
            if ($r < $rank) {
                [$pick, $rank] = [$record, $r];
            }
        }

        return $pick === null ? null : ['id' => (string) $pick['id'], 'label' => $pick['label'], 'state' => (string) $pick['state']];
    }

    // ---- end integrity-viz ------------------------------------------------------------------------------------------

    /**
     * Runs the full check now (trigger 'manual').
     *
     * @return array<string, mixed> the finished integrity_checks row with 'report'
     */
    public function runNow(AuthUser $admin): array
    {
        $this->guard->authorize($admin, 'integrity.run', []);
        if (!$this->mode->enabled()) {
            throw HttpException::notFound('The blockchain layer is switched off.');
        }

        return $this->checker->run('manual', $admin);
    }

    /**
     * @param array<string, mixed>|null $row
     * @return array<string, mixed>|null
     */
    private static function withReport(?array $row): ?array
    {
        if ($row === null) {
            return null;
        }
        $report = json_decode((string) ($row['report_json'] ?? ''), true);
        $row['report'] = is_array($report) ? $report : null;
        unset($row['report_json']);

        return $row;
    }
}
