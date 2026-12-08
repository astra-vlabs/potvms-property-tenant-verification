<?php

declare(strict_types=1);

namespace Tests\Feature\Zrp;

use App\Core\ArraySessionStore;
use App\Core\Hasher;
use Tests\Support\FeatureTestCase;
use Tests\Support\ZrpFactory;

/**
 * FR13, FR16 — an officer submits a scoped, time-limited investigative access request
 * (§5.9): docket normalised, hashed and encrypted; lawful purpose (min. 30 characters) and
 * authorisation basis encrypted; one to three scopes; expiry capped at zrp_max_access_days;
 * the submission is audited before any decision. Record-level isolation per §8.3 / TC15.
 */
final class RequestSubmissionTest extends FeatureTestCase
{
    private ZrpFactory $zrp;

    /** @var array{institution_id: string, officer_id: string, officer2_id: string, supervisor_id: string, supervisor2_id: string} */
    private array $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->zrp = new ZrpFactory($this->factory);
        $this->team = $this->zrp->team();
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function validInput(array $overrides = []): array
    {
        return $overrides + [
            'docket_reference' => 'CR 123/09/2026',
            'lawful_purpose' => 'Locate the suspect in an armed robbery at Avondale shops on 12 September.',
            'authorisation_basis' => 'Criminal Procedure and Evidence Act s.50, warrant W-2026-114',
            'scope_current_residence' => '1',
            'requested_expires_at' => date('Y-m-d\TH:i', strtotime('+10 days')),
            'subject_1_type' => 'national_id',
            'subject_1_identifier' => '70-111222 K 33',
            'subject_1_label' => 'Suspect',
        ];
    }

