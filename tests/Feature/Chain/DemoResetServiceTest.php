<?php

declare(strict_types=1);

namespace Tests\Feature\Chain;

use App\Core\Config;
use App\Core\Database;
use App\Core\Uuid;
use App\Repositories\ChainAnchorRepository;
use App\Repositories\ChainDemoResetRepository;
use App\Services\Audit;
use App\Services\Chain\DemoResetService;
use Tests\Support\FeatureTestCase;
use Tests\Support\ZrpFactory;

/**
 * bin/demo-reset.php's prune step (docs/DEMO-SCRIPT.md, CHAIN-ARCHITECTURE.md §19): the anchors of dead development
 * chain instances go, with the tenancy and ZRP step details that hang off them; the running instance's anchors,
 * anchors tied to no instance yet, and every anchor an audit Merkle batch points at stay. The prune is audited in
 * the same transaction, with counts only, and refused outside a development chain.
 */
final class DemoResetServiceTest extends FeatureTestCase
{
    private const CALLDATA = '0x12345678';

    private ChainAnchorRepository $anchors;
    private string $running;

    protected function setUp(): void
    {
        parent::setUp();
        $this->anchors = $this->container()->get(ChainAnchorRepository::class);
        $this->running = $this->genesis();
        // A clean slate inside the test's transaction (rolled back afterwards): the counts below are exact.
        $this->db->run('DELETE FROM chain_tenancy_intents');
        $this->db->run('DELETE FROM investigative_chain_steps');
        $this->db->run('DELETE FROM chain_anchors');
    }

    public function testPrunesDeadInstancesButKeepsTheLiveOnesTheUntiedOnesAndTheAuditBatches(): void
    {
        $deadA = $this->genesis();
        $deadB = $this->genesis();
        $live = [
            $this->anchor($this->running, 'confirmed'),
            $this->anchor($this->running, 'pending'),
            $this->anchor(null, 'pending'),              // queued before any deployment: live work
        ];
        $orphan = $this->anchor($deadA, 'orphaned');
        $stale = $this->anchor($deadA, 'failed');
        $withIntent = $this->anchor($deadB, 'orphaned');
        $forBatch = $this->anchor($deadB, 'orphaned');

        $scenario = $this->factory->activeTenancyScenario();
        $this->db->insert('chain_tenancy_intents', [
            'id' => Uuid::v4(), 'anchor_id' => $withIntent, 'tenancy_id' => $scenario['tenancy_id'], 'kind' => 'move_out',
            'reason_code' => 1, 'created_by' => $scenario['landlord_id'],
        ]);
        $zrp = new ZrpFactory($this->factory);
        $team = $zrp->team();
        $request = $zrp->request($team['officer_id']);
        $this->db->insert('investigative_chain_steps', [
            'id' => Uuid::v4(), 'request_id' => $request, 'anchor_id' => $orphan, 'step' => 'decide', 'decision' => 'deny',
            'created_by' => $team['supervisor_id'],
        ]);
        $seq = random_int(900_000_000, 990_000_000);
        $this->db->insert('audit_merkle_batches', [
            'id' => Uuid::v4(), 'merkle_root' => $this->genesis(), 'from_seq' => $seq, 'to_seq' => $seq + 1, 'leaf_count' => 2,
            'anchor_id' => $forBatch, 'status' => 'built',
        ]);

        $result = $this->service()->pruneDeadInstances($this->running);

        $this->assertSame(
            ['anchors' => 3, 'tenancy_intents' => 1, 'zrp_steps' => 1, 'by_status' => ['failed' => 1, 'orphaned' => 2], 'kept_for_batches' => 1],
            $result,
        );
        foreach ([...$live, $forBatch] as $id) {
            $this->assertNotNull($this->anchors->find($id), 'kept: ' . $id);
        }
        foreach ([$orphan, $stale, $withIntent] as $id) {
            $this->assertNull($this->anchors->find($id), 'pruned: ' . $id);
        }
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM chain_tenancy_intents'));
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM investigative_chain_steps'));

        $this->assertAudited('chain.demo.prune', 'success');
        $context = json_decode((string) $this->auditEntries('chain.demo.prune')[0]['context'], true);
        $this->assertSame([
            'running_genesis' => $this->running,
            'anchors_deleted' => 3,
            'by_status' => ['failed' => 1, 'orphaned' => 2],
            'tenancy_intents_deleted' => 1,
            'zrp_steps_deleted' => 1,
            'kept_for_audit_batches' => 1,
        ], $context, 'counts and the genesis hash only');

        // A second prune finds nothing more: idempotent.
        $again = $this->service()->pruneDeadInstances($this->running);
        $this->assertSame(
            [0, 0, 0, [], 1],
            [$again['anchors'], $again['tenancy_intents'], $again['zrp_steps'], $again['by_status'], $again['kept_for_batches']],
        );
    }

