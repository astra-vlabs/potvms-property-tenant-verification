<?php

declare(strict_types=1);

namespace Tests\Feature\Chain\Integrity;

use App\Core\Container;
use App\Repositories\ChainRecordRepository;
use App\Repositories\IntegrityRepository;
use App\Services\Audit;
use App\Services\Chain\AuditBatchService;
use App\Services\Chain\MerkleTree;
use App\Services\Chain\MerkleVisualiserService;
use App\Services\Chain\ProofService;
use App\Services\Chain\RecordCanonicaliser;
use Tests\Support\ChainFake;
use Tests\Support\FeatureTestCase;
use Tests\Support\IntegrityFactory;

/**
 * The Merkle visualiser (stage 7; docs/CHAIN-INTEGRITY.md §7; TC33, TC15): /audit/proofs/{id} for the platform admin
 * and oversight auditors, the proof data the page draws and its script recomputes (the entry as its RCS-1 record,
 * the path's geometry, the steps in words), the pending and failing states, the chain-off state, and the audit
 * log's "Proof" links.
 */
final class MerkleVisualiserTest extends FeatureTestCase
{
    private const UUID = '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i';

    private const ZERO = '0x0000000000000000000000000000000000000000000000000000000000000000';

    private ?IntegrityFactory $it = null;

