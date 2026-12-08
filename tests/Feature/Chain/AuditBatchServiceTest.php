<?php

declare(strict_types=1);

namespace Tests\Feature\Chain;

use App\Core\Config;
use App\Core\Container;
use App\Core\Uuid;
use App\Database\MigrationRunner;
use App\Repositories\AuditMerkleRepository;
use App\Repositories\ChainAnchorRepository;
use App\Services\Chain\Abi;
use App\Services\Chain\AuditBatchService;
use App\Services\Chain\ChainActions;
use App\Services\Chain\ChainBridgeException;
use App\Services\Chain\ChainDeployment;
use App\Services\Chain\ChainReader;
use App\Services\Chain\ChainRecordBuilder;
use App\Services\Chain\ChainUnavailableException;
use App\Services\Chain\MerkleTree;
use Tests\Support\ChainTestDeployment;
use Tests\Support\FeatureTestCase;

/**
 * Audit Merkle batches and their Path B anchors (CHAIN-ARCHITECTURE.md §2 C6/C7, §8, §12; TC33): the oldest
 * uncollected audit rows get the next contiguous seq values, leaves are RCS-1 audit_entry hashes with
 * proofs that verify against the stored root, the pending AuditAnchor.anchorBatch anchor carries exactly
 * the calldata the bridge must send, a batch can be re-anchored after a chain reset, and recheck() flags
 * tampered leaves, proofs and roots.
 */
final class AuditBatchServiceTest extends FeatureTestCase
{
    private const ZERO = '0x0000000000000000000000000000000000000000000000000000000000000000';

    private Container $c;
    private AuditBatchService $service;
    private AuditMerkleRepository $merkle;
    private ChainAnchorRepository $anchors;
    private ChainDeployment $deployment;
    private int $baseSeq;

    protected function setUp(): void
    {
        parent::setUp();
        $this->c = $this->container();
        $this->service = $this->c->get(AuditBatchService::class);
        $this->merkle = $this->c->get(AuditMerkleRepository::class);
        $this->anchors = $this->c->get(ChainAnchorRepository::class);
        $this->deployment = ChainTestDeployment::make(['genesisHash' => '0x' . bin2hex(random_bytes(32))]);
        $this->baseSeq = $this->merkle->lastSeq();
    }

    /**
     * $n audit rows dated 2000-01-01, older than anything a shared test database has committed (audit_logs
     * is append-only, so earlier runs leave rows behind): they are the oldest uncollected rows.
     *
     * @return list<string> their ids, in collection order
     */
    private function auditRows(int $n): array
    {
        static $tick = 0;
        $ids = [];
        for ($i = 0; $i < $n; $i++) {
            $id = Uuid::v4();
            $this->db->insert('audit_logs', [
                'id' => $id,
                'actor_role' => 'system',
                'action' => 'test.chain.audit_batch',
                'subject_type' => 'probe',
                'subject_id' => 'row-' . $i,
                'outcome' => 'success',
                'ip_address' => '127.0.0.1',
                'user_agent' => 'PHPUnit',
                'context' => '{"i":' . $i . '}',
                'created_at' => sprintf('2000-01-01 00:00:00.%06d', ++$tick),
            ]);
            $ids[] = $id;
        }

        return $ids;
    }

    /**
     * Counts every audit row committed by earlier runs as collected (inside this test's transaction).
     */
    private function collectEverything(): void
    {
        $this->db->run(
            'INSERT INTO audit_merkle_leaves (seq, audit_log_id, leaf_hash)
             SELECT ? + ROW_NUMBER() OVER (ORDER BY a.created_at, a.id), a.id, ?
               FROM audit_logs a
              WHERE NOT EXISTS (SELECT 1 FROM audit_merkle_leaves l WHERE l.audit_log_id = a.id)',
            [$this->merkle->lastSeq(), self::ZERO],
        );
    }

