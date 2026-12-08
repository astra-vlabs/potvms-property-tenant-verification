<?php

declare(strict_types=1);

namespace Tests\Feature\Chain\tenancy;

use Tests\Support\FeatureTestCase;

/**
 * With the chain layer off (the default, docs/CHAIN-ARCHITECTURE.md §7) nothing about properties, endorsement or
 * tenancies changes: no chain panel on any page, the tenant confirms in POTVMS as before, and the chain routes
 * prepare nothing (they say the layer is off).
 */
final class ChainOffTenancyTest extends FeatureTestCase
{
    public function testThePagesShowNoChainPanelAndTheMysqlHandshakeWorksAsBefore(): void
    {
        $s = $this->factory->activeTenancyScenario();
        $property = $this->factory->property($s['institution_id'], $s['landlord_id']);
        $awaiting = $this->factory->tenancy($property, $s['tenant']['profile_id'], [
            'status' => 'awaiting_tenant_confirmation',
            'start_date' => date('Y-m-d', strtotime('+400 days')),
        ]);

        foreach (['/landlord/properties/' . $s['property_id'], '/landlord/tenancies/' . $awaiting] as $page) {
            $this->actingAs($s['landlord_id'])->get($page)->assertOk()->assertDontSee('chain-att')->assertDontSee('on chain');
        }
        $this->actingAs($s['tenant']['user_id'])->get('/tenant/tenancies/' . $awaiting)->assertOk()
            ->assertDontSee('chain-att')->assertSee('Confirm tenancy');

        $this->post('/tenant/tenancies/' . $awaiting . '/chain/confirm')->assertRedirect('/tenant/tenancies/' . $awaiting);
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM chain_anchors WHERE record_id = ?', [$awaiting]));

        $this->post('/tenant/tenancies/' . $awaiting . '/confirm')->assertRedirect('/tenant/tenancies/' . $awaiting);
        $this->assertSame('active', $this->db->fetchValue('SELECT status FROM tenancies WHERE id = ?', [$awaiting]));
        $context = (array) json_decode((string) $this->auditEntries('tenancy.confirm')[0]['context'], true);
        $this->assertArrayNotHasKey('via', $context, 'the same audit entry as before');
    }
}
