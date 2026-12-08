<?php

declare(strict_types=1);

namespace Tests\Unit\Chain;

use App\Services\Chain\ChainActions;
use App\Services\Chain\Network\AttestationGraphBuilder;
use App\Services\Chain\Network\ForceLayout;
use App\Services\Chain\Network\LabelPlacer;
use PHPUnit\Framework\TestCase;

/**
 * The attestation network's pure parts (prompt feature 6): the deterministic force layout, the graph builder
 * (nodes, edges, provenance, and what each viewer may read) and the hub-label placement.
 */
final class AttestationNetworkTest extends TestCase
{
    private const AGENCY = '10000000-0000-4000-8000-000000000001';
    private const INDIVIDUAL = '10000000-0000-4000-8000-000000000002';
    private const COUNCIL = '10000000-0000-4000-8000-000000000003';
    private const P1 = '20000000-0000-4000-8000-000000000001';
    private const P2 = '20000000-0000-4000-8000-000000000002';
    private const T1 = '30000000-0000-4000-8000-000000000001';
    private const T2 = '30000000-0000-4000-8000-000000000002';
    private const T3 = '30000000-0000-4000-8000-000000000003';
    private const TP1 = '40000000-0000-4000-8000-000000000001';
    private const TP2 = '40000000-0000-4000-8000-000000000002';
    private const C1 = '50000000-0000-4000-8000-000000000001';
    private const LANDLORD_WALLET = '0x22d491bde2303f2f43325b2108d26f1eaba1e32b';
    private const COUNCIL_WALLET = '0xffcf8fdee72ac11b5c542428b35eef5769c409f0';
    private const TENANT_WALLET = '0xd03ea8624c8c5987235048901fb614fdca89b117';
    private const STRANGER_WALLET = '0x95ced938f7991cd0dfcb48f0a06a40fa1af46ebc';
    private const SYSTEM = '0x90f8bf6a479f320ead074411a4b0e7944ea8c9c1';

    // ------------------------------------------------------------------ ForceLayout

    public function testTheLayoutIsTheSameEveryTimeWhateverTheInputOrder(): void
    {
        [$nodes, $edges] = self::register(40, 90, 3);
        $first = ForceLayout::run($nodes, $edges);
        $this->assertSame($first, ForceLayout::run($nodes, $edges), 'same input, same picture');

        mt_srand(99);
        shuffle($nodes);
        shuffle($edges);
        // An edge given the other way round is the same edge.
        $edges = array_map(static fn (array $e): array => ['source' => $e['target'], 'target' => $e['source']] + $e, $edges);
        $this->assertSame($first, ForceLayout::run($nodes, $edges), 'the order of nodes and edges never moves a node');
    }

    public function testAnotherSeedGivesAnotherPictureOfTheSameGraph(): void
    {
        [$nodes, $edges] = self::register(10, 20, 2);
        $this->assertNotSame(
            ForceLayout::run($nodes, $edges)['positions'],
            ForceLayout::run($nodes, $edges, ['seed' => 7])['positions'],
        );
    }

    public function testEveryNodeIsInsideTheFrameAndNoTwoGlyphsOverlap(): void
    {
        [$nodes, $edges] = self::register(30, 70, 3);
        $out = ForceLayout::run($nodes, $edges, ['padding' => 20]);
        $this->assertCount(count($nodes), $out['positions']);
        $radius = array_column($nodes, 'radius', 'key');
        foreach ($out['positions'] as $key => $p) {
            $this->assertGreaterThanOrEqual(20 + $radius[$key] - 0.1, $p['x'], $key);
            $this->assertLessThanOrEqual($out['width'] - 20 - $radius[$key] + 0.1, $p['x'], $key);
            $this->assertGreaterThanOrEqual(20 + $radius[$key] - 0.1, $p['y'], $key);
            $this->assertLessThanOrEqual($out['height'] - 20 - $radius[$key] + 0.1, $p['y'], $key);
        }
        $keys = array_keys($out['positions']);
        $overlaps = 0;
        foreach ($keys as $i => $a) {
            foreach (array_slice($keys, $i + 1) as $b) {
                $d = hypot($out['positions'][$a]['x'] - $out['positions'][$b]['x'], $out['positions'][$a]['y'] - $out['positions'][$b]['y']);
                $overlaps += $d < $radius[$a] + $radius[$b] ? 1 : 0;
            }
        }
        $this->assertSame(0, $overlaps);
    }

