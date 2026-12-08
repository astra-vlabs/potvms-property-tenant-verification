<?php

declare(strict_types=1);

namespace Tests\Feature\Properties;

use App\Core\Crypto;
use App\Core\Uuid;
use App\Services\PropertyService;

/**
 * Property registration, portfolio list and detail (POTVMS.md §5.3; FR3, O1).
 *
 * TC04-style: a landlord registers a property with an encrypted address; it is linked to the
 * landlord's institution, starts pending endorsement and opens its management history.
 * TC05-style: a duplicate stand/cadastre number is rejected system-wide, whatever its spacing or case.
 * TC13: missing mandatory fields are reported field by field and nothing is saved.
 * Audit (FR10): property.create, property.list and property.view are recorded.
 */
final class PropertyRegistrationTest extends PropertyTestCase
{
    public function testRegistrationFormRendersWithMandatoryMarkers(): void
    {
        $landlord = $this->props->landlord();
        $this->actingAs($landlord['user_id'])->get('/landlord/properties/new')
            ->assertOk()
            ->assertSee('Register a property')
            ->assertSeeRaw('name="_token"')
            ->assertSeeRaw('<span class="req" aria-hidden="true">*</span>');
    }

    public function testLandlordRegistersPropertyPendingEndorsementWithEncryptedAddressAndHistory(): void
    {
        $landlord = $this->props->landlord();
        $response = $this->actingAs($landlord['user_id'])->post('/landlord/properties', $this->input([
            'stand_number' => 'Stand 4521 Avondale West',
            'address' => '14 King George Road, Avondale',
            'occupancy_type' => 'multi',
        ]));

        $row = $this->db->fetchOne('SELECT * FROM properties WHERE stand_number = ?', ['STAND 4521 AVONDALE WEST']);
        $this->assertNotNull($row);
        $response->assertRedirect('/landlord/properties/' . $row['id']);
        $this->assertSame('pending', $row['endorsement_status']);
        $this->assertSame($landlord['institution_id'], $row['managed_by_institution_id']);
        $this->assertSame($landlord['user_id'], $row['created_by']);
        $this->assertSame('multi', $row['occupancy_type']);
        $this->assertNull($row['endorsed_by']);
        // Address is encrypted at rest (§9.3) and decrypts to what was entered.
        $this->assertStringNotContainsString('King George', (string) $row['address_encrypted']);
        $crypto = $this->factory->container->get(Crypto::class);
        $this->assertSame('14 King George Road, Avondale', $crypto->decrypt((string) $row['address_encrypted']));

        $history = $this->props->history((string) $row['id']);
        $this->assertCount(1, $history);
        $this->assertSame($landlord['institution_id'], $history[0]['institution_id']);
        $this->assertSame(date('Y-m-d'), $history[0]['from_date']);
        $this->assertNull($history[0]['to_date']);

        $this->assertAudited('property.create', 'success', (string) $row['id']);
        $context = $this->lastAuditContext('property.create');
        $this->assertSame($landlord['institution_id'], $context['institution_id']);
        $this->assertStringNotContainsString('King George', json_encode($context, JSON_THROW_ON_ERROR));

        $response->follow()
            ->assertOk()
            ->assertSee('Property STAND 4521 AVONDALE WEST registered')
            ->assertSee('14 King George Road, Avondale')
            ->assertSee('Awaiting council endorsement');
    }

    public function testStandNumberIsNormalised(): void
    {
        $this->assertSame('STAND 4521 AVONDALE', PropertyService::normaliseStandNumber("  stand\t4521   avondale "));

        $landlord = $this->props->landlord();
        $this->actingAs($landlord['user_id'])
            ->post('/landlord/properties', $this->input(['stand_number' => '  stand   99   hatfield ']))
            ->assertRedirect();
        $this->assertNotNull($this->db->fetchValue('SELECT id FROM properties WHERE stand_number = ?', ['STAND 99 HATFIELD']));
    }

