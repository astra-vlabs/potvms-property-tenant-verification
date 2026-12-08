<?php

declare(strict_types=1);

namespace Tests\Feature\Lookups;

use App\Core\Hasher;
use Tests\Support\FeatureTestCase;
use Tests\Support\LookupsFactory;
use Tests\Support\ZrpFactory;

/**
 * TC60 ZRP person lookup starts a supervised request and shows nothing before approval.
 * TC61 The approved case shows the full residence timeline, household memberships included, within the scope.
 * (new-upgrade/LOOKUPS-PLAN.md; FR13–FR16, TC15.)
 */
final class ZrpPersonLookupTest extends FeatureTestCase
{
    private LookupsFactory $lookups;
    private ZrpFactory $zrp;

    /** @var array<string, string> */
    private array $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lookups = new LookupsFactory($this->factory);
        $this->zrp = new ZrpFactory($this->factory);
        $this->team = $this->zrp->team();
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function input(array $overrides = []): array
    {
        return $overrides + [
            'subject_type' => 'national_id',
            'subject_identifier' => '63-999888 K 42',
            'subject_label' => 'Suspect',
            'docket_reference' => 'CR 555/09/2026',
            'purpose_code' => 'criminal_investigation',
            'lawful_purpose' => 'Locate a suspect in an armed robbery investigation at Avondale shops.',
            'authorisation_basis' => 'Criminal Procedure and Evidence Act, s.50',
            'requested_expires_at' => date('Y-m-d\TH:i', strtotime('+7 days')),
            'scope_identity_summary' => '1',
            'scope_current_residence' => '1',
            'scope_tenancy_history' => '1',
        ];
    }

    public function testTc60OfficerSeesTheLookupFormWithTheGate(): void
    {
        $this->actingAs($this->team['officer_id'])->get('/zrp/lookup')
            ->assertOk()
            ->assertSee('Person lookup')
            ->assertSee('Gate: supervised investigative request')
            ->assertSee('POTVMS reference');
    }

    public function testTc60LookupStartsAPendingRequestAndShowsNoData(): void
    {
        $person = $this->lookups->person();
        $response = $this->actingAs($this->team['officer_id'])
            ->post('/zrp/lookup', $this->input(['subject_identifier' => $person['tenant']['national_id']]))
            ->assertRedirect();
        $request = $this->db->fetchOne(
            'SELECT * FROM investigative_access_requests WHERE officer_user_id = ? ORDER BY created_at DESC LIMIT 1',
            [$this->team['officer_id']],
        );
        $this->assertNotNull($request);
        $this->assertSame('pending', $request['status']);
        $this->assertSame('identity_summary,current_residence,tenancy_history', $request['requested_scope']);
        $this->assertSame('/zrp/requests/' . $request['id'], $response->redirectPath());
        $subject = $this->db->fetchOne('SELECT * FROM investigative_access_subjects WHERE request_id = ?', [$request['id']]);
        $this->assertSame(
            $this->factory->hasher()->lookup($person['tenant']['national_id'], Hasher::KIND_NATIONAL_ID),
            $subject['subject_national_id_hash'],
        );

        $page = $response->follow()->assertOk()->assertSee('A supervisor must approve it');
        $page->assertDontSee(LookupsFactory::CURRENT_ADDRESS)->assertDontSee(LookupsFactory::PAST_ADDRESS)->assertDontSee(LookupsFactory::SPOUSE);

        $record = $this->db->fetchOne('SELECT * FROM lookup_records WHERE request_id = ?', [$request['id']]);
        $this->assertSame('zrp', $record['lookup_kind']);
        $this->assertSame('supervised_request', $record['gate']);
        $this->assertSame('submitted', $record['outcome']);
        $this->assertAudited('lookup.zrp.search', 'success', $request['id']);
        $this->assertAudited('zrp.request.submit', 'success', $request['id']);
        $entry = $this->auditEntries('lookup.zrp.search')[0];
        $this->assertSame('criminal_investigation', $entry['purpose']);
        $this->assertSame(
            $this->factory->hasher()->digest([
                'by' => 'national_id',
                'query' => Hasher::normalise($person['tenant']['national_id'], Hasher::KIND_NATIONAL_ID),
            ]),
            $entry['query_digest'],
        );
        $this->assertStringNotContainsString(
            substr(Hasher::normalise($person['tenant']['national_id'], Hasher::KIND_NATIONAL_ID), 2, 6),
            (string) $entry['context'],
        );
    }

    public function testTc60AReferenceResolvesToThePersonAndAnUnknownOneReadsTheSame(): void
    {
        $person = $this->lookups->person();
        $this->actingAs($this->team['officer_id']);
        $known = $this->post(
            '/zrp/lookup',
            $this->input(['subject_type' => 'reference', 'subject_identifier' => $person['tenant']['tvms_reference']]),
        )->assertRedirect();
        $unknown = $this->post(
            '/zrp/lookup',
            $this->input(['subject_type' => 'reference', 'subject_identifier' => 'TV-ZZZZ-ZZZZ']),
        )->assertRedirect();

        $subjects = $this->db->fetchAll(
            'SELECT s.subject_national_id_hash, s.tenant_profile_id FROM investigative_access_subjects s
               JOIN investigative_access_requests r ON r.id = s.request_id WHERE r.officer_user_id = ? ORDER BY r.created_at, r.id',
            [$this->team['officer_id']],
        );
        $this->assertCount(2, $subjects);
        $hashes = array_column($subjects, 'subject_national_id_hash');
        $this->assertContains($this->factory->hasher()->lookup($person['tenant']['national_id'], Hasher::KIND_NATIONAL_ID), $hashes);

        // Same answer either way: a redirect to a pending request and the same message shape, no person named.
        $knownPage = $known->follow()->assertOk()->assertSee('No subject data is available yet')->assertDontSee(LookupsFactory::CURRENT_ADDRESS);
        $unknownPage = $unknown->follow()->assertOk()->assertSee('No subject data is available yet');
        $this->assertStringNotContainsString('No POTVMS record', $knownPage->body());
        $this->assertStringNotContainsString('No POTVMS record', $unknownPage->body());
        $this->assertSame(
            2,
            (int) $this->db->fetchValue(
                "SELECT COUNT(*) FROM lookup_records WHERE actor_user_id = ? AND outcome = 'submitted'",
                [$this->team['officer_id']],
            ),
        );
    }

