<?php

declare(strict_types=1);

namespace Tests\Feature\Chain;

use App\Core\AuthUser;
use App\Repositories\UserRepository;
use App\Services\Chain\AnchorRequest;
use App\Services\Chain\AnchorService;
use App\Services\Chain\ChainActions;
use App\Services\Chain\ReasonCodes;
use Tests\Support\ChainFactory;
use Tests\Support\ChainFake;
use Tests\Support\FeatureTestCase;

/**
 * The Transaction Lifecycle Indicator's endpoints (docs/CHAIN-ARCHITECTURE.md §15 F6/F7, §16):
 * GET /chain/anchors/{id} (the actor or the admin, nobody else) and POST /chain/anchors/{id}/tx (the actor's
 * browser reports its wallet's transaction: Path A only, 0x hash format, pending or retryable only, the
 * linked wallet kept as the expected sender, rate-limited per user). A posted hash proves nothing (TC29).
 */
final class AnchorLifecycleTest extends FeatureTestCase
{
    private ChainFake $chain;

    /** @var array<string, mixed> */
    private array $s;

    protected function setUp(): void
    {
        parent::setUp();
        $this->chain = ChainFake::install($this, $this->db);
        $institution = $this->factory->institution('managing_agency');
        $landlord = $this->factory->user('landlord', ['institution_id' => $institution]);
        $property = $this->factory->property($institution, $landlord);
        $tenant = $this->factory->tenant('tenancy_confirmed');
        $tenancy = $this->factory->tenancy($property, $tenant['profile_id'], ['status' => 'awaiting_tenant_confirmation']);
        $this->chain->bindWallet($landlord, ChainFactory::WALLETS['landlord'], ReasonCodes::ROLE_LANDLORD);
        $this->chain->bindWallet($tenant['user_id'], ChainFactory::WALLETS['tenant'], ReasonCodes::ROLE_TENANT);
        $this->s = ['landlord' => $landlord, 'tenant' => $tenant, 'tenancy' => $tenancy, 'institution' => $institution];
        $this->withHeaders(['Accept' => 'application/json']);
    }

    private function propose(): AnchorRequest
    {
        $c = $this->container();
        $user = AuthUser::fromRow((array) $c->get(UserRepository::class)->findAuthRow($this->s['landlord']));

        return $c->get(AnchorService::class)->prepare(ChainActions::PROPOSE_TENANCY, ['id' => $this->s['tenancy']], $user);
    }

    /**
     * @return array<string, mixed>
     */
    private function anchor(string $id): array
    {
        return (array) $this->db->fetchOne('SELECT * FROM chain_anchors WHERE id = ?', [$id]);
    }

    public function testTheActorAndTheAdminSeeTheStatusAndNobodyElse(): void
    {
        $request = $this->propose();

        $status = $this->actingAs($this->s['landlord'])->get('/chain/anchors/' . $request->id)->assertOk()->json();
        $this->assertSame(['pending', 'signing', 'A', 'propose_tenancy', true, false], [
            $status['status'], $status['stage'], $status['path'], $status['action'], $status['retryable'], $status['applied'],
        ]);
        $this->assertNull($status['tx_hash']);
        $this->assertArrayNotHasKey('calldata', $status);

        $this->actingAs($this->factory->user('platform_admin'))->get('/chain/anchors/' . $request->id)->assertOk();
        $this->actingAs($this->s['tenant']['user_id'])->get('/chain/anchors/' . $request->id)->assertForbidden();
        $this->actingAs(
            $this->factory->user('landlord', ['institution_id' => $this->s['institution']]),
        )->get('/chain/anchors/' . $request->id)->assertForbidden();
        $this->assertAudited('security.access_denied', 'denied');
        $this->actingAs($this->s['landlord'])->get('/chain/anchors/00000000-0000-4000-8000-000000000000')->assertNotFound();
        $this->asGuest()->get('/chain/anchors/' . $request->id)->assertRedirect('/login');
    }

