<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use Tests\Support\FeatureTestCase;

/**
 * FR11 / POTVMS.md §5.12 "Tenancy history report — tenant", §5.4 "Tenant can view their own
 * ... tenancy history", TC15: a tenant's printable report lists only their own confirmed
 * tenancies (never another tenant's), with decrypted addresses, and is audited.
 */
final class TenantReportTest extends FeatureTestCase
{
    public function testListsOnlyOwnConfirmedTenancies(): void
    {
        $s = $this->factory->activeTenancyScenario();
        $profile = $s['tenant']['profile_id'];
        $reference = fn (string $id): string => (string) $this->db->fetchValue('SELECT reference FROM tenancies WHERE id = ?', [$id]);
        $ended = $this->factory->tenancy($s['property_id'], $profile, [
            'status' => 'ended', 'start_date' => '2024-01-01', 'end_date' => '2025-05-31', 'moved_out_on' => '2025-05-31',
        ]);
        $awaiting = $this->factory->tenancy($s['property_id'], $profile, ['status' => 'awaiting_tenant_confirmation']);
        $rejected = $this->factory->tenancy($s['property_id'], $profile, ['status' => 'rejected']);
        $someoneElse = $this->factory->activeTenancyScenario();

        $this->actingAs($s['tenant']['user_id'])->get('/tenant/reports/tenancy-history')->assertOk()
            ->assertSee($s['tenant']['tvms_reference'])
            ->assertSee($reference($s['tenancy_id']))
            ->assertSee($reference($ended))
            ->assertSee('31 May 2025')
            ->assertSee('12 Test Avenue, Avondale')
            ->assertSee('Present')
            ->assertSee('Report reference')
            ->assertDontSee($reference($awaiting))
            ->assertDontSee($reference($rejected))
            ->assertDontSee($reference($someoneElse['tenancy_id']))
            ->assertDontSee($someoneElse['tenant']['tvms_reference']);

        $this->assertAudited('report.view', 'success', $profile);
        $context = json_decode((string) $this->auditEntries('report.view')[0]['context'], true);
        $this->assertSame('tenant_tenancy_history', $context['report']);
        $this->assertSame(2, $context['rows']);
    }

    public function testTenantWithoutProfileSeesAnEmptyReport(): void
    {
        $tenant = $this->factory->user('tenant');
        $this->actingAs($tenant)->get('/tenant/reports/tenancy-history')->assertOk()
            ->assertSee('Your identity profile has not been set up yet');
        $this->assertAudited('report.view', 'success');
    }

    public function testTenantWithNoConfirmedTenancies(): void
    {
        $tenant = $this->factory->tenant('pending');
        $this->actingAs($tenant['user_id'])->get('/tenant/reports/tenancy-history')->assertOk()
            ->assertSee('You have no confirmed tenancies yet.');
    }
}
