<?php

declare(strict_types=1);

namespace Tests\Feature\Tenancies;

use Tests\Support\FeatureTestCase;
use Tests\Support\TenancyFactory;

/**
 * §7 landlord "tenant list" and tenancy list filters (FR6): current tenants are those in
 * active (or disputed) tenancies of the landlord's own institution only; every list is
 * audited as a data-returning request (§5.13, §10 auditability).
 */
final class LandlordTenantListTest extends FeatureTestCase
{
    private TenancyFactory $tenancies;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenancies = new TenancyFactory($this->factory);
    }

    public function testCurrentTenantsListShowsActiveAndDisputedOnly(): void
    {
        $l = $this->tenancies->landlord();
        $multi = $this->tenancies->multiProperty($l['institution_id'], $l['landlord_id']);
        $flat = $this->tenancies->unit($multi, $l['landlord_id'], 'Flat 4');
        $active = $this->factory->tenant();
        $disputed = $this->factory->tenant();
        $ended = $this->factory->tenant();
        $invited = $this->factory->tenant();
        $this->tenancies->tenancy($l['property_id'], $active['profile_id'], ['start_date' => '2025-06-01']);
        $this->tenancies->tenancy($multi, $disputed['profile_id'], ['unit_id' => $flat, 'status' => 'disputed']);
        $this->tenancies->tenancy($multi, $ended['profile_id'], ['status' => 'ended', 'start_date' => '2020-01-01', 'end_date' => '2020-12-31']);
        $this->tenancies->tenancy($multi, $invited['profile_id'], ['status' => 'awaiting_tenant_confirmation', 'start_date' => '2030-01-01']);

        $this->actingAs($l['landlord_id'])->get('/landlord/tenants')
            ->assertOk()
            ->assertSee($active['tvms_reference'])
            ->assertSee('1 Jun 2025')
            ->assertSee($disputed['tvms_reference'])
            ->assertSee('Flat 4')
            ->assertSee('Disputed')
            ->assertDontSee($ended['tvms_reference'])
            ->assertDontSee($invited['tvms_reference'])
            ->assertDontSee($active['national_id']);
        $entry = $this->auditEntries('tenancy.tenant_list')[0];
        $this->assertStringContainsString('"count":2', (string) $entry['context']);
    }

    public function testTenancyListFiltersByStatusAndProperty(): void
    {
        $l = $this->tenancies->landlord();
        $second = $this->factory->property($l['institution_id'], $l['landlord_id']);
        $a = $this->tenancies->tenancy($l['property_id'], $this->factory->tenant()['profile_id']);
        $b = $this->tenancies->tenancy($second, $this->factory->tenant()['profile_id'], [
            'status' => 'ended',
            'start_date' => '2020-01-01',
            'end_date' => '2020-06-30',
        ]);
        $invite = $this->tenancies->tenancy($second, null, ['status' => 'awaiting_tenant_confirmation', 'start_date' => '2030-01-01']);
        $ref = fn (string $id): string => (string) $this->tenancies->row($id)['reference'];
        $this->actingAs($l['landlord_id']);

        $this->get('/landlord/tenancies')->assertOk()
            ->assertSee($ref($a))->assertSee($ref($b))->assertSee($ref($invite))->assertSee('not yet registered');
        $this->get('/landlord/tenancies', ['status' => 'ended'])->assertOk()->assertDontSee($ref($a))->assertSee($ref($b));
        $this->get('/landlord/tenancies', ['property' => $second])->assertOk()
            ->assertDontSee($ref($a))->assertSee($ref($b))->assertSee($ref($invite));
        $this->get('/landlord/tenancies', ['status' => 'bogus'])->assertRedirect('/landlord/tenancies');
        $this->assertSame(3, $this->auditCount('tenancy.list'));
    }

    public function testEmptyStates(): void
    {
        $l = $this->tenancies->landlord();
        $this->actingAs($l['landlord_id']);
        $this->get('/landlord/tenancies')->assertOk()->assertSee('No tenancies yet');
        $this->get('/landlord/tenants')->assertOk()->assertSee('No current tenants');
    }
}
