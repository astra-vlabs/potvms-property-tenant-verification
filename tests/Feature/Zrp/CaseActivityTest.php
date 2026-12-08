<?php

declare(strict_types=1);

namespace Tests\Feature\Zrp;

use App\Core\ArraySessionStore;
use Tests\Support\FeatureTestCase;
use Tests\Support\ZrpFactory;

/**
 * FR14–FR16 — case management on an investigative access grant (§5.9): encrypted case
 * notes, subject additions and extensions that need a supervisor (extension capped at
 * zrp_max_access_days from now, decided_by ≠ requested_by), flags, revocation and closing
 * the case. Every action is audited (zrp.note.add, zrp.subject.request/decide,
 * zrp.extension.request/decide, zrp.flag.raise/resolve, zrp.request.revoke, zrp.case.close).
 */
final class CaseActivityTest extends FeatureTestCase
{
    private ZrpFactory $zrp;

    /** @var array{institution_id: string, officer_id: string, officer2_id: string, supervisor_id: string, supervisor2_id: string} */
    private array $team;

    private string $grant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->zrp = new ZrpFactory($this->factory);
        $this->team = $this->zrp->team();
        $this->grant = $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id'], ['reference' => 'IA-2026-ACTV01'], [
            ['national_id' => '70-111222 K 33', 'label' => 'Suspect Alpha'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function grantRow(): array
    {
        return (array) $this->db->fetchOne('SELECT * FROM investigative_access_requests WHERE id = ?', [$this->grant]);
    }

    // ------------------------------------------------------------------ notes

    public function testOfficerAddsAnEncryptedCaseNote(): void
    {
        $this->actingAs($this->team['officer_id']);
        $note = ['note' => 'Visited the address; neighbour confirms occupancy.', 'return_to' => 'case'];
        $this->post('/zrp/requests/' . $this->grant . '/notes', $note)
            ->assertRedirect('/zrp/cases/' . $this->grant)->follow()->assertOk()
            ->assertSee('Visited the address; neighbour confirms occupancy.');
        $stored = (string) $this->db->fetchValue('SELECT note_encrypted FROM investigative_case_notes WHERE request_id = ?', [$this->grant]);
        $this->assertStringNotContainsString('neighbour', $stored);
        $this->assertAudited('zrp.note.add', 'success', $this->grant);
        $this->assertStringNotContainsString('neighbour', (string) $this->auditEntries('zrp.note.add')[0]['context']);
    }

    public function testSupervisorOfTheSameInstitutionAddsANote(): void
    {
        $this->actingAs($this->team['supervisor_id']);
        $this->post('/zrp/requests/' . $this->grant . '/notes', ['note' => 'Reviewed progress with the officer today.'])
            ->assertRedirect('/zrp/requests/' . $this->grant)->follow()->assertOk()
            ->assertSee('Reviewed progress with the officer today.')->assertSee('Insp. Test Supervisor');
        $this->assertAudited('zrp.note.add', 'success', $this->grant);
    }

    public function testNotesAreRefusedToOtherOfficersAndOtherInstitutions(): void
    {
        $other = $this->zrp->team();
        $path = '/zrp/requests/' . $this->grant . '/notes';
        $this->actingAs($this->team['officer2_id'])->post($path, ['note' => 'Should not be stored.'])->assertForbidden();
        $this->actingAs($other['supervisor_id'])->post($path, ['note' => 'Should not be stored.'])->assertForbidden();
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM investigative_case_notes WHERE request_id = ?', [$this->grant]));
        $this->assertSame(2, $this->auditCount('security.access_denied'));
    }

    public function testClosedRequestsAreReadOnly(): void
    {
        $this->db->run('UPDATE investigative_access_requests SET closed_at = NOW() WHERE id = ?', [$this->grant]);
        $this->actingAs($this->team['officer_id']);
        $this->get('/zrp/requests/' . $this->grant)->assertOk()->assertSee('This case is closed');
        $this->post('/zrp/requests/' . $this->grant . '/notes', ['note' => 'Too late for this note.'])->assertRedirect()
            ->follow()->assertSee('read-only');
        $this->assertSame(0, $this->auditCount('zrp.note.add'));
    }

    // ------------------------------------------------------------------ subjects

    public function testSubjectRequestsAreValidatedAndDeduplicated(): void
    {
        $this->actingAs($this->team['officer_id']);
        $this->get('/zrp/cases/' . $this->grant);
        $this->post('/zrp/cases/' . $this->grant . '/subjects', ['subject_type' => 'national_id', 'subject_identifier' => '12345'])
            ->assertRedirect('/zrp/cases/' . $this->grant)->follow()->assertSee('National ID must look like');
        $this->post('/zrp/cases/' . $this->grant . '/subjects', ['subject_type' => 'national_id', 'subject_identifier' => '70 111222 k 33'])
            ->assertRedirect('/zrp/cases/' . $this->grant)->follow()->assertSee('already part of the request');
        $this->assertSame(0, $this->auditCount('zrp.subject.request'));

        $this->post('/zrp/cases/' . $this->grant . '/subjects', ['subject_type' => 'passport', 'subject_identifier' => 'FN998877'])
            ->assertRedirect('/zrp/cases/' . $this->grant);
        $row = $this->db->fetchOne("SELECT * FROM investigative_access_subjects WHERE request_id = ? AND status = 'pending'", [$this->grant]);
        $this->assertNotNull($row);
        $this->assertNotNull($row['subject_passport_hash']);
        $entry = $this->auditEntries('zrp.subject.request')[0];
        $this->assertNotNull($entry['query_digest']);
        $this->assertStringNotContainsString('FN998877', (string) json_encode($entry));
    }

    /**
     * Review finding [MEDIUM]: the identifier and label of a subject addition are never
     * flashed to the session nor written back into the form after an error (fields named
     * subject_* so the kernel drops them). The new expiry of the extension form may be kept.
     */
    public function testSubjectIdentifierIsNeverRepopulatedAfterAnError(): void
    {
        $this->actingAs($this->team['officer_id']);
        $this->get('/zrp/cases/' . $this->grant);
        $response = $this->post('/zrp/cases/' . $this->grant . '/subjects', [
            'subject_type' => 'national_id',
            'subject_identifier' => '70 111222 k 33',
            'subject_label' => 'Codename Juliet',
        ])->assertRedirect('/zrp/cases/' . $this->grant);

        $old = ArraySessionStore::read($this->sessionId, '_flash_new')['_old_input'] ?? [];
        $this->assertArrayNotHasKey('subject_identifier', $old);
        $this->assertArrayNotHasKey('subject_label', $old);
        $response->follow()->assertOk()
            ->assertSee('already part of the request')
            ->assertSee('never stored, only a keyed hash')
            ->assertDontSee('111222')
            ->assertDontSee('Codename Juliet');
        $this->assertSame(0, $this->auditCount('zrp.subject.request'));
    }

    public function testSubjectAdditionsNeedAnActiveGrant(): void
    {
        $pending = $this->zrp->request($this->team['officer_id']);
        $this->actingAs($this->team['officer_id'])
            ->post('/zrp/cases/' . $pending . '/subjects', ['subject_type' => 'passport', 'subject_identifier' => 'FN998877'])
            ->assertRedirect('/zrp/requests/' . $pending);
        $this->assertSame(0, $this->auditCount('zrp.subject.request'));
    }

    public function testSupervisorCannotDecideASubjectOfAnotherInstitution(): void
    {
        $subject = $this->zrp->subject($this->grant, $this->team['officer_id'], ['passport' => 'FN998877']);
        $other = $this->zrp->team();
        $this->actingAs($other['supervisor_id'])->post('/zrp/approvals/subjects/' . $subject, ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($this->team['officer_id'])->post('/zrp/approvals/subjects/' . $subject, ['decision' => 'approve'])->assertForbidden();
        $this->assertSame('pending', $this->db->fetchValue('SELECT status FROM investigative_access_subjects WHERE id = ?', [$subject]));
    }

    // ------------------------------------------------------------------ extensions

    public function testOfficerRequestsAnExtensionAndASupervisorApprovesIt(): void
    {
        $newExpiry = date('Y-m-d\TH:i', strtotime('+20 days'));
        $this->actingAs($this->team['officer_id']);
        $input = ['requested_expires_at' => $newExpiry, 'reason' => 'Suspect moved; tracing continues.'];
        $this->post('/zrp/cases/' . $this->grant . '/extensions', $input)
            ->assertRedirect('/zrp/cases/' . $this->grant)->follow()->assertSee('already awaiting a supervisor');
        $extension = $this->db->fetchOne('SELECT * FROM investigative_extensions WHERE request_id = ?', [$this->grant]);
        $this->assertNotNull($extension);
        $this->assertSame('pending', $extension['status']);
        $this->assertStringNotContainsString('tracing', (string) $extension['reason_encrypted']);
        $this->assertAudited('zrp.extension.request', 'success', $this->grant);
        $before = $this->grantRow()['expires_at'];

        $this->actingAs($this->team['supervisor_id'])->get('/zrp/approvals')->assertOk()->assertSee('Suspect moved; tracing continues.');
        $this->post('/zrp/approvals/extensions/' . $extension['id'], ['decision' => 'approve', 'note' => 'Granted once.'])
            ->assertRedirect('/zrp/approvals');

        $this->assertSame(str_replace('T', ' ', $newExpiry) . ':00', $this->grantRow()['expires_at']);
        $this->assertNotSame($before, $this->grantRow()['expires_at']);
        $decided = $this->db->fetchOne('SELECT * FROM investigative_extensions WHERE id = ?', [$extension['id']]);
        $this->assertSame('approved', $decided['status']);
        $this->assertSame($this->team['supervisor_id'], $decided['decided_by']);
        $this->assertAudited('zrp.extension.decide', 'success', $this->grant);
    }

    public function testExtensionIsCappedAtThirtyDaysFromNow(): void
    {
        $this->actingAs($this->team['officer_id']);
        $this->get('/zrp/cases/' . $this->grant);
        $this->post('/zrp/cases/' . $this->grant . '/extensions', [
            'requested_expires_at' => date('Y-m-d\TH:i', strtotime('+31 days')),
            'reason' => 'Need a long extension please.',
        ])->assertRedirect()->follow()->assertSee('no more than 30 days from now');
        $this->post('/zrp/cases/' . $this->grant . '/extensions', [
            'requested_expires_at' => date('Y-m-d\TH:i', strtotime('+1 day')),
            'reason' => 'Shorter than the current expiry.',
        ])->assertRedirect()->follow()->assertSee('later than the current expiry');
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM investigative_extensions WHERE request_id = ?', [$this->grant]));
        $this->assertSame(0, $this->auditCount('zrp.extension.request'));
    }

    public function testApprovingAnExtensionRechecksTheCapAtDecisionTime(): void
    {
        // Requested long ago for a date now beyond the 30-day window.
        $extension = $this->zrp->extension($this->grant, $this->team['officer_id'], date('Y-m-d H:i:s', strtotime('+35 days')));
        $before = $this->grantRow()['expires_at'];
        $this->actingAs($this->team['supervisor_id'])->post('/zrp/approvals/extensions/' . $extension, ['decision' => 'approve'])
            ->assertRedirect('/zrp/approvals')->follow()->assertSee('no more than 30 days from now');
        $this->assertSame($before, $this->grantRow()['expires_at']);
        $this->assertSame('pending', $this->db->fetchValue('SELECT status FROM investigative_extensions WHERE id = ?', [$extension]));
    }

    public function testDeniedExtensionKeepsTheExpiry(): void
    {
        $extension = $this->zrp->extension($this->grant, $this->team['officer_id'], date('Y-m-d H:i:s', strtotime('+20 days')));
        $before = $this->grantRow()['expires_at'];
        $this->actingAs($this->team['supervisor_id'])
            ->post('/zrp/approvals/extensions/' . $extension, ['decision' => 'deny', 'note' => 'Show progress first.'])
            ->assertRedirect('/zrp/approvals');
        $this->assertSame($before, $this->grantRow()['expires_at']);
        $this->assertSame('denied', $this->db->fetchValue('SELECT status FROM investigative_extensions WHERE id = ?', [$extension]));
        $this->assertStringContainsString('"decision":"deny"', (string) $this->auditEntries('zrp.extension.decide')[0]['context']);
    }

    public function testExtensionRequesterCannotDecideIt(): void
    {
        // A supervisor who also holds a grant of their own (e.g. promoted officer).
        $ownGrant = $this->zrp->approvedRequest($this->team['supervisor2_id'], $this->team['supervisor_id']);
        $extension = $this->zrp->extension($ownGrant, $this->team['supervisor2_id'], date('Y-m-d H:i:s', strtotime('+20 days')));
        $this->actingAs($this->team['supervisor2_id'])->post('/zrp/approvals/extensions/' . $extension, ['decision' => 'approve'])->assertForbidden();
        $this->assertSame('pending', $this->db->fetchValue('SELECT status FROM investigative_extensions WHERE id = ?', [$extension]));
        $this->expectException(\PDOException::class);
        $this->db->run('UPDATE investigative_extensions SET decided_by = requested_by WHERE id = ?', [$extension]);
    }

    // ------------------------------------------------------------------ flags

    public function testOfficerRaisesAFlagAndASupervisorResolvesIt(): void
    {
        $this->actingAs($this->team['officer_id']);
        $this->post('/zrp/cases/' . $this->grant . '/flags', ['flag_type' => 'data_quality', 'flag_note' => 'Address on record looks outdated.'])
            ->assertRedirect('/zrp/cases/' . $this->grant);
        $flag = $this->db->fetchOne('SELECT * FROM investigative_flags WHERE request_id = ?', [$this->grant]);
        $this->assertNotNull($flag);
        $this->assertSame('open', $flag['status']);
        $this->assertStringNotContainsString('outdated', (string) $flag['note_encrypted']);
        $this->assertAudited('zrp.flag.raise', 'success', $this->grant);

        $this->actingAs($this->team['supervisor_id'])->get('/zrp/approvals')->assertOk()->assertSee('Address on record looks outdated.');
        $this->post('/zrp/approvals/flags/' . $flag['id'] . '/resolve')->assertRedirect('/zrp/approvals');
        $resolved = $this->db->fetchOne('SELECT * FROM investigative_flags WHERE id = ?', [$flag['id']]);
        $this->assertSame('resolved', $resolved['status']);
        $this->assertSame($this->team['supervisor_id'], $resolved['resolved_by']);
        $this->assertAudited('zrp.flag.resolve', 'success', $this->grant);
    }

    public function testUrgentFlagOnAPendingRequestReachesTheReviewQueue(): void
    {
        $pending = $this->zrp->request($this->team['officer_id'], ['reference' => 'IA-2026-URGENT']);
        $this->actingAs($this->team['officer_id'])->post('/zrp/cases/' . $pending . '/flags', [
            'flag_type' => 'urgent', 'flag_note' => 'Suspect may leave the country tonight.', 'return_to' => 'request',
        ])->assertRedirect('/zrp/requests/' . $pending);
        $this->actingAs($this->team['supervisor_id'])->get('/zrp/review')->assertOk()->assertSee('IA-2026-URGENT')->assertSee('Urgent');
    }

    public function testFlagsOfAnotherInstitutionCannotBeResolved(): void
    {
        $flag = $this->zrp->flag($this->grant, $this->team['officer_id']);
        $other = $this->zrp->team();
        $this->actingAs($other['supervisor_id'])->post('/zrp/approvals/flags/' . $flag . '/resolve')->assertForbidden();
        $this->assertSame('open', $this->db->fetchValue('SELECT status FROM investigative_flags WHERE id = ?', [$flag]));
    }

    public function testInvalidFlagIsRejected(): void
    {
        $this->actingAs($this->team['officer_id']);
        $this->get('/zrp/cases/' . $this->grant);
        $this->post('/zrp/cases/' . $this->grant . '/flags', ['flag_type' => 'gossip', 'flag_note' => 'Something else entirely.'])
            ->assertRedirect()->follow()->assertSee('Flag type has an invalid value.');
        $this->post('/zrp/cases/' . $this->grant . '/flags', ['flag_type' => 'other', 'flag_note' => 'Hm'])
            ->assertRedirect()->follow()->assertSee('at least 5 characters');
        $this->assertSame(0, $this->auditCount('zrp.flag.raise'));
    }

    // ------------------------------------------------------------------ close and revoke

    public function testOfficerClosesTheCaseAndAccessEnds(): void
    {
        $this->actingAs($this->team['officer_id']);
        $this->post('/zrp/cases/' . $this->grant . '/close')->assertRedirect('/zrp/requests/' . $this->grant)
            ->follow()->assertOk()->assertSee('closed on')->assertSee('Closed');
        $this->assertNotNull($this->grantRow()['closed_at']);
        $this->assertSame('approved', $this->grantRow()['status']);
        $this->assertAudited('zrp.case.close', 'success', $this->grant);
        $this->get('/zrp/cases/' . $this->grant)->assertForbidden();
        $this->post('/zrp/cases/' . $this->grant . '/close')->assertRedirect('/zrp/requests/' . $this->grant);
        $this->assertSame(1, $this->auditCount('zrp.case.close'));

        $this->actingAs($this->team['supervisor_id'])->get('/zrp/grants')->assertOk()->assertDontSee('IA-2026-ACTV01');
    }

    public function testAnotherOfficerCannotCloseTheCase(): void
    {
        $this->actingAs($this->team['officer2_id'])->post('/zrp/cases/' . $this->grant . '/close')->assertForbidden();
        $this->assertNull($this->grantRow()['closed_at']);
    }

    public function testSupervisorRevokesAnActiveGrantWithAnEncryptedReason(): void
    {
        $this->actingAs($this->team['supervisor_id'])->get('/zrp/grants')->assertOk()->assertSee('IA-2026-ACTV01')->assertSee('Revoke');
        $this->assertAudited('zrp.grant.list', 'success');
        $this->post('/zrp/grants/' . $this->grant . '/revoke', ['reason' => 'Docket withdrawn by the prosecutor.'])
            ->assertRedirect('/zrp/grants')->follow()->assertOk()->assertSee('revoked on')->assertSee('No active grants.');

        $row = $this->grantRow();
        $this->assertSame('revoked', $row['status']);
        $this->assertSame($this->team['supervisor_id'], $row['revoked_by']);
        $this->assertNotNull($row['revoked_at']);
        $this->assertStringNotContainsString('Docket withdrawn', (string) $row['revoke_reason_encrypted']);
        $this->assertAudited('zrp.request.revoke', 'success', $this->grant);
        $this->assertStringNotContainsString('Docket withdrawn', (string) $this->auditEntries('zrp.request.revoke')[0]['context']);
    }

    public function testRevocationNeedsAReasonAndAnActiveGrant(): void
    {
        $this->actingAs($this->team['supervisor_id']);
        $this->get('/zrp/grants');
        $this->post('/zrp/grants/' . $this->grant . '/revoke', ['reason' => 'short'])->assertRedirect()
            ->follow()->assertSee('at least 10 characters');
        $pending = $this->zrp->request($this->team['officer_id']);
        $this->post('/zrp/grants/' . $pending . '/revoke', ['reason' => 'Nothing to revoke yet.'])->assertRedirect('/zrp/grants')
            ->follow()->assertSee('Only an active grant can be revoked.');
        $this->assertSame('approved', $this->grantRow()['status']);
        $this->assertSame(0, $this->auditCount('zrp.request.revoke'));
    }

    public function testRevocationIsLimitedToTheOwnInstitutionAndNeverOwnRequests(): void
    {
        $other = $this->zrp->team();
        $path = '/zrp/grants/' . $this->grant . '/revoke';
        $this->actingAs($other['supervisor_id'])->post($path, ['reason' => 'Cross-institution attempt.'])->assertForbidden();
        $this->actingAs($this->team['officer_id'])->post($path, ['reason' => 'Officer attempt to revoke.'])->assertForbidden();
        $ownGrant = $this->zrp->approvedRequest($this->team['supervisor2_id'], $this->team['supervisor_id']);
        $this->actingAs($this->team['supervisor2_id'])
            ->post('/zrp/grants/' . $ownGrant . '/revoke', ['reason' => 'Revoking my own request.'])
            ->assertForbidden();
        $this->assertSame('approved', $this->grantRow()['status']);
        $this->assertSame(3, $this->auditCount('security.access_denied'));
    }

    /**
     * §5.9 lifecycle review: once a grant is revoked (or expires, or is closed) a subject
     * addition or extension still awaiting a supervisor can never be decided. The request
     * page shows it as lapsed instead of "awaiting approval", and the grant's expiry as the
     * scheduled one, not as the moment access ends.
     */
    public function testPendingAdditionsLapseWhenTheGrantIsRevoked(): void
    {
        $this->zrp->subject($this->grant, $this->team['officer_id'], ['passport' => 'FN998877', 'label' => 'Late addition']);
        $this->zrp->extension($this->grant, $this->team['officer_id'], date('Y-m-d H:i:s', strtotime('+20 days')));
        $this->actingAs($this->team['officer_id'])->get('/zrp/requests/' . $this->grant)->assertOk()
            ->assertSee('Awaiting approval')->assertSee('Access ends')->assertDontSee('Lapsed');

        $this->actingAs($this->team['supervisor2_id'])
            ->post('/zrp/grants/' . $this->grant . '/revoke', ['reason' => 'Docket withdrawn by the prosecutor.'])
            ->assertRedirect('/zrp/grants');

        $page = $this->actingAs($this->team['officer_id'])->get('/zrp/requests/' . $this->grant)->assertOk()
            ->assertSee('Late addition')
            ->assertSee('Scheduled expiry')
            ->assertDontSee('Awaiting approval')
            ->assertDontSee('Access ends');
        $this->assertSame(2, substr_count($page->body(), 'Lapsed (access ended)'));
        $this->actingAs($this->team['supervisor_id'])->get('/zrp/approvals')->assertOk()
            ->assertDontSee('Late addition')->assertSee('No extension requests are waiting.');
    }

    public function testApprovalsPageIsAuditedAndScopedToTheInstitution(): void
    {
        $this->zrp->subject($this->grant, $this->team['officer_id'], ['passport' => 'FN998877', 'label' => 'Own institution subject']);
        $other = $this->zrp->team();
        $otherGrant = $this->zrp->approvedRequest($other['officer_id'], $other['supervisor_id']);
        $this->zrp->subject($otherGrant, $other['officer_id'], ['passport' => 'FN112233', 'label' => 'Other institution subject']);

        $this->actingAs($this->team['supervisor_id'])->get('/zrp/approvals')->assertOk()
            ->assertSee('Own institution subject')->assertDontSee('Other institution subject');
        $this->assertAudited('zrp.approval.list', 'success');
    }
}