    public function testBuildsTheNextBatchFromTheOldestUncollectedRowsWithAPendingAnchor(): void
    {
        $ids = $this->auditRows(5);

        $built = $this->service->buildNext($this->deployment, 3);

        $this->assertNotNull($built);
        ['batch' => $batch, 'anchor' => $anchor] = $built;
        $this->assertSame([$this->baseSeq + 1, $this->baseSeq + 3, 3, 'built'], [
            (int) $batch['from_seq'], (int) $batch['to_seq'], (int) $batch['leaf_count'], $batch['status'],
        ]);
        $leaves = $this->merkle->auditLogsOfBatch($batch['id']);
        $this->assertSame(array_slice($ids, 0, 3), array_column($leaves, 'id'), 'the oldest rows, in (created_at, id) order');
        $builder = $this->c->get(ChainRecordBuilder::class);
        foreach ($leaves as $i => $leaf) {
            $this->assertSame($this->baseSeq + 1 + $i, (int) $leaf['seq']);
            $this->assertSame($i, (int) $leaf['leaf_index']);
            $this->assertSame(MerkleTree::leafOf($builder->auditEntry($leaf)), $leaf['leaf_hash'], 'the leaf is the RCS-1 hash of the stored row');
            $this->assertTrue(MerkleTree::verify($leaf['leaf_hash'], json_decode($leaf['proof_json'], true), $batch['merkle_root']));
        }
        $this->assertSame(MerkleTree::fromLeaves(array_column($leaves, 'leaf_hash'))->root(), $batch['merkle_root']);

        // The pending anchor: exactly the call the bridge must make, and nothing the anchor-chain job would send.
        $row = $this->anchors->find($anchor['id']);
        $this->assertSame($anchor['id'], $batch['anchor_id']);
        $this->assertSame(
            ['audit_batch', $batch['id'], ChainActions::ANCHOR_AUDIT_BATCH, 'B', 'AuditAnchor', 'anchorBatch', 'pending', null, null],
            [$row['record_type'], $row['record_id'], $row['action'], $row['signing_path'], $row['contract_name'], $row['function_name'],
                $row['status'], $row['next_attempt_at'], $row['salt']],
        );
        $this->assertSame([$batch['merkle_root'], $batch['merkle_root']], [$row['record_key'], $row['content_hash']]);
        $this->assertSame(
            $this->deployment->encodeCall('AuditAnchor', 'anchorBatch', [$batch['merkle_root'], $this->baseSeq + 1, $this->baseSeq + 3, 3]),
            $row['calldata'],
        );
        $this->assertSame([1337, $this->deployment->genesisHash()], [(int) $row['chain_id'], $row['genesis_hash']]);
        $this->assertAudited('chain.audit_batch.build', 'success', $batch['id']);
        $this->assertNotContains($anchor['id'], array_column($this->anchors->dueForSubmission(100), 'id'));

        // The next batch continues the sequence with the two rows left.
        $next = $this->service->buildNext($this->deployment, 10, true);
        $this->assertNotNull($next);
        $this->assertSame($this->baseSeq + 4, (int) $next['batch']['from_seq']);
        $this->assertSame(array_slice($ids, 3), array_slice(array_column($this->merkle->auditLogsOfBatch($next['batch']['id']), 'id'), 0, 2));
        $this->assertContains($next['anchor']['id'], array_column($this->anchors->dueForSubmission(100), 'id'), 'queued for the anchor-chain job');
    }

