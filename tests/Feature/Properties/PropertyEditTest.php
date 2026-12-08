<?php

declare(strict_types=1);

namespace Tests\Feature\Properties;

use App\Core\Crypto;

/**
 * Editing a property (POTVMS.md §5.3; FR4) and how edits interact with endorsement.
 *
 * Rules under test ([Module B decision], see PropertyService):
 *  - stand number editable while pending/rejected, locked once endorsed; still unique system-wide (TC05-style);
 *  - address/city change on an endorsed property returns it to pending; locality/type do not;
 *  - saving a rejected property resubmits it (rejected → pending);
 *  - occupancy only changes while there are no units and no tenancies.
 * Audit: property.view (edit form), property.update success and failed refusals.
 */
final class PropertyEditTest extends PropertyTestCase
{
    public function testEditFormShowsCurrentValuesAndIsAudited(): void
    {
        $landlord = $this->props->landlord();
        $id = $this->props->property(
            $landlord['institution_id'],
            $landlord['user_id'],
            ['stand_number' => 'STAND 12 EDITME', 'endorsement_status' => 'pending'],
            '5 Edit Street, Milton Park',
        );

        $this->actingAs($landlord['user_id'])->get('/landlord/properties/' . $id . '/edit')
            ->assertOk()
            ->assertSee('5 Edit Street, Milton Park')
            ->assertSeeRaw('name="stand_number"')
            ->assertSeeRaw('name="_method" value="PUT"');
        $this->assertAudited('property.view', 'success', $id);
        $this->assertSame('edit', $this->lastAuditContext('property.view')['section']);
    }

    public function testLandlordUpdatesPendingPropertyIncludingStandNumber(): void
    {
        $landlord = $this->props->landlord();
        $id = $this->props->property($landlord['institution_id'], $landlord['user_id'], [
            'stand_number' => 'STAND 13 OLD',
            'endorsement_status' => 'pending',
        ]);

        $this->actingAs($landlord['user_id'])->put('/landlord/properties/' . $id, [
            'stand_number' => 'stand 13a new',
            'address' => '9 New Road,   Mount Pleasant',
            'city' => 'Harare',
            'locality' => 'Mount Pleasant',
            'property_type' => 'commercial',
            'occupancy_type' => 'multi',
        ])->assertRedirect('/landlord/properties/' . $id)->follow()->assertSee('Property STAND 13A NEW updated');

        $row = $this->props->row($id);
        $this->assertSame('STAND 13A NEW', $row['stand_number']);
        $this->assertSame('9 New Road, Mount Pleasant', $this->factory->container->get(Crypto::class)->decrypt((string) $row['address_encrypted']));
        $this->assertSame('Mount Pleasant', $row['locality']);
        $this->assertSame('commercial', $row['property_type']);
        $this->assertSame('multi', $row['occupancy_type']);
        $this->assertSame('pending', $row['endorsement_status']);

        $this->assertAudited('property.update', 'success', $id);
        $context = $this->lastAuditContext('property.update');
        $this->assertEqualsCanonicalizing(['stand_number', 'address', 'locality', 'property_type', 'occupancy_type'], $context['changed']);
        $this->assertStringNotContainsString('Mount Pleasant', (string) json_encode($context));
    }

    public function testStandNumberIsLockedOnceEndorsed(): void
    {
        $landlord = $this->props->landlord();
        $id = $this->props->property($landlord['institution_id'], $landlord['user_id'], ['stand_number' => 'STAND 14 ENDORSED']);

        $form = $this->actingAs($landlord['user_id'])->get('/landlord/properties/' . $id . '/edit')
            ->assertOk()->assertSee('Locked: this stand has been endorsed');
        $this->assertStringNotContainsString('name="stand_number"', $form->body());

        $this->put('/landlord/properties/' . $id, $this->input([
            'stand_number' => 'STAND 14 CHANGED',
            'address' => '12 Test Avenue, Avondale',
            'locality' => 'Avondale',
        ]))
            ->assertRedirect('/landlord/properties/' . $id . '/edit')
            ->follow()
            ->assertSee('The stand number of an endorsed property cannot be changed');

        $this->assertSame('STAND 14 ENDORSED', $this->props->row($id)['stand_number']);
        $this->assertAudited('property.update', 'failed', $id);
        $this->assertSame('stand_number_locked', $this->lastAuditContext('property.update')['reason']);
    }

    public function testStandNumberChangeToAnExistingOneIsRejected(): void
    {
        $other = $this->props->landlord();
        $this->props->property($other['institution_id'], $other['user_id'], ['stand_number' => 'STAND 15 TAKEN']);
        $landlord = $this->props->landlord();
        $id = $this->props->property($landlord['institution_id'], $landlord['user_id'], [
            'stand_number' => 'STAND 15 MINE',
            'endorsement_status' => 'pending',
        ]);

        $this->actingAs($landlord['user_id'])
            ->put('/landlord/properties/' . $id, $this->input(['stand_number' => 'Stand 15 taken']))
            ->assertRedirect('/landlord/properties/' . $id . '/edit')
            ->follow()
            ->assertSee('already registered');
        $this->assertSame('STAND 15 MINE', $this->props->row($id)['stand_number']);
        $this->assertSame('duplicate_stand_number', $this->lastAuditContext('property.update')['reason']);
    }

