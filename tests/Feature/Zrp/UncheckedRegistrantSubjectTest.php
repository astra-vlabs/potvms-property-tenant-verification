<?php

declare(strict_types=1);

namespace Tests\Feature\Zrp;

use App\Core\Hasher;
use App\Repositories\InvestigativeSubjectDataRepository;
use Tests\Support\FeatureTestCase;

/**
 * Registration oracle ([Blueprint decision], RegistrationService) on the ZRP side (§5.9, FR15):
 * an investigative subject resolves only to a profile whose identity an administrator has
 * checked. An email-confirmed but unchecked self-registration — which may have typed someone
 * else's number — is "no POTVMS record": the officer never sees the registrant's typed name as
 * the identity of that number, and no §5.9 access notice is scheduled for the registrant (which
 * would otherwise tell them, months later, that the number was free when they registered it).
 *
 * The profile id stored with a subject at submission is never trusted: every case view
 * resolves the subject again (checked, active, still holding the number) and uses that id for
 * the record shown, the zrp.access.view entry and so the notice scheduled when access ends. A
 * stored id of a holder suspended since, of an unchecked profile, or of a profile that no
 * longer holds the number is ignored.
 */
final class UncheckedRegistrantSubjectTest extends FeatureTestCase
{
    use NoticesScenario;