    public function testNothingToCollectAndBatchSizeLimits(): void
    {
        $this->collectEverything();
        $this->assertNull($this->service->buildNext($this->deployment, 5));
        foreach ([0, AuditBatchService::MAX_BATCH_SIZE + 1] as $size) {
            try {
                $this->service->buildNext($this->deployment, $size);
                $this->fail('size ' . $size . ' must be refused');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testRecordsTheSubmissionAndReleasesAHashHeldByAResetChain(): void
    {
        $this->auditRows(2);
        ['batch' => $batch, 'anchor' => $anchor] = $this->service->buildNext($this->deployment, 2);
        $tx = '0x' . bin2hex(random_bytes(32));
        // Ganache -d replayed the same transaction on the previous chain instance, under the same hash.
        $orphan = $this->service->anchorExisting(ChainTestDeployment::make(['genesisHash' => '0x' . bin2hex(random_bytes(32))]), $batch);
        $this->db->run(
            'UPDATE chain_anchors SET status = ?, tx_hash = ?, last_error = ? WHERE id = ?',
            ['orphaned', $tx, 'chain_reset', $orphan['id']],
        );
        $this->db->run('UPDATE audit_merkle_batches SET anchor_id = ? WHERE id = ?', [$anchor['id'], $batch['id']]);

        $this->assertTrue($this->service->recordSubmitted($anchor['id'], $tx, '0x90F8bf6A479f320ead074411a4B0e7944Ea8c9C1', $this->deployment));

        $row = $this->anchors->find($anchor['id']);
        $this->assertSame(['submitted', $tx, '0x90f8bf6a479f320ead074411a4b0e7944ea8c9c1', 1], [
            $row['status'], $row['tx_hash'], $row['signer_address'], (int) $row['attempts'],
        ]);
        $this->assertNull($this->anchors->find($orphan['id'])['tx_hash'], 'the dead chain\'s row gives the hash up');
        $this->assertSame('orphaned', $this->anchors->find($orphan['id'])['status']);
        $this->assertAudited('chain.anchor.submit', 'success', $anchor['id']);
        $this->assertFalse($this->service->recordSubmitted($anchor['id'], $tx, null, $this->deployment), 'only a pending anchor');
    }

    public function testRecordsAPermanentBridgeFailureWithAFixedCode(): void
    {
        $this->auditRows(1);
        $anchor = $this->service->buildNext($this->deployment, 1)['anchor'];

        $this->assertTrue($this->service->recordFailed($anchor['id'], 'NonContiguousBatch'));
        $failed = $this->anchors->find($anchor['id']);
        $this->assertSame(['failed', 'NonContiguousBatch'], [$failed['status'], $failed['last_error']]);
        $this->assertAudited('chain.anchor.submit', 'failed', $anchor['id']);

        $this->auditRows(1);
        $other = $this->service->buildNext($this->deployment, 1)['anchor'];
        $this->service->recordFailed($other['id'], 'free text with spaces & <b>');
        $this->assertSame('bridge_failed', $this->anchors->find($other['id'])['last_error'], 'never free text');
    }

    public function testABridgeFailureNeverLosesATransactionThatMayBeMined(): void
    {
        $admin = '0x90F8bf6A479f320ead074411a4B0e7944Ea8c9C1';
        // Never asked in these cases: any chain read would fail.
        $unreachable = new ChainReader('http://127.0.0.1:8545', 1000, static function (): string {
            throw new ChainUnavailableException('not expected to be called');
        });

        // 504 SUBMIT_UNCERTAIN (or any answer with a hash): recorded as submitted, never resent (review F2).
        $this->auditRows(1);
        ['batch' => $batch, 'anchor' => $anchor] = $this->service->buildNext($this->deployment, 1);
        $tx = '0x' . bin2hex(random_bytes(32));
        $uncertain = new ChainBridgeException('504', 504, 'SUBMIT_UNCERTAIN', null, $tx, strtolower($admin));
        $this->assertSame(
            AuditBatchService::OUTCOME_SUBMITTED,
            $this->service->recordBridgeFailure($anchor['id'], $batch, $uncertain, $this->deployment, $unreachable),
        );
        $row = $this->anchors->find($anchor['id']);
        $this->assertSame(['submitted', $tx, strtolower($admin)], [$row['status'], $row['tx_hash'], $row['signer_address']]);

        // Nothing sent (chain down): stays pending for the retry.
        $this->auditRows(1);
        ['batch' => $batch2, 'anchor' => $anchor2] = $this->service->buildNext($this->deployment, 1);
        $down = new ChainBridgeException('503', 503, 'CHAIN_UNREACHABLE');
        $outcome = $this->service->recordBridgeFailure($anchor2['id'], $batch2, $down, $this->deployment, $unreachable);
        $this->assertSame(AuditBatchService::OUTCOME_PENDING, $outcome);
        $this->assertSame('pending', $this->anchors->find($anchor2['id'])['status']);

        // A real refusal: failed with the revert name.
        $refused = new ChainBridgeException('409', 409, 'CONTRACT_REVERT', 'NonContiguousBatch');
        $outcome = $this->service->recordBridgeFailure($anchor2['id'], $batch2, $refused, $this->deployment, $unreachable);
        $this->assertSame(AuditBatchService::OUTCOME_FAILED, $outcome);
        $failed = $this->anchors->find($anchor2['id']);
        $this->assertSame(['failed', 'NonContiguousBatch'], [$failed['status'], $failed['last_error']]);
    }

    public function testRootAlreadyAnchoredIsReconciledWithTheChainNotMarkedFailed(): void
    {
        $this->auditRows(2);
        ['batch' => $batch, 'anchor' => $anchor] = $this->service->buildNext($this->deployment, 2);
        $tx = '0x' . bin2hex(random_bytes(32));
        $calls = [];
        // A node whose AuditAnchor holds this root anchored with seq $from..$to in block 7 by transaction $tx.
        $reader = static function (int $from, int $to, bool $voided = false) use ($tx, &$calls): ChainReader {
            return new ChainReader(
                'http://127.0.0.1:8545',
                1000,
                static function (string $url, string $body) use ($from, $to, $voided, $tx, &$calls): string {
                    $request = json_decode($body, true);
                    $calls[] = $request;
                    $result = match ($request['method']) {
                        // AuditAnchor.batchOf(root): {fromSeq, toSeq, count, index, anchoredAt, blockNumber, anchoredBy, voided}
                        'eth_call' => Abi::encode(
                            ['uint64', 'uint64', 'uint32', 'uint32', 'uint64', 'uint64', 'address', 'bool'],
                            [$from, $to, $to - $from + 1, 0, 1790000000, 7, ChainTestDeployment::DEPLOYER, $voided],
                        ),
                        'eth_getLogs' => [['transactionHash' => $tx, 'blockNumber' => '0x7', 'logIndex' => '0x0']],
                        'eth_getTransactionReceipt' => ['from' => ChainTestDeployment::DEPLOYER, 'status' => '0x1'],
                        default => null,
                    };

                    return (string) json_encode(['jsonrpc' => '2.0', 'id' => $request['id'], 'result' => $result]);
                },
            );
        };
        $landed = new ChainBridgeException('409', 409, 'CONTRACT_REVERT', 'RootAlreadyAnchored');
        $from = (int) $batch['from_seq'];
        $to = (int) $batch['to_seq'];

        // The first attempt landed although its answer was lost: the retry's revert leads to that transaction.
        $this->assertSame(
            AuditBatchService::OUTCOME_ALREADY_ANCHORED,
            $this->service->recordBridgeFailure($anchor['id'], $batch, $landed, $this->deployment, $reader($from, $to)),
        );
        $row = $this->anchors->find($anchor['id']);
        $this->assertSame(['submitted', $tx, ChainTestDeployment::DEPLOYER], [$row['status'], $row['tx_hash'], $row['signer_address']]);
        $logs = array_values(array_filter($calls, static fn (array $c): bool => $c['method'] === 'eth_getLogs'));
        $topic = Abi::eventTopic(Abi::signature($this->deployment->event('AuditAnchor', 'BatchAnchored')));
        $this->assertSame([$topic, $batch['merkle_root']], $logs[0]['params'][0]['topics'], 'the BatchAnchored log of this root');
        $this->assertSame(['0x7', '0x7'], [$logs[0]['params'][0]['fromBlock'], $logs[0]['params'][0]['toBlock']]);

        // The same root on chain with another range is not "anchored": the anchor fails.
        $this->auditRows(2);
        ['batch' => $other, 'anchor' => $otherAnchor] = $this->service->buildNext($this->deployment, 2);
        $this->assertSame(
            AuditBatchService::OUTCOME_FAILED,
            $this->service->recordBridgeFailure(
                $otherAnchor['id'],
                $other,
                $landed,
                $this->deployment,
                $reader((int) $other['from_seq'], (int) $other['to_seq'] + 1),
            ),
        );
        $this->assertSame('root_range_mismatch', $this->anchors->find($otherAnchor['id'])['last_error']);

        // Chain unreachable while reconciling: nothing is decided, the anchor stays pending.
        $this->auditRows(1);
        ['batch' => $third, 'anchor' => $thirdAnchor] = $this->service->buildNext($this->deployment, 1);
        $dead = new ChainReader('http://127.0.0.1:8545', 1000, static function (): string {
            throw new ChainUnavailableException('down');
        });
        $outcome = $this->service->recordBridgeFailure($thirdAnchor['id'], $third, $landed, $this->deployment, $dead);
        $this->assertSame(AuditBatchService::OUTCOME_PENDING, $outcome);
        $this->assertSame('pending', $this->anchors->find($thirdAnchor['id'])['status']);
    }

    public function testBatchBuildersAreSerialisedByANamedLock(): void
    {
        $this->auditRows(2);
        $before = $this->merkle->lastSeq();
        $other = MigrationRunner::connect((array) $this->c->get(Config::class)->get('database'));
        try {
            $held = $other->query("SELECT GET_LOCK(CONCAT(DATABASE(), ':audit_merkle_batch'), 0)");
            $this->assertSame(1, (int) ($held === false ? 0 : $held->fetchColumn()), 'another builder holds the lock');
            try {
                $this->service->buildNext($this->deployment, 2, false, 0);
                $this->fail('a second builder must wait for the lock, not race it (review F11)');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('Another audit batch is being built', $e->getMessage());
            }
            $this->assertSame($before, $this->merkle->lastSeq(), 'nothing was built while the lock was held');
            $other->query("SELECT RELEASE_LOCK(CONCAT(DATABASE(), ':audit_merkle_batch'))");

            $this->assertNotNull($this->service->buildNext($this->deployment, 2, false, 0));
            $this->assertTrue($this->merkle->batchLockIsFree(), 'released after the build');
        } finally {
            $other->query("SELECT RELEASE_LOCK(CONCAT(DATABASE(), ':audit_merkle_batch'))");
        }
    }

    public function testMarksTheBatchAnchoredOnlyOnceItsAnchorIsConfirmed(): void
    {
        $this->auditRows(2);
        ['batch' => $batch, 'anchor' => $anchor] = $this->service->buildNext($this->deployment, 2);

        $this->assertFalse($this->service->markAnchored($batch['id'], $anchor['id']), 'pending is not anchored');
        $this->db->run('UPDATE chain_anchors SET status = ? WHERE id = ?', ['confirmed', $anchor['id']]);
        $this->assertFalse($this->service->markAnchored('00000000-0000-4000-8000-000000000000', $anchor['id']), 'another batch');

        $this->assertTrue($this->service->markAnchored($batch['id'], $anchor['id']));
        $stored = $this->merkle->batch($batch['id']);
        $this->assertSame(['anchored', $anchor['id']], [$stored['status'], $stored['anchor_id']]);
        $this->assertNotNull($stored['anchored_at']);
    }

    public function testReanchorsABuiltBatchUnderTheSameRootButNeverAVoidedOne(): void
    {
        $this->auditRows(3);
        ['batch' => $batch, 'anchor' => $first] = $this->service->buildNext($this->deployment, 3);
        $newChain = ChainTestDeployment::make(['genesisHash' => '0x' . bin2hex(random_bytes(32))]);

        $again = $this->service->anchorExisting($newChain, $batch);

        $this->assertNotSame($first['id'], $again['id']);
        $this->assertSame([$first['calldata'], $first['record_key']], [$again['calldata'], $again['record_key']], 'same root and range');
        $this->assertSame($newChain->genesisHash(), $this->anchors->find($again['id'])['genesis_hash']);
        $this->assertSame($again['id'], $this->merkle->batch($batch['id'])['anchor_id']);
        $this->assertSame($batch['id'], $this->merkle->batchStartingAt((int) $batch['from_seq'])['id']);
        $this->assertAudited('chain.audit_batch.reanchor', 'success', $batch['id']);

        $this->db->run('UPDATE audit_merkle_batches SET status = ? WHERE id = ?', ['voided', $batch['id']]);
        $this->expectException(\InvalidArgumentException::class);
        $this->service->anchorExisting($newChain, $this->merkle->batch($batch['id']));
    }

    public function testRecheckFlagsTamperedLeavesProofsRootsAndMissingLeaves(): void
    {
        $this->auditRows(4);
        $batch = $this->service->buildNext($this->deployment, 4)['batch'];
        $this->assertSame([], $this->service->recheck($batch));
        $seq = (int) $batch['from_seq'];
        $fresh = fn (): array => $this->merkle->batch($batch['id']);

        $this->db->run('UPDATE audit_merkle_leaves SET leaf_hash = ? WHERE seq = ?', ['0x' . str_repeat('ab', 32), $seq + 1]);
        $this->assertSame(['leaf_mismatch:' . ($seq + 1), 'proof_invalid:' . ($seq + 1)], $this->service->recheck($fresh()));

        $this->db->run('UPDATE audit_merkle_leaves SET proof_json = ? WHERE seq = ?', ['["' . str_repeat('0', 64) . '"]', $seq]);
        $this->assertContains('proof_invalid:' . $seq, $this->service->recheck($fresh()));

        $this->db->run('UPDATE audit_merkle_batches SET merkle_root = ? WHERE id = ?', ['0x' . str_repeat('cd', 32), $batch['id']]);
        $this->assertContains('root_mismatch', $this->service->recheck($fresh()));

        $this->db->run('DELETE FROM audit_merkle_leaves WHERE seq = ?', [$seq + 3]);
        $this->assertContains('leaf_count', $this->service->recheck($fresh()));
    }
}
