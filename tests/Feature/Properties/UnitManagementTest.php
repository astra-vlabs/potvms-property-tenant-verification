<?php

declare(strict_types=1);

namespace Tests\Feature\Properties;

/**
 * Units of multi-occupancy properties (POTVMS.md §5.3 [Blueprint decision]; FR3, FR4).
 *
 * Rules under test: units only on "multi" properties; labels unique per property (case-insensitive);
 * lifecycle active ⇄ inactive; a unit with an open (draft/awaiting/active/disputed) tenancy cannot
 * be deactivated. Record level: another institution's unit is 403, a unit under the wrong property
 * is 404. Audit: property.unit_list, property.unit_create, property.unit_status (success and failed).
 */
final class UnitManagementTest extends PropertyTestCase
{
    public function testUnitsPageListsUnitsAndIsAudited(): void
    {
        $landlord = $this->props->landlord();
        $multi = $this->props->multiProperty($landlord['institution_id'], $landlord['user_id'], ['Flat 1', 'Flat 2']);
        $this->props->tenancy($multi['property_id'], 'active', $multi['units']['Flat 1']);

        $this->actingAs($landlord['user_id'])->get('/landlord/properties/' . $multi['property_id'] . '/units')
            ->assertOk()
            ->assertSee('Flat 1')
            ->assertSee('Flat 2')
            ->assertSee('In use — cannot be deactivated')
            ->assertSee('Add a unit');
        $this->assertAudited('property.unit_list', 'success', $multi['property_id']);
    }

    public function testLandlordAddsAUnitToAMultiOccupancyProperty(): void
    {
        $landlord = $this->props->landlord();
        $multi = $this->props->multiProperty($landlord['institution_id'], $landlord['user_id'], []);
        $path = '/landlord/properties/' . $multi['property_id'] . '/units';

        $this->actingAs($landlord['user_id'])
            ->post($path, ['label' => '  Cottage   A ', 'occupancy_type' => 'shared'])
            ->assertRedirect($path)
            ->follow()
            ->assertSee('Unit Cottage A added');

        $unit = $this->db->fetchOne('SELECT * FROM units WHERE property_id = ?', [$multi['property_id']]);
        $this->assertNotNull($unit);
        $this->assertSame('Cottage A', $unit['label']);
        $this->assertSame('shared', $unit['occupancy_type']);
        $this->assertSame('active', $unit['status']);
        $this->assertSame($landlord['user_id'], $unit['created_by']);
        $this->assertAudited('property.unit_create', 'success', (string) $unit['id']);
    }

    public function testSingleOccupancyPropertyCannotHaveUnits(): void
    {
        $landlord = $this->props->landlord();
        $id = $this->props->property($landlord['institution_id'], $landlord['user_id']);
        $path = '/landlord/properties/' . $id . '/units';

        $this->actingAs($landlord['user_id'])->get($path)->assertOk()->assertSee('This is a single-occupancy property');
        $this->post($path, ['label' => 'Flat 1', 'occupancy_type' => 'single'])
            ->assertRedirect($path)
            ->follow()
            ->assertSee('Units can only be added to a multi-occupancy property.');

        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM units WHERE property_id = ?', [$id]));
        $this->assertAudited('property.unit_create', 'failed', $id);
        $this->assertSame('not_multi_occupancy', $this->lastAuditContext('property.unit_create')['reason']);
    }

    public function testUnitLabelsAreUniquePerPropertyIgnoringCase(): void
    {
        $landlord = $this->props->landlord();
        $multi = $this->props->multiProperty($landlord['institution_id'], $landlord['user_id'], ['Flat 1']);
        $other = $this->props->multiProperty($landlord['institution_id'], $landlord['user_id'], []);

        $this->actingAs($landlord['user_id'])
            ->post('/landlord/properties/' . $multi['property_id'] . '/units', ['label' => 'FLAT  1', 'occupancy_type' => 'single'])
            ->assertRedirect()
            ->follow()
            ->assertSee('already has a unit with that label');
        $this->assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM units WHERE property_id = ?', [$multi['property_id']]));
        $this->assertSame('duplicate_unit_label', $this->lastAuditContext('property.unit_create')['reason']);

        // The same label on a different property is fine.
        $this->post('/landlord/properties/' . $other['property_id'] . '/units', ['label' => 'Flat 1', 'occupancy_type' => 'single'])
            ->assertRedirect('/landlord/properties/' . $other['property_id'] . '/units');
        $this->assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM units WHERE property_id = ?', [$other['property_id']]));
    }

    public function testUnitFieldsAreValidated(): void
    {
        $landlord = $this->props->landlord();
        $multi = $this->props->multiProperty($landlord['institution_id'], $landlord['user_id'], []);

        $this->actingAs($landlord['user_id'])
            ->post('/landlord/properties/' . $multi['property_id'] . '/units', ['label' => '', 'occupancy_type' => 'penthouse'])
            ->assertRedirect()
            ->follow()
            ->assertSee('Unit label is required.')
            ->assertSee('Unit occupancy has an invalid value.');
        $this->assertSame(0, $this->auditCount('property.unit_create'));
    }

