<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Services\Dashboards\LandlordPropertyName;
use Tests\Support\FeatureTestCase;
use Tests\Support\ReportsFactory;

/**
 * FR11 / POTVMS.md §5.12 "Property occupancy report — landlord" and "Tenancy history report —
 * landlord"; §4.2 "A landlord can manage only properties their own institution manages";
 * TC15: another institution's tenancy or property is a 403 (audited as security.access_denied).
 */
final class LandlordReportsTest extends FeatureTestCase
{
    private ReportsFactory $reports;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reports = new ReportsFactory($this->factory);
    }

    private function reference(string $tenancyId): string
    {
        return (string) $this->db->fetchValue('SELECT reference FROM tenancies WHERE id = ?', [$tenancyId]);
    }

    private function stand(string $propertyId): string
    {
        return (string) $this->db->fetchValue('SELECT stand_number FROM properties WHERE id = ?', [$propertyId]);
    }

    /** The stand as the occupancy report names a property ("Stand 1A2B…", not the registry capitals). */
    private function propertyName(string $propertyId): string
    {
        return LandlordPropertyName::display($this->stand($propertyId));
    }

    public function testOccupancyShowsEachPropertyAndUnitOfOwnInstitution(): void
    {
        $s = $this->factory->activeTenancyScenario();
        $this->db->run("UPDATE tenancies SET start_date = '2025-06-01' WHERE id = ?", [$s['tenancy_id']]);
        $multi = $this->factory->property($s['institution_id'], $s['landlord_id'], ['occupancy_type' => 'multi']);
        $flat1 = $this->reports->unit($multi, 'Flat 1', $s['landlord_id']);
        $flat2 = $this->reports->unit($multi, 'Flat 2', $s['landlord_id']);
        $tenant2 = $this->factory->tenant();
        $flat1Tenancy = $this->factory->tenancy($multi, $tenant2['profile_id'], ['unit_id' => $flat1, 'start_date' => '2026-02-01']);
        $invite = $this->factory->tenancy($multi, $tenant2['profile_id'], ['unit_id' => $flat2, 'status' => 'awaiting_tenant_confirmation']);
        $vacant = $this->factory->property($s['institution_id'], $s['landlord_id']);
        $other = $this->factory->activeTenancyScenario();

        $response = $this->actingAs($s['landlord_id'])->get('/landlord/reports/occupancy')->assertOk()
            ->assertSee($this->propertyName($s['property_id']))
            ->assertSee($this->reference($s['tenancy_id']))
            ->assertSee('1 Jun 2025')
            ->assertSee('12 Test Avenue, Avondale')
            ->assertSee('Flat 1')
            ->assertSee('Flat 2')
            ->assertSee($this->reference($flat1Tenancy))
            ->assertSee('1 awaiting tenant')
            ->assertSee($this->propertyName($vacant))
            ->assertDontSee($this->reference($invite))
            ->assertDontSee($this->propertyName($other['property_id']))
            ->assertDontSee($this->stand($other['property_id']))
            ->assertDontSee($this->reference($other['tenancy_id']));
        // 4 spaces: the single property, Flat 1, Flat 2 and the vacant property; 2 occupied.
        $response->assertSeeRaw('<span>Properties</span></div><div class="stat-value"><data value="3">3</data></div>')
            ->assertSeeRaw('<span>Occupied spaces</span></div><div class="stat-value"><data value="2">2</data></div>')
            ->assertSeeRaw('<span>Vacant spaces</span></div><div class="stat-value"><data value="2">2</data></div>')
            ->assertSeeRaw('<data value="50">50</data><span class="ws-rpt-figure-unit">%</span>')
            ->assertSee('2 spaces of 4 across 3 properties are occupied; 2 are vacant.');

        $this->assertAudited('report.view', 'success', $s['institution_id']);
        $this->assertStringContainsString('"report":"occupancy"', (string) $this->auditEntries('report.view')[0]['context']);
    }

    public function testOccupancyDoesNotIdentifyTenanciesCreatedByAPreviousManager(): void
    {
        $s = $this->factory->activeTenancyScenario();
        $previous = $this->factory->institution();
        $this->db->run('UPDATE tenancies SET landlord_institution_id = ? WHERE id = ?', [$previous, $s['tenancy_id']]);

        $this->actingAs($s['landlord_id'])->get('/landlord/reports/occupancy')->assertOk()
            ->assertSee('Created by a previous manager')
            ->assertDontSee($this->reference($s['tenancy_id']));
        $this->get('/landlord/reports/tenancy-history', ['tenancy' => $this->reference($s['tenancy_id'])])->assertForbidden();
    }

    public function testTenancyHistoryByReferenceShowsTheTimeline(): void
    {
        $s = $this->factory->activeTenancyScenario();
        $this->reports->statusChange($s['tenancy_id'], null, 'awaiting_tenant_confirmation', $s['landlord_id'], 'Invitation sent');
        $this->reports->statusChange($s['tenancy_id'], 'awaiting_tenant_confirmation', 'active', $s['tenant']['user_id']);
        $name = $this->factory->crypto()->decrypt((string) $this->db->fetchValue(
            'SELECT full_name_encrypted FROM tenant_profiles WHERE id = ?',
            [$s['tenant']['profile_id']],
        ));
        $reference = $this->reference($s['tenancy_id']);

        $this->actingAs($s['landlord_id'])->get('/landlord/reports/tenancy-history', ['tenancy' => strtolower($reference)])->assertOk()
            ->assertSee($reference)
            ->assertSee($name)
            ->assertSee($s['tenant']['tvms_reference'])
            ->assertSee('Invitation sent')
            ->assertSee('Awaiting tenant confirmation → Active')
            ->assertSee('Report reference');

        $this->assertAudited('report.view', 'success', $s['tenancy_id']);
    }

    public function testAnotherInstitutionsTenancyIsForbiddenAndAudited(): void
    {
        $mine = $this->factory->activeTenancyScenario();
        $other = $this->factory->activeTenancyScenario();

        $this->actingAs($mine['landlord_id'])
            ->get('/landlord/reports/tenancy-history', ['tenancy' => $this->reference($other['tenancy_id'])])
            ->assertForbidden();
        $this->get('/landlord/reports/tenancy-history', ['property' => $this->stand($other['property_id'])])->assertForbidden();

        $this->assertSame(2, $this->auditCount('security.access_denied'));
        $this->assertSame(0, $this->auditCount('report.view'));
    }

    public function testUnknownReferenceRedirectsWithAMessageAndIsAuditedAsNoMatch(): void
    {
        $landlord = $this->factory->user('landlord');
        $this->actingAs($landlord)->get('/landlord/reports/tenancy-history', ['tenancy' => 'TN-NONE-XIST'])
            ->assertRedirect('/landlord/reports/tenancy-history')
            ->follow()->assertSee('No tenancy was found with that reference.');
        $this->get('/landlord/reports/tenancy-history', ['property' => 'stand 0 nowhere'])
            ->assertRedirect('/landlord/reports/tenancy-history')
            ->follow()->assertSee('No property was found with that stand number.');

        $this->assertAudited('report.view', 'no_match');
        $entry = $this->auditEntries('report.view')[0];
        $this->assertStringNotContainsString('TN-NONE-XIST', (string) $entry['context']);
        $this->get('/landlord/reports/tenancy-history', ['tenancy' => 'not a reference!'])->assertRedirect('/landlord/reports/tenancy-history');
    }

    public function testPropertyHistoryListsOnlyTenanciesOfOwnInstitution(): void
    {
        $s = $this->factory->activeTenancyScenario();
        $past = $this->factory->tenancy($s['property_id'], $s['tenant']['profile_id'], [
            'status' => 'ended', 'start_date' => '2023-01-01', 'end_date' => '2023-12-31',
        ]);
        $foreign = $this->factory->tenancy($s['property_id'], $s['tenant']['profile_id'], [
            'status' => 'ended', 'start_date' => '2020-01-01', 'end_date' => '2020-12-31',
            'landlord_institution_id' => $this->factory->institution(),
        ]);

        $this->actingAs($s['landlord_id'])->get('/landlord/reports/tenancy-history', ['property' => strtolower($this->stand($s['property_id']))])
            ->assertOk()
            ->assertSee($this->reference($s['tenancy_id']))
            ->assertSee($this->reference($past))
            ->assertSee('31 Dec 2023')
            ->assertDontSee($this->reference($foreign));
        $this->assertAudited('report.view', 'success', $s['property_id']);
    }

    public function testPickerListsOwnPropertiesOnly(): void
    {
        $mine = $this->factory->activeTenancyScenario();
        $other = $this->factory->activeTenancyScenario();
        $this->actingAs($mine['landlord_id'])->get('/landlord/reports/tenancy-history')->assertOk()
            ->assertSee($this->stand($mine['property_id']))
            ->assertDontSee($this->stand($other['property_id']));
        $this->get('/landlord/reports')->assertOk()->assertSee('Property occupancy');
    }
}
