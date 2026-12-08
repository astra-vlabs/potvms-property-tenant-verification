<?php

declare(strict_types=1);

namespace Tests\Feature\Chain\tenancy;

use App\Services\Chain\Abi;
use App\Services\Chain\ChainActions;
use App\Services\Chain\ChainRecordFacts;
use App\Services\Chain\ReasonCodes;
use Tests\Support\ChainFactory;
use Tests\Support\ChainFake;
use Tests\Support\ChainTenancyScenario;
use Tests\Support\FeatureTestCase;

/**
 * Review finding (medium, "Property on chain"): an endorsed property that was edited or transferred could never go
 * back on chain. The contract locks an endorsed property for its manager and lets only the manager it holds propose
 * tenancies, and POTVMS offered the administrator no re-commit and no on-chain transfer. CHAIN-ARCHITECTURE.md §18:
 * the administrator re-commits (resetting the endorsement on chain exactly when the register reset it) and moves
 * management on chain, Path A with the administrator's own (deployer) wallet; a MySQL transfer prepares the
 * on-chain one at once; a landlord whose wallet the chain does not hold as manager is told so before signing.
 */
final class AdminPropertyChainTest extends FeatureTestCase
{
    private ChainFake $chain;
    private ChainTenancyScenario $scenario;
    private string $admin;

    /** @var array<string, mixed> */
    private array $s;

    protected function setUp(): void
    {
        parent::setUp();
        $this->chain = ChainFake::install($this, $this->db);
        $this->scenario = new ChainTenancyScenario($this->factory, $this->chain, fn () => $this->container());
        $this->s = $this->scenario->build(['property' => ['endorsement_status' => 'pending']]);
        $this->admin = $this->factory->user('platform_admin');
        $this->chain->bindWallet($this->admin, ChainFactory::WALLETS['admin'], ReasonCodes::ROLE_PLATFORM_ADMIN);
        $this->scenario->onChain($this->s);
    }

    private function page(): string
    {
        return '/admin/properties/' . $this->s['property'];
    }

    /**
     * @return array<string, mixed>
     */
    private function facts(): array
    {
        return $this->container()->get(ChainRecordFacts::class)->property((string) $this->s['property']);
    }

    /**
     * @return array<string, mixed> the newest anchor of $action on the property
     */
    private function latest(string $action): array
    {
        return (array) $this->db->fetchOne(
            'SELECT * FROM chain_anchors WHERE record_id = ? AND action = ? ORDER BY created_at DESC, id DESC LIMIT 1',
            [$this->s['property'], $action],
        );
    }

    /**
     * @return array<string, mixed> the decoded call of an anchor
     */
    private function call(array $anchor): array
    {
        return Abi::decodeFunctionCall(
            $this->chain->deployment->function('PropertyAnchor', (string) $anchor['function_name']),
            (string) $anchor['calldata'],
        );
    }

    public function testTheAdministratorReCommitsAnEndorsedPropertyAfterAnAddressEditAndTheCouncilEndorsesItAgain(): void
    {
        $this->actingAs($this->s['landlord'])->put('/landlord/properties/' . $this->s['property'], [
            'address' => '5 Corrected Crescent, Belgravia', 'city' => 'Harare', 'locality' => 'Belgravia', 'property_type' => 'residential',
        ])->assertRedirect('/landlord/properties/' . $this->s['property']);
        $this->assertSame('pending', $this->db->fetchValue('SELECT endorsement_status FROM properties WHERE id = ?', [$this->s['property']]));
        $this->assertSame('endorsed_changed', $this->facts()['stage']);

        $this->actingAs($this->admin)->get($this->page())->assertOk()
            ->assertSee('Changed after the council endorsed it on chain.')->assertSee('Prepare the re-commit');
        $this->post($this->page() . '/chain/recommit')->assertRedirect($this->page());
        $recommit = $this->latest(ChainActions::RECOMMIT_PROPERTY);
        $this->assertSame(['A', $this->admin, ChainFactory::WALLETS['admin'], 'pending'], [
            $recommit['signing_path'], $recommit['actor_user_id'], $recommit['signer_address'], $recommit['status'],
        ]);
        $this->assertTrue($this->call($recommit)['resetEndorsement'], 'the register reset the endorsement, so the chain resets it too');
        $this->get($this->page())->assertOk()->assertSee('Re-commit the register')->assertSeeRaw('data-chain-stage="signing"');

        $this->chain->confirm((string) $recommit['id'], ['endorsementReset' => true]);
        $this->scenario->sync();
        $facts = $this->facts();
        $this->assertSame(['anchored', true, false], [$facts['stage'], $facts['matches'], $facts['endorsed']]);

        // The council endorses the corrected details on chain, and POTVMS records it once confirmed.
        $this->scenario->step(ChainActions::ENDORSE_PROPERTY, (string) $this->s['property'], (string) $this->s['council']);
        $this->assertSame('endorsed', $this->facts()['stage']);
        $endorse = $this->latest(ChainActions::ENDORSE_PROPERTY);
        $status = $this->db->fetchValue('SELECT endorsement_status FROM properties WHERE id = ?', [$this->s['property']]);
        $this->assertSame([null, 'endorsed'], [$endorse['apply_error'], $status]);
    }

