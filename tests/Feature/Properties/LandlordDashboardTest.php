<?php

declare(strict_types=1);

namespace Tests\Feature\Properties;

/**
 * Landlord workspace dashboard (POTVMS.md §7; O5): counts for the landlord's own institution
 * and recent tenancy activity, never another institution's. Audited as landlord.dashboard.
 */
final class LandlordDashboardTest extends PropertyTestCase
{
    public function testDashboardCountsOnlyTheLandlordsOwnInstitution(): void
    {
        $landlord = $this->props->landlord();
        $endorsed = $this->props->property($landlord['institution_id'], $landlord['user_id']);
        $multi = $this->props->multiProperty($landlord['institution_id'], $landlord['user_id'], ['Flat 1', 'Flat 2', 'Flat 3']);
        $this->props->property($landlord['institution_id'], $landlord['user_id'], ['endorsement_status' => 'pending']);
        $this->props->property($landlord['institution_id'], $landlord['user_id'], ['endorsement_status' => 'rejected']);
        $this->props->tenancy($endorsed, 'active');
        $this->props->tenancy($multi['property_id'], 'active', $multi['units']['Flat 1']);
        $this->props->tenancy($multi['property_id'], 'awaiting_tenant_confirmation', $multi['units']['Flat 2']);
        $this->props->tenancy($multi['property_id'], 'disputed', $multi['units']['Flat 3']);
        $this->props->tenancy($endorsed, 'ended');

        $other = $this->props->landlord();
        $otherProperty = $this->props->property($other['institution_id'], $other['user_id'], ['endorsement_status' => 'pending']);
        $this->props->tenancy($otherProperty, 'active');
        $this->props->tenancy($otherProperty, 'awaiting_tenant_confirmation');

        $data = $this->serviceAs($landlord['user_id'])->dashboard($this->authUser($landlord['user_id']));
        $this->assertSame(4, $data['properties']);
        $this->assertSame(1, $data['pending_endorsement']);
        $this->assertSame(1, $data['rejected']);
        $this->assertSame(2, $data['active_tenancies']);
        $this->assertSame(1, $data['awaiting_confirmation']);
        $this->assertSame(1, $data['disputed']);
        $this->assertCount(5, $data['recent']);
    }

    public function testDashboardShowsRecentTenancyActivityAndLinks(): void
    {
        $landlord = $this->props->landlord();
        $multi = $this->props->multiProperty($landlord['institution_id'], $landlord['user_id'], ['Flat 2'], ['stand_number' => 'STAND D1 DASH']);
        $tenancyId = $this->props->tenancy($multi['property_id'], 'awaiting_tenant_confirmation', $multi['units']['Flat 2']);
        $reference = (string) $this->db->fetchValue('SELECT reference FROM tenancies WHERE id = ?', [$tenancyId]);

        $other = $this->props->landlord();
        $otherProperty = $this->props->property($other['institution_id'], $other['user_id'], ['stand_number' => 'STAND D2 OTHER']);
        $otherTenancy = $this->props->tenancy($otherProperty, 'active');
        $otherReference = (string) $this->db->fetchValue('SELECT reference FROM tenancies WHERE id = ?', [$otherTenancy]);

        $response = $this->actingAs($landlord['user_id'])->get('/landlord')
            ->assertOk()
            ->assertSee('Recent tenancy activity')
            ->assertSee($reference)
            ->assertSee('Stand D1, Dash')
            ->assertSee('Flat 2')
            ->assertSee('Awaiting tenant confirmation')
            ->assertDontSee($otherReference)
            ->assertDontSee('Stand D2, Other')
            ->assertDontSee('STAND D2 OTHER')
            ->assertSeeRaw('href="' . url('/landlord/properties') . '"')
            ->assertSeeRaw('href="' . url('/landlord/tenancies') . '"');
        // The tenancy UUID may appear only inside the link, never as text.
        $response->assertSeeRaw('href="' . url('/landlord/tenancies/' . $tenancyId) . '"');
        $this->assertStringNotContainsString('>' . $tenancyId . '<', $response->body());
        $this->assertAudited('landlord.dashboard', 'success', $landlord['institution_id']);
    }

    public function testEmptyDashboardInvitesTheLandlordToRegisterAProperty(): void
    {
        $landlord = $this->props->landlord();
        $this->actingAs($landlord['user_id'])->get('/landlord')
            ->assertOk()
            ->assertSee('No tenancies yet.')
            ->assertSee('Register a property');
    }
}
