<?php

declare(strict_types=1);

namespace Tests\Feature\Zrp;

use App\Core\Hasher;
use Tests\Support\FeatureTestCase;

/**
 * §5.9 [Open question] "tenant notification policy after the case closes", closed as a
 * [Blueprint decision] (InvestigativeNoticeService): when a grant ends — the officer closes
 * the case, the expiry job expires it or a supervisor revokes it — one notice is scheduled per
 * APPROVED subject whose data was actually viewed and who has a POTVMS profile, due
 * `zrp_tenant_notice_days` after the end, in the same transaction, audited as
 * zrp.notice.schedule, idempotent. FR16 (every ZRP event audited).
 */
final class NoticesSchedulingTest extends FeatureTestCase
{
    use NoticesScenario;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNotices();
    }

    public function testClosingACaseSchedulesNoticesOnlyForViewedApprovedSubjectsWithAProfile(): void
    {
        $viewed = $this->zrp->residentTenant();
        $denied = $this->zrp->residentTenant('Denied Subject Person');
        $id = $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id'], [], [
            ['national_id' => $viewed['tenant']['national_id'], 'label' => 'Witness Alpha'],
            ['passport' => 'ZZ000111', 'label' => 'Unregistered person'],
        ]);
        $this->zrp->subject($id, $this->team['officer_id'], [
            'national_id' => $denied['tenant']['national_id'], 'status' => 'denied', 'decided_by' => $this->team['supervisor_id'],
        ]);
        $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)->assertOk();
        // Approved after the officer last looked: never viewed, so no notice.
        $late = $this->factory->tenant();
        $lateSubject = $this->zrp->subject($id, $this->team['officer_id'], [
            'national_id' => $late['national_id'], 'status' => 'approved', 'decided_by' => $this->team['supervisor_id'],
        ]);
        $this->assertSame(0, $this->noticeCount($id), 'Nothing is scheduled while access is still active.');

        $this->closeCase($id);

        $this->assertSame(1, $this->noticeCount($id));
        $viewedSubject = (string) $this->db->fetchValue(
            'SELECT id FROM investigative_access_subjects WHERE request_id = ? AND tenant_profile_id = ?',
            [$id, $viewed['tenant']['profile_id']],
        );
        $notice = $this->noticeFor($viewedSubject);
        $this->assertSame('scheduled', $notice['status']);
        $this->assertSame($viewed['tenant']['profile_id'], $notice['tenant_profile_id']);
        $closedAt = (string) $this->db->fetchValue('SELECT closed_at FROM investigative_access_requests WHERE id = ?', [$id]);
        $this->assertSame(date('Y-m-d H:i:s', strtotime($closedAt . ' +30 days')), $notice['due_at']);
        $this->assertNull($this->db->fetchOne('SELECT id FROM investigative_access_notices WHERE subject_id = ?', [$lateSubject]));

        $this->assertAudited('zrp.notice.schedule', 'success', $id);
        $entries = $this->auditEntries('zrp.notice.schedule');
        $this->assertCount(1, $entries);
        $context = json_decode((string) $entries[0]['context'], true);
        $this->assertSame($notice['id'], $context['notice_id']);
        $this->assertSame('close', $context['trigger']);
        $this->assertSame(30, $context['notice_days']);
        foreach ([$viewed['name'], $viewed['tenant']['national_id'], $viewed['address'], 'Witness Alpha'] as $pii) {
            $this->assertStringNotContainsString($pii, (string) $entries[0]['context']);
        }
    }

    public function testTheNoticePeriodIsASetting(): void
    {
        $this->setSetting('zrp_tenant_notice_days', '0');
        $grant = $this->viewedGrant();
        $this->closeCase($grant['request_id']);

        $closedAt = (string) $this->db->fetchValue('SELECT closed_at FROM investigative_access_requests WHERE id = ?', [$grant['request_id']]);
        $this->assertSame($closedAt, $this->noticeFor($grant['subject_id'])['due_at']);
    }

    public function testASubjectWhoRegisteredAfterTheRequestIsCoveredThroughTheViewedProfile(): void
    {
        $resident = $this->zrp->residentTenant();
        $id = $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id'], [], [
            ['national_id' => $resident['tenant']['national_id'], 'profile_id' => null],
        ]);
        $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)->assertOk()->assertSee($resident['address']);
        $this->closeCase($id);

        $subjectId = (string) $this->db->fetchValue('SELECT id FROM investigative_access_subjects WHERE request_id = ?', [$id]);
        $this->assertSame($resident['tenant']['profile_id'], $this->noticeFor($subjectId)['tenant_profile_id']);
    }

    public function testExpiryJobSchedulesFromTheExpiryTime(): void
    {
        $grant = $this->viewedGrant();
        $expiredAt = date('Y-m-d H:i:s', strtotime('-2 hours'));
        $this->db->run('UPDATE investigative_access_requests SET expires_at = ? WHERE id = ?', [$expiredAt, $grant['request_id']]);

        $this->runExpireJob();

        $notice = $this->noticeFor($grant['subject_id']);
        $this->assertSame(date('Y-m-d H:i:s', strtotime($expiredAt . ' +30 days')), $notice['due_at']);
        $context = json_decode((string) $this->auditEntries('zrp.notice.schedule')[0]['context'], true);
        $this->assertSame('expire', $context['trigger']);
        $this->assertSame('system', $this->auditEntries('zrp.notice.schedule')[0]['actor_role']);
    }

    public function testRevocationSchedulesFromTheRevocationTime(): void
    {
        $grant = $this->viewedGrant();
        $this->actingAs($this->team['supervisor_id'])->post('/zrp/grants/' . $grant['request_id'] . '/revoke', [
            'reason' => 'The suspect has been arrested; access is no longer needed.',
        ])->assertRedirect('/zrp/grants');

        $revokedAt = (string) $this->db->fetchValue('SELECT revoked_at FROM investigative_access_requests WHERE id = ?', [$grant['request_id']]);
        $this->assertSame(date('Y-m-d H:i:s', strtotime($revokedAt . ' +30 days')), $this->noticeFor($grant['subject_id'])['due_at']);
        $context = json_decode((string) $this->auditEntries('zrp.notice.schedule')[0]['context'], true);
        $this->assertSame('revoke', $context['trigger']);
    }

    public function testAGrantThatWasNeverViewedGetsNoNotice(): void
    {
        $resident = $this->zrp->residentTenant();
        $id = $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id'], [], [
            ['national_id' => $resident['tenant']['national_id']],
        ]);
        $this->closeCase($id);

        $this->assertSame(0, $this->noticeCount($id));
        $this->assertSame(0, $this->auditCount('zrp.notice.schedule'));
    }

    public function testADeniedRequestGetsNoNotice(): void
    {
        $resident = $this->zrp->residentTenant();
        $id = $this->zrp->request($this->team['officer_id'], [], [['national_id' => $resident['tenant']['national_id']]]);
        $this->actingAs($this->team['supervisor_id'])->post('/zrp/review/' . $id, [
            'decision' => 'deny',
            'reason' => 'No link between the subject and the docket is shown.',
        ])->assertRedirect('/zrp/review');
        $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)->assertForbidden();
        $this->runExpireJob();

        $this->assertSame(0, $this->noticeCount($id));
    }

    public function testSchedulingIsIdempotentWhenAClosedCaseLaterExpires(): void
    {
        $grant = $this->viewedGrant();
        $this->closeCase($grant['request_id']);
        $dueAt = $this->noticeFor($grant['subject_id'])['due_at'];
        $this->db->run(
            'UPDATE investigative_access_requests SET expires_at = ? WHERE id = ?',
            [date('Y-m-d H:i:s', strtotime('-1 minute')), $grant['request_id']],
        );

        $this->runExpireJob();

        $this->assertSame('expired', $this->db->fetchValue('SELECT status FROM investigative_access_requests WHERE id = ?', [$grant['request_id']]));
        $this->assertSame(1, $this->noticeCount($grant['request_id']));
        $this->assertSame($dueAt, $this->noticeFor($grant['subject_id'])['due_at']);
        $this->assertSame(1, $this->auditCount('zrp.notice.schedule'));
    }

    /**
     * Key rotation support (migration 010): every subject row stores its normalised identifier
     * encrypted — initial subjects of a submission and subjects added later.
     */
    public function testSubjectIdentifiersAreStoredEncryptedForKeyRotation(): void
    {
        $this->actingAs($this->team['officer_id'])->post('/zrp/requests', [
            'docket_reference' => 'CR 777/09/2026',
            'lawful_purpose' => 'Locate the suspect in an armed robbery at Avondale shops on 12 September.',
            'authorisation_basis' => 'Criminal Procedure and Evidence Act s.50, warrant W-2026-114',
            'scope_current_residence' => '1',
            'requested_expires_at' => date('Y-m-d\TH:i', strtotime('+10 days')),
            'subject_1_type' => 'national_id',
            'subject_1_identifier' => '70-111222 k 33',
        ])->assertRedirect();
        $crypto = $this->factory->crypto();
        $stored = (string) $this->db->fetchValue(
            'SELECT subject_identifier_encrypted FROM investigative_access_subjects WHERE subject_national_id_hash = ?',
            [$this->factory->hasher()->lookup('70111222K33', Hasher::KIND_NATIONAL_ID)],
        );
        $this->assertStringNotContainsString('70111222', $stored);
        $this->assertSame('70111222K33', $crypto->decrypt($stored));

        $grant = $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id']);
        $this->post('/zrp/cases/' . $grant . '/subjects', ['subject_type' => 'passport', 'subject_identifier' => 'fn 998877'])
            ->assertRedirect('/zrp/cases/' . $grant);
        $added = (string) $this->db->fetchValue(
            'SELECT subject_identifier_encrypted FROM investigative_access_subjects WHERE request_id = ?',
            [$grant],
        );
        $this->assertSame('FN998877', $crypto->decrypt($added));
        foreach ($this->auditEntries('zrp.subject.request') as $entry) {
            $this->assertStringNotContainsString('FN998877', (string) $entry['context']);
        }
    }
}
