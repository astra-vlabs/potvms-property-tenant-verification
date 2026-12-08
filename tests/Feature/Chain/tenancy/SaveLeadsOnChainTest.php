<?php

declare(strict_types=1);

namespace Tests\Feature\Chain\tenancy;

use App\Core\Session;
use App\Services\Chain\AnchorService;
use App\Services\Chain\ChainActions;
use App\Services\Chain\ChainAutostart;
use App\Services\Chain\ReasonCodes;
use Tests\Support\ChainFactory;
use Tests\Support\ChainFake;
use Tests\Support\ChainTenancyScenario;
use Tests\Support\FeatureTestCase;

/**
 * Saving a record leads straight into its on-chain step (docs/CHAIN-ARCHITECTURE.md §20): the record saves in
 * MySQL first (TC35), the Path A step is prepared in the same request, and the record's page renders it with
 * data-chain-autostart so wallet.js opens MetaMask with the transaction. The mark is honoured once, for the step's own
 * actor only; with no linked wallet the page carries a call to action to link one instead of an error; with the
 * chain layer off nothing changes.
 */
final class SaveLeadsOnChainTest extends FeatureTestCase
{
    private const AUTOSTART = 'data-chain-autostart="1"';

    private ChainFake $chain;
    private ChainTenancyScenario $scenario;

    /** @var array<string, mixed> */
    private array $s;

    protected function setUp(): void
    {
        parent::setUp();
        $this->chain = ChainFake::install($this, $this->db);
        $this->scenario = new ChainTenancyScenario($this->factory, $this->chain, fn () => $this->container());
        $this->s = $this->scenario->build(['property' => ['endorsement_status' => 'pending']]);
    }

    /**
     * @return array<string, mixed>
     */
    private function latest(string $recordId, string $action): array
    {
        return (array) $this->db->fetchOne(
            'SELECT * FROM chain_anchors WHERE record_id = ? AND action = ? ORDER BY created_at DESC, id DESC LIMIT 1',
            [$recordId, $action],
        );
    }

    /**
     * @return array<string, string>
     */
    private function propertyForm(string $stand): array
    {
        return [
            'stand_number' => $stand,
            'address' => '14 Autostart Crescent, Avondale',
            'city' => 'Harare',
            'property_type' => 'residential',
            'occupancy_type' => 'single',
        ];
    }

    // ------------------------------------------------------------------ properties

    public function testRegisteringAPropertyLeadsIntoItsAnchorOnceAndOnlyForTheLandlord(): void
    {
        $this->actingAs($this->s['landlord'])->post('/landlord/properties', $this->propertyForm('Stand 8101 Autostart'))->assertRedirect();
        $id = (string) $this->db->fetchValue('SELECT id FROM properties WHERE stand_number = ?', ['STAND 8101 AUTOSTART']);
        $this->assertNotSame('', $id, 'saved in MySQL first');
        $anchor = $this->latest($id, ChainActions::ANCHOR_PROPERTY);
        $this->assertSame(['A', 'pending', $this->s['landlord']], [$anchor['signing_path'], $anchor['status'], $anchor['actor_user_id']]);

        $page = '/landlord/properties/' . $id;
        $this->get($page)->assertOk()->assertSee('Anchor this property on chain')
            ->assertSeeRaw('data-chain-anchor="' . $anchor['id'] . '"')->assertSeeRaw(self::AUTOSTART);
        // Once: a reload shows the same step, to sign by hand.
        $this->get($page)->assertOk()->assertSee('Anchor this property on chain')->assertDontSeeRaw('data-chain-autostart');
    }

