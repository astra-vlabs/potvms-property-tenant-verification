<?php

declare(strict_types=1);

namespace Tests\Feature\Lookups;

use App\Core\Hasher;
use App\Services\Lookups\LookupRecorder;
use App\Services\RateLimiter;
use Tests\Support\FeatureTestCase;
use Tests\Support\LookupsFactory;

/**
 * TC67 The landlord's tenant lookup adds a tenancy-history summary (counts only).
 * TC68 The administrator's unified person timeline; the auditor's lookup activity shows who, gate, purpose and
 *      outcome but never the query or the result.
 * TC69 Every stakeholder lookup is rate limited per user and per institution, matched or not.
 * (new-upgrade/LOOKUPS-PLAN.md.)
 */
final class LookupHistoryAndOversightTest extends FeatureTestCase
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

    public function testTc67LandlordLookupShowsTheHistorySummaryWithoutOtherLandlords(): void
    {
        $this->db->run(
            "INSERT INTO tenancy_status_history (id, tenancy_id, from_status, to_status, changed_by)
             SELECT UUID(), id, 'active', 'disputed', created_by FROM tenancies WHERE property_id = ?",
            [$this->person['past_property']],
        );
        $landlord = $this->factory->user('landlord');
        $this->actingAs($landlord)->post('/landlord/tenant-lookup', ['by' => 'reference', 'query' => $this->person['tenant']['tvms_reference']])
            ->assertOk()
            ->assertSee('Tenancy history summary')
            ->assertSee('Past tenancies')
            ->assertSee('Verified residence')
            ->assertSee('3 years')
            ->assertSee('Disputed tenancies')
            ->assertSee('Current')
            ->assertDontSee(LookupsFactory::PAST_LANDLORD)
            ->assertDontSee(LookupsFactory::CURRENT_LANDLORD)
            ->assertDontSee(LookupsFactory::PAST_ADDRESS)
            ->assertDontSee(LookupsFactory::SPOUSE);
        $this->assertAudited('lookup.landlord.search', 'success', $this->person['tenant']['profile_id']);
        $this->assertSame('business_need', $this->db->fetchValue("SELECT gate FROM lookup_records WHERE actor_user_id = ?", [$landlord]));
    }

    /**
     * TC70 The landlord's tenancy page shows the tenant's household through the household panel: in full when it lives
     * in that tenancy (names, relationships, ages, masked identity numbers, dates; never a full identity number);
     * another landlord gets 403; the past landlord (another institution) sees only reference, size and city.
     * The tenancy.view audit entry carries the household id (HouseholdPanelTest has TC71–TC76).
     */
    public function testTc70LandlordTenancyPageShowsTheHouseholdLivingThere(): void
    {
        $landlord = (string) $this->db->fetchValue('SELECT id FROM users WHERE institution_id = ?', [$this->person['current_institution']]);
        $memberNumber = (string) $this->factory->crypto()->decrypt((string) $this->db->fetchValue(
            "SELECT identity_number_encrypted FROM household_members WHERE household_id = ? AND relationship = 'spouse'",
            [$this->person['household_id']],
        ));
        $reference = (string) $this->db->fetchValue('SELECT reference FROM households WHERE id = ?', [$this->person['household_id']]);
        $this->actingAs($landlord)->get('/landlord/tenancies/' . $this->person['current_tenancy'])
            ->assertOk()
            ->assertSee('Household registered at this residence')
            ->assertSee($reference)
            ->assertSee(LookupsFactory::SPOUSE)
            ->assertSee(LookupsFactory::CHILD)
            ->assertSee('Blessing Formernephew')
            ->assertSee('Former members (1)')
            ->assertSee('Spouse')
            ->assertSee('3 people')
            ->assertSee(substr(Hasher::normalise($memberNumber, Hasher::KIND_NATIONAL_ID), -3))
            ->assertDontSee($memberNumber)
            ->assertDontSee($this->person['tenant']['national_id']);
        $context = json_decode((string) $this->auditEntries('tenancy.view')[0]['context'], true);
        $this->assertSame($this->person['household_id'], $context['household_id']);
        $this->assertSame('here', $context['household_state']);

        $this->actingAs($this->factory->user('landlord'))->get('/landlord/tenancies/' . $this->person['current_tenancy'])->assertForbidden();
        // The past landlord (another institution): the household lives elsewhere, so reference, size and city only.
        $pastLandlord = (string) $this->db->fetchValue('SELECT id FROM users WHERE institution_id = ?', [$this->person['past_institution']]);
        $pastTenancy = (string) $this->db->fetchValue('SELECT id FROM tenancies WHERE property_id = ?', [$this->person['past_property']]);
        $this->actingAs($pastLandlord)->get('/landlord/tenancies/' . $pastTenancy)->assertOk()
            ->assertSee('household is registered at another residence')
            ->assertSee($reference)
            ->assertSee('3 people')
            ->assertSee('only its reference, size and city are shown')
            ->assertDontSee(LookupsFactory::SPOUSE)
            ->assertDontSee(LookupsFactory::CHILD)
            ->assertDontSee(LookupsFactory::CURRENT_ADDRESS);
    }

    public function testTc68AdministratorSeesOneTimeline(): void
    {
        $admin = $this->factory->user('platform_admin');
        $this->actingAs($admin)->get('/admin/lookup')->assertOk()->assertSee('Person history')->assertSee('Gate: registry duty');
        $this->post('/admin/lookup', ['by' => 'national_id', 'query' => $this->person['tenant']['national_id'], 'purpose_code' => 'household_review'])
            ->assertOk()
            ->assertSee(LookupsFactory::PAST_ADDRESS)
            ->assertSee(LookupsFactory::CURRENT_ADDRESS)
            ->assertSee(LookupsFactory::CURRENT_LANDLORD)
            ->assertSee($this->person['certificate']['reference'])
            ->assertSee('Household membership')
            ->assertSee('Head of household')
            ->assertDontSee($this->person['tenant']['national_id']);
        $this->assertAudited('lookup.admin.search', 'success', $this->person['tenant']['profile_id']);
    }

    public function testTc68AChildIsFoundByBirthCertificateAndNoMatchIsAudited(): void
    {
        $number = (string) $this->factory->crypto()->decrypt((string) $this->db->fetchValue(
            "SELECT identity_number_encrypted FROM household_members WHERE household_id = ? AND relationship = 'child'",
            [$this->person['household_id']],
        ));
        $admin = $this->factory->user('platform_admin');
        $this->actingAs($admin);
        $this->post('/admin/lookup', ['by' => 'birth_certificate', 'query' => $number, 'purpose_code' => 'household_review'])
            ->assertOk()->assertSee(LookupsFactory::CHILD)->assertSee('No POTVMS account')->assertSee('Child');
        $this->post('/admin/lookup', ['by' => 'national_id', 'query' => '11-111111 A 11', 'purpose_code' => 'identity_review'])
            ->assertOk()->assertSee('Nobody on the register matches');
        $this->assertAudited('lookup.admin.search', 'no_match');
        $this->actingAs($this->factory->user('institution.auditor'))->get('/admin/lookup')->assertForbidden();
    }

    public function testTc68AuditorSeesWhoLookedButNeverWhatWasFound(): void
    {
        $bank = $this->lookups->certificates->verifier('confirmation', 'bank');
        $consent = $this->lookups->consent($this->person);
        $this->actingAs($bank['user_id'])->post('/institution/lookup', [
            'by' => 'certificate', 'query' => $this->person['certificate']['reference'], 'consent_code' => $consent['code'],
            'purpose_code' => 'other', 'lookup_reason' => 'Secret mortgage reason text',
        ])->assertOk()->assertSee('Consented residence history');

        $auditor = $this->factory->user('institution.auditor');
        $page = $this->actingAs($auditor)->get('/audit/lookups')
            ->assertOk()
            ->assertSee('Lookup activity')
            ->assertSee('Customer lookup')
            ->assertSee("Customer's history consent")
            ->assertSee('Free text given (stored encrypted)')
            ->assertSee('Shown')
            ->assertDontSee('Secret mortgage reason text')
            ->assertDontSee($this->person['certificate']['reference'])
            ->assertDontSee('Avondale, Harare')
            ->assertDontSee($consent['code']);
        $this->assertSame(1, preg_match_all('/LK-[A-Z2-9]{4}-[A-Z2-9]{4}/', $page->body()) >= 1 ? 1 : 0);
        $this->assertAudited('lookup.activity.view', 'success');
        $this->actingAs($auditor)->get('/audit/lookups', ['kind' => 'zimra'])->assertOk()->assertSee('No lookups match this filter');

        // An auditor without the oversight level, and other roles, are refused.
        $bankAuditor = $this->factory->user('institution.auditor', ['institution_id' => $this->factory->institution('bank', 'confirmation')]);
        $this->actingAs($bankAuditor)->get('/audit/lookups')->assertForbidden();
        $this->actingAs($bank['user_id'])->get('/audit/lookups')->assertForbidden();
        $this->actingAs($this->factory->user('platform_admin'))->get('/audit/lookups')->assertOk();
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

    public function testTc69LookupsAreLimitedPerUser(): void
    {
        $zimra = $this->factory->user('institution.verifier', ['institution_id' => $this->factory->institution('zimra', 'confirmation')]);
        $limiter = $this->factory->container->get(RateLimiter::class);
        $key = $limiter->keyGlobal('lookup-user:' . $zimra);
        for ($i = 0; $i < 29; $i++) {
            $limiter->hit(LookupRecorder::BUCKET_USER, $key, $this->ip);
        }
        $this->actingAs($zimra);
        $input = ['by' => 'stand_number', 'query' => 'STAND 0 NOWHERE', 'purpose_code' => 'presumptive_rental_tax'];
        $this->post('/institution/lookup', $input)->assertOk();
        $this->assertAudited('lookup.lockout', 'denied', $zimra);
        $this->post('/institution/lookup', $input)->assertStatus(429);
        $this->assertContains(LookupRecorder::BUCKET_USER, $this->throttledBuckets());
        $this->assertSame(1, $this->auditCount('lookup.zimra.search'));
        $this->assertAudited('security.throttled', 'denied');
    }

    public function testTc69LookupsAreLimitedPerInstitution(): void
    {
        $institution = $this->factory->institution('bank', 'confirmation');
        $first = $this->factory->user('institution.verifier', ['institution_id' => $institution]);
        $second = $this->factory->user('institution.verifier', ['institution_id' => $institution]);
        $limiter = $this->factory->container->get(RateLimiter::class);
        $key = $limiter->keyGlobal('lookup-institution:' . $institution);
        for ($i = 0; $i < 200; $i++) {
            $limiter->hit(LookupRecorder::BUCKET_INSTITUTION, $key, $this->ip);
        }
        $input = ['by' => 'certificate', 'query' => 'POR-2026-ZZZZZZ', 'consent_code' => Hasher::randomCode(8), 'purpose_code' => 'kyc'];
        foreach ([$first, $second] as $user) {
            $this->actingAs($user)->post('/institution/lookup', $input)->assertStatus(429);
        }
        $this->assertSame([LookupRecorder::BUCKET_INSTITUTION, LookupRecorder::BUCKET_INSTITUTION], $this->throttledBuckets());
        $this->assertSame(0, $this->auditCount('lookup.verifier.search'));
        // Another institution's verifier is unaffected.
        $other = $this->lookups->certificates->verifier('confirmation', 'bank');
        $this->actingAs($other['user_id'])->post('/institution/lookup', $input)->assertOk();
    }
}
