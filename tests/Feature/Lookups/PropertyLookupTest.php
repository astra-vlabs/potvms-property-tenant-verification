<?php

declare(strict_types=1);

namespace Tests\Feature\Lookups;

use Tests\Support\FeatureTestCase;
use Tests\Support\LookupsFactory;

/**
 * TC65 ZIMRA property / landlord lookup: property-level history only, never a tenant or a household.
 * TC66 Council property lookup: its jurisdiction city only (a stand elsewhere reads like an unknown one), no names.
 * (new-upgrade/LOOKUPS-PLAN.md; TC15 allowed and denied roles.)
 */
final class PropertyLookupTest extends FeatureTestCase
{
    private LookupsFactory $lookups;

    /** @var array<string, mixed> */
    private array $person;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lookups = new LookupsFactory($this->factory);
        $this->person = $this->lookups->person();
    }

    private function zimra(): string
    {
        return $this->factory->user('institution.verifier', ['institution_id' => $this->factory->institution('zimra', 'confirmation')]);
    }

    private function council(?string $city = 'Harare'): string
    {
        $institution = $this->factory->institution('council', 'validity', ['jurisdiction_city' => $city]);

        return $this->factory->user('institution.endorser', ['institution_id' => $institution]);
    }

    /**
     * Everything that would identify a tenant or a household member.
     */
    private function assertNoPersonalData(\Tests\Support\TestResponse $response): void
    {
        $tenantName = $this->factory->crypto()->decrypt((string) $this->db->fetchValue(
            'SELECT full_name_encrypted FROM tenant_profiles WHERE id = ?',
            [$this->person['tenant']['profile_id']],
        ));
        $response->assertDontSee($tenantName)
            ->assertDontSee($this->person['tenant']['tvms_reference'])
            ->assertDontSee($this->person['tenant']['national_id'])
            ->assertDontSee(LookupsFactory::SPOUSE)
            ->assertDontSee(LookupsFactory::CHILD)
            ->assertDontSee(LookupsFactory::CURRENT_ADDRESS)
            ->assertDontSee('Msasa');
    }

    public function testTc65ZimraSeesThePropertysRentalHistoryOnly(): void
    {
        $user = $this->zimra();
        $this->actingAs($user)->get('/institution/lookup')->assertOk()->assertSee('Property and landlord lookup')->assertSee('Gate: tax purpose');
        $response = $this->post('/institution/lookup', [
            'by' => 'stand_number',
            'query' => strtolower($this->person['current_stand']),
            'purpose_code' => 'presumptive_rental_tax',
        ])->assertOk()
            ->assertSee('Lettings per year')
            ->assertSee('Managed by ' . LookupsFactory::CURRENT_LANDLORD)
            ->assertSee('Let under a confirmed tenancy')
            ->assertSee('Avondale');
        $this->assertNoPersonalData($response);
        $response->assertDontSee('Households over time');
        $this->assertAudited('lookup.zimra.search', 'success', $this->person['current_property']);
        $entry = $this->auditEntries('lookup.zimra.search')[0];
        $this->assertSame('presumptive_rental_tax', $entry['purpose']);
        $this->assertStringNotContainsString('AVONDALE', (string) $entry['context']);
    }

    public function testTc65ZimraSeesALandlordsPortfolioWithoutTenants(): void
    {
        $code = (string) $this->db->fetchValue('SELECT code FROM institutions WHERE id = ?', [$this->person['current_institution']]);
        $response = $this->actingAs($this->zimra())->post('/institution/lookup', [
            'by' => 'landlord_entity',
            'query' => $code,
            'purpose_code' => 'rental_income_audit',
        ])->assertOk()
            ->assertSee(LookupsFactory::CURRENT_LANDLORD)
            ->assertSee('Portfolio')
            ->assertSee('Properties managed now');
        $this->assertNoPersonalData($response);
        $this->assertAudited('lookup.zimra.search', 'success', $this->person['current_institution']);
    }

    public function testTc65NoMatchIsAuditedToo(): void
    {
        $this->actingAs($this->zimra())->post('/institution/lookup', [
            'by' => 'stand_number',
            'query' => 'STAND 0 NOWHERE',
            'purpose_code' => 'presumptive_rental_tax',
        ])->assertOk()->assertSee('Nothing matches');
        $this->assertAudited('lookup.zimra.search', 'no_match');
        $this->assertSame('no_match', $this->db->fetchValue("SELECT outcome FROM lookup_records WHERE lookup_kind = 'zimra'"));
    }

    public function testTc66CouncilSeesAStandInItsJurisdiction(): void
    {
        $user = $this->council('harare');
        $this->actingAs($user)->get('/council/lookup')->assertOk()->assertSee('Gate: your jurisdiction, harare');
        $response = $this->post('/council/lookup', ['query' => $this->person['current_stand'], 'purpose_code' => 'planning'])
            ->assertOk()
            ->assertSee('Households over time')
            ->assertSee('Lettings per year')
            ->assertSee('Endorsement');
        $this->assertNoPersonalData($response);
        // Agencies are named; nobody else is.
        $response->assertSee(LookupsFactory::CURRENT_LANDLORD);
        $this->assertAudited('lookup.council.search', 'success', $this->person['current_property']);
    }

    public function testTc66AStandOutsideTheJurisdictionReadsLikeAnUnknownStand(): void
    {
        $user = $this->council('Bulawayo');
        $this->actingAs($user);
        $outside = $this->post('/council/lookup', ['query' => $this->person['current_stand'], 'purpose_code' => 'planning'])->assertOk();
        $unknown = $this->post('/council/lookup', ['query' => 'STAND 0 NOWHERE', 'purpose_code' => 'planning'])->assertOk();
        foreach ([$outside, $unknown] as $response) {
            $response->assertSee('No property in Bulawayo has that stand number')->assertDontSee('Lettings per year')->assertDontSee('Avondale');
        }
        $strip = static fn (string $b): string => (string) preg_replace(
            ['/LK-[A-Z2-9]{4}-[A-Z2-9]{4}/', '/\d{1,2} \w{3} \d{4}, \d{2}:\d{2}/'],
            ['LK', 'WHEN'],
            substr($b, (int) strpos($b, 'id="lk-council-result"')),
        );
        $this->assertSame($strip($outside->body()), $strip($unknown->body()));
        $outcomes = array_column($this->auditEntries('lookup.council.search'), 'outcome');
        $this->assertEqualsCanonicalizing(['denied', 'no_match'], $outcomes);
    }

    public function testTc66ACouncilWithoutAJurisdictionCannotLookUp(): void
    {
        $user = $this->council(null);
        $this->actingAs($user)->get('/council/lookup')->assertOk()->assertSee('no jurisdiction city on record');
        $this->post('/council/lookup', ['query' => $this->person['current_stand'], 'purpose_code' => 'planning'])->assertRedirect('/council/lookup');
        $this->assertSame(0, $this->auditCount('lookup.council.search'));
    }

    public function testTc66IndividualLandlordsAreNotNamedToTheCouncil(): void
    {
        $individual = $this->factory->institution('individual_landlord', 'none', ['name' => 'Chipo Individualname (individual landlord)']);
        $landlord = $this->factory->user('landlord', ['institution_id' => $individual]);
        $stand = 'STAND 77 INDIVIDUAL';
        $this->factory->property($individual, $landlord, ['stand_number' => $stand]);
        $this->actingAs($this->council())->post('/council/lookup', ['query' => $stand, 'purpose_code' => 'planning'])
            ->assertOk()->assertSee('An individual landlord')->assertDontSee('Individualname');
        $this->actingAs($this->zimra())->post(
            '/institution/lookup',
            ['by' => 'stand_number', 'query' => $stand, 'purpose_code' => 'presumptive_rental_tax'],
        )
            ->assertOk()->assertSee('Individualname');
    }

    public function testTc15PropertyLookupsAreForTheirRolesOnly(): void
    {
        $this->actingAs($this->factory->user('institution.verifier'))->get('/council/lookup')->assertForbidden();
        $this->actingAs($this->factory->user('landlord'))->get('/council/lookup')->assertForbidden();
        // An endorser of a non-council institution: the guard refuses.
        $this->actingAs($this->factory->user('institution.endorser', ['institution_id' => $this->factory->institution('bank', 'confirmation')]))
            ->get('/council/lookup')->assertForbidden();
        $this->actingAs($this->factory->user('institution.auditor'))->get('/institution/lookup')->assertForbidden();
    }
}