    public function testTc60UrgentLookupRaisesTheUrgentFlag(): void
    {
        $this->actingAs($this->team['officer_id'])->post('/zrp/lookup', $this->input(['urgent' => '1']))->assertRedirect();
        $flag = $this->db->fetchOne(
            'SELECT f.flag_type, f.status FROM investigative_flags f
               JOIN investigative_access_requests r ON r.id = f.request_id WHERE r.officer_user_id = ?',
            [$this->team['officer_id']],
        );
        $this->assertSame(['flag_type' => 'urgent', 'status' => 'open'], $flag);
    }

    public function testTc60InvalidInputIsRefusedAndSensitiveFieldsAreNotFlashed(): void
    {
        $this->actingAs($this->team['officer_id'])
            ->post('/zrp/lookup', $this->input(['subject_type' => 'reference', 'subject_identifier' => 'not-a-ref']))
            ->assertRedirect('/zrp/lookup')
            ->follow()
            ->assertSee('A POTVMS reference looks like')
            ->assertDontSee('Locate a suspect in an armed robbery')
            ->assertDontSee('CR 555/09/2026');
        $this->assertSame(
            0,
            (int) $this->db->fetchValue('SELECT COUNT(*) FROM investigative_access_requests WHERE officer_user_id = ?', [$this->team['officer_id']]),
        );
        $this->assertSame(0, $this->auditCount('lookup.zrp.search'));
    }

    public function testTc15OnlyOfficersOfAnInvestigativeInstitutionMayLookUp(): void
    {
        $this->actingAs($this->team['supervisor_id'])->get('/zrp/lookup')->assertForbidden();
        $this->actingAs($this->factory->user('institution.verifier'))->get('/zrp/lookup')->assertForbidden();
        $this->actingAs($this->factory->user('landlord'))->post('/zrp/lookup', $this->input())->assertForbidden();
        // An "officer" of an institution without the investigative level: the guard refuses.
        $bank = $this->factory->institution('bank', 'confirmation');
        $this->actingAs($this->factory->user('institution.officer', ['institution_id' => $bank]))->get('/zrp/lookup')->assertForbidden();
    }

    public function testTc61ApprovedCaseShowsTheFullResidenceTimelineWithHouseholds(): void
    {
        $person = $this->lookups->person();
        $id = $this->zrp->approvedRequest(
            $this->team['officer_id'],
            $this->team['supervisor_id'],
            [],
            [['national_id' => $person['tenant']['national_id']]],
        );

        $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)
            ->assertOk()
            ->assertSee('Tenancy history')
            ->assertSee(LookupsFactory::PAST_ADDRESS)
            ->assertSee(LookupsFactory::CURRENT_ADDRESS)
            ->assertSee(LookupsFactory::PAST_LANDLORD)
            ->assertSee(LookupsFactory::CURRENT_LANDLORD)
            ->assertSee('Household membership')
            ->assertSee('Head of household')
            ->assertSee(LookupsFactory::SPOUSE)
            ->assertSee(LookupsFactory::CHILD)
            ->assertSee('Blessing Formernephew')
            ->assertSeeRaw('ws-lk-timeline');
        $this->assertAudited('zrp.access.view', 'success', $id);
    }

    public function testTc61HouseholdMembersAreNamedOnlyWithTheIdentityScope(): void
    {
        $person = $this->lookups->person();
        $id = $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id'], [
            'requested_scope' => 'tenancy_history',
        ], [['national_id' => $person['tenant']['national_id']]]);

        $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)
            ->assertOk()
            ->assertSee('Household membership')
            ->assertSee('Spouse')
            ->assertSee(LookupsFactory::PAST_ADDRESS)
            ->assertDontSee(LookupsFactory::SPOUSE)
            ->assertDontSee(LookupsFactory::CHILD);
    }

    public function testTc61NoHistoryOutsideTheApprovedScope(): void
    {
        $person = $this->lookups->person();
        $id = $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id'], [
            'requested_scope' => 'identity_summary,current_residence',
        ], [['national_id' => $person['tenant']['national_id']]]);

        $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)
            ->assertOk()
            ->assertSee(LookupsFactory::CURRENT_ADDRESS)
            ->assertDontSee(LookupsFactory::PAST_ADDRESS)
            ->assertDontSee('Household membership')
            ->assertDontSee(LookupsFactory::PAST_LANDLORD);
    }

    public function testTc61PendingRequestShowsNoTimeline(): void
    {
        $person = $this->lookups->person();
        $id = $this->zrp->request($this->team['officer_id'], [], [['national_id' => $person['tenant']['national_id']]]);

        $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)->assertForbidden();
        $this->assertAudited('zrp.access.view', 'denied', $id);
    }
}
