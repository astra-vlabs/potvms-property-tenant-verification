<?php

declare(strict_types=1);

namespace Tests\Feature\Chain\tenancy;

use App\Services\Chain\ChainActions;
use App\Services\Chain\ChainKeys;
use App\Services\Chain\IntegrityChecker;
use App\Services\Chain\StandHasher;
use Tests\Support\ChainFake;
use Tests\Support\ChainTenancyScenario;
use Tests\Support\FeatureTestCase;

/**
 * The landlord anchors a property on chain and re-commits it after an edit (docs/CHAIN-ARCHITECTURE.md §2 C4, §5.2,
 * §12; TC35): the property always saves in MySQL first, the commitment is a salted hash (no address or stand
 * leaves MySQL, only the unsalted stand hash), the page says honestly where the property stands, and an edit made
 * after the council's on-chain endorsement is shown as a change, never re-committed by a transaction the contract
 * would refuse.
 */
final class PropertyAnchoringTest extends FeatureTestCase
{
    private const ADDRESS = '21 Chain Handshake Close, Belgravia';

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

    private function page(): string
    {
        return '/landlord/properties/' . $this->s['property'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function anchors(): array
    {
        return $this->db->fetchAll('SELECT * FROM chain_anchors WHERE record_id = ? ORDER BY created_at, id', [$this->s['property']]);
    }

    private function edit(array $changes): void
    {
        $this->put($this->page(), $changes + [
            'address' => self::ADDRESS,
            'city' => 'Harare',
            'locality' => 'Avondale',
            'property_type' => 'residential',
        ])->assertRedirect($this->page());
    }

    public function testTheLandlordAnchorsThePropertyWithASaltedCommitment(): void
    {
        $this->actingAs($this->s['landlord'])->get($this->page())->assertOk()->assertSee('Not on chain yet.')->assertSee('Anchor on chain');
        $this->post($this->page() . '/chain/anchor')->assertRedirect($this->page());

        $anchors = $this->anchors();
        $this->assertCount(1, $anchors);
        $anchor = $anchors[0];
        $this->assertSame([ChainActions::ANCHOR_PROPERTY, 'A', 'pending'], [$anchor['action'], $anchor['signing_path'], $anchor['status']]);
        $stand = (string) $this->db->fetchValue('SELECT stand_number FROM properties WHERE id = ?', [$this->s['property']]);
        $blinded = $this->container()->get(StandHasher::class)->of($stand);
        $this->assertStringContainsString(substr($blinded, 2), (string) $anchor['calldata'], 'the blinded stand hash (§18)');
        $invertible = substr(ChainKeys::standHash($stand), 2);
        $this->assertStringNotContainsString($invertible, (string) $anchor['calldata'], 'never the invertible C4 hash (review)');
        foreach ([self::ADDRESS, $stand, bin2hex(self::ADDRESS)] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $anchor['calldata']);
        }
        $this->get($this->page())->assertOk()->assertSee('Anchor this property on chain')->assertSeeRaw('data-chain-stage="signing"');

        $this->chain->confirm((string) $anchor['id']);
        $this->assertSame(1, $this->scenario->sync()['applied']);
        $this->assertSame('pending', $this->db->fetchValue('SELECT endorsement_status FROM properties WHERE id = ?', [$this->s['property']]));
        $this->get($this->page())->assertOk()->assertSee('Anchored by you. Waiting for the council to endorse it on chain.');
    }

    /**
     * Second review (§18.3): a property anchored before the stand hash was blinded holds the invertible C4 hash on
     * chain. The integrity checker reports that older form for re-anchoring, never as tampering; any other stand
     * hash is still a mismatch.
     */
    public function testAnUnblindedStandHashOnChainIsReportedAsTheOlderFormNotAsTampering(): void
    {
        $this->scenario->onChain($this->s);
        $stand = (string) $this->db->fetchValue('SELECT stand_number FROM properties WHERE id = ?', [$this->s['property']]);
        $content = (string) $this->db->fetchValue(
            'SELECT content_hash FROM chain_anchors WHERE record_id = ? AND action = ? AND status = ?',
            [$this->s['property'], ChainActions::ANCHOR_PROPERTY, 'confirmed'],
        );
        $zero = '0x' . str_repeat('0', 40);
        $onChainStand = ChainKeys::standHash($stand);
        $this->chain->onView('PropertyAnchor', 'propertyOf', static function () use (&$onChainStand, $content, $zero): array {
            return [[$onChainStand, $content, $zero, 1, false, $zero, 1]];
        });
        $checker = $this->container()->get(IntegrityChecker::class);

        $legacy = $checker->inspect('property', (string) $this->s['property']);
        $this->assertNotNull($legacy);
        $this->assertSame(IntegrityChecker::MATCH, $legacy['state']);
        $this->assertContains('stand_hash_unblinded', array_column($legacy['findings'], 'code'));

        $onChainStand = ChainKeys::standHash('STAND 1 SOMEWHERE ELSE');
        $other = $checker->inspect('property', (string) $this->s['property']);
        $this->assertSame(IntegrityChecker::MISMATCH, $other['state']);
        $this->assertContains('stand_mismatch', array_column($other['findings'], 'code'));
    }

    public function testAnEditBeforeTheEndorsementIsReCommitted(): void
    {
        $this->scenario->step(ChainActions::ANCHOR_PROPERTY, $this->s['property'], $this->s['landlord']);
        $this->actingAs($this->s['landlord']);
        $this->edit(['locality' => 'Mount Pleasant']);

        // Saving the edit leads straight into the re-commit (§20): prepared at once, and the page opens MetaMask with it once.
        $this->get($this->page())->assertOk()->assertSee('Changed since you anchored it.')->assertSee('Re-commit the edited details')
            ->assertSeeRaw('data-chain-autostart="1"');
        $this->get($this->page())->assertOk()->assertSee('Re-commit the edited details')->assertDontSeeRaw('data-chain-autostart');
        $recommit = (array) $this->db->fetchOne(
            'SELECT * FROM chain_anchors WHERE record_id = ? AND action = ?',
            [$this->s['property'], ChainActions::RECOMMIT_PROPERTY],
        );
        $this->assertSame('pending', $recommit['status']);
        $this->chain->confirm((string) $recommit['id']);
        $this->scenario->sync();
        $this->get($this->page())->assertOk()->assertSee('Anchored by you.');
    }

    public function testAnEditAfterTheCouncilsOnChainEndorsementIsShownAsAChange(): void
    {
        $this->scenario->onChain($this->s);
        $this->assertSame('endorsed', $this->db->fetchValue('SELECT endorsement_status FROM properties WHERE id = ?', [$this->s['property']]));
        $this->actingAs($this->s['landlord']);
        $this->get($this->page())->assertOk()->assertSee('Endorsed on chain by the council.');

        $this->edit(['locality' => 'Borrowdale']);
        $this->get($this->page())->assertOk()->assertSee('Changed after the council endorsed it on chain.')->assertDontSee('Re-commit on chain');
        $this->post($this->page() . '/chain/anchor')->assertRedirect($this->page());
        $this->assertCount(2, $this->anchors(), 'no transaction the contract would refuse (EndorsedPropertyLocked)');
    }

    public function testWithoutAWalletTheLandlordIsToldToLinkOne(): void
    {
        $this->db->run('DELETE FROM chain_accounts WHERE user_id = ?', [$this->s['landlord']]);

        $this->actingAs($this->s['landlord'])->get($this->page())->assertOk()->assertSee('Link your wallet');
        $this->post($this->page() . '/chain/anchor')->assertRedirect($this->page());
        $this->assertSame([], $this->anchors());
        $this->get($this->page())->assertOk()->assertSee('This step is signed with your own wallet. Link a wallet to your account first.');
    }

    public function testAnotherInstitutionCannotAnchorTheProperty(): void
    {
        $other = $this->factory->user('landlord');
        $this->actingAs($other)->post($this->page() . '/chain/anchor')->assertForbidden();
        $this->actingAs($this->s['tenant']['user_id'])->post($this->page() . '/chain/anchor')->assertForbidden();
        $this->assertSame([], $this->anchors());
    }

    public function testARegistrationSavesFirstEvenWithTheChainDown(): void
    {
        $this->chain->chainDown();
        $this->actingAs($this->s['landlord'])->post('/landlord/properties', [
            'stand_number' => 'Stand 7007 Chain Down',
            'address' => '9 Offline Avenue, Hatfield',
            'city' => 'Harare',
            'property_type' => 'residential',
            'occupancy_type' => 'single',
        ])->assertRedirect();
        $id = (string) $this->db->fetchValue('SELECT id FROM properties WHERE stand_number = ?', ['STAND 7007 CHAIN DOWN']);
        $this->assertNotSame('', $id);
        // The anchor step is prepared offline all the same (§20): the page leads into it, and the wallet's own preflight
        // says honestly that the chain is not answering until it is back.
        $this->get('/landlord/properties/' . $id)->assertOk()->assertSee('Anchor this property on chain')
            ->assertSeeRaw('data-chain-autostart="1"');
    }
}