    public function testTheActorsStatusOffersTheExactCallWhileATransactionMayBeSentAndToNobodyElse(): void
    {
        // What a wallet without the page is asked to sign (contracts/scripts/wallet-sim.js reads it here; wallet.js
        // reads the same values from data-chain-to, -data and -from).
        $request = $this->propose();
        $status = $this->actingAs($this->s['landlord'])->get('/chain/anchors/' . $request->id)->assertOk()->json();
        $this->assertSame([
            'contract' => 'TenancyAttestation',
            'function' => 'proposeTenancy',
            'to' => $request->to,
            'data' => $request->data,
            'value' => '0x0',
            'from' => ChainFactory::WALLETS['landlord'],
            'chain_id' => 1337,
            'chain_hex' => '0x539',
        ], $status['offer']);

        $admin = $this->actingAs($this->factory->user('platform_admin'))->get('/chain/anchors/' . $request->id)->assertOk()->json();
        $this->assertNull($admin['offer'], 'the admin sees the status, never an offer');

        $this->actingAs($this->s['landlord']);
        $posted = $this->post('/chain/anchors/' . $request->id . '/tx', ['tx_hash' => $this->chain->sent($request->id)])->assertOk()->json();
        $this->assertNull($posted['offer'], 'once a transaction is recorded there is nothing left to sign');
        $this->chain->revert($request->id, 'TenancyOverlap');
        $retry = $this->get('/chain/anchors/' . $request->id)->assertOk()->json();
        $this->assertSame($request->data, $retry['offer']['data'] ?? null, 'a retryable failure offers the same call again');
    }

    public function testThePostBackRecordsTheHashAndKeepsTheLinkedWalletAsExpectedSender(): void
    {
        $request = $this->propose();
        $tx = $this->chain->sent($request->id);
        $this->actingAs($this->s['landlord']);

        // Upper-case hex is accepted (stored lower-case); a "from" the browser claims is ignored.
        $status = $this->post(
            '/chain/anchors/' . $request->id . '/tx',
            ['tx_hash' => '0x' . strtoupper(substr($tx, 2)), 'from' => ChainFactory::WALLETS['auditor']],
        )
            ->assertOk()->json();

        $this->assertSame(['submitted', 'pending', $tx], [$status['status'], $status['stage'], $status['tx_hash']]);
        $anchor = $this->anchor($request->id);
        $this->assertSame(
            [$tx, ChainFactory::WALLETS['landlord']],
            [$anchor['tx_hash'], $anchor['signer_address']],
            'a claimed sender is never stored (F6)',
        );
        $this->assertAudited('chain.anchor.submit', 'success', $request->id);
        $this->assertSame(
            'awaiting_tenant_confirmation',
            $this->db->fetchValue('SELECT status FROM tenancies WHERE id = ?', [$this->s['tenancy']]),
            'TC29: a hash alone changes nothing',
        );

        // The same hash again is answered as it stands; another hash is refused while this one is out.
        $this->post('/chain/anchors/' . $request->id . '/tx', ['tx_hash' => $tx])->assertOk();
        $this->assertSame(1, $this->auditCount('chain.anchor.submit'));
        $other = $this->post('/chain/anchors/' . $request->id . '/tx', ['tx_hash' => $this->chain->newTxHash()])->assertStatus(409);
        $this->assertSame('not_retryable', $other->json()['error']);

        // Confirmations count from the indexer's head.
        $this->chain->confirm($request->id, [], 140);
        $this->chain->head(143);
        $confirmed = $this->get('/chain/anchors/' . $request->id)->assertOk()->json();
        $this->assertSame(['confirmed', 'confirmed', 140, 143, 3], [
            $confirmed['status'], $confirmed['stage'], $confirmed['block_number'], $confirmed['head_block'], $confirmed['confirmations'],
        ]);
    }

    public function testOnlyTheActorOnAPathAAnchorMayPostAndOnlyAWellFormedHash(): void
    {
        $request = $this->propose();
        $tx = $this->chain->newTxHash();

        $this->actingAs($this->factory->user('landlord', ['institution_id' => $this->s['institution']]))
            ->post('/chain/anchors/' . $request->id . '/tx', ['tx_hash' => $tx])->assertForbidden();
        $this->actingAs($this->s['tenant']['user_id'])->post('/chain/anchors/' . $request->id . '/tx', ['tx_hash' => $tx])->assertForbidden();
        $this->actingAs($this->factory->user('institution.verifier'))->post(
            '/chain/anchors/' . $request->id . '/tx',
            ['tx_hash' => $tx],
        )->assertForbidden();
        $this->actingAs($this->factory->user('platform_admin'))->post(
            '/chain/anchors/' . $request->id . '/tx',
            ['tx_hash' => $tx],
        )->assertForbidden();

        $this->actingAs($this->s['landlord']);
        foreach (['', '0x1234', 'x' . substr($tx, 1), $tx . '00', '0x' . str_repeat('g', 64)] as $bad) {
            $this->assertSame(
                'invalid_tx_hash',
                $this->post('/chain/anchors/' . $request->id . '/tx', ['tx_hash' => $bad])->assertStatus(422)->json()['error'],
            );
        }
        $this->assertSame('pending', $this->anchor($request->id)['status']);

        // A system-signed (Path B) anchor never takes a browser's hash, even from its actor.
        $bindingId = (string) $this->db->fetchValue('SELECT id FROM chain_accounts WHERE user_id = ?', [$this->s['landlord']]);
        $c = $this->container();
        $user = AuthUser::fromRow((array) $c->get(UserRepository::class)->findAuthRow($this->s['landlord']));
        $grant = $c->get(AnchorService::class)->prepare(
            ChainActions::REVOKE_ROLE,
            ['id' => $bindingId, 'address' => ChainFactory::WALLETS['landlord']],
            $user,
        );
        $this->post('/chain/anchors/' . $grant->id . '/tx', ['tx_hash' => $tx])->assertForbidden();
    }

