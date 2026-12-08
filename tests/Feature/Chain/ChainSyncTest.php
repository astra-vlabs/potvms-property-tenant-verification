<?php

declare(strict_types=1);

namespace Tests\Feature\Chain;

use App\Core\AuthUser;
use App\Core\Container;
use App\Core\Uuid;
use App\Jobs\ChainSyncJob;
use App\Repositories\UserRepository;
use App\Services\Chain\AnchorRequest;
use App\Services\Chain\AnchorService;
use App\Services\Chain\ChainActions;
use App\Services\Chain\ChainSyncService;
use App\Services\Chain\Effects\ChainEffect;
use App\Services\Chain\Effects\ChainEffectRegistry;
use App\Services\Chain\Effects\ChainEffects;
use App\Services\Chain\ReasonCodes;
use Tests\Support\ChainFactory;
use Tests\Support\ChainFake;
use Tests\Support\FeatureTestCase;
use Tests\Support\RecordingChainEffect;

/**
 * ChainSyncService and the chain-sync job (docs/CHAIN-ARCHITECTURE.md §13, §16; TC29): a domain row changes
 * only when the indexer has CONFIRMED the anchor, exactly once, through the effect registered for the action,
 * in one transaction with applied_at and the audit entries; never on a posted hash, never on a reverted
 * transaction. Failed effects are retried (transient) or kept for review (a conflict); the registry has one
 * effect per action.
 */
final class ChainSyncTest extends FeatureTestCase
{
    private ChainFake $chain;

    /** @var array<string, mixed> */
    private array $s;

    protected function setUp(): void
    {
        parent::setUp();
        RecordingChainEffect::reset();
        $this->chain = ChainFake::install($this, $this->db);
        $this->onEachContainer(static function (Container $c): void {
            RecordingChainEffect::register($c);
        });
        $institution = $this->factory->institution('managing_agency');
        $landlord = $this->factory->user('landlord', ['institution_id' => $institution]);
        $property = $this->factory->property($institution, $landlord);
        $tenant = $this->factory->tenant('tenancy_confirmed');
        $tenancy = $this->factory->tenancy($property, $tenant['profile_id'], ['status' => 'awaiting_tenant_confirmation']);
        $this->chain->bindWallet($landlord, ChainFactory::WALLETS['landlord'], ReasonCodes::ROLE_LANDLORD);
        $this->chain->bindWallet($tenant['user_id'], ChainFactory::WALLETS['tenant'], ReasonCodes::ROLE_TENANT);
        $this->s = ['landlord' => $landlord, 'tenant' => $tenant, 'tenancy' => $tenancy];
    }

    protected function tearDown(): void
    {
        RecordingChainEffect::reset();
        parent::tearDown();
    }

    private function prepare(string $action, string $userId): AnchorRequest
    {
        $c = $this->container();
        $user = AuthUser::fromRow((array) $c->get(UserRepository::class)->findAuthRow($userId));

        return $c->get(AnchorService::class)->prepare($action, ['id' => $this->s['tenancy']], $user);
    }

    /**
     * The tenant's confirmation, prepared on a proposal already confirmed on chain.
     */
    private function confirmation(): AnchorRequest
    {
        $proposal = $this->prepare(ChainActions::PROPOSE_TENANCY, $this->s['landlord']);
        $this->chain->confirm($proposal->id, [], 10);
        $this->sync();

        return $this->prepare(ChainActions::CONFIRM_TENANCY, $this->s['tenant']['user_id']);
    }

    /**
     * @return array{applied: int, unchanged: int, retrying: int, failed: int}
     */
    private function sync(): array
    {
        return $this->container()->get(ChainSyncService::class)->run();
    }

    private function tenancyStatus(): string
    {
        return (string) $this->db->fetchValue('SELECT status FROM tenancies WHERE id = ?', [$this->s['tenancy']]);
    }

    /**
     * @return array<string, mixed>
     */
    private function anchor(string $id): array
    {
        return (array) $this->db->fetchOne('SELECT * FROM chain_anchors WHERE id = ?', [$id]);
    }

