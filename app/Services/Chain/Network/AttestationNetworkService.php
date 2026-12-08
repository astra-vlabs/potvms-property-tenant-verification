<?php

declare(strict_types=1);

namespace App\Services\Chain\Network;

use App\Core\AuthUser;
use App\Core\Crypto;
use App\Core\Database;
use App\Repositories\AttestationNetworkRepository;
use App\Services\Audit;
use App\Services\Chain\ChainClients;
use App\Services\Chain\ChainDeploymentException;
use App\Services\Chain\ChainMode;
use App\Services\Guards\ChainNetworkGuard;

/**
 * The attestation network page (prompt feature 6: /admin/chain/network for the platform admin, /audit/network for an
 * oversight auditor). It reads the confirmed anchors of the running chain instance (the indexer's last word: the page
 * never calls the node), builds the graph (AttestationGraphBuilder), lays it out server-side (ForceLayout, a fixed
 * seed, so the picture is the same on every load and in every screenshot) and applies the viewer's date range and
 * record types.
 *
 * Positions always come from the WHOLE graph, so a filtered view, and the script's replay of the register's growth,
 * show each node where it always stands: the network grows in place instead of rearranging.
 *
 * Guarded (ChainNetworkGuard: network.view; network.names decides names or role labels) and audited as
 * chain.network.view with counts and the filter only. Tenant names are decrypted for the administrator alone.
 */
final class AttestationNetworkService
{
    public const AUDIT_VIEW = 'chain.network.view';

    /** The tall (phone) frame: label size in its units and how much the stylesheet enlarges its glyphs. */
    public const TALL_LABEL_SIZE = 22.0;
    public const TALL_GLYPH_SCALE = 1.6;

    public function __construct(
        private readonly Database $db,
        private readonly ChainMode $mode,
        private readonly ChainClients $clients,
        private readonly ChainNetworkGuard $guard,
        private readonly AttestationNetworkRepository $repo,
        private readonly Crypto $crypto,
        private readonly Audit $audit,
    ) {
    }

    /**
     * @param array{from?: string|null, to?: string|null, types?: list<string>|null} $filter dates as Y-m-d
     * @return array<string, mixed>
     */
    public function network(AuthUser $viewer, array $filter = []): array
    {
        $this->guard->authorize($viewer, 'network.view', []);
        $mode = $this->guard->can($viewer, 'network.names', []) ? AttestationGraphBuilder::MODE_NAMES : AttestationGraphBuilder::MODE_ROLES;
        $types = array_values(array_intersect(array_keys(AttestationGraphBuilder::TYPES), (array) ($filter['types'] ?? [])));
        $types = $types === [] ? array_keys(AttestationGraphBuilder::TYPES) : $types;
        $from = self::date($filter['from'] ?? null);
        $to = self::date($filter['to'] ?? null);
        if ($from !== null && $to !== null && $from > $to) {
            [$from, $to] = [$to, $from];
        }
        $base = [
            'state' => 'ready',
            'mode' => $mode,
            'enabled' => $this->mode->enabled(),
            'guard_problem' => $this->mode->configured() ? $this->mode->guardProblem() : null,
            'filter' => ['from' => $from, 'to' => $to, 'types' => $types, 'active' => $from !== null || $to !== null || count($types) < 3],
            'width' => ForceLayout::WIDTH,
            'height' => ForceLayout::HEIGHT,
            'nodes' => [],
            'edges' => [],
            'bounds' => null,
            'months' => [],
            'stats' => self::emptyStats(),
            'totals' => self::emptyStats(),
        ];
        if (!$base['enabled']) {
            return ['state' => 'off'] + $base;
        }
        try {
            $genesis = $this->clients->deployment()->genesisHash();
        } catch (ChainDeploymentException) {
            return ['state' => 'no_deployment'] + $base;
        }

        $graph = $this->graph($genesis, $mode);
        $layout = ForceLayout::run(
            array_map(static fn (array $n): array => ['key' => $n['key'], 'radius' => $n['radius'], 'group' => $n['group']], $graph['nodes']),
            array_map(
                static fn (array $e): array => ['source' => $e['source'], 'target' => $e['target'], 'weight' => $e['count']],
                self::withKeys($graph),
            ),
        );
        $shown = self::filtered($graph, $layout['positions'], $from, $to, $types);

        $this->db->transaction(function () use ($mode, $shown, $from, $to, $types): void {
            $this->audit->record(self::AUDIT_VIEW, context: [
                'mode' => $mode,
                'nodes' => count($shown['nodes']),
                'edges' => count($shown['edges']),
                'attestations' => $shown['stats']['attestations'],
                'from' => $from,
                'to' => $to,
                'types' => implode(',', $types),
            ]);
        });

        return [
            'state' => $graph['edges'] === [] ? 'empty' : 'ready',
            'width' => $layout['width'],
            'height' => $layout['height'],
            'nodes' => $shown['nodes'],
            'edges' => $shown['edges'],
            'bounds' => self::bounds($graph['edges']),
            'months' => self::months($shown['edges']),
            'stats' => $shown['stats'],
            'totals' => self::stats($graph['nodes'], $graph['edges']),
        ] + $base;
    }

