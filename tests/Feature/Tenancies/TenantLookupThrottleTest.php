<?php

declare(strict_types=1);

namespace Tests\Feature\Tenancies;

use Tests\Support\FeatureTestCase;
use Tests\Support\TenancyFactory;

/**
 * Review finding [MEDIUM] "Tenant lookup is an unthrottled national-ID → identity oracle"
 * (§12.3 fishing through records, §5.13 audit): every landlord tenant lookup counts against
 * the `lookup` bucket (30 an hour per landlord user and IP) and the `lookup_ip` bucket (60 an
 * hour per IP); once used up the request is refused with 429 before anything is searched,
 * and the refusal is audited as security.throttled naming the bucket. Creating a tenancy for
 * a tenant identified by national ID reveals the matched name too, so it counts against the
 * same buckets and is refused with 429 when they are used up.
 */
final class TenantLookupThrottleTest extends FeatureTestCase
{
    private TenancyFactory $tenancies;

    /** @var array{landlord_id: string, institution_id: string, property_id: string} */
    private array $l;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenancies = new TenancyFactory($this->factory);
        $this->l = $this->tenancies->landlord();
    }

    /**
     * Run $count lookups as the current user, each answered normally.
     */
    private function lookups(int $count, string $nationalId = '12-345678 X 90'): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->post('/landlord/tenant-lookup', ['by' => 'national_id', 'query' => $nationalId])->assertOk();
        }
    }

    /**
     * @return list<string> the bucket named by each security.throttled entry of this test
     */
    private function throttledBuckets(): array
    {
        return array_map(
            static fn (array $entry): string => (string) (json_decode((string) $entry['context'], true)['bucket'] ?? ''),
            $this->auditEntries('security.throttled'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function form(string $identifyBy, string $identifier): array
    {
        return [
            'property_id' => $this->l['property_id'],
            'unit_id' => '',
            'identify_by' => $identifyBy,
            'tenant_identifier' => $identifier,
            'start_date' => date('Y-m-d', strtotime('+7 days')),
            'end_date' => '',
            'intent' => 'draft',
        ];
    }

    public function testLookupIsRefusedAfterThirtyAnHourAndAudited(): void
    {
        $tenant = $this->factory->tenant('identity_checked', [], '71-246810 M 35');
        $this->actingAs($this->l['landlord_id']);

        $this->lookups(29);
        $this->post('/landlord/tenant-lookup', ['by' => 'national_id', 'query' => $tenant['national_id']])
            ->assertOk()->assertSee($tenant['tvms_reference']);
        $this->assertAudited('tenancy.tenant_lookup_lockout', 'denied', $this->l['landlord_id']);

        $this->post('/landlord/tenant-lookup', ['by' => 'national_id', 'query' => $tenant['national_id']])
            ->assertStatus(429)
            ->assertSee('Too many tenant lookups')
            ->assertDontSee($tenant['tvms_reference']);
        $this->post('/landlord/tenant-lookup', ['by' => 'reference', 'query' => $tenant['tvms_reference']])
            ->assertStatus(429);

        $this->assertSame(30, $this->auditCount('lookup.landlord.search'));
        $this->assertAudited('security.throttled', 'denied');
        $this->assertSame(['lookup', 'lookup'], $this->throttledBuckets());
    }

    public function testAnotherLandlordIsUnaffected(): void
    {
        $other = $this->tenancies->landlord();
        $tenant = $this->factory->tenant();
        $this->actingAs($this->l['landlord_id']);
        $this->lookups(30);
        $this->post('/landlord/tenant-lookup', ['by' => 'reference', 'query' => $tenant['tvms_reference']])->assertStatus(429);

        $this->actingAs($other['landlord_id'])
            ->post('/landlord/tenant-lookup', ['by' => 'reference', 'query' => $tenant['tvms_reference']])
            ->assertOk()
            ->assertSee('Tenant found');
        $this->assertSame(31, $this->auditCount('lookup.landlord.search'));
    }

    public function testManyLandlordsFromOneAddressShareTheIpBucket(): void
    {
        $second = $this->tenancies->landlord();
        $third = $this->tenancies->landlord();
        $this->actingAs($this->l['landlord_id']);
        $this->lookups(30);
        $this->actingAs($second['landlord_id']);
        $this->lookups(30);

        $this->actingAs($third['landlord_id'])
            ->post('/landlord/tenant-lookup', ['by' => 'national_id', 'query' => '12-345678 X 90'])
            ->assertStatus(429);
        $this->assertSame(['lookup_ip'], $this->throttledBuckets());

        $this->ip = '198.51.100.7';
        $this->post('/landlord/tenant-lookup', ['by' => 'national_id', 'query' => '12-345678 X 90'])->assertOk();
    }

    public function testCreatingATenancyByNationalIdCountsAsALookup(): void
    {
        $tenant = $this->factory->tenant('identity_checked', [], '42-555666 K 17');
        $this->actingAs($this->l['landlord_id']);
        $this->lookups(29);

        $this->post('/landlord/tenancies', $this->form('national_id', $tenant['national_id']))->assertRedirect();
        $this->assertSame($tenant['profile_id'], $this->tenancies->latestOn($this->l['property_id'])['tenant_profile_id']);
        $this->assertAudited('tenancy.tenant_lookup_lockout', 'denied', $this->l['landlord_id']);

        // The allowance is used up: lookups and national-ID creations are refused alike.
        $this->post('/landlord/tenant-lookup', ['by' => 'national_id', 'query' => $tenant['national_id']])->assertStatus(429);
        $second = $this->factory->property($this->l['institution_id'], $this->l['landlord_id']);
        $this->post('/landlord/tenancies', ['property_id' => $second] + $this->form('national_id', $tenant['national_id']))
            ->assertStatus(429)
            ->assertDontSee('Test Tenant');
        $this->assertSame([], $this->tenancies->latestOn($second));
        $this->assertSame(1, $this->auditCount('tenancy.create'));
        $this->assertSame(['lookup', 'lookup'], $this->throttledBuckets());

        // A POTVMS reference is not a national-ID lookup and still works.
        $this->post('/landlord/tenancies', ['property_id' => $second] + $this->form('reference', $tenant['tvms_reference']))
            ->assertRedirect();
        $this->assertSame($tenant['profile_id'], $this->tenancies->latestOn($second)['tenant_profile_id']);
    }

    public function testFailedCreationDoesNotUseTheAllowance(): void
    {
        $this->actingAs($this->l['landlord_id'])->get('/landlord/tenancies/new');
        for ($i = 0; $i < 31; $i++) {
            // A malformed national ID is rejected before any identity is resolved.
            $this->post('/landlord/tenancies', $this->form('national_id', 'not-an-id'))->assertRedirect('/landlord/tenancies/new');
        }

        $this->post('/landlord/tenant-lookup', ['by' => 'national_id', 'query' => '12-345678 X 90'])->assertOk();
        $this->assertSame(0, $this->auditCount('security.throttled'));
    }
}
