<?php

declare(strict_types=1);

namespace Tests\Feature\Chain\Integrity;

use App\Core\Container;
use App\Repositories\ChainRecordRepository;
use App\Repositories\IntegrityRepository;
use App\Services\Audit;
use App\Services\Chain\AuditBatchService;
use App\Services\Chain\MerkleTree;
use App\Services\Chain\ProofService;
use Tests\Support\ChainFake;
use Tests\Support\FeatureTestCase;
use Tests\Support\IntegrityFactory;

/**
 * TC33: an audit entry's Merkle proof validates against the root anchored on chain; a tampered entry does not
 * (docs/CHAIN-ARCHITECTURE.md §8, §12). The leaf is always recomputed from the audit row, never read from the
 * stored leaf, and the chain answers through AuditAnchor.verifyEntry (a free view call, emulated here with the
 * contract's semantics: the proof must lead to the root, and the root must be anchored and not voided).
 */
final class ProofServiceTest extends FeatureTestCase
{
    private ChainFake $chain;
    private IntegrityFactory $it;

    protected function setUp(): void
    {
        parent::setUp();
        $this->chain = ChainFake::install($this, $this->db);
        $this->it = new IntegrityFactory($this->factory, $this->chain, fn (): Container => $this->container());
        $this->it->emulate();
    }

    /**
     * Five audit entries batched, anchored on chain and applied; returns the batch and its audit ids in leaf order.
     *
     * @return array{batch: array<string, mixed>, ids: list<string>}
     */
    private function anchoredBatch(): array
    {
        $c = $this->it->c();
        for ($i = 0; $i < 5; $i++) {
            $c->get(Audit::class)->record('test.proof.entry', context: ['n' => $i]);
        }
        $built = $c->get(AuditBatchService::class)->buildNext($this->chain->deployment, 5);
        $this->chain->confirm((string) $built['anchor']['id']);
        $this->it->sync();
        $ids = array_map('strval', array_column($this->db->fetchAll(
            'SELECT audit_log_id FROM audit_merkle_leaves WHERE batch_id = ? ORDER BY leaf_index',
            [$built['batch']['id']],
        ), 'audit_log_id'));

        return ['batch' => (array) $this->db->fetchOne('SELECT * FROM audit_merkle_batches WHERE id = ?', [$built['batch']['id']]), 'ids' => $ids];
    }

    private function service(): ProofService
    {
        return $this->it->c()->get(ProofService::class);
    }

    public function testTc33AnEntrysProofVerifiesAgainstTheRootAnchoredOnChain(): void
    {
        $b = $this->anchoredBatch();
        $admin = $this->it->actor($this->factory->user('platform_admin'));

        $proof = $this->service()->forAuditEntry($admin, $b['ids'][2]);

        $this->assertTrue($proof['verified']);
        $this->assertSame([true, true, true, []], [$proof['batched'], $proof['leaf_matches'], $proof['root_matches'], $proof['problems']]);
        $this->assertSame($b['batch']['merkle_root'], $proof['root']);
        $this->assertSame(['anchored', 5, 2], [$proof['batch']['status'], $proof['batch']['leaf_count'], $proof['leaf_index']]);
        $this->assertNotNull($proof['anchor']['tx_hash']);
        $this->assertNotNull($proof['anchor']['block_number']);
        // The replay, level by level (5 leaves: 3 levels; the odd node is promoted on the way).
        $this->assertCount(3, $proof['steps']);
        $this->assertSame($proof['leaf'], $proof['steps'][0]['node']);
        $this->assertSame($proof['root'], $proof['steps'][2]['parent']);
        $this->assertSame($proof['proof'], array_values(array_filter(array_column($proof['steps'], 'sibling'))));
        $this->assertSame(['checked' => true, 'verified' => true], array_intersect_key($proof['on_chain'], ['checked' => 1, 'verified' => 1]));
        $this->assertSame($this->chain->deployment->address('AuditAnchor'), $proof['on_chain']['contract']);
        $this->assertAudited('chain.proof.view', 'success', $b['ids'][2]);

        // Every entry of the batch proves, and the JSON endpoint says the same.
        foreach ($b['ids'] as $id) {
            $this->assertTrue($this->service()->forAuditEntry($admin, $id)['verified']);
        }
        $json = $this->actingAs($admin->id)->get('/chain/proofs/audit/' . $b['ids'][4])->assertOk()->json();
        $this->assertSame([true, true, $b['batch']['merkle_root']], [$json['verified'], $json['on_chain']['verified'], $json['root']]);
        $this->assertArrayNotHasKey('context', $json, 'hashes only, never the entry itself');
    }

