<?php

declare(strict_types=1);

namespace Tests\Feature\Zrp;

use App\Core\Router;
use Tests\Support\FeatureTestCase;

/**
 * §5.9 tenant notification policy ([Blueprint decision], InvestigativeNoticeService): only a
 * supervisor of the request's institution may defer a scheduled or deferred notice, with a
 * written legal reason (min. 20 characters, stored encrypted) and a date at most
 * `zrp_notice_max_deferral_days` ahead; repeated deferrals are each capped, counted and audited
 * (zrp.notice.defer, reason length and digest only). Officers cannot defer, other institutions
 * get 403, and nobody can cancel a notice. TC15 role boundaries; FR16 audit.
 */
final class NoticesDeferralTest extends FeatureTestCase
{
    use NoticesScenario;

    private const REASON = 'Telling the tenant now would alert co-accused before the arrests planned in the investigation.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNotices();
    }

    /**
     * @return array{request_id: string, subject_id: string, notice_id: string, reference: string}
     */
    private function scheduledNotice(): array
    {
        $grant = $this->viewedGrant(['reference' => 'IA-2026-NOTE' . random_int(10, 99)]);
        $this->closeCase($grant['request_id']);

        return [
            'request_id' => $grant['request_id'],
            'subject_id' => $grant['subject_id'],
            'notice_id' => (string) $this->noticeFor($grant['subject_id'])['id'],
            'reference' => (string) $this->db->fetchValue('SELECT reference FROM investigative_access_requests WHERE id = ?', [$grant['request_id']]),
        ];
    }

    private function days(int $days): string
    {
        return date('Y-m-d', strtotime('+' . $days . ' days'));
    }

    public function testSupervisorSeesTheNoticeAndDefersItWithALegalReason(): void
    {
        $notice = $this->scheduledNotice();
        $this->actingAs($this->team['supervisor_id'])->get('/zrp/notices')->assertOk()
            ->assertSee($notice['reference'])
            ->assertSee('Witness Alpha')
            ->assertSee('Scheduled')
            ->assertSee('A notice cannot be cancelled');
        $this->assertAudited('zrp.notice.list');

        $this->post('/zrp/notices/' . $notice['notice_id'] . '/defer', ['deferred_until' => $this->days(40), 'reason' => self::REASON])
            ->assertRedirect('/zrp/notices')->follow()->assertSee('deferred until')->assertSee('Deferred')->assertSee(self::REASON);

        $row = $this->noticeFor($notice['subject_id']);
        $this->assertSame('deferred', $row['status']);
        $this->assertSame($this->days(40) . ' 00:00:00', $row['deferred_until']);
        $this->assertSame(1, (int) $row['deferral_count']);
        $this->assertSame($this->team['supervisor_id'], $row['deferred_by']);
        $this->assertStringNotContainsString('co-accused', (string) $row['deferral_reason_encrypted']);
        $this->assertSame(self::REASON, $this->factory->crypto()->decrypt((string) $row['deferral_reason_encrypted']));

        $this->assertAudited('zrp.notice.defer', 'success', $notice['request_id']);
        $entry = $this->auditEntries('zrp.notice.defer')[0];
        $context = json_decode((string) $entry['context'], true);
        $this->assertSame(mb_strlen(self::REASON), $context['reason_length']);
        $this->assertSame(64, strlen((string) $context['reason_digest']));
        $this->assertSame(1, $context['deferral_count']);
        $this->assertStringNotContainsString('co-accused', (string) $entry['context']);
    }

    public function testRepeatedDeferralsAreAllowedButEachIsCapped(): void
    {
        $notice = $this->scheduledNotice();
        $this->actingAs($this->team['supervisor_id']);
        $url = '/zrp/notices/' . $notice['notice_id'] . '/defer';
        $this->post($url, ['deferred_until' => $this->days(40), 'reason' => self::REASON])->assertRedirect('/zrp/notices');
        $this->post($url, ['deferred_until' => $this->days(90), 'reason' => self::REASON . ' Still ongoing.'])->assertRedirect('/zrp/notices');
        $this->assertSame(2, (int) $this->noticeFor($notice['subject_id'])['deferral_count']);
        $this->assertSame(2, $this->auditCount('zrp.notice.defer'));

        // Beyond the cap (90 days from now), or not later than the current release date: refused.
        $this->post($url, ['deferred_until' => $this->days(91), 'reason' => self::REASON])->assertRedirect('/zrp/notices')
            ->follow()->assertSee('at most 90 days at a time');
        $this->post($url, ['deferred_until' => $this->days(60), 'reason' => self::REASON])->assertRedirect('/zrp/notices')
            ->follow()->assertSee('later than the current release date');
        $row = $this->noticeFor($notice['subject_id']);
        $this->assertSame($this->days(90) . ' 00:00:00', $row['deferred_until']);
        $this->assertSame(2, (int) $row['deferral_count']);
        $this->assertSame(2, $this->auditCount('zrp.notice.defer'));

        // The cap is a setting.
        $this->setSetting('zrp_notice_max_deferral_days', '120');
        $this->post($url, ['deferred_until' => $this->days(110), 'reason' => self::REASON])->assertRedirect('/zrp/notices');
        $this->assertSame(3, (int) $this->noticeFor($notice['subject_id'])['deferral_count']);
    }

    public function testAShortReasonOrAPastDateIsRefused(): void
    {
        $notice = $this->scheduledNotice();
        $this->actingAs($this->team['supervisor_id']);
        $url = '/zrp/notices/' . $notice['notice_id'] . '/defer';
        $this->post($url, ['deferred_until' => $this->days(40), 'reason' => 'Ongoing case.'])->assertRedirect('/zrp/notices')
            ->follow()->assertSee('at least 20 characters');
        $this->post($url, ['deferred_until' => date('Y-m-d', strtotime('-1 day')), 'reason' => self::REASON])->assertRedirect('/zrp/notices');
        $this->post($url, ['deferred_until' => 'next month', 'reason' => self::REASON])->assertRedirect('/zrp/notices');
        $this->assertSame('scheduled', $this->noticeFor($notice['subject_id'])['status']);
        $this->assertSame(0, $this->auditCount('zrp.notice.defer'));
    }

    public function testOfficersCannotDeferOrSeeTheNotices(): void
    {
        $notice = $this->scheduledNotice();
        $this->actingAs($this->team['officer_id']);
        $this->get('/zrp/notices')->assertForbidden();
        $this->post('/zrp/notices/' . $notice['notice_id'] . '/defer', ['deferred_until' => $this->days(40), 'reason' => self::REASON])
            ->assertForbidden();
        $this->assertSame('scheduled', $this->noticeFor($notice['subject_id'])['status']);
        $this->assertAudited('security.access_denied', 'denied');
    }

    public function testASupervisorOfAnotherInstitutionIsForbidden(): void
    {
        $notice = $this->scheduledNotice();
        $other = $this->factory->user('institution.supervisor');
        $this->actingAs($other);
        $this->get('/zrp/notices')->assertOk()->assertDontSee($notice['reference'])->assertSee('No tenant notices are waiting');
        $this->post('/zrp/notices/' . $notice['notice_id'] . '/defer', ['deferred_until' => $this->days(40), 'reason' => self::REASON])
            ->assertForbidden();
        $this->assertSame('scheduled', $this->noticeFor($notice['subject_id'])['status']);
        $this->assertSame(0, $this->auditCount('zrp.notice.defer'));
    }

    public function testASentNoticeCannotBeDeferredAndNothingCancelsANotice(): void
    {
        $notice = $this->scheduledNotice();
        $this->db->run('UPDATE investigative_access_notices SET status = \'sent\', sent_at = NOW() WHERE id = ?', [$notice['notice_id']]);
        $this->actingAs($this->team['supervisor_id'])
            ->post('/zrp/notices/' . $notice['notice_id'] . '/defer', ['deferred_until' => $this->days(40), 'reason' => self::REASON])
            ->assertRedirect('/zrp/notices')->follow()->assertSee('already been sent');
        $this->assertSame('sent', $this->noticeFor($notice['subject_id'])['status']);

        $router = new Router();
        (require self::BASE_PATH . '/config/routes.php')($router);
        foreach ($router->routes() as $route) {
            if (str_contains($route['pattern'], 'notices')) {
                $this->assertContains($route['method'] . ' ' . $route['pattern'], [
                    'GET /zrp/notices', 'POST /zrp/notices/{id}/defer', 'GET /tenant/notices', 'GET /tenant/notices/{id}',
                ], 'Unexpected notice route (a notice can only be deferred, never cancelled).');
            }
        }
    }

    public function testTheSupervisorPageRendersWithNoNotices(): void
    {
        $this->actingAs($this->team['supervisor_id'])->get('/zrp/notices')->assertOk()
            ->assertSee('No tenant notices are waiting')
            ->assertSee('No tenant notices have been sent yet');
    }
}