    /**
     * The whole graph of the running chain instance, labelled for the viewer's mode.
     *
     * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>}
     */
    private function graph(string $genesis, string $mode): array
    {
        $anchors = $this->repo->confirmedAnchors($genesis);
        $ids = ['property' => [], 'tenancy' => [], 'certificate' => []];
        $senders = [];
        $institutions = [];
        foreach ($anchors as $anchor) {
            $ids[(string) $anchor['record_type']][] = (string) $anchor['record_id'];
            if (is_string($anchor['tx_from'] ?? null)) {
                $senders[] = strtolower($anchor['tx_from']);
            }
            if (is_string($anchor['actor_institution_id'] ?? null)) {
                $institutions[] = $anchor['actor_institution_id'];
            }
        }
        $certificates = $this->repo->certificates($ids['certificate']);
        $tenancies = $this->repo->tenancies(array_merge($ids['tenancy'], array_map(
            static fn (array $c): string => (string) $c['tenancy_id'],
            array_values($certificates),
        )));
        $properties = $this->repo->properties(array_merge($ids['property'], array_map(
            static fn (array $t): string => (string) $t['property_id'],
            array_values($tenancies),
        )));
        $profileIds = array_filter(array_merge(
            array_map(static fn (array $t): ?string => $t['tenant_profile_id'] ?? null, array_values($tenancies)),
            array_map(static fn (array $c): ?string => $c['tenant_profile_id'] ?? null, array_values($certificates)),
        ));
        $tenants = [];
        foreach ($this->repo->tenantProfiles(array_values(array_map('strval', $profileIds))) as $id => $profile) {
            $tenants[$id] = [
                'user_id' => (string) $profile['user_id'],
                // Decrypted only for the administrator: an auditor's graph never holds a name, even in memory.
                'name' => $mode === AttestationGraphBuilder::MODE_NAMES ? $this->crypto->decryptNullable($profile['full_name_encrypted']) : null,
            ];
        }
        foreach ($properties as $property) {
            $institutions[] = (string) $property['managed_by_institution_id'];
        }

        return AttestationGraphBuilder::build($anchors, [
            'properties' => $properties,
            'tenancies' => $tenancies,
            'certificates' => $certificates,
            'tenants' => $tenants,
            'institutions' => $this->repo->institutions(array_values(array_unique($institutions))),
            'bindings' => $this->repo->bindingSources($senders),
        ], $mode, self::link(...));
    }

    /**
     * Where a node opens, for the administrator: the record's own page. A tenant opens the provenance timeline of
     * their latest certificate (the certificate's request page, #provenance), or their account when they hold none.
     *
     * @param array<string, mixed> $node
     */
    private static function link(string $kind, string $ref, array $node): ?string
    {
        return match ($kind) {
            'property' => url('/admin/properties/' . $ref),
            'landlord', 'council' => url('/admin/institutions/' . $ref),
            'platform' => url('/admin/certificates'),
            'tenant' => isset($node['certificate']['request_id'])
                ? url('/admin/verification-requests/' . $node['certificate']['request_id']) . '#provenance'
                : url('/admin/users/' . $ref),
            default => null,
        };
    }