    public function testUnitCanBeDeactivatedAndReactivated(): void
    {
        $landlord = $this->props->landlord();
        $multi = $this->props->multiProperty($landlord['institution_id'], $landlord['user_id'], ['Flat 3']);
        $unitId = $multi['units']['Flat 3'];
        $base = '/landlord/properties/' . $multi['property_id'] . '/units/' . $unitId;

        $this->actingAs($landlord['user_id'])->post($base . '/deactivate')
            ->assertRedirect('/landlord/properties/' . $multi['property_id'] . '/units')
            ->follow()
            ->assertSee('Unit Flat 3 of')
            ->assertSee('is now inactive');
        $this->assertSame('inactive', $this->db->fetchValue('SELECT status FROM units WHERE id = ?', [$unitId]));
        $this->assertSame(
            ['property_id' => $multi['property_id'], 'from' => 'active', 'to' => 'inactive'],
            $this->lastAuditContext('property.unit_status'),
        );

        $this->post($base . '/reactivate')->assertRedirect();
        $this->assertSame('active', $this->db->fetchValue('SELECT status FROM units WHERE id = ?', [$unitId]));
        $this->assertSame(2, $this->auditCount('property.unit_status'));
        $this->assertAudited('property.unit_status', 'success', $unitId);
    }

    public function testRepeatingTheCurrentStatusIsRejected(): void
    {
        $landlord = $this->props->landlord();
        $multi = $this->props->multiProperty($landlord['institution_id'], $landlord['user_id'], ['Flat 4']);
        $unitId = $multi['units']['Flat 4'];
        $base = '/landlord/properties/' . $multi['property_id'] . '/units/' . $unitId;

        $this->actingAs($landlord['user_id'])->post($base . '/reactivate')
            ->assertRedirect()->follow()->assertSee('This unit is already active.');
        $this->db->run("UPDATE units SET status = 'inactive' WHERE id = ?", [$unitId]);
        $this->post($base . '/deactivate')->assertRedirect()->follow()->assertSee('This unit is already inactive.');
        $this->assertSame(2, $this->auditCount('property.unit_status'));
        $this->assertAudited('property.unit_status', 'failed', $unitId);
    }

    public function testUnitWithAnOpenTenancyCannotBeDeactivated(): void
    {
        $landlord = $this->props->landlord();
        foreach (['active', 'awaiting_tenant_confirmation', 'disputed'] as $status) {
            $multi = $this->props->multiProperty($landlord['institution_id'], $landlord['user_id'], ['Flat 9']);
            $unitId = $multi['units']['Flat 9'];
            $this->props->tenancy($multi['property_id'], $status, $unitId);

            $this->actingAs($landlord['user_id'])
                ->post('/landlord/properties/' . $multi['property_id'] . '/units/' . $unitId . '/deactivate')
                ->assertRedirect('/landlord/properties/' . $multi['property_id'] . '/units')
                ->follow()
                ->assertSee('cannot be deactivated until it ends');
            $this->assertSame('active', $this->db->fetchValue('SELECT status FROM units WHERE id = ?', [$unitId]), $status);
            $this->assertSame('open_tenancies', $this->lastAuditContext('property.unit_status')['reason']);
        }
        $this->assertAudited('property.unit_status', 'failed');
    }

    public function testUnitWhoseTenanciesEndedCanBeDeactivated(): void
    {
        $landlord = $this->props->landlord();
        $multi = $this->props->multiProperty($landlord['institution_id'], $landlord['user_id'], ['Flat 5']);
        $unitId = $multi['units']['Flat 5'];
        $this->props->tenancy($multi['property_id'], 'ended', $unitId);
        $this->props->tenancy($multi['property_id'], 'rejected', $unitId);

        $this->actingAs($landlord['user_id'])
            ->post('/landlord/properties/' . $multi['property_id'] . '/units/' . $unitId . '/deactivate')
            ->assertRedirect();
        $this->assertSame('inactive', $this->db->fetchValue('SELECT status FROM units WHERE id = ?', [$unitId]));
    }

    public function testUnitUnderTheWrongPropertyIsNotFound(): void
    {
        $landlord = $this->props->landlord();
        $a = $this->props->multiProperty($landlord['institution_id'], $landlord['user_id'], ['Flat 1']);
        $b = $this->props->multiProperty($landlord['institution_id'], $landlord['user_id'], ['Flat 1']);

        $this->actingAs($landlord['user_id'])
            ->post('/landlord/properties/' . $a['property_id'] . '/units/' . $b['units']['Flat 1'] . '/deactivate')
            ->assertNotFound();
        $this->post('/landlord/properties/' . $a['property_id'] . '/units/00000000-0000-4000-8000-000000000000/deactivate')->assertNotFound();
        $this->assertSame('active', $this->db->fetchValue('SELECT status FROM units WHERE id = ?', [$b['units']['Flat 1']]));
        $this->assertSame(0, $this->auditCount('property.unit_status'));
    }

    public function testAnotherInstitutionsUnitIsForbiddenWhateverPropertyTheUrlNames(): void
    {
        $owner = $this->props->landlord();
        $theirs = $this->props->multiProperty($owner['institution_id'], $owner['user_id'], ['Flat 1']);
        $intruder = $this->props->landlord();
        $mine = $this->props->multiProperty($intruder['institution_id'], $intruder['user_id'], ['Flat 1']);
        $unitId = $theirs['units']['Flat 1'];

        $this->actingAs($intruder['user_id']);
        $this->post('/landlord/properties/' . $mine['property_id'] . '/units/' . $unitId . '/deactivate')->assertForbidden();
        $this->post('/landlord/properties/' . $theirs['property_id'] . '/units/' . $unitId . '/deactivate')->assertForbidden();
        $this->assertSame('active', $this->db->fetchValue('SELECT status FROM units WHERE id = ?', [$unitId]));
        $this->assertSame(2, $this->auditCount('security.access_denied'));
        $this->assertSame(0, $this->auditCount('property.unit_status'));
    }
}