    public function testTheMarkIsHonouredOnlyForTheStepsOwnActorAndOnlyWhileItAwaitsASignature(): void
    {
        $page = '/landlord/properties/' . $this->s['property'];
        // A step already sent when the page renders is never auto-started, even with the mark.
        $this->actingAs($this->s['landlord'])->post($page . '/chain/anchor')->assertRedirect($page);
        $anchor = $this->latest((string) $this->s['property'], ChainActions::ANCHOR_PROPERTY);
        $this->db->run("UPDATE chain_anchors SET status = 'submitted', tx_hash = ? WHERE id = ?", ['0x' . str_repeat('ab', 32), $anchor['id']]);
        $this->get($page)->assertOk()->assertDontSeeRaw('data-chain-autostart');

        // The claim itself: only the marked anchor, only for its own actor, only while signing, and only once.
        $c = $this->container();
        $session = $c->get(Session::class);
        $session->start();
        $autostart = $c->get(ChainAutostart::class);
        $anchors = $c->get(AnchorService::class);
        $landlord = $this->scenario->user((string) $this->s['landlord'], $c);
        $step = $anchors->prepare(ChainActions::RECOMMIT_PROPERTY, ['id' => $this->s['property']], $landlord);
        $autostart->mark($step->id);

        $session->login((string) $this->s['council'], 1);
        $this->assertFalse($autostart->claim($step, 'signing'), 'another signed-in user never auto-starts it');
        $session->login((string) $this->s['landlord'], 1);
        $this->assertFalse($autostart->claim($step, 'pending'), 'a sent step is never auto-started');
        $this->assertTrue($autostart->claim($step, 'signing'));
        $this->assertTrue($autostart->claim($step, 'signing'), 'the same page may render it twice');
        $this->assertNull($session->getFlash(ChainAutostart::FLASH_KEY), 'the mark is used up');
    }

    public function testEditingAPropertyLeadsIntoItsReCommitAndAnEndorsedOneSaysWhoReCommitsIt(): void
    {
        $this->scenario->step(ChainActions::ANCHOR_PROPERTY, (string) $this->s['property'], (string) $this->s['landlord']);
        $page = '/landlord/properties/' . $this->s['property'];
        $edit = [
            'address' => '21 Chain Handshake Close, Belgravia', 'city' => 'Harare', 'locality' => 'Milton Park', 'property_type' => 'residential',
        ];

        $this->actingAs($this->s['landlord'])->put($page, $edit)->assertRedirect($page);
        $recommit = $this->latest((string) $this->s['property'], ChainActions::RECOMMIT_PROPERTY);
        $this->assertSame('pending', $recommit['status']);
        $this->get($page)->assertOk()->assertSee('Re-commit the edited details')->assertSeeRaw(self::AUTOSTART);

        // Saving without a change prepares nothing more.
        $this->put($page, $edit)->assertRedirect($page);
        $this->assertSame($recommit['id'], $this->latest((string) $this->s['property'], ChainActions::RECOMMIT_PROPERTY)['id']);
        $this->get($page)->assertOk()->assertDontSeeRaw('data-chain-autostart');
    }

    public function testAnEditAfterTheCouncilsEndorsementSavesAndSaysHonestlyWhyNothingIsSigned(): void
    {
        $this->scenario->onChain($this->s);
        $page = '/landlord/properties/' . $this->s['property'];
        $this->actingAs($this->s['landlord'])->put($page, [
            'address' => '21 Chain Handshake Close, Belgravia', 'city' => 'Harare', 'locality' => 'Borrowdale', 'property_type' => 'residential',
        ])->assertRedirect($page)->follow()
            ->assertSee('Saved, but not on chain yet: The council has endorsed this property on chain')
            ->assertDontSeeRaw('data-chain-autostart');
        $this->assertSame([], $this->db->fetchAll(
            'SELECT id FROM chain_anchors WHERE record_id = ? AND action = ?',
            [$this->s['property'], ChainActions::RECOMMIT_PROPERTY],
        ));
    }

    public function testWithoutALinkedWalletTheSaveLandsOnTheRecordWithACallToLinkOne(): void
    {
        $this->db->run('DELETE FROM chain_accounts WHERE user_id = ?', [$this->s['landlord']]);
        $response = $this->actingAs($this->s['landlord'])->post('/landlord/properties', $this->propertyForm('Stand 8102 No Wallet'));
        $id = (string) $this->db->fetchValue('SELECT id FROM properties WHERE stand_number = ?', ['STAND 8102 NO WALLET']);
        $response->assertRedirect('/landlord/properties/' . $id)->follow()->assertOk()
            ->assertSee(ChainAutostart::WALLET_MESSAGE)->assertSee('Link your wallet')->assertSeeRaw('/account/wallet"')
            ->assertDontSee('alert-error')->assertDontSeeRaw('data-chain-autostart');
        $this->assertSame([], $this->db->fetchAll('SELECT id FROM chain_anchors WHERE record_id = ?', [$id]));
    }

