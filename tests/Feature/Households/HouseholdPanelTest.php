<?php

declare(strict_types=1);

namespace Tests\Feature\Households;

use App\Core\AuthUser;
use App\Core\Hasher;
use App\Core\Uuid;
use App\Services\HouseholdPanelService;
use App\Services\TenantProfileService;
use Tests\Support\FeatureTestCase;
use Tests\Support\HouseholdFactory;
use Tests\Support\LookupsFactory;
use Tests\Support\ZrpFactory;

/**
 * The household panel on every stakeholder's view of a tenant or tenancy (HouseholdPanelService,
 * app/Views/partials/household-panel.php; new-upgrade/LOOKUPS-NOTES.md "Household panel"). TC70 (landlord, same
 * tenancy) is in tests/Feature/Lookups/LookupHistoryAndOversightTest.php.
 *
 * TC71 The panel always renders, in one of its states: no household, pending verification, registered at this
 *      residence, registered at another residence.
 * TC72 A household registered at another residence: in full for a landlord whose institution also manages that
 *      tenancy; reference, size and city only for any other landlord.
 * TC73 Police: the panel appears only inside an approved residence scope; members are named only with the identity
 *      summary and tenancy history scopes; the zrp.access.view entry carries the household id.
 * TC74 Verifier and landlord vetting: composition only (size, relationships, age bands), never a name, reference or
 *      identity number.
 * TC75 Identity numbers are masked to their last three characters and dates of birth shown as ages; delisting reasons
 *      reach the administrator only.
 * TC76 The tenant sees their own household (head: in full; member: their own membership only) and the dashboard link.
 */
