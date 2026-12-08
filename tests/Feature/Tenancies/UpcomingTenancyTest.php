<?php

declare(strict_types=1);

namespace Tests\Feature\Tenancies;

use Tests\Support\FeatureTestCase;
use Tests\Support\TenancyFactory;

/**
 * Review finding [LOW] "current tenancy" computations: a confirmed (active) tenancy whose
 * start date is still in the future is upcoming, not current. The landlord tenant lookup
 * does not report such a tenant as "currently in a tenancy", the landlord tenant list and
 * the tenant dashboard label it "Starts <date>" and do not count it as current (§5.5 "a
 * tenancy only counts ... once it is active", §5.10 lookup minimum disclosure).
 */
final class UpcomingTenancyTest extends FeatureTestCase
{
    private TenancyFactory $tenancies;

    /** @var array{landlord_id: string, institution_id: string, property_id: string} */
    private array $l;

    private string $start;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenancies = new TenancyFactory($this->factory);
        $this->l = $this->tenancies->landlord();
        $this->start = date('Y-m-d', strtotime('+10 days'));
    }

    public function testLookupDoesNotCountAnUpcomingTenancyAsCurrent(): void
    {
        $tenant = $this->factory->tenant();
        $this->tenancies->tenancy($this->l['property_id'], $tenant['profile_id'], ['start_date' => $this->start]);
        $looker = $this->tenancies->landlord();

        $this->actingAs($looker['landlord_id'])
            ->post('/landlord/tenant-lookup', ['by' => 'reference', 'query' => $tenant['tvms_reference']])
            ->assertOk()
            ->assertSee('Tenant found')
            ->assertSeeRaw('<dt>Currently in a tenancy</dt>' . "\n" . '                <dd>No')
            ->assertSee('Starts ' . format_date($this->start));

        // Once the tenancy has begun the tenant is currently housed.
        $this->db->run('UPDATE tenancies SET start_date = CURDATE() WHERE tenant_profile_id = ?', [$tenant['profile_id']]);
        $this->post('/landlord/tenant-lookup', ['by' => 'reference', 'query' => $tenant['tvms_reference']])
            ->assertOk()
            ->assertSeeRaw('<dd>Yes</dd>')
            ->assertDontSee('Starts ');
    }

    public function testLandlordTenantListLabelsAnUpcomingTenancy(): void
    {
        $living = $this->factory->tenant();
        $moving = $this->factory->tenant();
        $second = $this->factory->property($this->l['institution_id'], $this->l['landlord_id']);
        $this->tenancies->tenancy($this->l['property_id'], $living['profile_id'], ['start_date' => '2025-06-01']);
        $this->tenancies->tenancy($second, $moving['profile_id'], ['start_date' => $this->start]);

        $this->actingAs($this->l['landlord_id'])->get('/landlord/tenants')
            ->assertOk()
            ->assertSee($living['tvms_reference'])
            ->assertSee('1 Jun 2025')
            ->assertSee($moving['tvms_reference'])
            ->assertSee('Starts ' . format_date($this->start))
            ->assertSee('1 current tenant; 1 upcoming');
        $context = json_decode((string) $this->auditEntries('tenancy.tenant_list')[0]['context'], true);
        $this->assertSame(['count' => 2, 'upcoming' => 1], $context);
    }

    public function testTenantDashboardShowsAnUpcomingTenancySeparately(): void
    {
        $tenant = $this->factory->tenant('tenancy_confirmed');
        $second = $this->factory->property($this->l['institution_id'], $this->l['landlord_id']);
        $current = $this->tenancies->tenancy($this->l['property_id'], $tenant['profile_id'], ['start_date' => '2025-06-01']);
        $upcoming = $this->tenancies->tenancy($second, $tenant['profile_id'], ['start_date' => $this->start]);

        $body = $this->actingAs($tenant['user_id'])->get('/tenant')
            ->assertOk()
            ->assertSee($this->tenancies->row($current)['reference'])
            ->assertSee('Moving in soon')
            ->assertSee($this->tenancies->row($upcoming)['reference'])
            ->assertSee('Starts ' . format_date($this->start))
            ->body();
        $this->assertLessThan(
            strpos($body, 'Moving in soon'),
            strpos($body, (string) $this->tenancies->row($current)['reference']),
        );
        $this->assertGreaterThan(
            strpos($body, 'Moving in soon'),
            strpos($body, (string) $this->tenancies->row($upcoming)['reference']),
        );
        $this->assertStringContainsString('<span><strong>1</strong> current</span>', $body);
        $this->assertStringContainsString('<span><strong>1</strong> upcoming</span>', $body);
        $context = json_decode((string) $this->auditEntries('tenancy.dashboard')[0]['context'], true);
        $this->assertSame([1, 1], [$context['current'], $context['upcoming']]);
    }

    public function testTenantWhoseOnlyTenancyHasNotBegunHasNoCurrentTenancy(): void
    {
        $tenant = $this->factory->tenant('tenancy_confirmed');
        $this->tenancies->tenancy($this->l['property_id'], $tenant['profile_id'], ['start_date' => $this->start]);

        $this->actingAs($tenant['user_id'])->get('/tenant')
            ->assertOk()
            ->assertSee('No current tenancy yet')
            ->assertSee('Starts ' . format_date($this->start))
            ->assertSeeRaw('<span><strong>0</strong> current</span>')
            ->assertSeeRaw('<span><strong>1</strong> upcoming</span>');
    }
}