    // ------------------------------------------------------------------ tenancies

    public function testSendingAnInvitationLeadsIntoTheProposal(): void
    {
        $this->scenario->onChain($this->s);
        $this->db->run("UPDATE tenancies SET status = 'draft' WHERE id = ?", [$this->s['tenancy']]);
        $page = '/landlord/tenancies/' . $this->s['tenancy'];

        $this->actingAs($this->s['landlord'])->post($page . '/send')->assertRedirect($page);
        $this->assertSame('awaiting_tenant_confirmation', $this->db->fetchValue('SELECT status FROM tenancies WHERE id = ?', [$this->s['tenancy']]));
        $propose = $this->latest((string) $this->s['tenancy'], ChainActions::PROPOSE_TENANCY);
        $this->assertSame(['A', 'pending'], [$propose['signing_path'], $propose['status']]);
        $this->get($page)->assertOk()->assertSee('Propose this tenancy on chain')->assertSeeRaw(self::AUTOSTART);
    }

    public function testCreatingAndSendingLeadsIntoTheProposal(): void
    {
        $this->scenario->onChain($this->s);
        $this->db->run("UPDATE tenancies SET status = 'rejected' WHERE id = ?", [$this->s['tenancy']]);
        $this->actingAs($this->s['landlord'])->post('/landlord/tenancies', [
            'property_id' => $this->s['property'],
            'unit_id' => '',
            'identify_by' => 'reference',
            'tenant_identifier' => $this->s['tenant']['tvms_reference'],
            'start_date' => date('Y-m-d', strtotime('+10 days')),
            'end_date' => date('Y-m-d', strtotime('+375 days')),
            'intent' => 'send',
        ])->assertRedirect();
        $id = (string) $this->db->fetchValue(
            "SELECT id FROM tenancies WHERE property_id = ? AND status = 'awaiting_tenant_confirmation'",
            [$this->s['property']],
        );
        $this->assertNotSame('', $id);
        $this->assertSame('pending', $this->latest($id, ChainActions::PROPOSE_TENANCY)['status']);
        $this->get('/landlord/tenancies/' . $id)->assertOk()->assertSeeRaw(self::AUTOSTART);
    }

    public function testASentInvitationWaitsHonestlyForTheTenantsWallet(): void
    {
        $this->scenario->onChain($this->s);
        $this->db->run('DELETE FROM chain_accounts WHERE user_id = ?', [$this->s['tenant']['user_id']]);
        $this->db->run("UPDATE tenancies SET status = 'draft' WHERE id = ?", [$this->s['tenancy']]);
        $page = '/landlord/tenancies/' . $this->s['tenancy'];

        $this->actingAs($this->s['landlord'])->post($page . '/send')->assertRedirect($page)->follow()
            ->assertSee('Saved, but not on chain yet: Waiting for the tenant to link a wallet.')
            ->assertDontSeeRaw('data-chain-autostart');
        $this->assertSame('awaiting_tenant_confirmation', $this->db->fetchValue('SELECT status FROM tenancies WHERE id = ?', [$this->s['tenancy']]));
        $this->assertSame([], $this->db->fetchAll('SELECT id FROM chain_anchors WHERE record_id = ?', [$this->s['tenancy']]));
    }

