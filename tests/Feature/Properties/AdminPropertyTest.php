<?php

declare(strict_types=1);

namespace Tests\Feature\Properties;

/**
 * Platform administration of the registry (POTVMS.md §5.3, §5.14; FR3, FR4, O1).
 *
 * Endorsement lifecycle pending → endorsed / rejected (prototype stand-in for the council),
 * rejected → pending on resubmission, and nothing else. Management transfer closes the open
 * history period and opens a new one (§1.3.5 "history is never overwritten") and is refused while
 * the property has open tenancies. Audit: property.list, property.view, property.endorse,
 * property.reject, property.transfer (success and failed).
 */
final class AdminPropertyTest extends PropertyTestCase
{
    private string $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->factory->user('platform_admin');
    }

    public function testQueueListsPendingPropertiesFirstAcrossInstitutions(): void
    {
        $a = $this->props->landlord();
        $b = $this->props->landlord(null, 'individual_landlord');
        $this->props->property($a['institution_id'], $a['user_id'], ['stand_number' => 'STAND Q1 ENDORSED']);
        $this->props->property($b['institution_id'], $b['user_id'], ['stand_number' => 'STAND Q2 REJECTED', 'endorsement_status' => 'rejected']);
        $this->props->property($b['institution_id'], $b['user_id'], ['stand_number' => 'STAND Q3 PENDING', 'endorsement_status' => 'pending']);

        // Scoped by search so rows committed by other test runs in the shared DB cannot push these off page 1.
        $body = $this->actingAs($this->admin)->get('/admin/properties', ['q' => 'STAND Q'])
            ->assertOk()
            ->assertSee('STAND Q1 ENDORSED')
            ->assertSee('STAND Q2 REJECTED')
            ->assertSee('STAND Q3 PENDING')
            ->body();
        $this->assertLessThan(strpos($body, 'STAND Q2 REJECTED'), strpos($body, 'STAND Q3 PENDING'));
        $this->assertLessThan(strpos($body, 'STAND Q1 ENDORSED'), strpos($body, 'STAND Q2 REJECTED'));
        $this->assertAudited('property.list', 'success');
        $this->assertSame('admin', $this->lastAuditContext('property.list')['scope']);
    }

    public function testQueueFiltersByStatusCityAndSearch(): void
    {
        $a = $this->props->landlord();
        $this->props->property($a['institution_id'], $a['user_id'], ['stand_number' => 'STAND F1 HARARE', 'endorsement_status' => 'pending']);
        $this->props->property($a['institution_id'], $a['user_id'], [
            'stand_number' => 'STAND F2 BULAWAYO',
            'city' => 'Bulawayo',
            'locality' => 'Suburbs',
            'endorsement_status' => 'pending',
        ]);
        $this->props->property($a['institution_id'], $a['user_id'], ['stand_number' => 'STAND F3 HARARE ENDORSED']);

        $this->actingAs($this->admin)->get('/admin/properties', ['status' => 'pending', 'city' => 'Bulawayo'])
            ->assertOk()->assertSee('STAND F2 BULAWAYO')->assertDontSee('STAND F1 HARARE')->assertDontSee('STAND F3 HARARE ENDORSED');
        $this->get('/admin/properties', ['status' => 'endorsed', 'q' => 'F3'])
            ->assertOk()->assertSee('STAND F3 HARARE ENDORSED')->assertDontSee('STAND F2 BULAWAYO');
    }

    public function testReviewScreenShowsAddressAndActionsAndIsAudited(): void
    {
        $a = $this->props->landlord();
        $id = $this->props->property($a['institution_id'], $a['user_id'], ['endorsement_status' => 'pending'], '7 Bishop Gaul Avenue, Mabelreign');

        $this->actingAs($this->admin)->get('/admin/properties/' . $id)
            ->assertOk()
            ->assertSee('7 Bishop Gaul Avenue, Mabelreign')
            ->assertSee('Endorse')
            ->assertSee('Rejection note')
            ->assertSee('Transfer management')
            ->assertSeeRaw('data-confirm=');
        $this->assertAudited('property.view', 'success', $id);
        $this->assertSame('review', $this->lastAuditContext('property.view')['section']);
    }

    public function testAdminEndorsesAPendingProperty(): void
    {
        $a = $this->props->landlord();
        $id = $this->props->property($a['institution_id'], $a['user_id'], ['stand_number' => 'STAND E1', 'endorsement_status' => 'pending']);

        $this->actingAs($this->admin)->post('/admin/properties/' . $id . '/endorse', ['note' => 'Council roll ref HCC/2026/114'])
            ->assertRedirect('/admin/properties/' . $id)
            ->follow()
            ->assertSee('Property STAND E1 endorsed at');

        $row = $this->props->row($id);
        $this->assertSame('endorsed', $row['endorsement_status']);
        $this->assertSame($this->admin, $row['endorsed_by']);
        $this->assertNotNull($row['endorsed_at']);
        $this->assertSame('Council roll ref HCC/2026/114', $row['endorsement_note']);
        $this->assertAudited('property.endorse', 'success', $id);
        $context = $this->lastAuditContext('property.endorse');
        $this->assertSame(['pending', 'endorsed'], [$context['from'], $context['to']]);
        $this->assertStringNotContainsString('HCC', (string) json_encode($context));
    }

    public function testRejectionRequiresANote(): void
    {
        $a = $this->props->landlord();
        $id = $this->props->property($a['institution_id'], $a['user_id'], ['endorsement_status' => 'pending']);

        $this->actingAs($this->admin)->post('/admin/properties/' . $id . '/reject', ['note' => ''])
            ->assertRedirect('/admin/properties/' . $id)
            ->follow()
            ->assertSee('Rejection note is required.');
        $this->assertSame('pending', $this->props->row($id)['endorsement_status']);
        $this->assertSame(0, $this->auditCount('property.reject'));
    }

    public function testRejectedPropertyIsCorrectedResubmittedAndEndorsed(): void
    {
        $a = $this->props->landlord();
        $id = $this->props->property($a['institution_id'], $a['user_id'], ['stand_number' => 'STAND L1 TYPO', 'endorsement_status' => 'pending']);

        $this->actingAs($this->admin)->post('/admin/properties/' . $id . '/reject', ['note' => 'Stand number not found on the council roll'])
            ->assertRedirect('/admin/properties/' . $id);
        $this->assertSame('rejected', $this->props->row($id)['endorsement_status']);
        $this->assertAudited('property.reject', 'success', $id);

        // The landlord sees the note, corrects the stand number and resubmits.
        $this->actingAs($a['user_id'])->get('/landlord/properties/' . $id)
            ->assertOk()->assertSee('Not endorsed.')->assertSee('Stand number not found on the council roll');
        $this->put('/landlord/properties/' . $id, $this->input(['stand_number' => 'STAND L1 FIXED']))->assertRedirect('/landlord/properties/' . $id);
        $this->assertSame('pending', $this->props->row($id)['endorsement_status']);

        $this->actingAs($this->admin)->get('/admin/properties', ['status' => 'pending'])->assertOk()->assertSee('STAND L1 FIXED');
        $this->post('/admin/properties/' . $id . '/endorse')->assertRedirect('/admin/properties/' . $id);
        $this->assertSame('endorsed', $this->props->row($id)['endorsement_status']);
    }

    public function testOnlyPendingPropertiesCanBeDecided(): void
    {
        $a = $this->props->landlord();
        $endorsed = $this->props->property($a['institution_id'], $a['user_id']);
        $rejected = $this->props->property($a['institution_id'], $a['user_id'], [
            'endorsement_status' => 'rejected',
            'endorsement_note' => 'Original',
        ]);

        $this->actingAs($this->admin)->post('/admin/properties/' . $endorsed . '/reject', ['note' => 'Changed my mind'])
            ->assertRedirect('/admin/properties/' . $endorsed)
            ->follow()
            ->assertSee('Only a property awaiting endorsement can be decided. This property is endorsed.');
        $this->post('/admin/properties/' . $rejected . '/endorse')->assertRedirect('/admin/properties/' . $rejected);

        $this->assertSame('endorsed', $this->props->row($endorsed)['endorsement_status']);
        $this->assertSame('rejected', $this->props->row($rejected)['endorsement_status']);
        $this->assertSame('Original', $this->props->row($rejected)['endorsement_note']);
        $this->assertAudited('property.reject', 'failed', $endorsed);
        $this->assertAudited('property.endorse', 'failed', $rejected);
        $this->assertSame('not_pending', $this->lastAuditContext('property.endorse')['reason']);
    }

    public function testTransferClosesTheOldPeriodAndOpensANewOne(): void
    {
        $from = $this->props->landlord();
        $to = $this->props->landlord(null, 'individual_landlord');
        $toCode = (string) $this->db->fetchValue('SELECT code FROM institutions WHERE id = ?', [$to['institution_id']]);
        $id = $this->props->property($from['institution_id'], $from['user_id'], ['stand_number' => 'STAND T1']);
        $this->db->run('UPDATE property_management_history SET from_date = ? WHERE property_id = ?', [date('Y-m-d', strtotime('-200 days')), $id]);
        $this->props->tenancy($id, 'ended');

        $this->actingAs($this->admin)->post('/admin/properties/' . $id . '/transfer', [
            'institution_code' => $toCode,
            'reason' => 'Owner appointed a new manager by letter',
        ])->assertRedirect('/admin/properties/' . $id)->follow()->assertSee('Management of STAND T1 moved to');

        $this->assertSame($to['institution_id'], $this->props->row($id)['managed_by_institution_id']);
        $history = $this->props->history($id);
        $this->assertCount(2, $history);
        $this->assertSame($from['institution_id'], $history[0]['institution_id']);
        $this->assertSame(date('Y-m-d'), $history[0]['to_date'], 'The old period is closed, not deleted or rewritten.');
        $this->assertSame(date('Y-m-d', strtotime('-200 days')), $history[0]['from_date']);
        $this->assertSame($to['institution_id'], $history[1]['institution_id']);
        $this->assertSame(date('Y-m-d'), $history[1]['from_date']);
        $this->assertNull($history[1]['to_date']);
        $this->assertSame('Owner appointed a new manager by letter', $history[1]['reason']);
        $this->assertSame($this->admin, $history[1]['changed_by']);
        $this->assertSame('endorsed', $this->props->row($id)['endorsement_status'], 'Endorsement concerns the stand and survives a transfer.');

        $this->assertAudited('property.transfer', 'success', $id);
        $context = $this->lastAuditContext('property.transfer');
        $this->assertSame([$from['institution_id'], $to['institution_id']], [$context['from_institution_id'], $context['to_institution_id']]);
        $this->assertStringNotContainsString('letter', (string) json_encode($context));

        // Access follows the current manager immediately.
        $this->actingAs($from['user_id'])->get('/landlord/properties/' . $id)->assertForbidden();
        $this->actingAs($to['user_id'])->get('/landlord/properties/' . $id)->assertOk()->assertSee('STAND T1');
        $this->get('/landlord/properties')->assertOk()->assertSee('Stand T1');
    }

    public function testTransferIsRefusedWhileThePropertyHasOpenTenancies(): void
    {
        $to = $this->props->landlord();
        $toCode = (string) $this->db->fetchValue('SELECT code FROM institutions WHERE id = ?', [$to['institution_id']]);
        foreach (['active', 'awaiting_tenant_confirmation', 'disputed', 'draft'] as $status) {
            $from = $this->props->landlord();
            $id = $this->props->property($from['institution_id'], $from['user_id']);
            $this->props->tenancy($id, $status);

            $this->actingAs($this->admin)->get('/admin/properties/' . $id)->assertOk()->assertSee('open tenancy');
            $this->post('/admin/properties/' . $id . '/transfer', ['institution_code' => $toCode, 'reason' => 'Owner appointed a new manager'])
                ->assertRedirect('/admin/properties/' . $id)
                ->follow()
                ->assertSee('Management cannot move while the property has open tenancies (1).');

            $this->assertSame($from['institution_id'], $this->props->row($id)['managed_by_institution_id'], $status);
            $this->assertCount(1, $this->props->history($id));
            $this->assertNull($this->props->history($id)[0]['to_date']);
            $this->assertSame('open_tenancies', $this->lastAuditContext('property.transfer')['reason']);
        }
        $this->assertAudited('property.transfer', 'failed');
        $this->assertSame(4, $this->auditCount('property.transfer'));
    }

    public function testTransferTargetMustBeAnotherActiveLandlordInstitution(): void
    {
        $from = $this->props->landlord();
        $id = $this->props->property($from['institution_id'], $from['user_id']);
        $fromCode = (string) $this->db->fetchValue('SELECT code FROM institutions WHERE id = ?', [$from['institution_id']]);
        $bank = $this->factory->institution('bank', 'confirmation', ['code' => 'TESTBANK01']);
        $suspended = $this->factory->institution('managing_agency', 'none', ['code' => 'SUSPAGENCY1', 'status' => 'suspended']);
        unset($bank, $suspended);

        $this->actingAs($this->admin);
        $cases = [
            'TESTBANK01' => 'invalid_target',
            'SUSPAGENCY1' => 'invalid_target',
            'NO-SUCH-CODE' => 'invalid_target',
            $fromCode => 'same_institution',
        ];
        foreach ($cases as $code => $reason) {
            // An all-digit random code becomes an int array key: cast it back to the string it was.
            $code = (string) $code;
            $this->post('/admin/properties/' . $id . '/transfer', ['institution_code' => $code, 'reason' => 'Owner appointed a new manager'])
                ->assertRedirect('/admin/properties/' . $id);
            $this->assertSame($reason, $this->lastAuditContext('property.transfer')['reason'], $code);
        }
        $this->assertSame($from['institution_id'], $this->props->row($id)['managed_by_institution_id']);
        $this->assertCount(1, $this->props->history($id));
    }

    public function testTransferNeedsAReason(): void
    {
        $from = $this->props->landlord();
        $to = $this->props->landlord();
        $toCode = (string) $this->db->fetchValue('SELECT code FROM institutions WHERE id = ?', [$to['institution_id']]);
        $id = $this->props->property($from['institution_id'], $from['user_id']);

        $this->actingAs($this->admin)->post('/admin/properties/' . $id . '/transfer', ['institution_code' => $toCode, 'reason' => 'short'])
            ->assertRedirect('/admin/properties/' . $id)
            ->follow()
            ->assertSee('Reason for the transfer must be at least 10 characters.');
        $this->assertSame($from['institution_id'], $this->props->row($id)['managed_by_institution_id']);
        $this->assertSame(0, $this->auditCount('property.transfer'));
    }

    public function testUnknownPropertyIsNotFoundForTheAdmin(): void
    {
        $this->actingAs($this->admin)->get('/admin/properties/00000000-0000-4000-8000-000000000000')->assertNotFound();
        $this->post('/admin/properties/00000000-0000-4000-8000-000000000000/endorse')->assertNotFound();
    }
}
