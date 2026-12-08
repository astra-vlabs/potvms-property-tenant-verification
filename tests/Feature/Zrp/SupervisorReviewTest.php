<?php

declare(strict_types=1);

namespace Tests\Feature\Zrp;

use Tests\Support\FeatureTestCase;
use Tests\Support\ZrpFactory;

/**
 * FR14 — a supervisor of the SAME institution decides a pending request: approve the full
 * scope, approve a narrower scope and/or shorter expiry, or deny with an encrypted reason.
 * §4.2 separation of duties: an officer can never approve their own request, and a
 * supervisor can never decide a request they submitted (guard + CHECK constraint).
 * TC15 record-level isolation across institutions.
 */
final class SupervisorReviewTest extends FeatureTestCase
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
     * @return array<string, mixed>
     */
    private function row(string $id): array
    {
        return (array) $this->db->fetchOne('SELECT * FROM investigative_access_requests WHERE id = ?', [$id]);
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function approveAll(array $extra = []): array
    {
        return $extra + [
            'decision' => 'approve',
            'approve_identity_summary' => '1',
            'approve_current_residence' => '1',
            'approve_tenancy_history' => '1',
        ];
    }

    public function testQueueShowsOnlyPendingRequestsOfOwnInstitution(): void
    {
        $this->zrp->request($this->team['officer_id'], ['reference' => 'IA-2026-PEND01']);
        $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id'], ['reference' => 'IA-2026-APPR01']);
        $other = $this->zrp->team();
        $this->zrp->request($other['officer_id'], ['reference' => 'IA-2026-ELSE01']);

        $this->actingAs($this->team['supervisor_id'])->get('/zrp/review')->assertOk()
            ->assertSee('IA-2026-PEND01')->assertDontSee('IA-2026-APPR01')->assertDontSee('IA-2026-ELSE01')
            ->assertSee(ZrpFactory::DOCKET)->assertSee('Sgt. Test Officer');
        $this->assertAudited('zrp.review.list', 'success');
    }

    public function testReviewPageShowsTheRequestAndTheDecisionForms(): void
    {
        $subjects = [['national_id' => '70-111222 K 33', 'label' => 'Suspect Alpha']];
        $id = $this->zrp->request($this->team['officer_id'], ['reference' => 'IA-2026-REVIEW'], $subjects);
        $this->actingAs($this->team['supervisor_id'])->get('/zrp/review/' . $id)->assertOk()
            ->assertSee('IA-2026-REVIEW')->assertSee(ZrpFactory::PURPOSE)->assertSee(ZrpFactory::BASIS)
            ->assertSee('Suspect Alpha')->assertSee('Approve access')->assertSee('Deny request')
            ->assertSeeRaw('data-confirm=');
        $this->assertAudited('zrp.request.view', 'success', $id);
    }

    public function testSupervisorApprovesTheFullScope(): void
    {
        $id = $this->zrp->request($this->team['officer_id'], [], [['national_id' => '70-111222 K 33']]);
        $requested = $this->row($id)['requested_expires_at'];

        $this->actingAs($this->team['supervisor_id'])->post('/zrp/review/' . $id, $this->approveAll())
            ->assertRedirect('/zrp/review')->follow()->assertSee('approved on');

        $row = $this->row($id);
        $this->assertSame('approved', $row['status']);
        $this->assertSame('identity_summary,current_residence,tenancy_history', $row['approved_scope']);
        $this->assertSame(substr((string) $requested, 0, 16), substr((string) $row['expires_at'], 0, 16));
        $this->assertSame($this->team['supervisor_id'], $row['decided_by']);
        $this->assertNotNull($row['decided_at']);
        $this->assertSame('approved', $this->db->fetchValue('SELECT status FROM investigative_access_subjects WHERE request_id = ?', [$id]));
        $this->assertAudited('zrp.request.decide', 'success', $id);
        $context = (string) $this->auditEntries('zrp.request.decide')[0]['context'];
        $this->assertStringContainsString('"decision":"approve"', $context);
        $this->assertStringContainsString('"narrowed":false', $context);
    }

    public function testSupervisorApprovesANarrowerScopeAndShorterExpiry(): void
    {
        $id = $this->zrp->request($this->team['officer_id']);
        $shorter = date('Y-m-d\TH:i', strtotime('+3 days'));

        $this->actingAs($this->team['supervisor_id'])->post('/zrp/review/' . $id, [
            'decision' => 'approve',
            'approve_current_residence' => '1',
            'expires_at' => $shorter,
            'reason' => 'Current residence only; history is not needed yet.',
        ])->assertRedirect('/zrp/review')->follow()->assertSee('with a narrowed scope');

        $row = $this->row($id);
        $this->assertSame('approved', $row['status']);
        $this->assertSame('current_residence', $row['approved_scope']);
        $this->assertSame(str_replace('T', ' ', $shorter) . ':00', $row['expires_at']);
        $this->assertStringNotContainsString('history is not needed', (string) $row['decision_reason_encrypted']);
        $context = (string) $this->auditEntries('zrp.request.decide')[0]['context'];
        $this->assertStringContainsString('"narrowed":true', $context);
        $this->assertStringContainsString('"expiry_shortened":true', $context);
    }

    public function testApprovedScopeCanOnlyNarrowTheRequest(): void
    {
        $id = $this->zrp->request($this->team['officer_id'], ['requested_scope' => 'current_residence']);
        $this->actingAs($this->team['supervisor_id']);
        $this->get('/zrp/review/' . $id);
        $this->post('/zrp/review/' . $id, $this->approveAll())->assertRedirect('/zrp/review/' . $id)
            ->follow()->assertSee('can only narrow what the officer requested');
        $this->post('/zrp/review/' . $id, ['decision' => 'approve'])->assertRedirect()
            ->follow()->assertSee('Approve at least one scope');
        $this->assertSame('pending', $this->row($id)['status']);
    }

    public function testExpiryCannotBeLongerThanRequested(): void
    {
        $id = $this->zrp->request($this->team['officer_id'], ['requested_expires_at' => date('Y-m-d H:i:s', strtotime('+5 days'))]);
        $this->actingAs($this->team['supervisor_id']);
        $this->get('/zrp/review/' . $id);
        $this->post('/zrp/review/' . $id, $this->approveAll(['expires_at' => date('Y-m-d\TH:i', strtotime('+6 days'))]))
            ->assertRedirect()->follow()->assertSee('Expiry can only be shortened');
        $this->assertSame('pending', $this->row($id)['status']);
    }

    public function testARequestWhoseRequestedExpiryPassedCannotBeApproved(): void
    {
        $id = $this->zrp->request($this->team['officer_id'], ['requested_expires_at' => date('Y-m-d H:i:s', strtotime('-1 hour'))]);
        $this->actingAs($this->team['supervisor_id']);
        $this->get('/zrp/review/' . $id);
        $this->post('/zrp/review/' . $id, $this->approveAll())->assertRedirect()->follow()->assertSee('requested expiry has already passed');
        $this->assertSame('pending', $this->row($id)['status']);
    }

    public function testSupervisorDeniesWithAnEncryptedReason(): void
    {
        $id = $this->zrp->request($this->team['officer_id'], [], [['national_id' => '70-111222 K 33']]);
        $this->actingAs($this->team['supervisor_id'])->post('/zrp/review/' . $id, [
            'decision' => 'deny',
            'reason' => 'No link between the subject and the docket is shown.',
        ])->assertRedirect('/zrp/review');

        $row = $this->row($id);
        $this->assertSame('denied', $row['status']);
        $this->assertNull($row['approved_scope']);
        $this->assertNull($row['expires_at']);
        $this->assertStringNotContainsString('No link', (string) $row['decision_reason_encrypted']);
        $reason = $this->factory->crypto()->decrypt((string) $row['decision_reason_encrypted']);
        $this->assertSame('No link between the subject and the docket is shown.', $reason);
        $this->assertSame('denied', $this->db->fetchValue('SELECT status FROM investigative_access_subjects WHERE request_id = ?', [$id]));
        $this->assertAudited('zrp.request.decide', 'success', $id);

        $this->actingAs($this->team['officer_id'])->get('/zrp/requests/' . $id)->assertOk()
            ->assertSee('Denied')->assertSee('No link between the subject and the docket is shown.');
    }

    public function testDenialNeedsAReason(): void
    {
        $id = $this->zrp->request($this->team['officer_id']);
        $this->actingAs($this->team['supervisor_id']);
        $this->get('/zrp/review/' . $id);
        $this->post('/zrp/review/' . $id, ['decision' => 'deny', 'reason' => 'No'])->assertRedirect()
            ->follow()->assertSee('Give a reason of at least 10 characters');
        $this->assertSame('pending', $this->row($id)['status']);
        $this->assertSame(0, $this->auditCount('zrp.request.decide'));
    }

    public function testARequestCannotBeDecidedTwice(): void
    {
        $id = $this->zrp->request($this->team['officer_id']);
        $this->actingAs($this->team['supervisor_id']);
        $this->post('/zrp/review/' . $id, $this->approveAll())->assertRedirect('/zrp/review');
        $this->actingAs($this->team['supervisor2_id']);
        $this->post('/zrp/review/' . $id, ['decision' => 'deny', 'reason' => 'Changed my mind about this one.'])
            ->assertRedirect('/zrp/review')->follow()->assertSee('already been decided');
        $this->assertSame('approved', $this->row($id)['status']);
        $this->assertSame(1, $this->auditCount('zrp.request.decide'));
    }

    public function testOfficerCannotApproveOwnRequest(): void
    {
        $id = $this->zrp->request($this->team['officer_id']);
        $this->actingAs($this->team['officer_id']);
        $this->get('/zrp/review/' . $id)->assertForbidden();
        $this->post('/zrp/review/' . $id, $this->approveAll())->assertForbidden();
        $this->assertSame('pending', $this->row($id)['status']);
        $this->assertSame(2, $this->auditCount('security.access_denied'));
    }

    public function testSupervisorCannotDecideARequestTheySubmitted(): void
    {
        // e.g. an officer later promoted to supervisor: their old request is still theirs.
        $id = $this->zrp->request($this->team['supervisor_id'], ['reference' => 'IA-2026-SELF01']);
        $this->actingAs($this->team['supervisor_id']);
        $this->get('/zrp/review')->assertOk()->assertSee('IA-2026-SELF01')->assertSee('Submitted by you');
        $this->get('/zrp/review/' . $id)->assertForbidden();
        $this->post('/zrp/review/' . $id, $this->approveAll())->assertForbidden();
        $this->assertSame('pending', $this->row($id)['status']);
        $this->assertNull($this->row($id)['decided_by']);
        $this->assertSame(2, $this->auditCount('security.access_denied'));

        // A different supervisor of the institution can decide it.
        $this->actingAs($this->team['supervisor2_id'])->post('/zrp/review/' . $id, $this->approveAll())->assertRedirect('/zrp/review');
        $this->assertSame('approved', $this->row($id)['status']);
    }

    public function testTheDatabaseAlsoRejectsASelfDecision(): void
    {
        $id = $this->zrp->request($this->team['officer_id']);
        $this->expectException(\PDOException::class);
        $this->db->run('UPDATE investigative_access_requests SET decided_by = officer_user_id WHERE id = ?', [$id]);
    }

    public function testSupervisorOfAnotherInstitutionGets403(): void
    {
        $id = $this->zrp->request($this->team['officer_id']);
        $other = $this->zrp->team();
        $this->actingAs($other['supervisor_id']);
        $this->get('/zrp/review/' . $id)->assertForbidden();
        $this->post('/zrp/review/' . $id, $this->approveAll())->assertForbidden();
        $this->assertSame('pending', $this->row($id)['status']);
        $this->assertSame(2, $this->auditCount('security.access_denied'));
    }

    public function testSupervisorSeesInstitutionRequestsInDetailButNotOtherInstitutions(): void
    {
        $id = $this->zrp->approvedRequest($this->team['officer2_id'], $this->team['supervisor_id'], ['reference' => 'IA-2026-GRANT1']);
        $this->actingAs($this->team['supervisor2_id'])->get('/zrp/requests/' . $id)->assertOk()
            ->assertSee('IA-2026-GRANT1')->assertSee('Revoke access')->assertDontSee('Open case');
    }
}
