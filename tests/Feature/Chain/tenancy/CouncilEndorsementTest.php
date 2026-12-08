<?php

declare(strict_types=1);

namespace Tests\Feature\Chain\tenancy;

use App\Core\AuthUser;
use App\Repositories\UserRepository;
use App\Services\Chain\ChainActions;
use App\Services\PropertyService;
use Tests\Support\ChainFake;
use Tests\Support\ChainTenancyScenario;
use Tests\Support\FeatureTestCase;

/**
 * The council endorser's workspace and the endorsement on chain (docs/CHAIN-ARCHITECTURE.md §2 C9, §5.2, §12 F1;
 * TC15): the endorser sees the queue with each property's chain readiness (never an address in the list),
 * endorses with the council's own wallet, and POTVMS records the endorsement only once the chain has confirmed
 * it, for the details the council pinned. In chain mode the administrator no longer endorses.
 */
final class CouncilEndorsementTest extends FeatureTestCase
{
    private const ADDRESS = '21 Chain Handshake Close, Belgravia';

    private ChainFake $chain;

    /** @var array<string, mixed> */
    private array $s;

    private function chainOn(): ChainTenancyScenario
    {
        $this->chain = ChainFake::install($this, $this->db);
        $scenario = new ChainTenancyScenario($this->factory, $this->chain, fn () => $this->container());
        $this->s = $scenario->build(['property' => ['endorsement_status' => 'pending']]);

        return $scenario;
    }

    private function endorsement(): string
    {
        return (string) $this->db->fetchValue('SELECT endorsement_status FROM properties WHERE id = ?', [$this->s['property']]);
    }

    public function testTheEndorsersHomeIsTheCouncilWorkspace(): void
    {
        $council = $this->factory->user('institution.endorser', ['institution_id' => $this->factory->institution('council', 'validity')]);
        $user = AuthUser::fromRow((array) $this->container()->get(UserRepository::class)->findAuthRow($council));
        $this->assertSame('/council', $user->homePath());

        $this->actingAs($council)->get('/council')->assertOk()
            ->assertSee('While the blockchain layer is off, the platform administrator endorses properties.')
            ->assertSee('Endorsement queue');
    }

    /**
     * Second review (low): with the layer off a council account read every property's address. Now the workspace
     * reads nothing from the register while the council has nothing to sign, and the property pages do not exist.
     */
    public function testWithTheChainOffTheCouncilReadsNothingFromTheRegister(): void
    {
        $landlord = $this->factory->user('landlord');
        $institution = (string) $this->db->fetchValue('SELECT institution_id FROM users WHERE id = ?', [$landlord]);
        $property = $this->factory->property($institution, $landlord, [
            'address_encrypted' => $this->factory->crypto()->encrypt('99 Private Lane, Borrowdale'),
            'endorsement_status' => 'pending',
        ]);
        $stand = (string) $this->db->fetchValue('SELECT stand_number FROM properties WHERE id = ?', [$property]);
        $council = $this->factory->user('institution.endorser', ['institution_id' => $this->factory->institution('council', 'validity')]);
        $listed = $this->auditCount('property.list');

        $this->actingAs($council)->get('/council')->assertOk()->assertDontSee($stand)->assertSee('shows no property of the register');
        $this->assertSame($listed, $this->auditCount('property.list'), 'nothing read, nothing to audit');
        $this->get('/council/properties/' . $property)->assertNotFound()->assertDontSee('99 Private Lane');
        $this->post('/council/properties/' . $property . '/endorse')->assertNotFound();
        $this->assertSame('pending', $this->db->fetchValue('SELECT endorsement_status FROM properties WHERE id = ?', [$property]));
    }