    public function testTheTenantsConfirmationAndDeclineOpenMetaMaskOnTheirOwnPage(): void
    {
        $this->scenario->onChain($this->s);
        $this->scenario->step(ChainActions::PROPOSE_TENANCY, (string) $this->s['tenancy'], (string) $this->s['landlord']);
        $page = '/tenant/tenancies/' . $this->s['tenancy'];

        $this->actingAs($this->s['tenant']['user_id'])->post($page . '/chain/confirm')->assertRedirect($page);
        $confirm = $this->latest((string) $this->s['tenancy'], ChainActions::CONFIRM_TENANCY);
        $this->get($page)->assertOk()->assertSee('Confirm with your wallet')
            ->assertSeeRaw('data-chain-anchor="' . $confirm['id'] . '"')->assertSeeRaw(self::AUTOSTART);
        // The landlord's page shows the tenant's step state, never the tenant's auto-start.
        $this->actingAs($this->s['landlord'])->get('/landlord/tenancies/' . $this->s['tenancy'])->assertOk()
            ->assertDontSeeRaw('data-chain-autostart');

        $this->db->run("UPDATE chain_anchors SET status = 'failed', last_error = 'superseded' WHERE id = ?", [$confirm['id']]);
        $this->actingAs($this->s['tenant']['user_id'])->post($page . '/chain/reject', ['rejection_reason' => 'Not my home at all'])
            ->assertRedirect($page);
        $this->get($page)->assertOk()->assertSee('Decline on chain')->assertSeeRaw(self::AUTOSTART);
    }

    public function testEndingAndRenewingAnAttestedTenancyLeadIntoTheirSteps(): void
    {
        $this->db->run('UPDATE tenancies SET start_date = ? WHERE id = ?', [date('Y-m-d', strtotime('-30 days')), $this->s['tenancy']]);
        $this->scenario->attested($this->s);
        $this->assertSame('active', $this->db->fetchValue('SELECT status FROM tenancies WHERE id = ?', [$this->s['tenancy']]));
        $page = '/landlord/tenancies/' . $this->s['tenancy'];

        // A renewal saves in MySQL, and its re-commit follows at once.
        $this->actingAs($this->s['landlord'])->post($page . '/renew', ['renew_end_date' => date('Y-m-d', strtotime('+700 days'))])
            ->assertRedirect($page);
        $this->assertSame('pending', $this->latest((string) $this->s['tenancy'], ChainActions::RENEW_TENANCY)['status']);
        $this->get($page)->assertOk()->assertSee('Re-commit the renewal')->assertSeeRaw(self::AUTOSTART);

        // The tenant ends it on chain: their own page opens MetaMask.
        $this->db->run("UPDATE chain_anchors SET status = 'failed', last_error = 'superseded' WHERE record_id = ? AND action = ?", [
            $this->s['tenancy'], ChainActions::RENEW_TENANCY,
        ]);
        $tenantPage = '/tenant/tenancies/' . $this->s['tenancy'];
        $this->actingAs($this->s['tenant']['user_id'])->post($tenantPage . '/chain/end', [
            'end_code' => '1', 'moved_out_on' => date('Y-m-d'), 'move_out_note' => '',
        ])->assertRedirect($tenantPage);
        $this->get($tenantPage)->assertOk()->assertSee('End the tenancy on chain')->assertSeeRaw(self::AUTOSTART);
    }

    // ------------------------------------------------------------------ council and administrator

    public function testTheCouncilsEndorsementOpensMetaMaskOnThePropertyPage(): void
    {
        $this->scenario->step(ChainActions::ANCHOR_PROPERTY, (string) $this->s['property'], (string) $this->s['landlord']);
        $page = '/council/properties/' . $this->s['property'];
        $this->actingAs($this->s['council'])->post($page . '/endorse')->assertRedirect($page);
        $this->get($page)->assertOk()->assertSeeRaw(self::AUTOSTART);
    }

    public function testTheAdministratorsReCommitOpensMetaMaskOnTheReviewPage(): void
    {
        $this->scenario->onChain($this->s);
        $admin = $this->factory->user('platform_admin');
        $this->chain->bindWallet($admin, ChainFactory::WALLETS['admin'], ReasonCodes::ROLE_PLATFORM_ADMIN);
        $this->actingAs($this->s['landlord'])->put('/landlord/properties/' . $this->s['property'], [
            'address' => '21 Chain Handshake Close, Belgravia', 'city' => 'Harare', 'locality' => 'Borrowdale', 'property_type' => 'residential',
        ]);
        $page = '/admin/properties/' . $this->s['property'];
        $this->actingAs($admin)->post($page . '/chain/recommit')->assertRedirect($page);
        $this->get($page)->assertOk()->assertSee('Re-commit the register')->assertSeeRaw(self::AUTOSTART);
    }
}
