<?php

declare(strict_types=1);

namespace Tests\Feature\Chain;

use App\Core\Config;
use App\Jobs\AnchorChainJob;
use App\Jobs\ChainSyncJob;
use App\Services\Chain\AnchorRefusedException;
use App\Services\Chain\AnchorService;
use App\Services\Chain\ChainActions;
use App\Services\Chain\ChainMode;
use Tests\Support\ChainFake;
use Tests\Support\FeatureTestCase;
use Tests\Support\IntegrityFactory;

/**
 * Chain modes (docs/CHAIN-ARCHITECTURE.md §7, §16): with the layer off (the default, and every existing test)
 * nothing shows or changes; with it on against chain 1337 every page carries the honest development-chain
 * banner and the Wallet entry; a chain id the §7 guard refuses keeps the layer off and says why.
 */
final class ChainModeTest extends FeatureTestCase
{
    public function testLayerOffChangesNothing(): void
    {
        $tenant = $this->factory->tenant();
        $page = $this->actingAs($tenant['user_id'])->get('/tenant')->assertOk();
        $page->assertDontSee('chain-banner');
        $page->assertDontSee('/account/wallet');
        $this->asGuest()->get('/')->assertOk()->assertDontSee('chain-banner');

        $c = $this->container();
        $this->assertFalse($c->get(ChainMode::class)->enabled());
        $this->assertSame('chain layer off', $c->get(AnchorChainJob::class)->run());
        $this->assertSame('chain layer off', $c->get(ChainSyncJob::class)->run());
        try {
            $c->get(AnchorService::class)->prepare(ChainActions::REVOKE_ROLE, ['id' => 'x', 'address' => ChainFake::SYSTEM_SIGNER], null);
            $this->fail('prepare() must refuse while the layer is off');
        } catch (AnchorRefusedException $e) {
            $this->assertSame('chain_disabled', $e->reason);
        }
        $this->assertSame(
            0,
            (int) $this->db->fetchValue('SELECT COUNT(*) FROM chain_anchors WHERE created_at >= ?', [substr($this->testStartedAt, 0, 19)]),
        );

        // The wallet page says so, and nothing can be linked.
        $this->actingAs($tenant['user_id'])->get('/account/wallet')->assertOk()->assertSee('The blockchain layer is switched off.');
        $this->withHeaders(['Accept' => 'application/json']);
        $refused = $this->post('/account/wallet/nonce', ['address' => ChainFake::SYSTEM_SIGNER])->assertStatus(409);
        $this->assertSame('chain_disabled', $refused->json()['error']);
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM chain_binding_nonces WHERE user_id = ?', [$tenant['user_id']]));
    }

    public function testDevChainBannerAndWalletEntryOnEveryLayout(): void
    {
        $chain = ChainFake::install($this, $this->db);
        $chain->head(150);
        $tenant = $this->factory->tenant();

        $page = $this->actingAs($tenant['user_id'])->get('/tenant')->assertOk();
        $page->assertSee('Development chain');
        $page->assertSee('chain 1337');
        $page->assertSee('Chain reachable');
        $page->assertSeeRaw('href="' . url('/account/wallet') . '"');
        $this->assertStringNotContainsString('style=', $this->bannerOf($page->body()));

        $guest = $this->asGuest()->get('/')->assertOk();
        $guest->assertSee('Development chain');
        $guest->assertDontSee('/account/wallet');
    }

    public function testBannerSaysHonestlyWhenTheChainIsUnreachableOrUnknown(): void
    {
        ChainFake::install($this, $this->db);
        $tenant = $this->factory->tenant();
        $this->actingAs($tenant['user_id'])->get('/tenant')->assertOk()->assertSee('Chain status unknown');

        $this->db->run(
            'INSERT INTO chain_state (id, head_block, indexer_heartbeat_at, rpc_error_since) VALUES (1, 5, NOW(), NOW())
             ON DUPLICATE KEY UPDATE indexer_heartbeat_at = NOW(), rpc_error_since = NOW(), rpc_ok_at = NULL',
        );
        $this->get('/tenant')->assertOk()->assertSee('Chain unreachable: records still save and wait to be anchored');
    }

    public function testTheGuardRefusesAnotherChainAndOnlyTheAdminSeesWhy(): void
    {
        ChainFake::install($this, $this->db, ['chain_id' => 1, 'allow_production_chain' => false]);
        $c = $this->container();
        $mode = $c->get(ChainMode::class);
        $this->assertTrue($mode->configured());
        $this->assertFalse($mode->enabled(), 'a refused chain id keeps the layer off');
        $this->assertStringContainsString('Refusing chain id 1', (string) $mode->guardProblem());

        $admin = $this->factory->user('platform_admin');
        $this->actingAs($admin)->get('/admin')->assertOk()->assertSee('Blockchain checks off')->assertSee('Refusing chain id 1');
        $tenant = $this->factory->tenant();
        $this->actingAs($tenant['user_id'])->get('/tenant')->assertOk()->assertSee('Blockchain checks off')->assertDontSee('Refusing chain id');
        $this->asGuest()->get('/')->assertOk()->assertDontSee('chain-banner');
    }

    public function testAnAllowedProductionChainShowsNoDevBanner(): void
    {
        ChainFake::install($this, $this->db, ['chain_id' => 137, 'allow_production_chain' => true]);
        $mode = $this->container()->get(ChainMode::class);
        $this->assertTrue($mode->enabled());
        $this->assertFalse($mode->devChain());
        $this->assertNull($mode->bannerData(null));
        $this->assertSame('0x89', $mode->walletNetwork()['chain_hex']);
    }

    public function testDemoModeNeedsTheLayerTheFlagAndALocalEnvironment(): void
    {
        ChainFake::install($this, $this->db, ['demo_mode' => true]);
        $c = $this->container();
        $this->assertSame('testing', $c->get(Config::class)->get('app.env'));
        $this->assertFalse($c->get(ChainMode::class)->demoMode(), 'demo controls only when APP_ENV=local');
        $this->assertFalse($c->get(ChainMode::class)->bannerData(null)['demo']);
    }

    public function testP319TheDemoControlsPillIsForSignedInUsersNeverAGuestOnVerify(): void
    {
        ChainFake::install($this, $this->db);
        IntegrityFactory::demoMode($this);

        $this->actingAs($this->factory->user('platform_admin'))->get('/admin')->assertOk()->assertSee('Demo controls on');
        $this->asGuest()->get('/verify')->assertOk()
            ->assertSee('Development chain')
            ->assertDontSee('Demo controls on');
        $this->assertFalse($this->container()->get(ChainMode::class)->bannerData(null)['demo']);
    }

    private function bannerOf(string $html): string
    {
        $start = strpos($html, '<aside class="chain-banner');
        $this->assertNotFalse($start, 'the banner is rendered');

        return substr($html, (int) $start, (int) strpos($html, '</aside>', (int) $start) - (int) $start);
    }
}