    /**
     * Second review (low): an administrator can provision a council endorser, for a council institution only.
     */
    public function testTheAdministratorProvisionsAnEndorserForACouncilOnly(): void
    {
        $admin = $this->factory->user('platform_admin');
        $council = $this->factory->institution('council', 'validity');
        $bank = $this->factory->institution('bank', 'confirmation');
        $code = static fn (string $id, $db): string => (string) $db->fetchValue('SELECT code FROM institutions WHERE id = ?', [$id]);

        $this->actingAs($admin)->get('/admin/users/new')->assertOk()->assertSee('Council endorser');
        $this->post('/admin/users', [
            'role_key' => 'institution.endorser', 'display_name' => 'Rudo Council', 'identifier' => 'rudo.endorser@council.example.com',
            'institution_code' => $code($bank, $this->db), 'registry_number' => '', 'delivery' => 'password',
        ])->assertRedirect('/admin/users/new');
        $this->assertNull($this->db->fetchValue('SELECT id FROM users WHERE identifier = ?', ['rudo.endorser@council.example.com']));

        $this->post('/admin/users', [
            'role_key' => 'institution.endorser', 'display_name' => 'Rudo Council', 'identifier' => 'rudo.endorser@council.example.com',
            'institution_code' => $code($council, $this->db), 'registry_number' => '', 'delivery' => 'password',
        ]);
        $row = (array) $this->db->fetchOne(
            'SELECT role, institution_role, institution_id FROM users WHERE identifier = ?',
            ['rudo.endorser@council.example.com'],
        );
        $this->assertSame(
            ['institution', 'endorser', $council],
            [$row['role'] ?? null, $row['institution_role'] ?? null, $row['institution_id'] ?? null],
        );
    }

    public function testOnlyACouncilEndorserReachesTheWorkspace(): void
    {
        $this->chainOn();
        $page = '/council/properties/' . $this->s['property'];
        foreach (['landlord', 'tenant', 'platform_admin', 'institution.verifier', 'institution.auditor', 'institution.officer'] as $role) {
            $other = $this->factory->user($role);
            $this->actingAs($other)->get('/council')->assertForbidden();
            $this->actingAs($other)->get($page)->assertForbidden();
            $this->actingAs($other)->post($page . '/endorse')->assertForbidden();
        }
        $this->actingAs($this->s['council'])->get($page)->assertOk();
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM chain_anchors WHERE action = ?', [ChainActions::ENDORSE_PROPERTY]));
    }

    public function testTheQueueShowsChainReadinessWithoutAddresses(): void
    {
        $scenario = $this->chainOn();
        $other = $this->factory->property($this->s['institution'], $this->s['landlord'], [
            'endorsement_status' => 'pending',
            'address_encrypted' => $this->factory->crypto()->encrypt('4 Unanchored Road, Mabelreign'),
        ]);
        $scenario->step(ChainActions::ANCHOR_PROPERTY, $this->s['property'], $this->s['landlord']);

        $body = $this->actingAs($this->s['council'])->get('/council')->assertOk()
            ->assertSee('ready for your endorsement on chain')
            ->assertSee('Ready to endorse')
            ->assertSee('Awaiting the landlord\'s anchor')
            ->body();
        $this->assertStringNotContainsString('Handshake Close', $body);
        $this->assertStringNotContainsString('Unanchored Road', $body);
        $this->assertStringContainsString('/council/properties/' . $other, $body);

        // The address shows only on the property the endorser opens, and that view is logged.
        $this->get('/council/properties/' . $this->s['property'])->assertOk()->assertSee(self::ADDRESS)->assertSee('Endorse on chain');
        $this->assertAudited('property.view', 'success', $this->s['property']);
    }

    public function testTheEndorsementIsRecordedOnlyOnceTheChainConfirmsIt(): void
    {
        $scenario = $this->chainOn();
        $scenario->step(ChainActions::ANCHOR_PROPERTY, $this->s['property'], $this->s['landlord']);
        $page = '/council/properties/' . $this->s['property'];

        $this->actingAs($this->s['council'])->post($page . '/endorse')->assertRedirect($page);
        $anchor = (array) $this->db->fetchOne(
            'SELECT * FROM chain_anchors WHERE record_id = ? AND action = ?',
            [$this->s['property'], ChainActions::ENDORSE_PROPERTY],
        );
        $this->assertSame(['pending', 'A', $this->s['council']], [$anchor['status'], $anchor['signing_path'], $anchor['actor_user_id']]);
        $this->get($page)->assertOk()->assertSee('Sign the endorsement');
        $this->assertSame('pending', $this->endorsement(), 'prepared, not endorsed');

        $scenario->sync();
        $this->assertSame('pending', $this->endorsement(), 'nothing confirmed yet');
        $this->chain->confirm((string) $anchor['id']);
        $scenario->sync();

        $row = (array) $this->db->fetchOne(
            'SELECT endorsement_status, endorsed_by, endorsed_at FROM properties WHERE id = ?',
            [$this->s['property']],
        );
        $this->assertSame(['endorsed', $this->s['council']], [$row['endorsement_status'], $row['endorsed_by']]);
        $this->assertNotNull($row['endorsed_at']);
        $context = json_decode((string) $this->auditEntries('property.endorse')[0]['context'], true);
        $this->assertSame(['chain', $anchor['id']], [$context['via'], $context['anchor_id']]);
        $this->get($page)->assertOk()->assertSee('Endorsed on chain by the council.');
        $this->get('/council')->assertOk()->assertSee('The endorsement queue is clear.');
    }

