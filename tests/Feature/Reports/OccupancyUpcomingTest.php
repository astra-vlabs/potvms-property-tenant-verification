<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use Tests\Support\FeatureTestCase;

/**
 * §5.12 property occupancy report: a confirmed tenancy whose start date is still in the future
 * is "upcoming", not current occupancy (same rule as certificates, Level 2 and ZRP residence).
 */
final class OccupancyUpcomingTest extends FeatureTestCase
{
    public function testFutureStartTenancyIsUpcomingNotOccupied(): void
    {
        $s = $this->factory->activeTenancyScenario();
        $startsOn = date('Y-m-d', strtotime('+30 days'));
        $this->db->run('UPDATE tenancies SET start_date = ? WHERE id = ?', [$startsOn, $s['tenancy_id']]);

        $body = $this->actingAs($s['landlord_id'])->get('/landlord/reports/occupancy')->assertOk()->body();

        $this->assertStringContainsString('Vacant', $body);
        $this->assertStringNotContainsString('>Occupied<', $body);
        $this->assertStringContainsString('Starts ' . e(format_date($startsOn)), $body);
    }

    public function testStartedTenancyIsOccupied(): void
    {
        $s = $this->factory->activeTenancyScenario();
        $body = $this->actingAs($s['landlord_id'])->get('/landlord/reports/occupancy')->assertOk()->body();
        $this->assertStringContainsString('>Occupied<', $body);
    }

    public function testTenantHistoryShowsPresentOnlyOnceStarted(): void
    {
        $s = $this->factory->activeTenancyScenario();
        $this->actingAs($s['tenant']['user_id'])->get('/tenant/reports/tenancy-history')->assertOk()->assertSee('Present');

        $this->db->run('UPDATE tenancies SET start_date = ? WHERE id = ?', [date('Y-m-d', strtotime('+10 days')), $s['tenancy_id']]);
        $this->actingAs($s['tenant']['user_id'])->get('/tenant/reports/tenancy-history')->assertOk()->assertDontSee('Present');
    }
}