    public function testAFailedAttemptCanBeRetriedWithANewTransactionButNotASupersededOne(): void
    {
        $request = $this->propose();
        $this->actingAs($this->s['landlord']);
        $this->post('/chain/anchors/' . $request->id . '/tx', ['tx_hash' => $this->chain->sent($request->id)])->assertOk();
        $this->chain->revert($request->id, 'PropertyNotEndorsed');

        $failed = $this->get('/chain/anchors/' . $request->id)->assertOk()->json();
        $this->assertSame(['failed', 'PropertyNotEndorsed', true], [$failed['stage'], $failed['error'], $failed['retryable']]);
        $this->assertSame('The property is not endorsed by the council on chain yet.', $failed['error_text']);

        $retry = $this->chain->sent($request->id);
        $this->post('/chain/anchors/' . $request->id . '/tx', ['tx_hash' => $retry])->assertOk();
        $anchor = $this->anchor($request->id);
        $this->assertSame(['submitted', $retry, null, null], [$anchor['status'], $anchor['tx_hash'], $anchor['last_error'], $anchor['block_number']]);
        $context = json_decode((string) $this->auditEntries('chain.anchor.submit')[1]['context'], true);
        $this->assertSame(['reverted', 'PropertyNotEndorsed'], [$context['previous_status'], $context['previous_error']]);

        $newer = $this->propose();
        $older = $this->propose();
        $this->assertSame('superseded', $this->anchor($newer->id)['last_error']);
        $this->assertSame(
            'not_retryable',
            $this->post('/chain/anchors/' . $newer->id . '/tx', ['tx_hash' => $this->chain->newTxHash()])->assertStatus(409)->json()['error'],
        );
        $this->assertSame('pending', $this->anchor($older->id)['status']);
    }

    public function testAStaleChainAChangedWalletOrAHashInUseAreRefused(): void
    {
        $taken = $this->propose();
        $request = $this->propose();
        $this->actingAs($this->s['landlord']);
        $tx = $this->chain->sent($request->id);
        $this->db->run('UPDATE chain_anchors SET status = ?, tx_hash = ? WHERE id = ?', ['confirmed', $tx, $taken->id]);
        $this->assertSame('tx_in_use', $this->post('/chain/anchors/' . $request->id . '/tx', ['tx_hash' => $tx])->assertStatus(409)->json()['error']);

        $this->db->run('UPDATE chain_accounts SET address = ? WHERE user_id = ?', [ChainFactory::WALLETS['landlord_b'], $this->s['landlord']]);
        $this->assertSame(
            'wallet_changed',
            $this->post('/chain/anchors/' . $request->id . '/tx', ['tx_hash' => $this->chain->newTxHash()])->assertStatus(409)->json()['error'],
        );

        $this->db->run('UPDATE chain_anchors SET genesis_hash = ? WHERE id = ?', ['0x' . str_repeat('9', 64), $request->id]);
        $this->assertSame(
            'stale_chain',
            $this->post('/chain/anchors/' . $request->id . '/tx', ['tx_hash' => $this->chain->newTxHash()])->assertStatus(409)->json()['error'],
        );
    }