    public function testAPropertyChangedSinceItWasAnchoredIsNotEndorsed(): void
    {
        $scenario = $this->chainOn();
        $scenario->step(ChainActions::ANCHOR_PROPERTY, $this->s['property'], $this->s['landlord']);
        $page = '/council/properties/' . $this->s['property'];
        $this->actingAs($this->s['council'])->post($page . '/endorse')->assertRedirect($page);
        $endorse = (string) $this->db->fetchValue(
            'SELECT id FROM chain_anchors WHERE record_id = ? AND action = ?',
            [$this->s['property'], ChainActions::ENDORSE_PROPERTY],
        );

        // The register changes after the council signed: the chain endorses the anchored version, POTVMS does not
        // pretend it endorsed the new one.
        $this->db->run('UPDATE properties SET locality = ? WHERE id = ?', ['Changed Locality', $this->s['property']]);
        $this->chain->confirm($endorse);
        $this->assertSame(1, $scenario->sync()['failed']);
        $this->assertSame('pending', $this->endorsement());
        $this->assertSame('record_changed', $this->db->fetchValue('SELECT apply_error FROM chain_anchors WHERE id = ?', [$endorse]));

        // And the council is not offered an endorsement of a property that no longer matches.
        $this->get($page)->assertOk()->assertDontSee('Endorse on chain</button>');
    }

    public function testNothingToEndorseBeforeTheLandlordAnchors(): void
    {
        $this->chainOn();
        $page = '/council/properties/' . $this->s['property'];

        $this->actingAs($this->s['council'])->get($page)->assertOk()->assertSee('Waiting for the landlord to anchor this property on chain.');
        $this->post($page . '/endorse')->assertRedirect($page);
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM chain_anchors WHERE action = ?', [ChainActions::ENDORSE_PROPERTY]));
    }

    public function testInChainModeTheAdministratorNoLongerEndorses(): void
    {
        $scenario = $this->chainOn();
        $scenario->step(ChainActions::ANCHOR_PROPERTY, $this->s['property'], $this->s['landlord']);
        $admin = $this->factory->user('platform_admin');
        $page = '/admin/properties/' . $this->s['property'];

        $this->actingAs($admin)->get($page)->assertOk()
            ->assertSee('Awaiting council endorsement on chain.')
            ->assertDontSee('action="' . url($page . '/endorse') . '"');
        $this->post($page . '/endorse', ['note' => 'Checked'])->assertRedirect($page);
        $this->assertSame('pending', $this->endorsement());
        $context = json_decode((string) $this->auditEntries('property.endorse')[0]['context'], true);
        $this->assertSame('chain_required', $context['reason']);
        $this->assertAudited('property.endorse', 'failed', $this->s['property']);

        // Rejection stays with the administrator: the chain has no rejection to sign.
        $this->post($page . '/reject', ['note' => 'Stand number does not match the deeds'])->assertRedirect($page);
        $this->assertSame('rejected', $this->endorsement());
        $this->assertStringContainsString('council endorser', PropertyService::CHAIN_ENDORSEMENT_MESSAGE);
    }

    public function testWithTheChainOffTheAdministratorStillEndorses(): void
    {
        $institution = $this->factory->institution('managing_agency');
        $landlord = $this->factory->user('landlord', ['institution_id' => $institution]);
        $property = $this->factory->property($institution, $landlord, ['endorsement_status' => 'pending']);
        $admin = $this->factory->user('platform_admin');

        $this->actingAs($admin)->get('/admin/properties/' . $property)->assertOk()->assertDontSee('on chain');
        $this->post('/admin/properties/' . $property . '/endorse', ['note' => 'Checked'])->assertRedirect();
        $this->assertSame('endorsed', $this->db->fetchValue('SELECT endorsement_status FROM properties WHERE id = ?', [$property]));
    }
}