    /**
     * The edges with the nodes' stable keys (the layout works on keys, so numbering never moves a node).
     *
     * @param array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>} $graph
     * @return list<array<string, mixed>>
     */
    private static function withKeys(array $graph): array
    {
        $keys = array_column($graph['nodes'], 'key', 'id');

        return array_map(static fn (array $e): array => ['source' => $keys[$e['source']], 'target' => $keys[$e['target']]] + $e, $graph['edges']);
    }

    /**
     * The part of the graph the viewer asked for, placed: an edge keeps the attestations dated inside the range and
     * of a chosen type; a node stays while one of its edges does, sized by the degree it has in what is shown.
     *
     * @param array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>} $graph
     * @param array<string, array{x: float, y: float}> $positions
     * @param list<string> $types
     * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>, stats: array<string, int>}
     */
    private static function filtered(array $graph, array $positions, ?string $from, ?string $to, array $types): array
    {
        $byId = [];
        foreach ($graph['nodes'] as $node) {
            $byId[$node['id']] = $node + $positions[$node['key']];
        }
        $edges = [];
        $degree = [];
        foreach ($graph['edges'] as $edge) {
            if (!in_array($edge['type'], $types, true)) {
                continue;
            }
            $dates = array_values(array_filter(
                $edge['dates'],
                static fn (string $d): bool => ($from === null || $d >= $from) && ($to === null || $d <= $to),
            ));
            if ($dates === []) {
                continue;
            }
            $source = $byId[$edge['source']];
            $target = $byId[$edge['target']];
            $edges[] = [
                'shown' => count($dates),
                'shown_dates' => $dates,
                'x1' => $source['x'],
                'y1' => $source['y'],
                'x2' => $target['x'],
                'y2' => $target['y'],
                'width' => self::strokeWidth(count($dates)),
            ] + $edge;
            $degree[$edge['source']][$edge['target']] = true;
            $degree[$edge['target']][$edge['source']] = true;
        }
        $nodes = [];
        foreach ($byId as $id => $node) {
            if (!isset($degree[$id])) {
                continue;
            }
            $node['shown_degree'] = count($degree[$id]);
            $node['shown_radius'] = AttestationGraphBuilder::radius($node['shown_degree']);
            $nodes[] = $node;
        }

        // Hub labels, placed so that none collides (the most connected chooses first): once for the wide frame, and
        // once for the tall one a phone gets (the same layout transposed: x and y swapped, so no second simulation).
        $hubs = array_values(array_filter($nodes, static fn (array $n): bool => $n['hub']));
        $placeIn = static function (bool $tall, float $size, float $scale) use ($hubs, $nodes): array {
            $at = static fn (array $n): array => $tall
                ? ['x' => (float) $n['y'], 'y' => (float) $n['x']]
                : ['x' => (float) $n['x'], 'y' => (float) $n['y']];

            return LabelPlacer::place(
                array_map(static fn (array $n): array => ['id' => $n['id'], 'r' => (float) $n['shown_radius'], 'text' => (string) $n['label'],
                    'major' => (bool) $n['major'], 'rank' => (int) $n['shown_degree']] + $at($n), $hubs),
                array_map(static fn (array $n): array => ['r' => (float) $n['shown_radius']] + $at($n), $nodes),
                $tall ? ForceLayout::HEIGHT : ForceLayout::WIDTH,
                $tall ? ForceLayout::WIDTH : ForceLayout::HEIGHT,
                $size,
                $scale,
            );
        };
        $wide = $placeIn(false, LabelPlacer::FONT_SIZE, 1.0);
        $tall = $placeIn(true, self::TALL_LABEL_SIZE, self::TALL_GLYPH_SCALE);
        foreach ($nodes as $i => $node) {
            $nodes[$i]['label_at'] = $wide[$node['id']] ?? null;
            $nodes[$i]['label_tall'] = $tall[$node['id']] ?? null;
        }

        // Drawing order: the most numerous (certificates) underneath, imported history under what parties signed.
        $layer = ['certificate' => 0, 'property' => 1, 'tenancy' => 2];
        usort($edges, static fn (array $a, array $b): int => [$layer[$a['type']], !$a['imported'], (int) substr($a['id'], 1)]
            <=> [$layer[$b['type']], !$b['imported'], (int) substr($b['id'], 1)]);

        return ['nodes' => $nodes, 'edges' => $edges, 'stats' => self::stats($nodes, $edges)];
    }