    /**
     * Review finding (medium, transaction-hash squatting), CHAIN-ARCHITECTURE.md §18: a posted hash is recorded only
     * when the node knows it as this step's own transaction (the linked wallet, the anchor's contract, its exact
     * calldata). Before, any well-formed hash was taken, first come first served.
     */
    public function testAHashIsRecordedOnlyWhenTheNodeKnowsItAsThisStepsOwnTransaction(): void
    {
        $request = $this->propose();
        $this->actingAs($this->s['landlord']);
        $post = fn (string $tx) => $this->post('/chain/anchors/' . $request->id . '/tx', ['tx_hash' => $tx]);

        $this->assertSame('tx_unknown', $post($this->chain->newTxHash())->assertStatus(409)->json()['error']);
        $refused = [
            'another wallet' => $this->chain->sent($request->id, ['from' => ChainFactory::WALLETS['tenant']]),
            'another call' => $this->chain->sent($request->id, ['input' => '0x12345678']),
            'another contract' => $this->chain->sent($request->id, ['to' => $this->chain->deployment->address('PropertyAnchor')]),
        ];
        foreach ($refused as $what => $tx) {
            $this->assertSame('tx_mismatch', $post($tx)->assertStatus(422)->json()['error'], $what);
        }
        $anchor = $this->anchor($request->id);
        $this->assertSame(['pending', null], [$anchor['status'], $anchor['tx_hash']], 'nothing was recorded');
        $this->assertSame(0, $this->auditCount('chain.anchor.submit'));

        $mine = $this->chain->sent($request->id);
        $this->chain->chainDown();
        $this->assertSame('chain_unreachable', $post($mine)->assertStatus(503)->json()['error']);
        $this->chain->chainUp();
        $this->assertSame($mine, $post($mine)->assertOk()->json()['tx_hash']);
    }

    public function testNobodyCanClaimAnotherPartysTransactionAndBlockItsOwner(): void
    {
        $victim = $this->propose();
        $landlordsTx = $this->chain->sent($victim->id);
        $c = $this->container();
        $tenant = AuthUser::fromRow((array) $c->get(UserRepository::class)->findAuthRow($this->s['tenant']['user_id']));
        $attack = $c->get(AnchorService::class)->prepare(ChainActions::REJECT_TENANCY, ['id' => $this->s['tenancy']], $tenant);

        $this->actingAs($this->s['tenant']['user_id'])->post('/chain/anchors/' . $attack->id . '/tx', ['tx_hash' => $landlordsTx])
            ->assertStatus(422);
        $this->assertNull($this->anchor($attack->id)['tx_hash']);

        $this->actingAs($this->s['landlord'])->post('/chain/anchors/' . $victim->id . '/tx', ['tx_hash' => $landlordsTx])->assertOk();
        $this->assertSame(['submitted', $landlordsTx], [$this->anchor($victim->id)['status'], $this->anchor($victim->id)['tx_hash']]);
    }

    /**
     * Review finding (low): a post-back used to release the hash of other users' anchors of earlier chain instances
     * before anything was checked, wiping old-instance evidence one hash at a time.
     */
    public function testAPostBackNeverErasesAnotherInstancesHistory(): void
    {
        $history = $this->propose();
        $request = $this->propose();
        $h = $this->chain->newTxHash();
        $this->db->run(
            'UPDATE chain_anchors SET status = ?, tx_hash = ?, genesis_hash = ?, applied_at = NOW() WHERE id = ?',
            ['confirmed', $h, '0x' . str_repeat('11', 32), $history->id],
        );

        $this->actingAs($this->s['landlord'])->post('/chain/anchors/' . $request->id . '/tx', ['tx_hash' => $h])->assertStatus(409);
        $this->assertSame($h, $this->anchor($history->id)['tx_hash'], 'the earlier instance keeps its transaction');
    }

    public function testPostBacksAreRateLimitedPerUser(): void
    {
        $request = $this->propose();
        $this->actingAs($this->s['landlord']);
        for ($i = 0; $i < 30; $i++) {
            $this->post('/chain/anchors/' . $request->id . '/tx', ['tx_hash' => '0x12'])->assertStatus(422);
        }
        $this->post('/chain/anchors/' . $request->id . '/tx', ['tx_hash' => $this->chain->newTxHash()])->assertStatus(429);
        $this->assertAudited('security.throttled', 'denied');
        $this->assertSame('pending', $this->anchor($request->id)['status']);
    }

    public function testWithoutJavascriptThePastedHashComesBackToThePage(): void
    {
        $request = $this->propose();
        $this->withHeaders([]);
        $this->actingAs($this->s['landlord']);
        $this->post('/chain/anchors/' . $request->id . '/tx', ['tx_hash' => $this->chain->sent($request->id), 'return' => '/landlord'])
            ->assertRedirect('/landlord');
        $this->post('/chain/anchors/' . $request->id . '/tx', ['tx_hash' => 'nope', 'return' => 'https://evil.example/'])
            ->assertRedirect();
        $this->assertSame('submitted', $this->anchor($request->id)['status']);
    }
}