    public function testTc29TheTenancyBecomesActiveOnlyOnceTheChainHasConfirmedTheTenantsSignature(): void
    {
        $confirm = $this->confirmation();

        // The tenant's browser reports a hash: nothing changes in MySQL.
        $this->withHeaders(['Accept' => 'application/json']);
        $this->actingAs($this->s['tenant']['user_id'])->post(
            '/chain/anchors/' . $confirm->id . '/tx',
            ['tx_hash' => $this->chain->sent($confirm->id)],
        )->assertOk();
        $this->sync();
        $this->assertSame('awaiting_tenant_confirmation', $this->tenancyStatus(), 'never active on a hash alone');

        // The transaction reverted: still nothing.
        $this->chain->revert($confirm->id, 'TenancyOverlap');
        $this->sync();
        $this->assertSame('awaiting_tenant_confirmation', $this->tenancyStatus(), 'a reverted transaction never activates');
        $this->assertSame([], RecordingChainEffect::$calls);

        // A new attempt, confirmed by the indexer (the tenant's own wallet, the pinned digest): now, and once.
        $this->actingAs($this->s['tenant']['user_id'])->post(
            '/chain/anchors/' . $confirm->id . '/tx',
            ['tx_hash' => $this->chain->sent($confirm->id)],
        )->assertOk();
        $this->chain->confirm($confirm->id, [], 21);
        $counts = $this->sync();

        $this->assertSame(1, $counts['applied']);
        $this->assertSame('active', $this->tenancyStatus());
        $this->assertCount(1, RecordingChainEffect::$calls);
        $this->assertSame(['TenancyConfirmed', 21, $this->s['tenant']['user_id']], [
            RecordingChainEffect::$calls[0]['event'], RecordingChainEffect::$calls[0]['block'], RecordingChainEffect::$calls[0]['actor'],
        ], 'the effect gets the indexed event and runs as the anchor\'s acting user');
        $anchor = $this->anchor($confirm->id);
        $this->assertNotNull($anchor['applied_at']);
        $this->assertAudited('chain.anchor.apply', 'success', $confirm->id);
        $context = json_decode((string) $this->auditEntries('chain.anchor.apply')[1]['context'], true);
        $this->assertSame(['confirm_tenancy', 'RecordingChainEffect'], [$context['action'], $context['effect']]);

        $this->withHeaders(['Accept' => 'application/json']);
        $status = $this->get('/chain/anchors/' . $confirm->id)->assertOk()->json();
        $this->assertSame(['applied', true], [$status['stage'], $status['applied']]);
    }

    public function testApplyingIsIdempotent(): void
    {
        $confirm = $this->confirmation();
        $this->chain->confirm($confirm->id);

        $this->assertSame(1, $this->sync()['applied']);
        $this->assertSame(['applied' => 0, 'unchanged' => 0, 'retrying' => 0, 'failed' => 0], $this->sync());
        $again = $this->container()->get(ChainSyncService::class)->applyOne($this->anchor($confirm->id));
        $this->assertSame('unchanged', $again, 'an anchor already applied is never applied twice');
        $this->assertCount(1, RecordingChainEffect::$calls);
        $this->assertSame(1, $this->auditCount('chain.anchor.apply') - 1, 'one apply entry for the confirmation (plus the proposal\'s)');
    }

    public function testAnActionWithoutAnEffectIsMarkedAppliedAsItIs(): void
    {
        $proposal = $this->prepare(ChainActions::PROPOSE_TENANCY, $this->s['landlord']);
        $this->chain->confirm($proposal->id);

        $this->assertSame(1, $this->sync()['applied']);
        $this->assertNotNull($this->anchor($proposal->id)['applied_at']);
        $context = json_decode((string) $this->auditEntries('chain.anchor.apply')[0]['context'], true);
        $this->assertNull($context['effect']);
        $this->assertSame('awaiting_tenant_confirmation', $this->tenancyStatus());
    }

    public function testAConflictIsKeptForReviewAndATransientFailureIsRetried(): void
    {
        $confirm = $this->confirmation();
        $this->chain->confirm($confirm->id);

        RecordingChainEffect::$mode = 'crash';
        $this->assertSame(1, $this->sync()['retrying']);
        $anchor = $this->anchor($confirm->id);
        $this->assertSame([null, 1, 'effect_error'], [$anchor['applied_at'], (int) $anchor['apply_attempts'], $anchor['apply_error']]);
        $this->assertNotNull($anchor['apply_next_at']);
        $this->assertSame('awaiting_tenant_confirmation', $this->tenancyStatus(), 'rolled back');
        $this->assertAudited('chain.anchor.apply', 'failed', $confirm->id);
        $this->assertSame(['applied' => 0, 'unchanged' => 0, 'retrying' => 0, 'failed' => 0], $this->sync(), 'not before its retry time');

        $this->db->run('UPDATE chain_anchors SET apply_next_at = NOW() WHERE id = ?', [$confirm->id]);
        RecordingChainEffect::$mode = 'conflict';
        $this->assertSame(1, $this->sync()['failed']);
        $anchor = $this->anchor($confirm->id);
        $this->assertSame(['state_conflict', null, null], [$anchor['apply_error'], $anchor['apply_next_at'], $anchor['applied_at']]);
        RecordingChainEffect::$mode = 'ok';
        $this->assertSame(0, $this->sync()['applied'], 'a conflict is never retried: confirmed on chain, not applied, for review');

        // A transient failure stops being retried after MAX_APPLY_ATTEMPTS.
        $this->db->run(
            'UPDATE chain_anchors SET apply_error = ?, apply_next_at = NOW(), apply_attempts = ? WHERE id = ?',
            ['effect_error', ChainSyncService::MAX_APPLY_ATTEMPTS - 1, $confirm->id],
        );
        RecordingChainEffect::$mode = 'crash';
        $this->assertSame(1, $this->sync()['failed']);
        $this->assertNull($this->anchor($confirm->id)['apply_next_at']);
    }

