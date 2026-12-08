<?php

declare(strict_types=1);

namespace Tests\Feature\Zrp;

use Tests\Support\FeatureTestCase;
use Tests\Support\ZrpFactory;

/**
 * §5.9 tenant notification policy ([Blueprint decision], InvestigativeNoticeService), tenant
 * side: GET /tenant/notices lists only SENT notices about the tenant's own profile — never a
 * scheduled or deferred one (no tipping-off) and never another tenant's; opening one records
 * read_at and is audited (tenant.notice.view). Same content as the email, without docket,
 * purpose, authorisation basis or police names. TC15 role boundaries.
 */
final class NoticesTenantTest extends FeatureTestCase
{
    use NoticesScenario;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNotices();
    }

    /**
     * @return array{request_id: string, subject_id: string, notice_id: string, reference: string, resident: array<string, mixed>}
     */
    private function sentNotice(?array $resident = null, string $reference = 'IA-2026-TNT001'): array
    {
        $grant = $this->viewedGrant(['reference' => $reference], $resident);
        $this->closeCase($grant['request_id']);
        $noticeId = (string) $this->noticeFor($grant['subject_id'])['id'];
        $this->db->run('UPDATE investigative_access_notices SET due_at = ? WHERE id = ?', [date('Y-m-d H:i:s', strtotime('-1 minute')), $noticeId]);
        $this->runSendJob();

        return $grant + ['notice_id' => $noticeId, 'reference' => $reference];
    }

    public function testTenantSeesOnlyTheirOwnSentNotices(): void
    {
        $resident = $this->zrp->residentTenant();
        $sent = $this->sentNotice($resident, 'IA-2026-TNTSNT');

        $scheduled = $this->viewedGrant(['reference' => 'IA-2026-TNTSCH'], $resident);
        $this->closeCase($scheduled['request_id']);
        $deferred = $this->viewedGrant(['reference' => 'IA-2026-TNTDEF'], $resident);
        $this->closeCase($deferred['request_id']);
        $deferredId = (string) $this->noticeFor($deferred['subject_id'])['id'];
        $this->actingAs($this->team['supervisor_id'])->post('/zrp/notices/' . $deferredId . '/defer', [
            'deferred_until' => date('Y-m-d', strtotime('+60 days')),
            'reason' => 'Telling the tenant now would prejudice the ongoing investigation.',
        ])->assertRedirect('/zrp/notices');
        $other = $this->sentNotice(null, 'IA-2026-TNTOTH');

        $institution = (string) $this->db->fetchValue('SELECT name FROM institutions WHERE id = ?', [$this->team['institution_id']]);
        $this->actingAs($resident['tenant']['user_id'])->get('/tenant/notices')->assertOk()
            ->assertSee('IA-2026-TNTSNT')
            ->assertSee($institution)
            ->assertSee('1 unread')
            ->assertDontSee('IA-2026-TNTSCH')
            ->assertDontSee('IA-2026-TNTDEF')
            ->assertDontSee('IA-2026-TNTOTH')
            ->assertDontSee('prejudice');
        $this->assertAudited('tenant.notice.list', 'success', $resident['tenant']['user_id']);

        $this->actingAs($other['resident']['tenant']['user_id'])->get('/tenant/notices')->assertOk()
            ->assertSee('IA-2026-TNTOTH')
            ->assertDontSee('IA-2026-TNTSNT');
        $this->assertSame('sent', $this->noticeFor($sent['subject_id'])['status']);
    }

    public function testOpeningANoticeShowsTheSafeContentAndRecordsTheFirstRead(): void
    {
        $sent = $this->sentNotice();
        $tenantId = $sent['resident']['tenant']['user_id'];
        $request = $this->db->fetchOne('SELECT decided_at, closed_at FROM investigative_access_requests WHERE id = ?', [$sent['request_id']]);

        $page = $this->actingAs($tenantId)->get('/tenant/notices/' . $sent['notice_id'])->assertOk()
            ->assertSee($sent['reference'])
            ->assertSee('Identity summary')
            ->assertSee('Current residence')
            ->assertSee('Tenancy history')
            ->assertSee(format_date((string) $request['decided_at']))
            ->assertSee(format_date((string) $request['closed_at']))
            ->assertSee('If you have questions about this access');
        $secrets = [ZrpFactory::DOCKET, ZrpFactory::PURPOSE, ZrpFactory::BASIS, 'Sgt. Test Officer', 'Insp. Test Supervisor', 'Witness Alpha'];
        foreach ($secrets as $secret) {
            $page->assertDontSee($secret);
        }
        $readAt = $this->noticeFor($sent['subject_id'])['read_at'];
        $this->assertNotNull($readAt);
        $this->assertAudited('tenant.notice.view', 'success', $sent['notice_id']);
        $context = json_decode((string) $this->auditEntries('tenant.notice.view')[0]['context'], true);
        $this->assertTrue($context['first_read']);

        $this->db->run('UPDATE investigative_access_notices SET read_at = ? WHERE id = ?', ['2026-01-01 08:00:00', $sent['notice_id']]);
        $this->get('/tenant/notices/' . $sent['notice_id'])->assertOk();
        $this->assertSame('2026-01-01 08:00:00', $this->noticeFor($sent['subject_id'])['read_at']);
        $this->assertSame(2, $this->auditCount('tenant.notice.view'));
        $this->get('/tenant/notices')->assertOk()->assertDontSee('unread');
    }

    public function testATenantCannotOpenAnotherTenantsNoticeOrOneNotYetSent(): void
    {
        $sent = $this->sentNotice();
        $stranger = $this->factory->tenant();
        $this->actingAs($stranger['user_id'])->get('/tenant/notices/' . $sent['notice_id'])->assertForbidden();
        $this->assertNull($this->noticeFor($sent['subject_id'])['read_at']);

        $scheduled = $this->viewedGrant([], $sent['resident']);
        $this->closeCase($scheduled['request_id']);
        $scheduledId = (string) $this->noticeFor($scheduled['subject_id'])['id'];
        $this->actingAs($sent['resident']['tenant']['user_id'])->get('/tenant/notices/' . $scheduledId)->assertNotFound();
        $this->get('/tenant/notices/not-a-uuid')->assertNotFound();
        $this->assertSame(0, $this->auditCount('tenant.notice.view'));
    }

    public function testOnlyTenantsReachTheNoticePages(): void
    {
        $sent = $this->sentNotice();
        foreach (['landlord', 'platform_admin', 'institution.officer', 'institution.supervisor', 'institution.auditor'] as $role) {
            $this->actingAs($this->factory->user($role));
            $this->get('/tenant/notices')->assertForbidden();
            $this->get('/tenant/notices/' . $sent['notice_id'])->assertForbidden();
        }
        $this->actingAs($this->team['supervisor_id'])->get('/tenant/notices/' . $sent['notice_id'])->assertForbidden();
        $this->asGuest()->get('/tenant/notices')->assertRedirect('/login');
    }

    public function testTheTenantPageRendersWithNoNotices(): void
    {
        $tenant = $this->factory->tenant();
        $this->actingAs($tenant['user_id'])->get('/tenant/notices')->assertOk()->assertSee('You have no notices');
    }
}