    public function testTheInstanceSummaryCountsWhatIsLeftToApply(): void
    {
        $applied = $this->anchor($this->running, 'confirmed');
        $this->anchor($this->running, 'confirmed');
        $broken = $this->anchor($this->running, 'confirmed');
        $this->anchor($this->running, 'pending');
        $this->anchor($this->genesis(), 'confirmed');   // another instance: not counted
        $this->db->run('UPDATE chain_anchors SET applied_at = NOW() WHERE id = ?', [$applied]);
        $this->db->run('UPDATE chain_anchors SET apply_error = ? WHERE id = ?', ['state_conflict', $broken]);

        $this->assertSame(
            ['by_status' => ['confirmed' => 3, 'pending' => 1], 'unapplied' => 1, 'apply_errors' => 1],
            $this->service()->instanceSummary($this->running),
        );
    }

    public function testRefusedOutsideADevelopmentChainAndForAMalformedGenesis(): void
    {
        $dead = $this->anchor($this->genesis(), 'orphaned');
        $configs = [
            'production' => ['app' => ['env' => 'production'], 'chain' => ['chain_id' => 1337]],
            'another chain' => ['app' => ['env' => 'local'], 'chain' => ['chain_id' => 5]],
        ];
        foreach ($configs as $case => $items) {
            try {
                $this->service(new Config($items))->pruneDeadInstances($this->running);
                $this->fail($case . ' must be refused');
            } catch (\LogicException) {
                $this->addToAssertionCount(1);
            }
        }
        foreach (['', '0x1234', strtoupper($this->running), 'not a hash'] as $genesis) {
            try {
                $this->service()->pruneDeadInstances($genesis);
                $this->fail(var_export($genesis, true) . ' must be refused');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertNotNull($this->anchors->find($dead), 'nothing was pruned');
        $this->assertSame(0, $this->auditCount('chain.demo.prune'));
    }

    private function service(?Config $config = null): DemoResetService
    {
        $c = $this->container();

        return new DemoResetService(
            $config ?? new Config(['app' => ['env' => 'local'], 'chain' => ['chain_id' => 1337]]),
            $c->get(Database::class),
            $c->get(ChainDemoResetRepository::class),
            $c->get(Audit::class),
        );
    }

    private function genesis(): string
    {
        return '0x' . bin2hex(random_bytes(32));
    }

    private function anchor(?string $genesis, string $status): string
    {
        $id = Uuid::v4();
        $this->anchors->insert([
            'id' => $id, 'record_type' => 'tenancy', 'record_id' => Uuid::v4(), 'action' => 'import_tenancy',
            'record_key' => $this->genesis(), 'signing_path' => 'B', 'contract_name' => 'TenancyAttestation',
            'function_name' => 'importTenancy', 'calldata' => self::CALLDATA, 'chain_id' => $genesis === null ? null : 1337,
            'genesis_hash' => $genesis, 'status' => $status,
        ]);

        return $id;
    }
}
