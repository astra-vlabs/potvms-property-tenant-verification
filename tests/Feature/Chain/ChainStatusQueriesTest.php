<?php

declare(strict_types=1);

namespace Tests\Feature\Chain;

use App\Core\Config;
use App\Core\Uuid;
use App\Repositories\AuditMerkleRepository;
use App\Repositories\ChainAnchorRepository;
use App\Repositories\ChainStateRepository;
use App\Services\Chain\ChainBridgeClient;
use App\Services\Chain\ChainReader;
use Tests\Support\FeatureTestCase;

/**
 * What `php bin/chain-demo.php status` (and later the chain health dashboard) reads: the indexer's
 * chain_state with its lag and heartbeat age, event counts, and anchors per chain instance by action and
 * status, so the anchors a reset orphaned stay visible apart from the current chain's.
 */
final class ChainStatusQueriesTest extends FeatureTestCase
{
    /** Any well-formed calldata (every anchor must record one). */
    private const CALLDATA = '0x12345678';

    public function testChainStateWithLagAndHeartbeatAge(): void
    {
        $repo = $this->container()->get(ChainStateRepository::class);
        $this->db->run('DELETE FROM chain_state');
        $this->assertNull($repo->current(), 'before the indexer\'s first run');

        $genesis = '0x' . str_repeat('AB', 32);
        $this->db->run(
            'INSERT INTO chain_state (id, chain_id, genesis_hash, deploy_block, last_indexed_block, head_block,
                                      indexer_heartbeat_at, rpc_ok_at, reset_count)
             VALUES (1, 1337, ?, 1, 190, 198, NOW() - INTERVAL 5 SECOND, NOW() - INTERVAL 5 SECOND, 2)',
            [$genesis],
        );
        $state = $repo->current();
        $this->assertSame(
            [1337, strtolower($genesis), 1, 190, 198, 8, 2, true],
            [$state['chain_id'], $state['genesis_hash'], $state['deploy_block'], $state['last_indexed_block'], $state['head_block'], $state['lag'],
                $state['reset_count'], $state['chain_reachable']],
        );
        $this->assertGreaterThanOrEqual(5, $state['heartbeat_age_seconds']);