    /**
     * An edge's stroke in pixels (drawn non-scaling): 1.25px for one attestation, thicker by the log of the count.
     */
    public static function strokeWidth(int $count): float
    {
        return round(min(5.5, 1.25 + 1.1 * log(max(1, $count), 2)), 2);
    }

    /**
     * @param list<array<string, mixed>> $nodes
     * @param list<array<string, mixed>> $edges
     * @return array<string, int>
     */
    private static function stats(array $nodes, array $edges): array
    {
        $stats = self::emptyStats();
        foreach ($nodes as $node) {
            $stats['kind_' . $node['kind']]++;
        }
        $stats['nodes'] = count($nodes);
        $stats['edges'] = count($edges);
        foreach ($edges as $edge) {
            $count = (int) ($edge['shown'] ?? $edge['count']);
            $stats['attestations'] += $count;
            $stats['type_' . $edge['type']] += $count;
            $stats['two_party'] += (int) $edge['two_party'];
            $scale = $edge['count'] > 0 ? $count / $edge['count'] : 1;
            foreach ($edge['origins'] as $origin => $n) {
                // Within a date range the split by origin is shown in proportion (the table has every edge exactly).
                $stats['origin_' . $origin] += (int) round($n * $scale);
            }
        }

        return $stats;
    }

    /**
     * @return array<string, int>
     */
    private static function emptyStats(): array
    {
        $stats = ['nodes' => 0, 'edges' => 0, 'attestations' => 0, 'two_party' => 0];
        foreach (AttestationGraphBuilder::KINDS as $kind) {
            $stats['kind_' . $kind] = 0;
        }
        foreach (array_keys(AttestationGraphBuilder::TYPES) as $type) {
            $stats['type_' . $type] = 0;
        }
        foreach (AttestationGraphBuilder::ORIGINS as $origin) {
            $stats['origin_' . $origin] = 0;
        }

        return $stats;
    }

    /**
     * The first and last effective date of every attestation (the replay's range), or null.
     *
     * @param list<array<string, mixed>> $edges
     * @return array{from: string, to: string}|null
     */
    private static function bounds(array $edges): ?array
    {
        $dates = array_merge([], ...array_map(static fn (array $e): array => $e['dates'], $edges));
        $dates = array_values(array_filter($dates, static fn (string $d): bool => $d !== ''));
        if ($dates === []) {
            return null;
        }

        return ['from' => min($dates), 'to' => max($dates)];
    }

    /**
     * Attestations of what is shown per bucket, first to last with empty buckets kept (the replay's strip): per day
     * when they span at most 62 days, per calendar month otherwise. Keys are each bucket's first day (Y-m-d).
     *
     * @param list<array<string, mixed>> $edges
     * @return array<string, int>
     */
    private static function months(array $edges): array
    {
        $dates = [];
        foreach ($edges as $edge) {
            foreach ($edge['shown_dates'] as $date) {
                $dates[] = $date;
            }
        }
        if ($dates === []) {
            return [];
        }
        $first = new \DateTimeImmutable(min($dates));
        $last = new \DateTimeImmutable(max($dates));
        $daily = $first->diff($last)->days <= 62;
        $bucket = static fn (string $d): string => $daily ? $d : substr($d, 0, 7) . '-01';
        $counts = [];
        foreach ($dates as $date) {
            $counts[$bucket($date)] = ($counts[$bucket($date)] ?? 0) + 1;
        }
        $out = [];
        $cursor = new \DateTimeImmutable($bucket($first->format('Y-m-d')));
        while ($cursor <= $last) {
            $key = $cursor->format('Y-m-d');
            $out[$key] = $counts[$key] ?? 0;
            $cursor = $cursor->modify($daily ? '+1 day' : '+1 month');
        }

        return $out;
    }

    private static function date(mixed $value): ?string
    {
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1) {
            return null;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $value));

        return checkdate($m, $d, $y) ? $value : null;
    }
}