    public function testConfirmedAnchorsAreAppliedInChainOrder(): void
    {
        $proposal = $this->prepare(ChainActions::PROPOSE_TENANCY, $this->s['landlord']);
        $this->chain->confirm($proposal->id, [], 50);
        $confirm = $this->prepare(ChainActions::CONFIRM_TENANCY, $this->s['tenant']['user_id']);
        $this->chain->confirm($confirm->id, [], 60);
        $this->db->run('UPDATE chain_anchors SET confirmed_at = DATE_SUB(NOW(), INTERVAL 1 HOUR) WHERE id = ?', [$confirm->id]);

        $this->assertSame(2, $this->sync()['applied']);
        $order = array_map(
            static fn (array $row): string => (string) json_decode((string) $row['context'], true)['action'],
            $this->auditEntries('chain.anchor.apply'),
        );
        $this->assertSame(['propose_tenancy', 'confirm_tenancy'], $order, 'block order, not confirmation time');
    }

    public function testTheCoreEffectsKeepWalletRolesAndAuditBatchesInStep(): void
    {
        $tenant = $this->factory->tenant();
        $binding = $this->chain->bindWallet($tenant['user_id'], ChainFactory::WALLETS['tenant_b'], null);
        $c = $this->container();
        $grant = $c->get(AnchorService::class)->prepare(
            ChainActions::GRANT_ROLE,
            ['id' => $binding, 'address' => ChainFactory::WALLETS['tenant_b']],
            null,
            ['role' => ReasonCodes::ROLE_TENANT, 'institution_id' => null, 'access_level' => 0],
        );
        $this->chain->confirm($grant->id);
        $this->sync();
        $this->assertSame(ReasonCodes::ROLE_TENANT, (int) $this->db->fetchValue('SELECT chain_role FROM chain_accounts WHERE id = ?', [$binding]));
        $this->assertAudited('chain.wallet.role', 'success', $binding);

        $revoke = $c->get(AnchorService::class)->prepare(
            ChainActions::REVOKE_ROLE,
            ['id' => $binding, 'address' => ChainFactory::WALLETS['tenant_b']],
            null,
        );
        $this->chain->confirm($revoke->id);
        $this->sync();
        $this->assertNull($this->db->fetchValue('SELECT chain_role FROM chain_accounts WHERE id = ?', [$binding]));

        // An audit batch is marked anchored once its anchor is confirmed.
        $batchId = Uuid::v4();
        $this->db->insert('audit_merkle_batches', [
            'id' => $batchId, 'merkle_root' => '0x' . bin2hex(random_bytes(32)), 'from_seq' => 900000001, 'to_seq' => 900000001, 'leaf_count' => 1,
        ]);
        $root = (string) $this->db->fetchValue('SELECT merkle_root FROM audit_merkle_batches WHERE id = ?', [$batchId]);
        $anchorId = Uuid::v4();
        $this->db->insert('chain_anchors', [
            'id' => $anchorId, 'record_type' => 'audit_batch', 'record_id' => $batchId, 'action' => ChainActions::ANCHOR_AUDIT_BATCH,
            'record_key' => $root, 'content_hash' => $root, 'signing_path' => 'B', 'contract_name' => 'AuditAnchor', 'function_name' => 'anchorBatch',
            'calldata' => $this->chain->deployment->encodeCall('AuditAnchor', 'anchorBatch', [$root, 900000001, 900000001, 1]),
            'chain_id' => 1337, 'genesis_hash' => $this->chain->deployment->genesisHash(), 'status' => 'pending',
        ]);
        $this->chain->confirm($anchorId);
        $this->assertSame(
            'confirmed anchors: applied 1, already applied 0, retry later 0, failed 0',
            $this->container()->get(ChainSyncJob::class)->run(),
        );
        $this->assertSame('anchored', $this->db->fetchValue('SELECT status FROM audit_merkle_batches WHERE id = ?', [$batchId]));
    }

    public function testTheRegistryHasOneEffectPerActionAndOnlyChainEffects(): void
    {
        $registry = $this->container()->get(ChainEffectRegistry::class);
        foreach (array_keys(ChainActions::MAP) as $action) {
            $registry->for($action); // throws when two effects claim it
        }
        foreach (ChainEffects::handlers() as $class) {
            $this->assertTrue(is_subclass_of($class, ChainEffect::class), $class . ' implements ChainEffect');
        }
        $this->assertCount(count(ChainEffects::handlers()), array_unique(ChainEffects::handlers()));

        $c = $this->container();
        $doubled = new ChainEffectRegistry($c, [RecordingChainEffect::class, RecordingChainEffect::class]);
        $this->assertCount(2, $doubled->effects());
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Two chain effects apply "confirm_tenancy"');
        $doubled->for(ChainActions::CONFIRM_TENANCY);
    }
}
