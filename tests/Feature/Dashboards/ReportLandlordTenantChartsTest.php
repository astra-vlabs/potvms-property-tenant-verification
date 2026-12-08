<?php

declare(strict_types=1);

namespace Tests\Feature\Dashboards;

use Tests\Support\FeatureTestCase;
use Tests\Support\ReportsFactory;

/**
 * FR11 / POTVMS.md §5.12, §12.3: the landlord occupancy and tenancy-history reports and the
 * tenant's tenancy history as analytics pages. The portfolio figure, the per-property meters and
 * the milestone rails are built from the same scoped rows as the tables: the landlord's own
 * institution only, the tenant's own confirmed tenancies only. "Current" means started: a
 * confirmed tenancy with a future start is upcoming, never occupied or present.
 */
final class ReportLandlordTenantChartsTest extends FeatureTestCase
{
    private ReportsFactory $reports;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reports = new ReportsFactory($this->factory);
    }

    public function testOccupancyMetersAndPortfolioFigureCountOnlyOwnStartedTenancies(): void
    {
        $s = $this->factory->activeTenancyScenario();
        $multi = $this->factory->property($s['institution_id'], $s['landlord_id'], ['occupancy_type' => 'multi', 'city' => 'Bulawayo']);
        $flat1 = $this->reports->unit($multi, 'Flat 1', $s['landlord_id']);
        $this->reports->unit($multi, 'Flat 2', $s['landlord_id']);
        $tenant = $this->factory->tenant('tenancy_confirmed');
        // Confirmed but starting next month: upcoming, not occupied.
        $this->factory->tenancy($multi, $tenant['profile_id'], ['unit_id' => $flat1, 'start_date' => date('Y-m-d', strtotime('+20 days'))]);
        $other = $this->factory->activeTenancyScenario();

        $body = $this->actingAs($s['landlord_id'])->get('/landlord/reports/occupancy')->assertOk()
            ->assertSeeRaw('class="focus-panel')
            ->assertSeeRaw('<data value="33">33</data><span class="ws-rpt-figure-unit">%</span>')
            ->assertSee('1 space of 3 across 2 properties is occupied; 2 are vacant. 1 confirmed tenancy starts later.')
            // Takeaway titles: where the vacant spaces are, and how many properties have room.
            ->assertSee('All 2 vacant spaces are in Bulawayo')
            ->assertSee('1 of 2 properties has space to let')
            ->assertDontSee($this->stand($other['property_id']))
            ->body();

        // One meter per own property: the single property is full, the multi property has 0 of 2 occupied.
        $this->assertSame(2, substr_count($body, 'role="meter"'));
        $this->assertStringContainsString('aria-valuenow="1" aria-valuetext="100%, 1 of 1"', $body);
        $this->assertStringContainsString('aria-valuenow="0" aria-valuetext="0%, 0 of 2"', $body);
        // Below ten spaces the meter states counts ("0 of 2 spaces"), not a percentage.
        $this->assertStringContainsString('<span class="chart-meter-value">0 of 2 spaces</span>', $body);
        $this->assertStringContainsString('<span class="chart-meter-value">1 of 1 space</span>', $body);
        $this->assertStringContainsString('<span>Bulawayo · 1 starting later</span>', $body);
    }

    public function testTenancyHistoryShowsMilestoneRails(): void
    {
        $s = $this->factory->activeTenancyScenario();
        $this->reports->statusChange($s['tenancy_id'], null, 'awaiting_tenant_confirmation', $s['landlord_id'], 'Invitation sent');
        $this->reports->statusChange($s['tenancy_id'], 'awaiting_tenant_confirmation', 'active', $s['tenant']['user_id'], 'Confirmed');
        $reference = (string) $this->factory->db->fetchValue('SELECT reference FROM tenancies WHERE id = ?', [$s['tenancy_id']]);

        $this->actingAs($s['landlord_id'])->get('/landlord/reports/tenancy-history', ['tenancy' => $reference])->assertOk()
            ->assertSeeRaw('class="record-hero is-valid"')
            ->assertSeeRaw('<ol class="timeline-rail ws-rpt-rail"')
            ->assertSeeRaw('<li class="is-done"><span class="rail-label">Invitation sent</span>')
            ->assertSeeRaw('<li class="is-current" aria-current="step"><span class="rail-label">Confirmed by tenant</span>');

        $stand = $this->stand($s['property_id']);
        $body = $this->get('/landlord/reports/tenancy-history', ['property' => $stand])->assertOk()
            ->assertSee('Who lived here, and when')
            ->assertSeeRaw('<span class="rail-label">Living here now</span>')
            ->body();
        $this->assertSame(1, substr_count($body, '<ol class="timeline-rail'));
    }

    public function testTenantRailListsOwnResidencesAndKeepsUpcomingOutOfThePresent(): void
    {
        $s = $this->factory->activeTenancyScenario();
        $ended = $this->factory->tenancy($s['property_id'], $s['tenant']['profile_id'], [
            'status' => 'ended',
            'start_date' => '2023-06-01',
            'end_date' => '2023-12-31',
            'confirmed_at' => '2023-05-20 10:00:00',
            'ended_at' => '2024-01-02 10:00:00',
        ]);
        $someoneElse = $this->factory->activeTenancyScenario();

        $body = $this->actingAs($s['tenant']['user_id'])->get('/tenant/reports/tenancy-history')->assertOk()
            ->assertSee('Where you have lived')
            ->assertSee('2 confirmed tenancies since 1 Jun 2023.')
            ->assertSee('1 Jun 2023 – 31 Dec 2023')
            ->assertSee('Since ' . format_date(date('Y-m-d', strtotime('-30 days'))))
            ->assertDontSee($someoneElse['tenant']['tvms_reference'])
            ->body();
        $this->assertSame(2, substr_count($body, '<span class="rail-label">'));
        $this->assertStringContainsString('<li class="is-done"><span class="rail-label">Avondale, Harare</span>', $body);
        $this->assertStringContainsString('<li class="is-current" aria-current="step"><span class="rail-label">Avondale, Harare</span>', $body);
        $this->assertNotSame('', $ended);

        // A confirmed tenancy that starts later is upcoming: "Moves in", an Upcoming badge, never "Present".
        $future = $this->factory->activeTenancyScenario();
        $this->factory->db->run('UPDATE tenancies SET start_date = ? WHERE id = ?', [date('Y-m-d', strtotime('+10 days')), $future['tenancy_id']]);
        $this->actingAs($future['tenant']['user_id'])->get('/tenant/reports/tenancy-history')->assertOk()
            ->assertSee('Moves in ' . format_date(date('Y-m-d', strtotime('+10 days'))))
            ->assertSeeRaw('<span class="badge badge-info">Upcoming</span>')
            ->assertDontSee('Present')
            ->assertDontSee('aria-current="step"');
    }

    public function testTenantWithoutTenanciesGetsACompactEmptyState(): void
    {
        $tenant = $this->factory->tenant('identity_checked');
        $this->actingAs($tenant['user_id'])->get('/tenant/reports/tenancy-history')->assertOk()
            ->assertSee('You have no confirmed tenancies yet.')
            ->assertSeeRaw('empty-state-compact')
            ->assertDontSee('timeline-rail');
    }

    private function stand(string $propertyId): string
    {
        return (string) $this->factory->db->fetchValue('SELECT stand_number FROM properties WHERE id = ?', [$propertyId]);
    }
}