    public function testTc33ATamperedEntryFailsLocallyAndOnChain(): void
    {
        $b = $this->anchoredBatch();
        $c = $this->it->c();
        $id = $b['ids'][1];
        $row = (array) $c->get(ChainRecordRepository::class)->auditLog($id);
        $leaf = $c->get(IntegrityRepository::class)->leafOf($id);

        $honest = $this->service()->prove($row, $leaf);
        $this->assertTrue($honest['verified']);
        $this->assertTrue($this->service()->verifyOnChain($honest)['verified']);

        // The entry edited after it was batched (the append-only triggers bypassed): its outcome turned to "denied".
        $tampered = $this->service()->prove(['outcome' => 'denied'] + $row, $leaf);
        $this->assertFalse($tampered['verified']);
        $this->assertFalse($tampered['leaf_matches']);
        $this->assertSame(['leaf_mismatch', 'root_mismatch'], $tampered['problems']);
        $this->assertNotSame($honest['leaf'], $tampered['leaf']);
        $onChain = $this->service()->verifyOnChain($tampered);
        $this->assertSame([true, false], [$onChain['checked'], $onChain['verified']]);
        $this->assertFalse(MerkleTree::verify((string) $tampered['leaf'], $honest['proof'], (string) $honest['root']));

        // A tampered path fails too.
        $this->db->run('UPDATE audit_merkle_leaves SET proof_json = ? WHERE audit_log_id = ?', [json_encode(array_reverse($honest['proof'])), $id]);
        $admin = $this->it->actor($this->factory->user('platform_admin'));
        $path = $this->service()->forAuditEntry($admin, $id);
        $this->assertSame([false, false], [$path['verified'], $path['on_chain']['verified']]);
    }

    public function testARootTheChainVoidedNoLongerProvesAnything(): void
    {
        $b = $this->anchoredBatch();
        $this->it->batchOverrides[$b['batch']['merkle_root']] = ['voided' => true];
        $admin = $this->it->actor($this->factory->user('platform_admin'));

        $proof = $this->service()->forAuditEntry($admin, $b['ids'][0]);

        $this->assertTrue($proof['verified'], 'the path still leads to the root');
        $this->assertSame([true, false], [$proof['on_chain']['checked'], $proof['on_chain']['verified']], 'but the chain refuses it');
    }

    public function testAnEntryNotBatchedYetSaysSoAndTheChainIsNotAsked(): void
    {
        $c = $this->it->c();
        $c->get(Audit::class)->record('test.proof.fresh');
        $id = (string) $this->auditEntries('test.proof.fresh')[0]['id'];
        $admin = $this->it->actor($this->factory->user('platform_admin'));

        $proof = $this->service()->forAuditEntry($admin, $id);

        $this->assertSame([false, false, ['not_batched']], [$proof['batched'], $proof['verified'], $proof['problems']]);
        $this->assertSame([false, 'not_batched'], [$proof['on_chain']['checked'], $proof['on_chain']['reason']]);
        $this->assertMatchesRegularExpression('/^0x[0-9a-f]{64}$/', (string) $proof['leaf']);
    }

    public function testTc15OnlyTheAdminAndOversightAuditorsReadProofs(): void
    {
        $b = $this->anchoredBatch();
        $path = '/chain/proofs/audit/' . $b['ids'][0];

        $this->actingAs($this->factory->user('platform_admin'))->get($path)->assertOk();
        $this->actingAs($this->factory->user('institution.auditor'))->get($path)->assertOk();
        $bank = $this->factory->institution('bank', 'confirmation');
        $this->actingAs($this->factory->user('institution.auditor', ['institution_id' => $bank]))->get($path)->assertForbidden();
        $this->actingAs($this->factory->tenant()['user_id'])->get($path)->assertForbidden();
        $this->actingAs($this->factory->user('institution.verifier'))->get($path)->assertForbidden();
        $this->actingAs($this->factory->user('platform_admin'))->get('/chain/proofs/audit/00000000-0000-4000-8000-000000000000')->assertNotFound();
    }
}