    private function requestCount(string $officerId): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM investigative_access_requests WHERE officer_user_id = ?', [$officerId]);
    }

    public function testOfficerSeesTheRequestFormWithPurposeCounter(): void
    {
        $this->actingAs($this->team['officer_id'])->get('/zrp/requests/new')
            ->assertOk()
            ->assertSee('Docket reference')
            ->assertSeeRaw('data-min-length="30"')
            ->assertSeeRaw('data-counter="lawful-purpose-counter"')
            ->assertSeeRaw('name="_token"')
            ->assertSeeRaw('type="datetime-local"');
    }

    public function testSubmissionIsStoredEncryptedHashedAndAuditedBeforeAnyDecision(): void
    {
        $tenant = $this->factory->tenant('identity_checked', [], '63-555444 B 21');
        $this->actingAs($this->team['officer_id']);
        $response = $this->post('/zrp/requests', $this->validInput([
            'scope_identity_summary' => '1',
            'subject_2_type' => 'national_id',
            'subject_2_identifier' => '63 555444b21',
            'subject_2_label' => 'Witness',
        ]))->assertRedirect();

        $row = $this->db->fetchOne('SELECT * FROM investigative_access_requests WHERE officer_user_id = ?', [$this->team['officer_id']]);
        $this->assertNotNull($row);
        $this->assertSame('/zrp/requests/' . $row['id'], $response->redirectPath());
        $this->assertSame('pending', $row['status']);
        $this->assertSame($this->team['institution_id'], $row['institution_id']);
        $this->assertMatchesRegularExpression('/^IA-\d{4}-[A-Z2-9]{6}$/', (string) $row['reference']);
        $this->assertSame('identity_summary,current_residence', $row['requested_scope']);
        $this->assertNull($row['decided_by']);

        // Docket: normalised keyed hash + encrypted at rest, never plaintext.
        $hasher = $this->factory->hasher();
        $this->assertSame($hasher->lookup('CR123092026', Hasher::KIND_DOCKET), $row['docket_reference_hash']);
        $this->assertStringNotContainsString('CR 123', (string) $row['docket_reference_encrypted']);
        $this->assertSame('CR 123/09/2026', $this->factory->crypto()->decrypt((string) $row['docket_reference_encrypted']));
        $this->assertStringNotContainsString('armed robbery', (string) $row['lawful_purpose_encrypted']);
        $this->assertStringNotContainsString('warrant', (string) $row['authorisation_basis_encrypted']);

        // Subjects: hashes only, labels encrypted; the matching profile is resolved.
        $subjects = $this->db->fetchAll('SELECT * FROM investigative_access_subjects WHERE request_id = ? ORDER BY created_at, id', [$row['id']]);
        $this->assertCount(2, $subjects);
        $byProfile = array_column($subjects, 'tenant_profile_id');
        $this->assertContains($tenant['profile_id'], $byProfile);
        $this->assertContains(null, $byProfile);
        foreach ($subjects as $subject) {
            $this->assertSame('pending', $subject['status']);
            $this->assertSame($this->team['officer_id'], $subject['added_by']);
            $this->assertStringNotContainsString('Witness', (string) $subject['subject_label_encrypted']);
        }

        // FR16: audited at submission with the docket digest, before (and without) any decision.
        $this->assertAudited('zrp.request.submit', 'success', (string) $row['id']);
        $entry = $this->auditEntries('zrp.request.submit')[0];
        $this->assertSame($hasher->digest(['docket' => 'CR123092026']), $entry['query_digest']);
        $this->assertSame('zrp_investigation', $entry['purpose']);
        $serialised = json_encode($entry);
        $this->assertStringNotContainsString('CR 123', (string) $serialised);
        $this->assertStringNotContainsString('CR123092026', (string) $serialised);
        $this->assertStringNotContainsString('armed robbery', (string) $serialised);
        $this->assertStringNotContainsString('555444', (string) $serialised);
        $this->assertSame(0, $this->auditCount('zrp.request.decide'));

        $page = $response->follow()->assertOk()->assertSee((string) $row['reference'])->assertSee('Pending review')
            ->assertSee('CR 123/09/2026')->assertSee('Request submitted');
        $this->assertStringNotContainsString((string) $row['id'], strip_tags($page->body()), 'UUIDs must never be shown as text.');
    }

    public function testDocketSpellingsNormaliseToTheSameHashAndDigest(): void
    {
        $this->actingAs($this->team['officer_id']);
        $this->post('/zrp/requests', $this->validInput(['docket_reference' => 'cr 123-09-2026']))->assertRedirect();
        $this->post('/zrp/requests', $this->validInput(['docket_reference' => 'CR 123/09/2026', 'subject_1_identifier' => '70-111222 K 34']))
            ->assertRedirect();

        $hashes = $this->db->fetchAll(
            'SELECT DISTINCT docket_reference_hash FROM investigative_access_requests WHERE officer_user_id = ?',
            [$this->team['officer_id']],
        );
        $this->assertCount(1, $hashes);
        $digests = array_unique(array_column($this->auditEntries('zrp.request.submit'), 'query_digest'));
        $this->assertCount(1, $digests);
    }

    public function testLawfulPurposeMustBeAtLeastThirtyCharacters(): void
    {
        $this->actingAs($this->team['officer_id']);
        $this->post('/zrp/requests', $this->validInput(['lawful_purpose' => 'Robbery suspect lookup']))
            ->assertRedirect('/zrp/requests/new')
            ->follow()->assertSee('Lawful purpose must be at least 30 characters.');
        $this->assertSame(0, $this->requestCount($this->team['officer_id']));
    }

    /**
     * Review finding [MEDIUM]: sensitive request fields (docket, lawful purpose, authorisation
     * basis, subject identifiers and labels) are never flashed to the session nor written back
     * into the form after a validation error; scope and expiry are.
     */
    public function testSensitiveFieldsAreNeverRepopulatedAfterAnError(): void
    {
        $this->actingAs($this->team['officer_id']);
        $response = $this->post('/zrp/requests', $this->validInput([
            'docket_reference' => 'CR 777/09/2026',
            'lawful_purpose' => 'Too short to pass',
            'authorisation_basis' => 'Warrant W-2026-SECRET',
            'subject_1_type' => 'passport',
            'subject_1_identifier' => 'ZZ445566',
            'subject_1_label' => 'Informant Kilo',
        ]))->assertRedirect('/zrp/requests/new');

        $old = ArraySessionStore::read($this->sessionId, '_flash_new')['_old_input'] ?? [];
        $sensitive = ['docket_reference', 'lawful_purpose', 'authorisation_basis', 'subject_1_type', 'subject_1_identifier', 'subject_1_label'];
        foreach ($sensitive as $field) {
            $this->assertArrayNotHasKey($field, $old, $field . ' must not be flashed as old input.');
        }
        $this->assertSame('1', $old['scope_current_residence'] ?? null);
        $this->assertArrayHasKey('requested_expires_at', $old);

        $response->follow()->assertOk()
            ->assertSee('Lawful purpose must be at least 30 characters.')
            ->assertSee('never kept after an error')
            ->assertSeeRaw('name="scope_current_residence" value="1" checked')
            ->assertDontSee('CR 777')
            ->assertDontSee('Too short to pass')
            ->assertDontSee('W-2026-SECRET')
            ->assertDontSee('ZZ445566')
            ->assertDontSee('Informant Kilo');
        $this->assertSame(0, $this->requestCount($this->team['officer_id']));
    }

    public function testFormTellsTheOfficerTheIdentifierIsOnlyKeptAsAKeyedHash(): void
    {
        $this->actingAs($this->team['officer_id'])->get('/zrp/requests/new')->assertOk()
            ->assertSee('The number itself is never stored: POTVMS keeps only a keyed hash of it')
            ->assertDontSee('never kept after an error');
    }

    public function testAtLeastOneScopeIsRequiredAndTheRejectionIsAudited(): void
    {
        $input = $this->validInput();
        unset($input['scope_current_residence']);
        $this->actingAs($this->team['officer_id']);
        $this->post('/zrp/requests', $input)->assertRedirect('/zrp/requests/new')->follow()->assertSee('Choose at least one scope');
        $this->assertSame(0, $this->requestCount($this->team['officer_id']));
        $this->assertAudited('zrp.request.submit', 'failed');
        $entry = $this->auditEntries('zrp.request.submit')[0];
        $this->assertStringContainsString('scope', (string) $entry['context']);
        $this->assertNotNull($entry['query_digest']);
    }

    public function testRequestedExpiryIsCappedAtThirtyDays(): void
    {
        $this->actingAs($this->team['officer_id']);
        $this->post('/zrp/requests', $this->validInput(['requested_expires_at' => date('Y-m-d\TH:i', strtotime('+31 days'))]))
            ->assertRedirect('/zrp/requests/new')->follow()->assertSee('must be no more than 30 days from now');
        $this->assertSame(0, $this->requestCount($this->team['officer_id']));

        $this->post('/zrp/requests', $this->validInput(['requested_expires_at' => date('Y-m-d\TH:i', strtotime('+30 days'))]))
            ->assertRedirect();
        $this->assertSame(1, $this->requestCount($this->team['officer_id']));
    }

    public function testExpiryCapFollowsTheAdminSetting(): void
    {
        $this->db->run("UPDATE settings SET value = '7' WHERE `key` = 'zrp_max_access_days'");
        $this->actingAs($this->team['officer_id']);
        $this->post('/zrp/requests', $this->validInput(['requested_expires_at' => date('Y-m-d\TH:i', strtotime('+8 days'))]))
            ->assertRedirect('/zrp/requests/new')->follow()->assertSee('must be no more than 7 days from now');
        $this->assertSame(0, $this->requestCount($this->team['officer_id']));
    }

    public function testExpiryMustBeAValidFutureDateTime(): void
    {
        $this->actingAs($this->team['officer_id']);
        $this->post('/zrp/requests', $this->validInput(['requested_expires_at' => date('Y-m-d\TH:i', strtotime('-1 hour'))]))
            ->assertRedirect('/zrp/requests/new')->follow()->assertSee('must be in the future');
        $this->post('/zrp/requests', $this->validInput(['requested_expires_at' => 'next tuesday']))
            ->assertRedirect('/zrp/requests/new')->follow()->assertSee('must be a valid date and time');
        $this->assertSame(0, $this->requestCount($this->team['officer_id']));
    }

    public function testSubjectsAreRequiredValidAndDistinct(): void
    {
        $this->actingAs($this->team['officer_id']);
        $this->post('/zrp/requests', $this->validInput(['subject_1_identifier' => '', 'subject_1_label' => '']))
            ->assertRedirect('/zrp/requests/new')->follow()->assertSee('Name at least one subject');
        $this->post('/zrp/requests', $this->validInput(['subject_1_identifier' => 'not-an-id']))
            ->assertRedirect('/zrp/requests/new')->follow()->assertSee('National ID must look like 63-123456 A 42.');
        $this->post('/zrp/requests', $this->validInput(['subject_2_identifier' => '70 111222k33', 'subject_2_type' => 'national_id']))
            ->assertRedirect('/zrp/requests/new')->follow()->assertSee('Subject 2 is the same person as an earlier subject.');
        $this->assertSame(0, $this->requestCount($this->team['officer_id']));
    }

    public function testPassportSubjectResolvesItsProfile(): void
    {
        $tenant = $this->factory->tenant('identity_checked', [
            'passport_encrypted' => $this->factory->crypto()->encrypt('FN123456'),
            'passport_hash' => $this->factory->hasher()->lookup('FN123456', Hasher::KIND_PASSPORT),
        ]);
        $this->actingAs($this->team['officer_id']);
        $this->post('/zrp/requests', $this->validInput(['subject_1_type' => 'passport', 'subject_1_identifier' => 'fn 123456']))->assertRedirect();
        $subject = $this->db->fetchOne(
            'SELECT s.* FROM investigative_access_subjects s JOIN investigative_access_requests r ON r.id = s.request_id WHERE r.officer_user_id = ?',
            [$this->team['officer_id']],
        );
        $this->assertNotNull($subject);
        $this->assertSame($tenant['profile_id'], $subject['tenant_profile_id']);
        $this->assertNull($subject['subject_national_id_hash']);
    }

    public function testOfficerListsOnlyOwnRequestsAndTheListIsAudited(): void
    {
        $own = $this->zrp->request($this->team['officer_id'], ['reference' => 'IA-2026-OWN111']);
        $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id'], ['reference' => 'IA-2026-OWN222']);
        $this->zrp->request($this->team['officer2_id'], ['reference' => 'IA-2026-OTHER1']);

        $this->actingAs($this->team['officer_id']);
        $page = $this->get('/zrp/requests')->assertOk()->assertSee('IA-2026-OWN111')->assertSee('IA-2026-OWN222')
            ->assertDontSee('IA-2026-OTHER1');
        $this->assertStringNotContainsString($own, strip_tags($page->body()));
        $this->get('/zrp/requests', ['status' => 'pending'])->assertOk()->assertSee('IA-2026-OWN111')->assertDontSee('IA-2026-OWN222');
        $this->assertAudited('zrp.request.list', 'success');
    }

    public function testOfficerSeesOwnRequestDetailWithAuditTrail(): void
    {
        $subjects = [['national_id' => '70-111222 K 33', 'label' => 'Suspect Alpha']];
        $id = $this->zrp->request($this->team['officer_id'], ['reference' => 'IA-2026-DETAIL'], $subjects);
        $this->actingAs($this->team['officer_id'])->get('/zrp/requests/' . $id)->assertOk()
            ->assertSee('IA-2026-DETAIL')
            ->assertSee(ZrpFactory::DOCKET)
            ->assertSee(ZrpFactory::PURPOSE)
            ->assertSee('Suspect Alpha')
            ->assertSee('Awaiting approval')
            ->assertSee('Request details viewed')
            ->assertDontSee('70-111222');
        $this->assertAudited('zrp.request.view', 'success', $id);
    }

    public function testAnotherOfficerOfTheSameInstitutionGets403(): void
    {
        $id = $this->zrp->request($this->team['officer_id']);
        $this->actingAs($this->team['officer2_id'])->get('/zrp/requests/' . $id)->assertForbidden();
        $this->assertAudited('security.access_denied', 'denied');
        $this->assertSame(0, $this->auditCount('zrp.request.view'));
    }

    public function testUsersOfAnotherInstitutionGet403EvenWithAValidId(): void
    {
        $id = $this->zrp->request($this->team['officer_id']);
        $other = $this->zrp->team();
        $this->actingAs($other['officer_id'])->get('/zrp/requests/' . $id)->assertForbidden();
        $this->actingAs($other['supervisor_id'])->get('/zrp/requests/' . $id)->assertForbidden();
        $this->assertSame(2, $this->auditCount('security.access_denied'));
    }

    public function testUnknownRequestIs404(): void
    {
        $this->actingAs($this->team['officer_id']);
        $this->get('/zrp/requests/00000000-0000-4000-8000-000000000000')->assertNotFound();
        $this->get('/zrp/requests/not-a-uuid')->assertNotFound();
    }

    public function testOfficerOfANonInvestigativeInstitutionCannotSubmit(): void
    {
        $bank = $this->factory->institution('bank', 'confirmation');
        $officer = $this->factory->user('institution.officer', ['institution_id' => $bank]);
        $this->actingAs($officer);
        $this->get('/zrp/requests/new')->assertForbidden();
        $this->post('/zrp/requests', $this->validInput())->assertForbidden();
        $this->assertSame(0, $this->requestCount($officer));
    }
}