    public function testDuplicateStandNumberIsRejectedSystemWide(): void
    {
        $other = $this->props->landlord();
        $this->props->property($other['institution_id'], $other['user_id'], ['stand_number' => 'STAND 10 GREENDALE']);

        $landlord = $this->props->landlord();
        $this->actingAs($landlord['user_id'])
            ->post('/landlord/properties', $this->input(['stand_number' => ' stand 10    Greendale']))
            ->assertRedirect('/landlord/properties/new')
            ->follow()
            ->assertSee('already registered');

        $this->assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM properties WHERE stand_number = ?', ['STAND 10 GREENDALE']));
        $this->assertAudited('property.create', 'failed');
        $this->assertSame(1, $this->auditCount('property.create'));
        $entry = $this->auditEntries('property.create')[0];
        $this->assertStringContainsString('duplicate_stand_number', (string) $entry['context']);
        $this->assertNotNull($entry['query_digest']);
        $this->assertStringNotContainsString('GREENDALE', (string) $entry['context']);
    }

    public function testMissingMandatoryFieldsAreReportedAndNothingIsSaved(): void
    {
        $landlord = $this->props->landlord();
        $before = (int) $this->db->fetchValue('SELECT COUNT(*) FROM properties WHERE managed_by_institution_id = ?', [$landlord['institution_id']]);

        $this->actingAs($landlord['user_id'])
            ->post('/landlord/properties', ['locality' => 'Avondale'])
            ->assertRedirect('/landlord/properties/new')
            ->follow()
            ->assertSee('Stand/cadastre number is required.')
            ->assertSee('Street address is required.')
            ->assertSee('City/town is required.')
            ->assertSee('Property type is required.')
            ->assertSee('Occupancy is required.');

        $after = (int) $this->db->fetchValue('SELECT COUNT(*) FROM properties WHERE managed_by_institution_id = ?', [$landlord['institution_id']]);
        $this->assertSame($before, $after);
        $this->assertSame(0, $this->auditCount('property.create'));
    }

    public function testInvalidValuesAreRejected(): void
    {
        $landlord = $this->props->landlord();
        $this->actingAs($landlord['user_id'])
            ->post('/landlord/properties', $this->input([
                'property_type' => 'industrial',
                'occupancy_type' => 'shared',
                'stand_number' => '<script>',
            ]))
            ->assertRedirect('/landlord/properties/new')
            ->follow()
            ->assertSee('Property type has an invalid value.')
            ->assertSee('Occupancy has an invalid value.')
            ->assertSee('Stand/cadastre number has an invalid format.');
        $this->assertSame(0, $this->auditCount('property.create'));
    }

    public function testPortfolioListsOnlyOwnInstitutionsPropertiesAndIsAudited(): void
    {
        $landlord = $this->props->landlord();
        $colleague = $this->props->landlord($landlord['institution_id']);
        $own = $this->props->property($landlord['institution_id'], $colleague['user_id'], ['stand_number' => 'STAND 1 OWN AGENCY']);
        $this->props->tenancy($own, 'active');
        $this->props->property($landlord['institution_id'], $landlord['user_id'], [
            'stand_number' => 'STAND 2 OWN AGENCY',
            'endorsement_status' => 'pending',
        ]);
        $other = $this->props->landlord();
        $this->props->property($other['institution_id'], $other['user_id'], ['stand_number' => 'STAND 3 OTHER AGENCY']);

        $this->actingAs($landlord['user_id'])->get('/landlord/properties')
            ->assertOk()
            ->assertSee('Stand 1, Own Agency')
            ->assertSee('Stand 2, Own Agency')
            ->assertDontSee('Stand 3, Other Agency')
            ->assertDontSee('STAND 3 OTHER AGENCY')
            ->assertSeeRaw('class="ws-ll-props"');
        $this->assertAudited('property.list', 'success', $landlord['institution_id']);
        $this->assertSame(2, $this->lastAuditContext('property.list')['total']);
    }