    public function testAClusterStaysTogether(): void
    {
        [$nodes, $edges] = self::register(24, 0, 2);
        $out = ForceLayout::run($nodes, $edges)['positions'];
        // Each landlord's properties sit nearer their own landlord than the other one, on average.
        foreach (['l0' => 'l1', 'l1' => 'l0'] as $own => $other) {
            $near = $far = 0.0;
            foreach ($nodes as $node) {
                if (($node['group'] ?? null) === $own && $node['key'] !== $own) {
                    $near += hypot($out[$node['key']]['x'] - $out[$own]['x'], $out[$node['key']]['y'] - $out[$own]['y']);
                    $far += hypot($out[$node['key']]['x'] - $out[$other]['x'], $out[$node['key']]['y'] - $out[$other]['y']);
                }
            }
            $this->assertLessThan($far, $near, $own);
        }
    }

    public function testAnEmptyGraphHasNoPositions(): void
    {
        $this->assertSame([], ForceLayout::run([], [])['positions']);
        $one = ForceLayout::run([['key' => 'solo', 'radius' => 6]], [['source' => 'solo', 'target' => 'nowhere']]);
        $this->assertCount(1, $one['positions']);
    }

    // ------------------------------------------------------------------ AttestationGraphBuilder

    public function testTheGraphJoinsLandlordCouncilPropertyTenantAndPlatform(): void
    {
        $graph = AttestationGraphBuilder::build(self::anchors(), self::rows(), AttestationGraphBuilder::MODE_NAMES);
        $byKey = array_column($graph['nodes'], null, 'key');

        $this->assertSame(
            ['platform' => 1, 'council' => 1, 'landlord' => 2, 'property' => 2, 'tenant' => 2],
            array_count_values(array_column($graph['nodes'], 'kind')),
        );
        $this->assertSame('Stand 12 Avondale', $byKey['property:' . self::P1]['label']);
        $this->assertSame('Tendai Moyo', $byKey['tenant:' . self::TP1]['label']);
        $this->assertSame('Harare City Council', $byKey['inst:' . self::COUNCIL]['label']);

        $edges = self::edgesByKind($graph);
        // P1: anchored by the agency's wallet (demo key) and endorsed by the council's (demo key).
        $this->assertSame(['reenacted' => 1], $edges['managed:inst:' . self::AGENCY . '>property:' . self::P1]['origins']);
        $this->assertSame(['reenacted' => 1], $edges['endorsed:inst:' . self::COUNCIL . '>property:' . self::P1]['origins']);
        // T1: proposed by the landlord (demo key), confirmed by the tenant who proved their key: two-party.
        $tenancy = $edges['tenancy:property:' . self::P1 . '>tenant:' . self::TP1];
        $this->assertSame(2, $tenancy['count']);
        $this->assertSame(1, $tenancy['two_party']);
        $this->assertSame(['attested' => 1, 'reenacted' => 1], $tenancy['origins']);
        $this->assertFalse($tenancy['imported']);
        $this->assertSame(['TN-AAAA-0001'], $tenancy['records']);
        // T2: imported history, drawn dashed; P2 imported with its endorsement, which comes from the platform.
        $this->assertTrue($edges['tenancy:property:' . self::P2 . '>tenant:' . self::TP2]['imported']);
        $this->assertTrue($edges['endorsed:platform>property:' . self::P2]['imported']);
        // The certificate: issued by the system and later revoked; two attestations, dated by the register.
        $certificate = $edges['certificate:platform>tenant:' . self::TP1];
        $this->assertSame(['system' => 2], $certificate['origins']);
        $this->assertSame(['2025-02-01', '2025-06-30'], $certificate['dates']);
        // Ids are graph-local, never the register's.
        foreach ($graph['nodes'] as $node) {
            $this->assertMatchesRegularExpression('/^n\d+$/', $node['id']);
        }
        foreach ($graph['edges'] as $edge) {
            $this->assertMatchesRegularExpression('/^e\d+$/', $edge['id']);
        }
    }

    public function testAProposalNobodyConfirmedIsNotARelationship(): void
    {
        $graph = AttestationGraphBuilder::build(self::anchors(), self::rows(), AttestationGraphBuilder::MODE_NAMES);
        $this->assertArrayNotHasKey('tenant:' . self::T3, array_column($graph['nodes'], null, 'key'));
        foreach ($graph['edges'] as $edge) {
            $this->assertNotContains('TN-AAAA-0003', $edge['records']);
        }
    }