    public function testAddressChangeReturnsAnEndorsedPropertyToPending(): void
    {
        $landlord = $this->props->landlord();
        $admin = $this->factory->user('platform_admin');
        $id = $this->props->property($landlord['institution_id'], $landlord['user_id'], [
            'endorsed_by' => $admin,
            'endorsed_at' => date('Y-m-d H:i:s'),
            'endorsement_note' => 'Checked against council roll',
        ]);

        $this->actingAs($landlord['user_id'])
            ->put('/landlord/properties/' . $id, $this->input([
                'stand_number' => null,
                'address' => '99 Different Road, Avondale',
                'locality' => 'Avondale',
            ]))
            ->assertRedirect('/landlord/properties/' . $id)
            ->follow()
            ->assertSee('pending endorsement again');

        $row = $this->props->row($id);
        $this->assertSame('pending', $row['endorsement_status']);
        $this->assertNull($row['endorsed_by']);
        $this->assertNull($row['endorsed_at']);
        $this->assertTrue($this->lastAuditContext('property.update')['endorsement_reset']);
    }

    public function testLocalityAndTypeChangesKeepEndorsement(): void
    {
        $landlord = $this->props->landlord();
        $id = $this->props->property($landlord['institution_id'], $landlord['user_id']);

        $this->actingAs($landlord['user_id'])
            ->put('/landlord/properties/' . $id, $this->input([
                'stand_number' => null,
                'address' => '12 Test Avenue, Avondale',
                'locality' => 'Avondale West',
                'property_type' => 'commercial',
            ]))
            ->assertRedirect('/landlord/properties/' . $id);

        $row = $this->props->row($id);
        $this->assertSame('endorsed', $row['endorsement_status']);
        $this->assertSame('Avondale West', $row['locality']);
        $this->assertFalse($this->lastAuditContext('property.update')['endorsement_reset']);
    }

    public function testSavingARejectedPropertyResubmitsItForEndorsement(): void
    {
        $landlord = $this->props->landlord();
        $admin = $this->factory->user('platform_admin');
        $id = $this->props->property($landlord['institution_id'], $landlord['user_id'], [
            'stand_number' => 'STAND 16 WRONG',
            'endorsement_status' => 'rejected',
            'endorsement_note' => 'Stand number not on council roll',
            'endorsed_by' => $admin,
            'endorsed_at' => date('Y-m-d H:i:s'),
        ]);

        $this->actingAs($landlord['user_id'])->get('/landlord/properties/' . $id . '/edit')
            ->assertOk()->assertSee('Stand number not on council roll')->assertSee('Save and resubmit');

        $this->put('/landlord/properties/' . $id, $this->input(['stand_number' => 'STAND 16 RIGHT']))
            ->assertRedirect('/landlord/properties/' . $id)
            ->follow()
            ->assertSee('resubmitted for endorsement');

        $row = $this->props->row($id);
        $this->assertSame('pending', $row['endorsement_status']);
        $this->assertSame('STAND 16 RIGHT', $row['stand_number']);
        $this->assertNull($row['endorsed_by']);
        $this->assertSame('Stand number not on council roll', $row['endorsement_note'], 'The previous note is kept for the reviewer.');
        $context = $this->lastAuditContext('property.update');
        $this->assertTrue($context['resubmitted']);
        $this->assertSame('rejected', $context['endorsement_from']);
        $this->assertSame('pending', $context['endorsement_to']);
    }

    public function testOccupancyIsLockedOnceThePropertyHasTenancies(): void
    {
        $landlord = $this->props->landlord();
        $id = $this->props->property($landlord['institution_id'], $landlord['user_id'], ['endorsement_status' => 'pending']);
        $this->props->tenancy($id, 'ended');

        $this->actingAs($landlord['user_id'])->get('/landlord/properties/' . $id . '/edit')
            ->assertOk()->assertSee('Locked: the property already has units or tenancies.');
        $this->put('/landlord/properties/' . $id, $this->input(['occupancy_type' => 'multi']))
            ->assertRedirect('/landlord/properties/' . $id . '/edit');

        $this->assertSame('single', $this->props->row($id)['occupancy_type']);
        $this->assertSame('occupancy_locked', $this->lastAuditContext('property.update')['reason']);
    }

    public function testOccupancyIsLockedOnceThePropertyHasUnits(): void
    {
        $landlord = $this->props->landlord();
        $multi = $this->props->multiProperty($landlord['institution_id'], $landlord['user_id'], ['Room 1']);

        $this->actingAs($landlord['user_id'])
            ->put('/landlord/properties/' . $multi['property_id'], $this->input(['occupancy_type' => 'single']))
            ->assertRedirect('/landlord/properties/' . $multi['property_id'] . '/edit');
        $this->assertSame('multi', $this->props->row($multi['property_id'])['occupancy_type']);
        $this->assertAudited('property.update', 'failed', $multi['property_id']);
    }

    public function testMissingFieldsOnEditAreReported(): void
    {
        $landlord = $this->props->landlord();
        $id = $this->props->property($landlord['institution_id'], $landlord['user_id']);

        $this->actingAs($landlord['user_id'])
            ->put('/landlord/properties/' . $id, ['address' => '', 'city' => ''])
            ->assertRedirect('/landlord/properties/' . $id . '/edit')
            ->follow()
            ->assertSee('Street address is required.')
            ->assertSee('City/town is required.');
        $this->assertSame(0, $this->auditCount('property.update'));
    }
}