    public function testPortfolioFiltersByEndorsementStatusAndSearch(): void
    {
        $landlord = $this->props->landlord();
        $this->props->property($landlord['institution_id'], $landlord['user_id'], [
            'stand_number' => 'STAND 5 PENDING PLACE',
            'endorsement_status' => 'pending',
        ]);
        $this->props->property($landlord['institution_id'], $landlord['user_id'], ['stand_number' => 'STAND 6 ENDORSED PLACE']);

        $this->actingAs($landlord['user_id'])->get('/landlord/properties', ['status' => 'pending'])
            ->assertOk()->assertSee('Stand 5, Pending Place')->assertDontSee('Stand 6, Endorsed Place');
        $this->get('/landlord/properties', ['q' => 'endorsed'])
            ->assertOk()->assertSee('Stand 6, Endorsed Place')->assertDontSee('Stand 5, Pending Place');
        $this->get('/landlord/properties', ['status' => 'bogus'])->assertRedirect('/landlord/properties');
    }

    public function testDetailShowsDecryptedAddressUnitsHistoryAndTenancySummary(): void
    {
        $landlord = $this->props->landlord();
        $multi = $this->props->multiProperty($landlord['institution_id'], $landlord['user_id'], ['Flat A', 'Flat B'], [
            'stand_number' => 'STAND 889 TEST MULTI',
        ]);
        $this->props->tenancy($multi['property_id'], 'active', $multi['units']['Flat A']);
        $this->props->tenancy($multi['property_id'], 'awaiting_tenant_confirmation', $multi['units']['Flat B']);
        $this->props->tenancy($multi['property_id'], 'ended', $multi['units']['Flat A']);

        $response = $this->actingAs($landlord['user_id'])->get('/landlord/properties/' . $multi['property_id'])
            ->assertOk()
            ->assertSee('STAND 889 TEST MULTI')
            ->assertSee('12 Test Avenue, Avondale')
            ->assertSee('Flat A')
            ->assertSee('Flat B')
            ->assertSee('Management history')
            ->assertSee('Awaiting tenant confirmation')
            ->assertSee('2 open (draft, awaiting confirmation, active or disputed).');
        // UUIDs appear only inside links and form actions, never as text.
        $this->assertStringNotContainsString('>' . $multi['property_id'] . '<', $response->body());
        $this->assertAudited('property.view', 'success', $multi['property_id']);
        $this->assertSame('detail', $this->lastAuditContext('property.view')['section']);
    }

    public function testHistoryShowsOtherInstitutionsOnlyByType(): void
    {
        $previous = $this->factory->institution('individual_landlord', 'none', ['name' => 'Previous Owner Person']);
        $landlord = $this->props->landlord();
        $propertyId = $this->props->property($landlord['institution_id'], $landlord['user_id']);
        $admin = $this->factory->user('platform_admin');
        $tenDaysAgo = date('Y-m-d', strtotime('-10 days'));
        $this->db->run('UPDATE property_management_history SET from_date = ? WHERE property_id = ?', [$tenDaysAgo, $propertyId]);
        $this->db->insert('property_management_history', [
            'id' => Uuid::v4(),
            'property_id' => $propertyId,
            'institution_id' => $previous,
            'from_date' => date('Y-m-d', strtotime('-400 days')),
            'to_date' => date('Y-m-d', strtotime('-10 days')),
            'changed_by' => $admin,
            'reason' => 'Private reason of the previous manager',
        ]);

        $this->actingAs($landlord['user_id'])->get('/landlord/properties/' . $propertyId)
            ->assertOk()
            ->assertDontSee('Previous Owner Person')
            ->assertDontSee('Private reason of the previous manager')
            ->assertSee('Another individual landlord');

        $this->actingAs($admin)->get('/admin/properties/' . $propertyId)
            ->assertOk()
            ->assertSee('Previous Owner Person')
            ->assertSee('Private reason of the previous manager');
    }

    public function testUnknownOrMalformedPropertyIsNotFound(): void
    {
        $landlord = $this->props->landlord();
        $this->actingAs($landlord['user_id'])->get('/landlord/properties/00000000-0000-4000-8000-000000000000')->assertNotFound();
        $this->get('/landlord/properties/not-a-uuid')->assertNotFound();
        $this->assertSame(0, $this->auditCount('property.view'));
    }
}