        // A reset waiting for the redeploy: no cursor, so no lag.
        $this->db->run('UPDATE chain_state SET deploy_block = NULL, last_indexed_block = NULL WHERE id = 1');
        $this->assertNull($repo->current()['lag']);
    }

    public function testTheLagIsUnknownWhileTheChainIsUnreachableOrNobodyProbesIt(): void
    {
        // Review F3: the indexer is alive (fresh heartbeat) but the node has been down for 20 s; the stored
        // head is the last one it saw, equal to the cursor. That must not read as "caught up".
        $repo = $this->container()->get(ChainStateRepository::class);
        $this->db->run('DELETE FROM chain_state');
        $this->db->run(
            'INSERT INTO chain_state (id, chain_id, genesis_hash, deploy_block, last_indexed_block, head_block,
                                      indexer_heartbeat_at, rpc_ok_at, rpc_error_since)
             VALUES (1, 1337, ?, 1, 163, 163, NOW(), NOW() - INTERVAL 22 SECOND, NOW() - INTERVAL 20 SECOND)',
            ['0x' . str_repeat('ab', 32)],
        );
        $down = $repo->current();
        $this->assertFalse($down['chain_reachable']);
        $this->assertNull($down['lag'], 'unknown, not 0');
        $this->assertGreaterThanOrEqual(20, $down['rpc_down_seconds']);
        $this->assertLessThanOrEqual(1, $down['heartbeat_age_seconds'], 'the indexer itself is alive');

        // The node answers again: reachable, the lag is known.
        $this->db->run('UPDATE chain_state SET rpc_error_since = NULL, rpc_ok_at = NOW(), head_block = 170 WHERE id = 1');
        $this->assertSame([true, 7], [$repo->current()['chain_reachable'], $repo->current()['lag']]);

        // No indexer has probed for a while: nobody knows the head, so neither the reachability nor the lag.
        $this->db->run('UPDATE chain_state SET rpc_ok_at = NOW() - INTERVAL ? SECOND WHERE id = 1', [ChainStateRepository::PROBE_FRESH_SECONDS + 60]);
        $stale = $repo->current();
        $this->assertSame([null, null], [$stale['chain_reachable'], $stale['lag']]);
    }

    public function testRoleGrantsAreListedWithHowEachWalletIsBound(): void
    {
        // Review F1: an enrolment POTVMS cannot attribute (no binding) is visible, and demo-seed bindings are
        // told apart from wallets whose holders proved their key.
        $this->db->run('DELETE FROM chain_events');
        $wallets = ['signed' => '0x' . str_repeat('a1', 20), 'demo' => '0x' . str_repeat('b2', 20), 'unbound' => '0x' . str_repeat('c3', 20)];
        foreach (array_values($wallets) as $i => $address) {
            $this->db->insert('chain_events', [
                'chain_id' => 1337,
                'contract_name' => 'POTVMSRegistry',
                'contract_address' => '0x' . str_repeat('a', 40),
                'event_name' => 'RoleGranted',
                'tx_hash' => '0x' . bin2hex(random_bytes(32)),
                'log_index' => 0,
                'block_number' => 10 + $i,
                'block_hash' => '0x' . bin2hex(random_bytes(32)),
                'block_timestamp' => 1790000000, 'record_key' => '0x' . str_repeat('0', 64),
                'args_json' => json_encode(
                    ['account' => $address, 'role' => '5', 'institutionKey' => '0x' . str_repeat('0', 64), 'accessLevel' => '0'],
                ),
            ]);
        }
        $signed = $this->factory->user('tenant');
        $demo = $this->factory->user('tenant');
        foreach ([[$signed, $wallets['signed'], 'signature'], [$demo, $wallets['demo'], 'demo_seed']] as [$user, $address, $source]) {
            $this->db->insert('chain_accounts', [
                'id' => Uuid::v4(), 'user_id' => $user, 'address' => $address, 'source' => $source, 'verified_at' => date('Y-m-d H:i:s'),
            ]);
        }

        $grants = [];
        foreach ($this->container()->get(ChainStateRepository::class)->roleGrants() as $grant) {
            $grants[$grant['account']] = $grant;
        }

        $this->assertSame(['signature', 'demo_seed', null], [
            $grants[$wallets['signed']]['binding'], $grants[$wallets['demo']]['binding'], $grants[$wallets['unbound']]['binding'],
        ]);
        $this->assertSame(
            [5, 12, $signed],
            [$grants[$wallets['signed']]['role'], $grants[$wallets['unbound']]['block_number'], $grants[$wallets['signed']]['user_id']],
        );
    }

    public function testMarkSubmittedNeverStoresAClaimedSenderOnAUserSignedAnchor(): void
    {
        // Review F6: a Path A row's sender is decided by the acting user's binding, never by what a submitter
        // reports; a Path B row takes the system signer the bridge reports when it has none.
        $repo = $this->container()->get(ChainAnchorRepository::class);
        $genesis = '0x' . bin2hex(random_bytes(32));
        $ids = [];
        foreach (['A', 'B'] as $path) {
            $ids[$path] = Uuid::v4();
            $repo->insert([
                'id' => $ids[$path], 'record_type' => 'tenancy', 'record_id' => Uuid::v4(), 'action' => 'end_tenancy',
                'record_key' => '0x' . str_repeat('1', 64), 'signing_path' => $path, 'contract_name' => 'TenancyAttestation',
                'function_name' => 'endTenancy', 'calldata' => self::CALLDATA, 'chain_id' => 1337, 'genesis_hash' => $genesis, 'status' => 'pending',
            ]);
            $repo->markSubmitted($ids[$path], '0x' . bin2hex(random_bytes(32)), '0x95cED938F7991cd0dFcb48F0a06a40FA1aF46EBC', 1337, $genesis);
        }
        $this->assertNull($repo->find($ids['A'])['signer_address'], 'the claimed sender is not stored on a Path A row');
        $this->assertSame('submitted', $repo->find($ids['A'])['status']);
        $this->assertSame('0x95ced938f7991cd0dfcb48f0a06a40fa1af46ebc', $repo->find($ids['B'])['signer_address']);
    }

    public function testEveryAnchorMustRecordItsCalldata(): void
    {
        // Review F5: the indexer never confirms an anchor without calldata, so none is ever written.
        $repo = $this->container()->get(ChainAnchorRepository::class);
        $row = [
            'id' => Uuid::v4(), 'record_type' => 'certificate', 'record_id' => Uuid::v4(), 'action' => 'issue_certificate',
            'record_key' => '0x' . str_repeat('2', 64), 'signing_path' => 'B', 'contract_name' => 'CertificateRegistry',
            'function_name' => 'issueCertificate', 'status' => 'pending',
        ];
        foreach ([null, '', '0x', '0x1234', 'not hex', '0x12345678zz'] as $calldata) {
            try {
                $repo->insert($row + ['calldata' => $calldata]);
                $this->fail('calldata ' . var_export($calldata, true) . ' must be refused');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertNull($repo->find($row['id']));
        $repo->insert($row + ['calldata' => '0xABCDEF01' . str_repeat('00', 32)]);
        $this->assertSame('0xabcdef01' . str_repeat('00', 32), $repo->find($row['id'])['calldata']);
    }

    public function testEventCountsByName(): void
    {
        $this->db->run('DELETE FROM chain_events');
        foreach (['BatchAnchored', 'RoleGranted', 'RoleGranted'] as $i => $name) {
            $this->db->insert('chain_events', [
                'chain_id' => 1337,
                'contract_name' => 'POTVMSRegistry',
                'contract_address' => '0x' . str_repeat('a', 40),
                'event_name' => $name,
                'tx_hash' => '0x' . bin2hex(random_bytes(32)),
                'log_index' => $i,
                'block_number' => 5 + $i,
                'block_hash' => '0x' . bin2hex(random_bytes(32)),
                'block_timestamp' => 1790000000,
                'args_json' => '{}',
            ]);
        }

        $this->assertSame(['BatchAnchored' => 1, 'RoleGranted' => 2], $this->container()->get(ChainStateRepository::class)->eventCounts());
    }

    public function testAnchorCountsPerChainInstanceByActionAndStatus(): void
    {
        $repo = $this->container()->get(ChainAnchorRepository::class);
        $current = '0x' . bin2hex(random_bytes(32));
        $old = '0x' . bin2hex(random_bytes(32));
        $rows = [
            [$current, 'grant_role', 'confirmed'],
            [$current, 'grant_role', 'confirmed'],
            [$current, 'import_tenancy', 'submitted'],
            [$old, 'grant_role', 'orphaned'],
        ];
        foreach ($rows as [$genesis, $action, $status]) {
            $repo->insert([
                'id' => Uuid::v4(),
                'record_type' => 'account',
                'record_id' => Uuid::v4(),
                'action' => $action,
                'record_key' => '0x' . str_repeat('0', 64),
                'signing_path' => 'B',
                'contract_name' => 'POTVMSRegistry',
                'function_name' => 'grantRole',
                'calldata' => self::CALLDATA,
                'chain_id' => 1337,
                'genesis_hash' => $genesis,
                'status' => $status,
            ]);
        }

        $this->assertSame(
            [['action' => 'grant_role', 'status' => 'confirmed', 'n' => 2], ['action' => 'import_tenancy', 'status' => 'submitted', 'n' => 1]],
            $repo->actionStatusCounts('0x' . strtoupper(substr($current, 2))),
        );
        $byGenesis = $repo->statusCountsByGenesis();
        $this->assertSame(['confirmed' => 2, 'submitted' => 1], $byGenesis[$current]);
        $this->assertSame(['orphaned' => 1], $byGenesis[$old]);
        // Over every chain instance (a shared test database may hold more rows than this test's).
        $orphaned = array_values(array_filter(
            $repo->actionStatusCounts(),
            static fn (array $r): bool => $r['status'] === 'orphaned' && $r['action'] === 'grant_role',
        ));
        $this->assertGreaterThanOrEqual(1, $orphaned[0]['n'] ?? 0);
    }

    public function testAuditBatchSummaryCountsWhatThisChainInstanceHasAnchored(): void
    {
        $c = $this->container();
        $merkle = $c->get(AuditMerkleRepository::class);
        $before = $merkle->summary('0x' . str_repeat('0', 64));
        $here = '0x' . bin2hex(random_bytes(32));
        $elsewhere = '0x' . bin2hex(random_bytes(32));
        $last = max($before['last_seq'], $merkle->lastSeq());
        foreach ([[$here, 'confirmed'], [$elsewhere, 'confirmed'], [$here, 'pending']] as $i => [$genesis, $status]) {
            $anchorId = Uuid::v4();
            $batchId = Uuid::v4();
            $from = $last + 1 + $i * 2;
            $merkle->insertBatch([
                'id' => $batchId, 'merkle_root' => '0x' . bin2hex(random_bytes(32)), 'from_seq' => $from, 'to_seq' => $from + 1, 'leaf_count' => 2,
            ]);
            $c->get(ChainAnchorRepository::class)->insert([
                'id' => $anchorId, 'record_type' => 'audit_batch', 'record_id' => $batchId, 'action' => 'anchor_audit_batch',
                'record_key' => '0x' . str_repeat('0', 64), 'signing_path' => 'B', 'contract_name' => 'AuditAnchor', 'function_name' => 'anchorBatch',
                'calldata' => self::CALLDATA, 'chain_id' => 1337, 'genesis_hash' => $genesis, 'status' => $status,
            ]);
            $merkle->setAnchor($batchId, $anchorId);
        }

        $summary = $merkle->summary(strtoupper($here));

        $this->assertSame($before['batches'] + 3, $summary['batches']);
        $this->assertSame(1, $summary['anchored_here'], 'confirmed on this instance only');
        $this->assertSame($last + 6, $summary['last_seq']);
    }

    public function testTheChainClientsAreBuiltLazilyFromConfiguration(): void
    {
        $c = $this->container();
        $this->assertInstanceOf(ChainReader::class, $c->get(ChainReader::class));
        $config = $c->get(Config::class);
        $url = (array) parse_url((string) $config->get('chain.rpc_url'));
        $this->assertSame($url['host'] . (isset($url['port']) ? ':' . $url['port'] : ''), $c->get(ChainReader::class)->host());
        if (strlen((string) $config->get('chain.bridge_secret', '')) >= 32) {
            $this->assertInstanceOf(ChainBridgeClient::class, $c->get(ChainBridgeClient::class));
        } else {
            $this->expectException(\InvalidArgumentException::class);
            $c->get(ChainBridgeClient::class);
        }
    }
}