    private const NUMBER = '49-135792 K 64';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNotices();
    }

    /**
     * @return array{user_id: string, profile_id: string, national_id: string, tvms_reference: string}
     */
    private function confirmedUncheckedRegistrant(): array
    {
        $registrant = $this->factory->tenant('pending', [
            'full_name_encrypted' => $this->factory->crypto()->encrypt('Typed Impostor Name'),
        ], self::NUMBER);
        $this->db->run("UPDATE users SET status = 'active', email_verified_at = NOW() WHERE id = ?", [$registrant['user_id']]);

        return $registrant;
    }

    public function testResolutionIgnoresUncheckedAndInactiveProfiles(): void
    {
        $registrant = $this->confirmedUncheckedRegistrant();
        $repo = $this->container()->get(InvestigativeSubjectDataRepository::class);
        $hash = $this->factory->hasher()->lookup(self::NUMBER, Hasher::KIND_NATIONAL_ID);

        $this->assertNull($repo->profileIdByNationalIdHash($hash), 'unchecked registration is no record');

        $this->db->run("UPDATE tenant_profiles SET trust_tier = 'identity_checked' WHERE id = ?", [$registrant['profile_id']]);
        $this->assertSame($registrant['profile_id'], $repo->profileIdByNationalIdHash($hash));

        $this->db->run("UPDATE users SET status = 'suspended' WHERE id = ?", [$registrant['user_id']]);
        $this->assertNull($repo->profileIdByNationalIdHash($hash), 'inactive account is no record');
    }

    public function testCaseShowsNoRecordAndClosingSchedulesNoNoticeForTheRegistrant(): void
    {
        $registrant = $this->confirmedUncheckedRegistrant();
        $requestId = $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id'], [], [
            ['national_id' => self::NUMBER, 'label' => 'Suspect Bravo', 'profile_id' => null],
        ]);

        $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $requestId)
            ->assertOk()
            ->assertSee('No POTVMS record')
            ->assertDontSee('Typed Impostor Name')
            ->assertDontSee($registrant['tvms_reference']);

        $this->closeCase($requestId);
        $this->assertSame(0, (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM investigative_access_notices WHERE tenant_profile_id = ?',
            [$registrant['profile_id']],
        ));
    }

    /**
     * Context of the officer's zrp.access.view entries for one subject.
     *
     * @return list<array<string, mixed>>
     */
    private function viewContexts(string $subjectId): array
    {
        $contexts = array_map(
            static fn (array $e): array => (array) json_decode((string) $e['context'], true),
            $this->auditEntries('zrp.access.view'),
        );

        return array_values(array_filter($contexts, static fn (array $c): bool => ($c['subject_id'] ?? null) === $subjectId));
    }

    private function subjectOf(string $requestId): string
    {
        return (string) $this->db->fetchValue('SELECT id FROM investigative_access_subjects WHERE request_id = ?', [$requestId]);
    }

    public function testAStoredProfileOfAHolderSuspendedSinceShowsNoRecordAndGetsNoNotice(): void
    {
        $resident = $this->zrp->residentTenant('Suspended Holder Name');
        $requestId = $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id'], [], [
            ['national_id' => $resident['tenant']['national_id'], 'label' => 'Suspect Charlie'],
        ]);
        $subjectId = $this->subjectOf($requestId);
        $this->assertSame(
            $resident['tenant']['profile_id'],
            $this->db->fetchValue('SELECT tenant_profile_id FROM investigative_access_subjects WHERE id = ?', [$subjectId]),
            'resolved (and stored) while the holder was active',
        );
        $this->db->run("UPDATE users SET status = 'suspended' WHERE id = ?", [$resident['tenant']['user_id']]);

        $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $requestId)
            ->assertOk()
            ->assertSee('No POTVMS record')
            ->assertDontSee('Suspended Holder Name')
            ->assertDontSee($resident['tenant']['tvms_reference'])
            ->assertDontSee($resident['address']);
        $contexts = $this->viewContexts($subjectId);
        $this->assertCount(1, $contexts);
        $this->assertNull($contexts[0]['tenant_profile_id']);
        $this->assertFalse($contexts[0]['record_found']);

        $this->closeCase($requestId);
        $this->assertSame(0, $this->noticeCount($requestId));
    }

    public function testAStoredProfileThatIsNotIdentityCheckedShowsNoRecordAndGetsNoNotice(): void
    {
        $registrant = $this->confirmedUncheckedRegistrant();
        // A stored id that points at the unchecked profile (e.g. written before the rule existed).
        $requestId = $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id'], [], [
            ['national_id' => self::NUMBER, 'label' => 'Suspect Delta', 'profile_id' => $registrant['profile_id']],
        ]);

        $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $requestId)
            ->assertOk()
            ->assertSee('No POTVMS record')
            ->assertDontSee('Typed Impostor Name')
            ->assertDontSee($registrant['tvms_reference']);
        $this->assertNull($this->viewContexts($this->subjectOf($requestId))[0]['tenant_profile_id']);

        $this->closeCase($requestId);
        $this->assertSame(0, $this->noticeCount($requestId));
        $this->assertSame(0, (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM investigative_access_notices WHERE tenant_profile_id = ?',
            [$registrant['profile_id']],
        ));
    }

    public function testTheProfileHoldingTheNumberNowIsShownAuditedAndNotifiedNotTheStoredOne(): void
    {
        $holder = $this->zrp->residentTenant('Current Holder Name');
        $former = $this->factory->tenant('identity_checked', [
            'full_name_encrypted' => $this->factory->crypto()->encrypt('Former Profile Name'),
        ]);
        $requestId = $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id'], [], [
            ['national_id' => $holder['tenant']['national_id'], 'label' => 'Witness Echo', 'profile_id' => $former['profile_id']],
        ]);
        $subjectId = $this->subjectOf($requestId);

        $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $requestId)
            ->assertOk()
            ->assertSee('Current Holder Name')
            ->assertSee($holder['tenant']['tvms_reference'])
            ->assertDontSee('Former Profile Name')
            ->assertDontSee($former['tvms_reference']);
        $this->assertSame($holder['tenant']['profile_id'], $this->viewContexts($subjectId)[0]['tenant_profile_id']);

        $this->closeCase($requestId);
        $this->assertSame($holder['tenant']['profile_id'], $this->noticeFor($subjectId)['tenant_profile_id']);
        $this->assertSame(1, $this->noticeCount($requestId));
    }

    public function testTheRecordAppearsOnceAnAdministratorHasCheckedTheIdentity(): void
    {
        $registrant = $this->confirmedUncheckedRegistrant();
        $requestId = $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id'], [], [
            ['national_id' => self::NUMBER, 'label' => 'Suspect Bravo', 'profile_id' => null],
        ]);
        $this->db->run("UPDATE tenant_profiles SET trust_tier = 'identity_checked' WHERE id = ?", [$registrant['profile_id']]);

        $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $requestId)
            ->assertOk()
            ->assertSee($registrant['tvms_reference']);
    }
}