final class HouseholdPanelTest extends FeatureTestCase
{
    private LookupsFactory $lookups;
    private HouseholdFactory $households;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lookups = new LookupsFactory($this->factory);
        $this->households = new HouseholdFactory($this->factory);
    }

    private function householdReference(string $householdId): string
    {
        return (string) $this->db->fetchValue('SELECT reference FROM households WHERE id = ?', [$householdId]);
    }

    /**
     * A member registered with a date of birth and a known number (for TC75).
     *
     * @return array{name: string, number: string}
     */
    private function addMember(string $householdId, string $headUserId, string $dob, ?string $profileId = null): array
    {
        $crypto = $this->factory->crypto();
        $name = 'Panel Member ' . Hasher::randomCode(4);
        $number = HouseholdFactory::nationalId();
        $hash = $this->factory->hasher()->lookup($number, Hasher::KIND_NATIONAL_ID);
        $memberId = Uuid::v4();
        $row = [
            'id' => $memberId,
            'household_id' => $householdId,
            'relationship' => 'spouse',
            'full_name_encrypted' => $crypto->encrypt($name),
            'date_of_birth_encrypted' => $crypto->encrypt($dob),
            'identity_kind' => 'national_id',
            'identity_number_encrypted' => $crypto->encrypt($number),
            'identity_hash' => $hash,
            'status' => 'active',
            'registered_at' => date('Y-m-d H:i:s', strtotime('-30 minutes')),
            'registered_by' => $headUserId,
        ];
        if ($profileId !== null) {
            $row += ['person_type' => 'tenant_profile', 'tenant_profile_id' => $profileId];
        } else {
            $personId = Uuid::v4();
            $this->db->insert('household_persons', [
                'id' => $personId,
                'full_name_encrypted' => $crypto->encrypt($name),
                'id_type' => 'national_id',
                'id_number_encrypted' => $crypto->encrypt($number),
                'id_hash' => $hash,
                'created_by' => $headUserId,
            ]);
            $row += ['person_type' => 'household_person', 'household_person_id' => $personId];
        }
        $this->db->insert('household_members', $row);
        $this->db->insert('household_active_identities', ['identity_hash' => $hash, 'household_id' => $householdId, 'member_id' => $memberId]);

        return ['name' => $name, 'number' => $number];
    }

    public function testTc71NoHouseholdIsAnExplicitState(): void
    {
        $head = $this->households->head(null);
        $scenario = $head['scenario'];
        $this->actingAs($scenario['landlord_id'])->get('/landlord/tenancies/' . $scenario['tenancy_id'])
            ->assertOk()
            ->assertSee('No household registered')
            ->assertSee('has not registered anyone as living with them');
        $context = json_decode((string) $this->auditEntries('tenancy.view')[0]['context'], true);
        $this->assertNull($context['household_id']);
        $this->assertSame('none', $context['household_state']);

        $this->actingAs($scenario['tenant']['user_id'])->get('/tenant/tenancies/' . $scenario['tenancy_id'])
            ->assertOk()
            ->assertSee('No household registered')
            ->assertSee('Register your household');
    }

    public function testTc71PendingVerificationIsShownAsSuch(): void
    {
        $head = $this->households->head('pending_verification');
        $this->actingAs($head['scenario']['landlord_id'])->get('/landlord/tenancies/' . $head['scenario']['tenancy_id'])
            ->assertOk()
            ->assertSee('Pending verification')
            ->assertSee('is registered at this residence and waits for an administrator to verify it')
            ->assertSee($this->householdReference((string) $head['household_id']));
    }

    public function testTc71AndTc72ElsewhereInFullForTheSameInstitutionSummaryForAnother(): void
    {
        $person = $this->lookups->person();
        $reference = $this->householdReference($person['household_id']);
        // A second tenancy of the same tenant at the institution that manages the household's tenancy.
        $sameLandlord = (string) $this->db->fetchValue('SELECT id FROM users WHERE institution_id = ?', [$person['current_institution']]);
        $otherProperty = $this->factory->property($person['current_institution'], $sameLandlord);
        $second = $this->factory->tenancy($otherProperty, $person['tenant']['profile_id']);
        $this->actingAs($sameLandlord)->get('/landlord/tenancies/' . $second)
            ->assertOk()
            ->assertSee('household is registered at another residence')
            ->assertSee('which your institution also manages')
            ->assertSee(LookupsFactory::SPOUSE)
            ->assertSee(LookupsFactory::CURRENT_ADDRESS);
        $context = json_decode((string) $this->auditEntries('tenancy.view')[0]['context'], true);
        $this->assertSame('elsewhere', $context['household_state']);
        $this->assertSame($person['household_id'], $context['household_id']);

        // The past landlord is another institution: reference, size and city only.
        $pastLandlord = (string) $this->db->fetchValue('SELECT id FROM users WHERE institution_id = ?', [$person['past_institution']]);
        $pastTenancy = (string) $this->db->fetchValue('SELECT id FROM tenancies WHERE property_id = ?', [$person['past_property']]);
        $this->actingAs($pastLandlord)->get('/landlord/tenancies/' . $pastTenancy)
            ->assertOk()
            ->assertSee($reference)
            ->assertSee('Harare')
            ->assertDontSee(LookupsFactory::SPOUSE)
            ->assertDontSee(LookupsFactory::CURRENT_ADDRESS)
            ->assertDontSee('Age not recorded');
        // A landlord with no link to the tenancy still gets nothing at all.
        $this->actingAs($this->factory->user('landlord'))->get('/landlord/tenancies/' . $pastTenancy)->assertForbidden();
    }

    public function testTc73PoliceSeeTheHouseholdOnlyWithinTheApprovedScope(): void
    {
        $zrp = new ZrpFactory($this->factory);
        $team = $zrp->team();
        $person = $this->lookups->person();
        $full = $zrp->approvedRequest($team['officer_id'], $team['supervisor_id'], [
            'requested_scope' => 'identity_summary,current_residence,tenancy_history',
        ], [['national_id' => $person['tenant']['national_id']]]);
        $this->actingAs($team['officer_id'])->get('/zrp/cases/' . $full)
            ->assertOk()
            ->assertSeeRaw('data-household-state="registered"')
            ->assertSee($this->householdReference($person['household_id']))
            ->assertSee(LookupsFactory::SPOUSE);
        $entries = array_filter(
            $this->auditEntries('zrp.access.view'),
            static fn (array $e): bool => (json_decode((string) $e['context'], true)['household_id'] ?? null) === $person['household_id'],
        );
        $this->assertNotEmpty($entries);

        $residence = $zrp->approvedRequest($team['officer_id'], $team['supervisor_id'], [
            'requested_scope' => 'identity_summary,current_residence',
        ], [['national_id' => $person['tenant']['national_id']]]);
        $this->actingAs($team['officer_id'])->get('/zrp/cases/' . $residence)
            ->assertOk()
            ->assertSeeRaw('data-household-state="registered"')
            ->assertSee('Spouse')
            ->assertSee(LookupsFactory::SPOUSE, 'identity summary + current residence names the household members');

        $residenceOnly = $zrp->approvedRequest($team['officer_id'], $team['supervisor_id'], [
            'requested_scope' => 'current_residence',
        ], [['national_id' => $person['tenant']['national_id']]]);
        $this->actingAs($team['officer_id'])->get('/zrp/cases/' . $residenceOnly)
            ->assertOk()
            ->assertSeeRaw('data-household-state="registered"')
            ->assertSee('Spouse')
            ->assertSee('Members are named only when the identity summary scope is approved as well')
            ->assertDontSee(LookupsFactory::SPOUSE)
            ->assertDontSee(LookupsFactory::CHILD);

        $identityOnly = $zrp->approvedRequest($team['officer_id'], $team['supervisor_id'], [
            'requested_scope' => 'identity_summary',
        ], [['national_id' => $person['tenant']['national_id']]]);
        $this->actingAs($team['officer_id'])->get('/zrp/cases/' . $identityOnly)
            ->assertOk()
            ->assertDontSeeRaw('data-household-state')
            ->assertDontSee(LookupsFactory::SPOUSE);
    }

    public function testTc74VerifierSeesCompositionOnly(): void
    {
        $person = $this->lookups->person();
        $bank = $this->lookups->certificates->verifier('confirmation', 'bank');
        $consent = $this->lookups->consent($person);
        $this->addMember($person['household_id'], $person['tenant']['user_id'], date('Y-m-d', strtotime('-70 years')));
        $this->actingAs($bank['user_id'])->post('/institution/lookup', [
            'by' => 'certificate',
            'query' => $person['certificate']['reference'],
            'consent_code' => $consent['code'],
            'purpose_code' => 'kyc',
        ])
            ->assertOk()
            ->assertSee('Household now')
            ->assertSee('By relationship')
            ->assertSee('Spouse')
            ->assertSee('60 and over')
            ->assertSee('Age not recorded')
            ->assertSee('the consent is the customer’s own')
            ->assertDontSee(LookupsFactory::SPOUSE)
            ->assertDontSee(LookupsFactory::CHILD)
            ->assertDontSee('Panel Member')
            ->assertDontSee($this->householdReference($person['household_id']))
            ->assertDontSee('•••');
        $this->assertAudited('lookup.verifier.search', 'success', $person['tenant']['profile_id']);
        $entry = $this->auditEntries('lookup.verifier.search')[0];
        $this->assertSame($person['household_id'], json_decode((string) $entry['context'], true)['household_id'] ?? null);

        // A landlord vetting a prospective tenant: composition too, no names.
        $this->actingAs($this->factory->user('landlord'))
            ->post('/landlord/tenant-lookup', ['by' => 'reference', 'query' => $person['tenant']['tvms_reference']])
            ->assertOk()
            ->assertSee('By relationship')
            ->assertSee('No member is named before you let to this tenant')
            ->assertDontSee(LookupsFactory::SPOUSE)
            ->assertDontSee($this->householdReference($person['household_id']));
    }

    public function testTc75MaskedNumbersAgesAndAdminOnlyDelistingReasons(): void
    {
        $person = $this->lookups->person();
        $dob = date('Y-m-d', strtotime('-34 years -2 months'));
        $member = $this->addMember($person['household_id'], $person['tenant']['user_id'], $dob);
        $reason = 'Moved to Bulawayo for work in March';
        $this->db->run(
            "UPDATE household_members SET delisting_reason_encrypted = ? WHERE household_id = ? AND status = 'delisted'",
            [$this->factory->crypto()->encrypt($reason), $person['household_id']],
        );
        $landlord = (string) $this->db->fetchValue('SELECT id FROM users WHERE institution_id = ?', [$person['current_institution']]);
        $this->actingAs($landlord)->get('/landlord/tenancies/' . $person['current_tenancy'])
            ->assertOk()
            ->assertSee($member['name'])
            ->assertSee('Age 34')
            ->assertSee(TenantProfileService::mask($member['number']))
            ->assertDontSee($member['number'])
            ->assertDontSee(Hasher::normalise($member['number'], Hasher::KIND_NATIONAL_ID))
            ->assertDontSee($dob)
            ->assertDontSee(format_date($dob))
            ->assertDontSee($reason);

        $admin = $this->factory->user('platform_admin');
        $this->actingAs($admin)->get('/admin/households/' . $person['household_id'])
            ->assertOk()
            ->assertSee('Mandate delisting')
            ->assertSee('Age 34')
            ->assertSee($reason)
            ->assertDontSee(format_date($dob))
            ->assertDontSee($member['number']);
        $this->actingAs($admin)->get('/admin/identity/' . $person['tenant']['profile_id'])
            ->assertOk()
            ->assertSee($this->householdReference($person['household_id']))
            ->assertSee($member['name']);
        $context = json_decode((string) $this->auditEntries('identity.review.view')[0]['context'], true);
        $this->assertSame($person['household_id'], $context['household_id']);
        $this->post('/admin/lookup', ['by' => 'national_id', 'query' => $person['tenant']['national_id'], 'purpose_code' => 'household_review'])
            ->assertOk()
            ->assertSeeRaw('data-household-state="registered"')
            ->assertSee($reason);
    }

    public function testTc76TheTenantSeesTheirOwnHousehold(): void
    {
        $person = $this->lookups->person();
        $this->actingAs($person['tenant']['user_id'])->get('/tenant/tenancies/' . $person['current_tenancy'])
            ->assertOk()
            ->assertSee('Household registered at this residence')
            ->assertSee(LookupsFactory::SPOUSE)
            ->assertSee('Open your household');
        $this->get('/tenant')->assertOk()->assertSee('Household ' . $this->householdReference($person['household_id']));

        // A tenant account that is a member (not the head): its own membership only.
        $memberTenant = $this->factory->tenant('identity_checked');
        $this->addMember($person['household_id'], $person['tenant']['user_id'], '1990-01-01', $memberTenant['profile_id']);
        $this->actingAs($memberTenant['user_id'])->get('/tenant')
            ->assertOk()
            ->assertSee('Household ' . $this->householdReference($person['household_id']));
        $container = $this->container();
        $panel = $container->get(HouseholdPanelService::class)->forTenant(
            new AuthUser($memberTenant['user_id'], 'm@test.local', 'Member', AuthUser::ROLE_TENANT, null, null, null, null, null),
            $memberTenant['profile_id'],
        );
        $this->assertSame(HouseholdPanelService::DETAIL_MEMBER, $panel['detail']);
        $this->assertCount(1, $panel['members']);
        $this->assertTrue($panel['members'][0]['is_you']);
        $this->assertSame([], $panel['former']);
    }

    public function testAgeBands(): void
    {
        $this->assertSame(34, HouseholdPanelService::age('1992-03-01', '2026-10-01'));
        $this->assertNull(HouseholdPanelService::age('not a date', '2026-10-01'));
        $this->assertNull(HouseholdPanelService::age('2030-01-01', '2026-10-01'));
        $this->assertSame('under_18', HouseholdPanelService::ageBand(9));
        $this->assertSame('adult', HouseholdPanelService::ageBand(18));
        $this->assertSame('senior', HouseholdPanelService::ageBand(60));
        $this->assertSame('unknown', HouseholdPanelService::ageBand(null));
    }
}