    public function testAnEditThatKeepsTheEndorsementIsReCommittedWithoutResettingIt(): void
    {
        $this->actingAs($this->s['landlord'])->put('/landlord/properties/' . $this->s['property'], [
            'address' => '21 Chain Handshake Close, Belgravia', 'city' => 'Harare', 'locality' => 'Mount Pleasant', 'property_type' => 'residential',
        ])->assertRedirect('/landlord/properties/' . $this->s['property']);
        $this->assertSame('endorsed', $this->db->fetchValue('SELECT endorsement_status FROM properties WHERE id = ?', [$this->s['property']]));

        $this->actingAs($this->admin)->post($this->page() . '/chain/recommit')->assertRedirect($this->page());
        $recommit = $this->latest(ChainActions::RECOMMIT_PROPERTY);
        $this->assertFalse($this->call($recommit)['resetEndorsement']);
        $this->chain->confirm((string) $recommit['id']);
        $this->scenario->sync();
        $this->assertSame('endorsed', $this->facts()['stage']);
    }

    public function testATransferInMysqlIsPreparedOnChainAndTheNewLandlordBecomesTheManagerThere(): void
    {
        $this->db->run('UPDATE tenancies SET status = ? WHERE id = ?', ['rejected', $this->s['tenancy']]);
        $newInstitution = $this->factory->institution('managing_agency');
        $code = (string) $this->db->fetchValue('SELECT code FROM institutions WHERE id = ?', [$newInstitution]);
        $newLandlord = $this->factory->user('landlord', ['institution_id' => $newInstitution]);
        $this->chain->bindWallet($newLandlord, ChainFactory::WALLETS['landlord_b'], ReasonCodes::ROLE_LANDLORD);
        $this->assertSame(ChainFactory::WALLETS['landlord'], $this->facts()['manager']);

        $this->actingAs($this->admin)->post($this->page() . '/transfer', ['institution_code' => $code, 'reason' => 'Owner appointed a new agent.'])
            ->assertRedirect($this->page());
        $transfer = $this->latest(ChainActions::TRANSFER_MANAGEMENT);
        $this->assertSame(['A', $this->admin, 'pending'], [$transfer['signing_path'], $transfer['actor_user_id'], $transfer['status']]);
        $this->assertSame(ChainFactory::WALLETS['landlord_b'], strtolower((string) $this->call($transfer)['newManager']));
        $this->get($this->page())->assertOk()->assertSee('Move management on chain')->assertSeeRaw('data-chain-stage="signing"');

        $this->chain->confirm((string) $transfer['id'], ['previousManager' => ChainFactory::WALLETS['landlord']]);
        $this->scenario->sync();
        $facts = $this->facts();
        $this->assertSame(ChainFactory::WALLETS['landlord_b'], $facts['manager']);
        // managed_by is part of the commitment: the endorsed record is re-committed next, without a reset.
        $this->assertSame('endorsed_changed', $facts['stage']);
        $this->get($this->page())->assertOk()->assertSee('Prepare the re-commit')->assertDontSee('Prepare the transfer');
        $this->post($this->page() . '/chain/recommit')->assertRedirect($this->page());
        $recommit = $this->latest(ChainActions::RECOMMIT_PROPERTY);
        $this->assertFalse($this->call($recommit)['resetEndorsement'], 'a transfer keeps the endorsement (it concerns the stand)');
        $this->chain->confirm((string) $recommit['id']);
        $this->scenario->sync();
        $this->assertSame('endorsed', $this->facts()['stage']);
        $this->get($this->page())->assertOk()->assertSee('On chain as the register holds it.');
    }

    public function testALandlordWhoseWalletTheChainDoesNotHoldAsManagerIsToldBeforeSigning(): void
    {
        $colleague = $this->factory->user('landlord', ['institution_id' => $this->s['institution']]);
        $this->chain->bindWallet($colleague, ChainFactory::WALLETS['landlord_b'], ReasonCodes::ROLE_LANDLORD);

        $this->actingAs($colleague)->post('/landlord/tenancies/' . $this->s['tenancy'] . '/chain/propose')
            ->assertRedirect('/landlord/tenancies/' . $this->s['tenancy']);
        $this->assertSame([], $this->db->fetchAll('SELECT id FROM chain_anchors WHERE record_id = ?', [$this->s['tenancy']]));
        $this->get('/landlord/tenancies/' . $this->s['tenancy'])->assertOk()->assertSee('only that wallet can propose a tenancy on it');

        // The administrator moves management on chain to the colleague's wallet (two eligible wallets: a choice).
        $this->actingAs($this->admin)->get($this->page())->assertOk()->assertSee('Prepare the transfer');
        $this->post($this->page() . '/chain/transfer', ['wallet' => '0x' . str_repeat('ab', 20)])->assertRedirect($this->page());
        $this->assertSame([], $this->latest(ChainActions::TRANSFER_MANAGEMENT), 'only a landlord wallet of the managing institution');
    }

    public function testOnlyThePlatformAdministratorReachesTheChainSteps(): void
    {
        foreach (['/chain/recommit', '/chain/transfer'] as $path) {
            $this->actingAs($this->s['landlord'])->post($this->page() . $path)->assertForbidden();
            $this->actingAs($this->factory->user('institution.auditor'))->post($this->page() . $path)->assertForbidden();
            $this->actingAs((string) $this->s['council'])->post($this->page() . $path)->assertForbidden();
            $this->asGuest()->post($this->page() . $path)->assertRedirect('/login');
        }
        $this->assertSame([], $this->latest(ChainActions::TRANSFER_MANAGEMENT));
        $this->assertSame([], $this->latest(ChainActions::RECOMMIT_PROPERTY));
    }

    public function testNothingToReCommitWhileTheChainHoldsTheRegistersDetails(): void
    {
        $this->actingAs($this->admin)->get($this->page())->assertOk()->assertDontSee('Prepare the re-commit');
        $this->post($this->page() . '/chain/recommit')->assertRedirect($this->page());
        $this->assertSame([], $this->latest(ChainActions::RECOMMIT_PROPERTY));
    }
}
