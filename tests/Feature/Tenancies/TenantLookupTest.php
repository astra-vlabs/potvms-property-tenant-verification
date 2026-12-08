<?php

declare(strict_types=1);

namespace Tests\Feature\Tenancies;

use App\Core\Hasher;
use App\Core\Uuid;
use Tests\Support\FeatureTestCase;
use Tests\Support\TenancyFactory;

/**
 * §5.5 landlord-side tenant lookup before letting, §5.10 rating summary, §1.3 minimum
 * necessary disclosure, TC07 (the search is logged even when nothing matches), TC25 (a
 * national ID with different spacing/case resolves to the same tenant) and §5.13 (purpose
 * and a keyed query digest recorded, never the plaintext query).
 */
final class TenantLookupTest extends FeatureTestCase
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
     * A tenant with a tenancy history at another landlord, rated by that landlord.
     *
     * @return array{tenant: array{user_id: string, profile_id: string, national_id: string, tvms_reference: string},
     *     otherInstitution: string, address: string}
     */
    private function tenantWithHistory(): array
    {
        $tenant = $this->factory->tenant('tenancy_confirmed', [], '71-246810 M 35');
        $other = $this->tenancies->landlord(['address_encrypted' => $this->factory->crypto()->encrypt('99 Secret Close, Borrowdale')]);
        $past = fn (string $status, string $start, ?string $end): string => $this->tenancies->tenancy(
            $other['property_id'],
            $tenant['profile_id'],
            ['status' => $status, 'start_date' => $start, 'end_date' => $end],
        );
        $ended = $past('ended', '2022-01-01', '2022-12-31');
        $terminated = $past('terminated', '2023-01-01', '2023-06-30');
        $past('active', '2024-01-01', null);
        foreach ([[$ended, 4, 'none'], [$terminated, 2, 'disputed']] as [$tenancyId, $score, $dispute]) {
            $this->db->insert('ratings', [
                'id' => Uuid::v4(),
                'tenancy_id' => $tenancyId,
                'landlord_institution_id' => $other['institution_id'],
                'tenant_profile_id' => $tenant['profile_id'],
                'rated_by' => $other['landlord_id'],
                'rent_payment' => $score,
                'property_care' => $score,
                'lease_compliance' => $score,
                'comment' => 'Private comment that must never be shown',
                'dispute_status' => $dispute,
            ]);
        }
        $name = (string) $this->db->fetchValue('SELECT name FROM institutions WHERE id = ?', [$other['institution_id']]);

        return ['tenant' => $tenant, 'otherInstitution' => $name, 'address' => '99 Secret Close, Borrowdale'];
    }

    public function testFormRenders(): void
    {
        $this->actingAs($this->l['landlord_id'])->get('/landlord/tenant-lookup')
            ->assertOk()->assertSee('Look up tenant')->assertSeeRaw('name="_token"');
    }

    public function testLookupByReferenceShowsOnlyTheMinimumFields(): void
    {
        $h = $this->tenantWithHistory();
        $cipher = $this->db->fetchValue('SELECT full_name_encrypted FROM tenant_profiles WHERE id = ?', [$h['tenant']['profile_id']]);
        $name = $this->factory->crypto()->decrypt((string) $cipher);

        $response = $this->actingAs($this->l['landlord_id'])
            ->post('/landlord/tenant-lookup', ['by' => 'reference', 'query' => strtolower($h['tenant']['tvms_reference'])])
            ->assertOk()
            ->assertSee('Tenant found')
            ->assertSee($name)
            ->assertSee($h['tenant']['tvms_reference'])
            ->assertSee('Tenancy confirmed')
            ->assertSeeRaw('<dt>Past tenancies</dt>' . "\n" . '                <dd>2</dd>')
            ->assertSee('Yes')
            ->assertSee('4.0 / 5')
            ->assertSee('1 disputed')
            ->assertDontSee($h['address'])
            ->assertDontSee($h['otherInstitution'])
            ->assertDontSee('Private comment')
            ->assertDontSee($h['tenant']['national_id'])
            ->assertDontSee($h['tenant']['profile_id']);
        $this->assertMatchesRegularExpression('/LK-[A-Z2-9]{4}-[A-Z2-9]{4}/', $response->body());

        $entry = $this->auditEntries('lookup.landlord.search')[0];
        $this->assertSame('success', $entry['outcome']);
        $this->assertSame('tenant_vetting', $entry['purpose']);
        $this->assertSame($h['tenant']['profile_id'], $entry['subject_id']);
        $this->assertSame($this->factory->hasher()->digest(['by' => 'reference', 'query' => $h['tenant']['tvms_reference']]), $entry['query_digest']);
        $this->assertStringNotContainsString($h['tenant']['tvms_reference'], (string) $entry['context']);
    }

    public function testLookupByNationalIdIgnoresSpacingAndCase(): void
    {
        $h = $this->tenantWithHistory();
        $this->actingAs($this->l['landlord_id']);

        foreach (['71-246810 M 35', '71246810m35', ' 71 246810-M-35 '] as $variant) {
            $this->post('/landlord/tenant-lookup', ['by' => 'national_id', 'query' => $variant])
                ->assertOk()
                ->assertSee($h['tenant']['tvms_reference']);
        }
        $entries = $this->auditEntries('lookup.landlord.search');
        $this->assertCount(3, $entries);
        $this->assertCount(1, array_unique(array_column($entries, 'query_digest')));
        $this->assertNotSame($this->factory->hasher()->lookup('71-246810 M 35', Hasher::KIND_NATIONAL_ID), $entries[0]['query_digest']);
        foreach ($entries as $entry) {
            $this->assertStringNotContainsString('246810', (string) $entry['context'] . (string) $entry['query_digest']);
        }
    }

    public function testNoMatchIsStillAudited(): void
    {
        $this->actingAs($this->l['landlord_id'])
            ->post('/landlord/tenant-lookup', ['by' => 'national_id', 'query' => '12-345678 X 90'])
            ->assertOk()
            ->assertSee('No matching tenant');

        $this->assertAudited('lookup.landlord.search', 'no_match');
        $entry = $this->auditEntries('lookup.landlord.search')[0];
        $this->assertNull($entry['subject_id']);
        $this->assertSame('tenant_vetting', $entry['purpose']);
        $this->assertNotNull($entry['query_digest']);
    }

    /**
     * A national ID resolves only to a profile whose identity an administrator has checked:
     * an unconfirmed OR email-confirmed-but-unchecked self-registration (which may have typed
     * someone else's number) is answered like an unknown number (registration oracle
     * [Blueprint decision, RegistrationService]).
     */
    public function testAnUncheckedSelfRegistrationIsNotFoundByNationalId(): void
    {
        $registrant = $this->factory->tenant('pending', [], '72-246810 M 35');
        $this->db->run("UPDATE users SET status = 'pending', email_verified_at = NULL WHERE id = ?", [$registrant['user_id']]);
        $lookup = fn () => $this->actingAs($this->l['landlord_id'])
            ->post('/landlord/tenant-lookup', ['by' => 'national_id', 'query' => '72-246810 M 35'])
            ->assertOk();

        $lookup()->assertSee('No matching tenant')->assertDontSee($registrant['tvms_reference']);
        $this->assertAudited('lookup.landlord.search', 'no_match');

        // Email confirmed but identity not yet checked: still nobody.
        $this->db->run("UPDATE users SET status = 'active', email_verified_at = NOW() WHERE id = ?", [$registrant['user_id']]);
        $lookup()->assertSee('No matching tenant')->assertDontSee($registrant['tvms_reference']);

        // Once an administrator has checked the identity, the lookup finds the tenant.
        $this->db->run("UPDATE tenant_profiles SET trust_tier = 'identity_checked' WHERE id = ?", [$registrant['profile_id']]);
        $lookup()->assertSee($registrant['tvms_reference']);
    }

    public function testTenantWithNoHistoryOrRatings(): void
    {
        $tenant = $this->factory->tenant('pending');

        $this->actingAs($this->l['landlord_id'])
            ->post('/landlord/tenant-lookup', ['by' => 'reference', 'query' => $tenant['tvms_reference']])
            ->assertOk()
            ->assertSee('No ratings within the retention period')
            ->assertSeeRaw('<dd>No</dd>');
    }

    public function testQueryIsRequired(): void
    {
        $this->actingAs($this->l['landlord_id'])
            ->post('/landlord/tenant-lookup', ['by' => 'reference', 'query' => ''])
            ->assertRedirect('/landlord/tenant-lookup');
        $this->post('/landlord/tenant-lookup', ['by' => 'passport', 'query' => 'AB123456'])->assertRedirect('/landlord/tenant-lookup');
        $this->assertSame(0, $this->auditCount('lookup.landlord.search'));
    }
}