    /** When this test began: audit rows older than it were committed by earlier runs. */
    private string $startedAt = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->startedAt = (string) $this->db->fetchValue('SELECT NOW(6)');
    }

    /**
     * Counts every audit row committed by earlier runs (audit_logs is append-only, so the shared test database's
     * uncollected backlog only grows) as collected, inside this test's transaction, so the batch holds this test's
     * own entries however large that backlog is.
     */
    private function collectEarlierRuns(): void
    {
        $this->db->run(
            'INSERT INTO audit_merkle_leaves (seq, audit_log_id, leaf_hash)
             SELECT ? + ROW_NUMBER() OVER (ORDER BY a.created_at, a.id), a.id, ?
               FROM audit_logs a
              WHERE a.created_at < ?
                AND NOT EXISTS (SELECT 1 FROM audit_merkle_leaves l WHERE l.audit_log_id = a.id)',
            [(int) $this->db->fetchValue('SELECT COALESCE(MAX(seq), 0) FROM audit_merkle_leaves'), self::ZERO, $this->startedAt],
        );
    }

    private function chainOn(): IntegrityFactory
    {
        $chain = ChainFake::install($this, $this->db);
        $this->it = new IntegrityFactory($this->factory, $chain, fn (): Container => $this->container());
        $this->it->emulate();

        return $this->it;
    }

    /**
     * Five audit entries batched (with any other entry this test wrote and not collected yet, e.g. its own
     * audit.search; the committed backlog of earlier runs is set aside first), anchored
     * on chain and applied; the batch and ITS ids in leaf order, and which of them are the five.
     *
     * @return array{batch: array<string, mixed>, ids: list<string>, mine: list<string>}
     */
    private function anchoredBatch(): array
    {
        $it = $this->it ?? $this->chainOn();
        $c = $it->c();
        for ($i = 0; $i < 5; $i++) {
            $c->get(Audit::class)->record('test.visualiser.entry', 'tenancy', '6f1c0c55-7a53-4f0e-9a7e-2f1f2b1b0c0' . $i, context: ['n' => $i]);
        }
        $this->collectEarlierRuns();
        $uncollected = (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM audit_logs a LEFT JOIN audit_merkle_leaves l ON l.audit_log_id = a.id WHERE l.audit_log_id IS NULL',
        );
        $built = $c->get(AuditBatchService::class)->buildNext($it->chain->deployment, min($uncollected, AuditBatchService::MAX_BATCH_SIZE));
        $it->chain->confirm((string) $built['anchor']['id']);
        $it->sync();
        $ids = array_map('strval', array_column($this->db->fetchAll(
            'SELECT audit_log_id FROM audit_merkle_leaves WHERE batch_id = ? ORDER BY leaf_index',
            [$built['batch']['id']],
        ), 'audit_log_id'));

        $mine = array_map('strval', array_column($this->auditEntries('test.visualiser.entry'), 'id'));

        return [
            'batch' => (array) $this->db->fetchOne('SELECT * FROM audit_merkle_batches WHERE id = ?', [$built['batch']['id']]),
            'ids' => $ids,
            'mine' => array_values(array_intersect($ids, $mine)),
        ];
    }

    public function testTc15OnlyThePlatformAdminAndOversightAuditorsSeeTheVisualiser(): void
    {
        $b = $this->anchoredBatch();
        $path = '/audit/proofs/' . $b['ids'][0];

        $this->actingAs($this->factory->user('platform_admin'))->get($path)->assertOk();
        $this->actingAs($this->factory->user('institution.auditor'))->get($path)->assertOk();
        $bank = $this->factory->institution('bank', 'confirmation');
        $this->actingAs($this->factory->user('institution.auditor', ['institution_id' => $bank]))->get($path)->assertForbidden();
        foreach (
            [
            $this->factory->tenant()['user_id'],
            $this->factory->user('landlord'),
            $this->factory->user('institution.verifier'),
            $this->factory->user('institution.officer'),
            $this->factory->user('institution.supervisor'),
            ] as $user
        ) {
            $this->actingAs($user)->get($path)->assertForbidden();
        }
        $this->actingAs($this->factory->user('platform_admin'))->get('/audit/proofs/00000000-0000-4000-8000-000000000000')->assertNotFound();
    }

    public function testTc33ThePageDrawsTheProvenPathAndHandsTheScriptTheEntryToRecomputeFrom(): void
    {
        $b = $this->anchoredBatch();
        $index = count($b['ids']) - 1;
        $id = $b['ids'][$index];
        $count = (int) $b['batch']['leaf_count'];
        $auditor = $this->factory->user('institution.auditor');

        $page = $this->actingAs($auditor)->get('/audit/proofs/' . $id)->assertOk()
            ->assertSee('Audit entry proof')
            ->assertSee('This entry is in the audit trail anchored in block')
            ->assertSee('The chain agrees: AuditAnchor.verifyEntry(leaf, proof, root) answered true.')
            ->assertSee(number_format($index + 1) . ' of ' . number_format($count))
            ->assertSee('The path to the root')
            ->assertSee('Tamper with this entry')
            ->assertSeeRaw('js/chain/merkle-viz.js')
            ->assertSeeRaw('js/vendor/sha3.min.js');
        $body = $page->body();

        // The script's input: the entry as its RCS-1 record, the stored path, the position and the anchored root.
        preg_match('/data-mv-entry="([^"]*)"/', $body, $entry);
        preg_match('/data-mv-proof="([^"]*)"/', $body, $proofAttr);
        preg_match('/data-mv-root="(0x[0-9a-f]{64})"/', $body, $root);
        $this->assertNotEmpty($entry);
        $record = json_decode(html_entity_decode($entry[1], ENT_QUOTES | ENT_HTML5), true);
        $path = json_decode(html_entity_decode($proofAttr[1], ENT_QUOTES | ENT_HTML5), true);
        $this->assertSame('audit_entry', $record['t']);
        $this->assertSame($id, $record['id']);
        $this->assertSame($b['batch']['merkle_root'], $root[1]);
        $this->assertStringContainsString('data-mv-index="' . $index . '"', $body);
        $this->assertStringContainsString('data-mv-count="' . $count . '"', $body);
        // What the page hands over recomputes, byte for byte, to the leaf and the anchored root.
        $leaf = RecordCanonicaliser::hashRecord($record);
        $stored = (string) $this->db->fetchValue('SELECT leaf_hash FROM audit_merkle_leaves WHERE audit_log_id = ?', [$id]);
        $this->assertSame(strtolower($stored), $leaf);
        $this->assertTrue(MerkleTree::verify($leaf, $path, $root[1]));

        // The tree: the leaf, the recomputed levels and the root on the spine, a sibling for every proof hash.
        $this->assertSame(1, substr_count($body, 'data-mv-role="leaf"'));
        $this->assertSame(1, substr_count($body, 'data-mv-role="root"'));
        $this->assertSame(count($path), substr_count($body, 'data-mv-role="sibling"'));
        $levels = (int) ceil(log($count, 2));
        $this->assertSame(max(0, $levels - 1), substr_count($body, 'data-mv-role="path"'), 'the levels between the leaf and the root');

        // Identifiers are part of the hash but never shown: only in the script's data and the links.
        $visible = (string) preg_replace(['/data-mv-entry="[^"]*"/', '/href="[^"]*"/', '/<script[^>]*><\/script>/'], '', $body);
        $this->assertDoesNotMatchRegularExpression(self::UUID, $visible);
        $page->assertSee('Internal identifier');

        $entryAudit = $this->auditEntries('chain.proof.view');
        $context = json_decode((string) $entryAudit[count($entryAudit) - 1]['context'], true);
        $this->assertSame(
            ['visualiser', 'proven', true, true, true],
            [$context['view'], $context['state'], $context['batched'], $context['verified'], $context['on_chain']],
        );
    }

    public function testTheProofDataShape(): void
    {
        $b = $this->anchoredBatch();
        $admin = $this->it->actor($this->factory->user('platform_admin'));

        $data = $this->it->c()->get(MerkleVisualiserService::class)->page($admin, $b['mine'][2]);

        $this->assertSame(['enabled', 'state', 'proof', 'entry', 'tree', 'steps'], array_keys($data));
        $this->assertSame([true, MerkleVisualiserService::PROVEN], [$data['enabled'], $data['state']]);
        $this->assertSame(['levels', 'height', 'nodes', 'edges'], array_keys($data['tree']));
        $levels = count($data['proof']['steps']);
        $this->assertSame($levels, $data['tree']['levels']);
        $position = (int) $data['proof']['leaf_index'] + 1;
        $leafNode = array_values(array_filter($data['tree']['nodes'], static fn (array $n): bool => $n['role'] === 'leaf'))[0];
        $this->assertSame([$data['proof']['leaf'], [$position, $position]], [$leafNode['hash'], $leafNode['covers']]);
        $rootNode = array_values(array_filter($data['tree']['nodes'], static fn (array $n): bool => $n['role'] === 'root'))[0];
        $this->assertSame($data['proof']['root'], $rootNode['hash']);
        $siblings = array_filter($data['tree']['nodes'], static fn (array $n): bool => $n['role'] === 'sibling');
        $this->assertCount(count($data['proof']['proof']), $siblings);
        // Steps in words: the leaf, one per level (a pair, or a promotion), the comparison with the anchored root.
        $kinds = array_map(static fn (array $step): string => $step['sibling'] === null ? 'promote' : 'pair', $data['proof']['steps']);
        $this->assertSame(array_merge(['leaf'], $kinds, ['compare']), array_column($data['steps'], 'kind'));
        $this->assertSame($data['proof']['root'], $data['steps'][$levels + 1]['hash']);
        $this->assertSame(array_column($data['proof']['steps'], 'parent'), array_column(array_slice($data['steps'], 1, $levels), 'hash'));
        // The entry: every audit column plus t and v, canonical order, identifiers masked.
        $fields = array_column($data['entry']['fields'], 'field');
        $expected = array_merge(RecordCanonicaliser::fields('audit_entry'), ['t', 'v']);
        sort($expected, SORT_STRING);
        $this->assertSame($expected, $fields);
        $byField = array_column($data['entry']['fields'], null, 'field');
        $this->assertSame(['Internal identifier', 'id'], [$byField['id']['value'], $byField['id']['kind']]);
        $this->assertSame('test.visualiser.entry', $byField['action']['value']);
        $this->assertDoesNotMatchRegularExpression(self::UUID, (string) $data['entry']['canonical_masked']);
        $this->assertSame(strlen(RecordCanonicaliser::canonicaliseRecord($data['entry']['record'])), $data['entry']['bytes']);
    }

    public function testAnEntryNotBatchedYetShowsItsPendingStateAndNoTree(): void
    {
        $it = $this->chainOn();
        $it->c()->get(Audit::class)->record('test.visualiser.fresh');
        $id = (string) $this->auditEntries('test.visualiser.fresh')[0]['id'];

        $this->actingAs($this->factory->user('platform_admin'))->get('/audit/proofs/' . $id)->assertOk()
            ->assertSee('Not yet in an anchored batch.')
            ->assertSee('Not batched yet')
            ->assertSee('The entry, as it is hashed')
            ->assertDontSee('The path to the root')
            ->assertDontSee('merkle-viz.js');
        $this->assertAudited('chain.proof.view', 'success', $id);
    }

    public function testABatchAwaitingItsAnchorAndAnEntryAlteredAfterBatchingSaySo(): void
    {
        $it = $this->chainOn();
        $c = $it->c();
        for ($i = 0; $i < 3; $i++) {
            $c->get(Audit::class)->record('test.visualiser.waiting', context: ['n' => $i]);
        }
        $built = $c->get(AuditBatchService::class)->buildNext($it->chain->deployment, 3);
        $id = (string) $this->db->fetchValue(
            'SELECT audit_log_id FROM audit_merkle_leaves WHERE batch_id = ? ORDER BY leaf_index LIMIT 1',
            [$built['batch']['id']],
        );

        $this->actingAs($this->factory->user('platform_admin'))->get('/audit/proofs/' . $id)->assertOk()
            ->assertSee('Batched, awaiting its anchor.')
            ->assertSee('The path to the root');

        // An entry edited after batching (the append-only triggers bypassed): the pure verdict, from ProofService.
        $row = (array) $c->get(ChainRecordRepository::class)->auditLog($id);
        $proofs = $c->get(ProofService::class);
        $altered = $proofs->prove(['outcome' => 'denied'] + $row, $c->get(IntegrityRepository::class)->leafOf($id));
        $altered['on_chain'] = ['checked' => false, 'verified' => null, 'reason' => 'not_asked', 'contract' => null];
        $this->assertSame(MerkleVisualiserService::ALTERED, MerkleVisualiserService::state($altered));
    }

    public function testP16AProofTheChainWasNotAskedAboutIsNeutralNotProven(): void
    {
        $b = $this->anchoredBatch();
        $admin = $this->factory->user('platform_admin');
        $path = '/audit/proofs/' . $b['mine'][0];

        // Asked: proven, and the root's source is the contract (P3-21).
        $this->actingAs($admin)->get($path)->assertOk()
            ->assertSee('Proven')
            ->assertSee('The anchored root was read from AuditAnchor at block');

        // Not asked (the node is down): the same path, but a neutral verdict about the stored root only.
        $this->it->chain->chainDown();
        $this->actingAs($admin)->get($path)->assertOk()
            ->assertSee('Matches the stored root')
            ->assertSee('This entry matches the batch root stored in POTVMS.')
            ->assertSee('The chain was not asked, so this does not by itself show that the root is on chain.')
            ->assertSee('the chain was not read for this page, so AuditAnchor did not confirm it')
            ->assertDontSee('This entry is in the audit trail anchored in block')
            ->assertDontSeeRaw('badge-success badge-lg');
    }

    public function testWithTheChainLayerOffThePageStillAnswersHonestly(): void
    {
        $admin = $this->factory->user('platform_admin');
        $this->actingAs($admin)->get('/audit')->assertOk();
        $id = (string) $this->auditEntries('audit.search')[0]['id'];

        $this->get('/audit/proofs/' . $id)->assertOk()
            ->assertSee('Not yet in an anchored batch.')
            ->assertSee('The blockchain layer is switched off, so audit entries are not being collected into anchored batches.');
    }

    public function testTheAuditLogLinksEachEntryToItsProofOnlyWhileTheLayerIsOn(): void
    {
        $admin = $this->factory->user('platform_admin');
        $this->actingAs($admin)->get('/audit')->assertOk()->assertDontSee('iv-audit-proof');

        $b = $this->anchoredBatch();
        $body = $this->actingAs($admin)->get('/audit', ['action' => 'test.visualiser.entry'])->assertOk()
            ->assertSeeRaw('iv-audit-proof is-anchored')
            ->body();
        $this->assertCount(5, $b['mine']);
        foreach ($b['mine'] as $id) {
            $this->assertStringContainsString(e(url('/audit/proofs/' . $id)), $body);
        }
        $this->actingAs($admin)->get('/audit', ['action' => 'audit.search'])->assertOk()->assertSeeRaw('iv-audit-proof is-pending');
    }
}