    public function testAWalletNobodyIsLinkedToIsUnattributed(): void
    {
        $anchors = self::anchors();
        $anchors[1]['tx_from'] = '0x' . str_repeat('ab', 20);
        $graph = AttestationGraphBuilder::build($anchors, self::rows(), AttestationGraphBuilder::MODE_NAMES);
        $this->assertSame(['unattributed' => 1], self::edgesByKind($graph)['endorsed:inst:' . self::COUNCIL . '>property:' . self::P1]['origins']);
    }

    public function testAnAuditorSeesRoleLabelsOnlyAndNoLinks(): void
    {
        $rows = self::rows();
        $link = static fn (string $kind, string $ref, array $node): string => '/admin/' . $kind . '/' . $ref;
        $graph = AttestationGraphBuilder::build(self::anchors(), $rows, AttestationGraphBuilder::MODE_ROLES, $link);
        // Everything the page may print (the stable 'key' only positions a node and is never rendered).
        $json = json_encode([
            array_map(static fn (array $n): array => array_diff_key($n, ['key' => true, 'group' => true]), $graph['nodes']),
            $graph['edges'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        $secrets = ['Tendai Moyo', 'Farai Mazarura', 'Chipo Mutasa', 'Stand 12', 'Avondale', 'TN-AAAA', 'POR-2025'];
        $secrets = array_merge($secrets, [self::P1, self::TP1, self::INDIVIDUAL]);
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $json, $secret . ' must not reach an auditor');
        }
        $labels = array_column($graph['nodes'], 'label', 'kind');
        $byKind = [];
        foreach ($graph['nodes'] as $node) {
            $byKind[$node['kind']][] = $node['label'];
            $this->assertNull($node['href']);
        }
        $this->assertSame(['Tenant 1', 'Tenant 2'], $byKind['tenant']);
        $this->assertSame(['Property 1', 'Property 2'], $byKind['property']);
        $this->assertContains('Individual landlord 1', $byKind['landlord'], 'a person who lets their own property is not named');
        $this->assertContains('Kopje Property Managers', $byKind['landlord'], 'an organisation keeps its name');
        $this->assertSame('POTVMS platform', $labels['platform']);

        // The administrator gets names and links.
        $admin = AttestationGraphBuilder::build(self::anchors(), $rows, AttestationGraphBuilder::MODE_NAMES, $link);
        $byKey = array_column($admin['nodes'], null, 'key');
        $this->assertSame('/admin/tenant/' . self::TP1 . '-user', $byKey['tenant:' . self::TP1]['href']);
        $this->assertSame('/admin/tenant/' . self::TP2 . '-user', $byKey['tenant:' . self::TP2]['href']);
    }

    public function testATenantOpensTheProvenanceOfTheirLatestCertificate(): void
    {
        $link = static fn (string $kind, string $ref, array $node): ?string => $kind === 'tenant'
            ? ($node['certificate']['request_id'] ?? 'account:' . $ref)
            : null;
        $graph = AttestationGraphBuilder::build(self::anchors(), self::rows(), AttestationGraphBuilder::MODE_NAMES, $link);
        $byKey = array_column($graph['nodes'], null, 'key');
        $this->assertSame('request-c1', $byKey['tenant:' . self::TP1]['href']);
        $this->assertSame('account:' . self::TP2 . '-user', $byKey['tenant:' . self::TP2]['href'], 'no certificate: the account');
    }

    public function testTheGraphDoesNotDependOnTheOrderOfItsRows(): void
    {
        $anchors = self::anchors();
        $first = AttestationGraphBuilder::build($anchors, self::rows(), AttestationGraphBuilder::MODE_ROLES);
        mt_srand(3);
        shuffle($anchors);
        $this->assertSame($first, AttestationGraphBuilder::build($anchors, self::rows(), AttestationGraphBuilder::MODE_ROLES));
    }

    public function testTheOriginOfEachKindOfAnchor(): void
    {
        $bindings = [self::TENANT_WALLET => 'signature', self::LANDLORD_WALLET => 'demo_seed'];
        $this->assertSame('imported', AttestationGraphBuilder::originOf(['action' => 'import_tenancy', 'signing_path' => 'B'], $bindings));
        $this->assertSame('system', AttestationGraphBuilder::originOf(['action' => 'issue_certificate', 'signing_path' => 'B'], $bindings));
        $pathA = static fn (string $action, ?string $from): array => ['action' => $action, 'signing_path' => 'A', 'tx_from' => $from];
        $this->assertSame('attested', AttestationGraphBuilder::originOf($pathA('confirm_tenancy', strtoupper(self::TENANT_WALLET)), $bindings));
        $this->assertSame('reenacted', AttestationGraphBuilder::originOf($pathA('propose_tenancy', self::LANDLORD_WALLET), $bindings));
        $this->assertSame('unattributed', AttestationGraphBuilder::originOf($pathA('endorse_property', null), $bindings));
    }

    // ------------------------------------------------------------------ LabelPlacer

    public function testHubLabelsNeverOverlapAndACrowdedMinorLabelIsDropped(): void
    {
        $labels = [];
        $glyphs = [];
        foreach (range(0, 5) as $i) {
            $labels[] = ['id' => 'n' . $i, 'x' => 300.0 + $i * 6, 'y' => 200.0, 'r' => 8.0, 'text' => 'Stand ' . (1000 + $i) . ' Avondale',
                'major' => $i < 2, 'rank' => 10 - $i];
            $glyphs[] = ['x' => 300.0 + $i * 6, 'y' => 200.0, 'r' => 8.0];
        }
        $placed = LabelPlacer::place($labels, $glyphs, 1120, 700);
        $this->assertArrayHasKey('n0', $placed);
        $this->assertArrayHasKey('n1', $placed, 'major labels are always placed');
        $this->assertLessThan(6, count($placed), 'six labels on one spot cannot all fit');
        $this->assertSame($placed, LabelPlacer::place(array_reverse($labels), $glyphs, 1120, 700), 'deterministic');
        foreach ($placed as $at) {
            $this->assertContains($at['anchor'], ['start', 'end', 'middle']);
        }
    }

    // ------------------------------------------------------------------ fixtures

    /**
     * A register-shaped graph: landlords (clusters), a council and the platform as hubs, properties, tenants.
     *
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private static function register(int $properties, int $tenants, int $landlords): array
    {
        $nodes = [['key' => 'platform', 'radius' => 16.0], ['key' => 'council', 'radius' => 13.0]];
        $edges = [];
        for ($l = 0; $l < $landlords; $l++) {
            $nodes[] = ['key' => 'l' . $l, 'radius' => 12.0, 'group' => 'l' . $l];
        }
        for ($p = 0; $p < $properties; $p++) {
            $l = 'l' . ($p % $landlords);
            $nodes[] = ['key' => 'p' . $p, 'radius' => 7.0, 'group' => $l];
            $edges[] = ['source' => $l, 'target' => 'p' . $p, 'weight' => 1];
            if ($p % 3 !== 0) {
                $edges[] = ['source' => 'council', 'target' => 'p' . $p, 'weight' => 1];
            }
        }
        for ($t = 0; $t < $tenants; $t++) {
            $p = ($t * 7) % max(1, $properties);
            $nodes[] = ['key' => 't' . $t, 'radius' => 6.0, 'group' => 'l' . ($p % $landlords)];
            $edges[] = ['source' => 'p' . $p, 'target' => 't' . $t, 'weight' => 2];
            if ($t % 4 !== 0) {
                $edges[] = ['source' => 'platform', 'target' => 't' . $t, 'weight' => 1 + $t % 3];
            }
        }

        return [$nodes, $edges];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function anchors(): array
    {
        $a = static fn (int $block, string $type, string $id, string $action, string $path, ?string $from, array $more = []): array => $more + [
            'id' => sprintf('a%04d', $block),
            'record_type' => $type,
            'record_id' => $id,
            'action' => $action,
            'signing_path' => $path,
            'tx_hash' => '0x' . str_pad(dechex($block), 64, '0', STR_PAD_LEFT),
            'block_number' => $block,
            'block_timestamp' => 1790000000 + $block,
            'actor_user_id' => null,
            'actor_institution_id' => null,
            'tx_from' => $from,
            'log_index' => 0,
            'args_json' => null,
        ];

        return [
            $a(10, 'property', self::P1, ChainActions::ANCHOR_PROPERTY, 'A', self::LANDLORD_WALLET),
            $a(11, 'property', self::P1, ChainActions::ENDORSE_PROPERTY, 'A', self::COUNCIL_WALLET, ['actor_institution_id' => self::COUNCIL]),
            $a(12, 'property', self::P2, ChainActions::IMPORT_PROPERTY, 'B', self::SYSTEM, ['args_json' => '{"endorsed":true}']),
            $a(13, 'tenancy', self::T1, ChainActions::PROPOSE_TENANCY, 'A', self::LANDLORD_WALLET),
            $a(14, 'tenancy', self::T1, ChainActions::CONFIRM_TENANCY, 'A', self::TENANT_WALLET),
            $a(15, 'tenancy', self::T2, ChainActions::IMPORT_TENANCY, 'B', self::SYSTEM),
            // A proposal the tenant never confirmed: one side's claim.
            $a(16, 'tenancy', self::T3, ChainActions::PROPOSE_TENANCY, 'A', self::LANDLORD_WALLET),
            $a(17, 'certificate', self::C1, ChainActions::ISSUE_CERTIFICATE, 'B', self::SYSTEM),
            $a(18, 'certificate', self::C1, ChainActions::REVOKE_CERTIFICATE, 'B', self::SYSTEM),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function rows(): array
    {
        return [
            'properties' => [
                self::P1 => ['id' => self::P1, 'stand_number' => 'STAND 12 AVONDALE', 'city' => 'Harare', 'locality' => 'Avondale',
                    'managed_by_institution_id' => self::AGENCY, 'created_at' => '2024-01-10 09:00:00', 'endorsed_at' => '2024-01-12 10:00:00'],
                self::P2 => ['id' => self::P2, 'stand_number' => 'STAND 40 MABELREIGN', 'city' => 'Harare', 'locality' => 'Mabelreign',
                    'managed_by_institution_id' => self::INDIVIDUAL, 'created_at' => '2023-06-01 09:00:00', 'endorsed_at' => '2023-06-02 09:00:00'],
            ],
            'tenancies' => [
                self::T1 => ['id' => self::T1, 'reference' => 'TN-AAAA-0001', 'property_id' => self::P1, 'tenant_profile_id' => self::TP1,
                    'start_date' => '2025-01-01', 'confirmed_at' => '2024-12-20 10:00:00', 'created_at' => '2024-12-18 10:00:00', 'ended_at' => null],
                self::T2 => ['id' => self::T2, 'reference' => 'TN-AAAA-0002', 'property_id' => self::P2, 'tenant_profile_id' => self::TP2,
                    'start_date' => '2023-07-01', 'confirmed_at' => '2023-06-25 10:00:00', 'created_at' => '2023-06-20 10:00:00', 'ended_at' => null],
                self::T3 => ['id' => self::T3, 'reference' => 'TN-AAAA-0003', 'property_id' => self::P1, 'tenant_profile_id' => null,
                    'start_date' => '2026-10-01', 'confirmed_at' => null, 'created_at' => '2026-09-20 10:00:00', 'ended_at' => null],
            ],
            'certificates' => [
                self::C1 => ['id' => self::C1, 'reference' => 'POR-2025-ABC123', 'verification_request_id' => 'request-c1',
                    'tenancy_id' => self::T1, 'tenant_profile_id' => self::TP1,
                    'issued_at' => '2025-02-01 09:00:00', 'revoked_at' => '2025-06-30 12:00:00'],
            ],
            'tenants' => [
                self::TP1 => ['user_id' => self::TP1 . '-user', 'name' => 'Tendai Moyo'],
                self::TP2 => ['user_id' => self::TP2 . '-user', 'name' => 'Farai Mazarura'],
            ],
            'institutions' => [
                self::AGENCY => ['id' => self::AGENCY, 'name' => 'Kopje Property Managers', 'code' => 'KOPJE', 'type' => 'managing_agency'],
                self::INDIVIDUAL => [
                    'id' => self::INDIVIDUAL, 'name' => 'Chipo Mutasa (individual landlord)', 'code' => 'LL-CHIPO', 'type' => 'individual_landlord',
                ],
                self::COUNCIL => ['id' => self::COUNCIL, 'name' => 'Harare City Council', 'code' => 'HRE-CC', 'type' => 'council'],
            ],
            'bindings' => [
                self::LANDLORD_WALLET => 'demo_seed',
                self::COUNCIL_WALLET => 'demo_seed',
                self::TENANT_WALLET => 'signature',
                self::STRANGER_WALLET => 'signature',
            ],
        ];
    }

    /**
     * Edges keyed "kind:source>target" by the nodes' stable keys.
     *
     * @param array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>} $graph
     * @return array<string, array<string, mixed>>
     */
    private static function edgesByKind(array $graph): array
    {
        $keys = array_column($graph['nodes'], 'key', 'id');
        $out = [];
        foreach ($graph['edges'] as $edge) {
            $out[$edge['kind'] . ':' . $keys[$edge['source']] . '>' . $keys[$edge['target']]] = $edge;
        }

        return $out;
    }
}
