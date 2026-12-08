<?php

declare(strict_types=1);

namespace Tests\Feature\Chain\tenancy;

use Tests\Support\FeatureTestCase;

/**
 * With the chain layer off (the default), saving a record is exactly as before (docs/CHAIN-ARCHITECTURE.md §7, §20):
 * nothing is prepared, no step auto-starts and no wallet call to action appears.
 */
final class SaveLeadsOnChainOffTest extends FeatureTestCase
{
    public function testSavesPrepareNothingAndShowNoChainNotice(): void
    {
        $institution = $this->factory->institution('managing_agency');
        $landlord = $this->factory->user('landlord', ['institution_id' => $institution]);
        $tenant = $this->factory->tenant('identity_checked');

        $this->actingAs($landlord)->post('/landlord/properties', [
            'stand_number' => 'Stand 8201 Chain Off',
            'address' => '3 Plain Road, Avondale',
            'city' => 'Harare',
            'property_type' => 'residential',
            'occupancy_type' => 'single',
        ])->assertRedirect()->follow()->assertOk()
            ->assertDontSee('Link your wallet')->assertDontSeeRaw('data-chain-notice')->assertDontSeeRaw('data-chain-autostart');
        $property = (string) $this->db->fetchValue('SELECT id FROM properties WHERE stand_number = ?', ['STAND 8201 CHAIN OFF']);

        $this->put('/landlord/properties/' . $property, [
            'address' => '3 Plain Road, Avondale', 'city' => 'Harare', 'locality' => 'Belgravia', 'property_type' => 'residential',
        ])->assertRedirect('/landlord/properties/' . $property)->follow()->assertOk()->assertDontSeeRaw('data-chain-notice');

        $this->db->run("UPDATE properties SET endorsement_status = 'endorsed' WHERE id = ?", [$property]);
        $this->post('/landlord/tenancies', [
            'property_id' => $property,
            'unit_id' => '',
            'identify_by' => 'reference',
            'tenant_identifier' => $tenant['tvms_reference'],
            'start_date' => date('Y-m-d', strtotime('+7 days')),
            'end_date' => date('Y-m-d', strtotime('+372 days')),
            'intent' => 'send',
        ])->assertRedirect()->follow()->assertOk()->assertDontSeeRaw('data-chain-notice')->assertDontSeeRaw('data-chain-action');

        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM chain_anchors WHERE record_id = ?', [$property]));
    }
}
