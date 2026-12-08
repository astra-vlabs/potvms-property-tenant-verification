<?php

declare(strict_types=1);

namespace Tests\Feature\Zrp;

use App\Jobs\JobRunner;
use App\Jobs\SendInvestigativeNoticesJob;
use App\Services\Mailer;
use Tests\Support\FeatureTestCase;
use Tests\Support\ZrpFactory;

/**
 * §5.9 tenant notification policy ([Blueprint decision], InvestigativeNoticeService): the
 * send-investigative-notices job sends notices scheduled past their due date or deferred past
 * the supervisor's date — never earlier — marks them sent, emails the tenant when the account
 * identifier is an email address (the Mailer status is stored) and audits zrp.notice.sent.
 * The notice names the institution, request reference, categories viewed, access period and
 * where to ask; it never carries the docket, lawful purpose, authorisation basis, police
 * names or case notes. §8.5 scheduled jobs; FR16 audit.
 */
final class NoticesSendingTest extends FeatureTestCase
{
    use NoticesScenario;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNotices();
    }

    private function useIdentifier(string $userId, string $identifier): void
    {
        $this->db->run('UPDATE users SET identifier = ? WHERE id = ?', [$identifier, $userId]);
    }

    public function testTheJobSendsADueNoticeAndEmailsTheTenant(): void
    {
        $resident = $this->zrp->residentTenant();
        $this->useIdentifier($resident['tenant']['user_id'], 'tendai.notice@mail.co.zw');
        $grant = $this->viewedGrant(['reference' => 'IA-2026-SEND01', 'approved_scope' => 'identity_summary,current_residence'], $resident);
        $this->actingAs($this->team['officer_id'])->post('/zrp/requests/' . $grant['request_id'] . '/notes', [
            'note' => 'Secret case note: informant Bravo met at the market.',
        ])->assertRedirect();
        $this->closeCase($grant['request_id']);
        $noticeId = (string) $this->noticeFor($grant['subject_id'])['id'];
        $this->db->run('UPDATE investigative_access_notices SET due_at = ? WHERE id = ?', [date('Y-m-d H:i:s', strtotime('-1 minute')), $noticeId]);

        [$summary, $mail] = $this->runSendJob();

        $this->assertSame('sent 1 tenant notice(s)', $summary);
        $row = $this->noticeFor($grant['subject_id']);
        $this->assertSame('sent', $row['status']);
        $this->assertNotNull($row['sent_at']);
        $this->assertSame(Mailer::STATUS_SENT, $row['email_status']);

        $this->assertCount(1, $mail);
        $message = $mail[0];
        $this->assertSame('tendai.notice@mail.co.zw', $message['to']);
        $this->assertSame(Mailer::STATUS_SENT, $message['status']);
        $institution = (string) $this->db->fetchValue('SELECT name FROM institutions WHERE id = ?', [$this->team['institution_id']]);
        $request = $this->db->fetchOne('SELECT decided_at, closed_at FROM investigative_access_requests WHERE id = ?', [$grant['request_id']]);
        foreach ([$message['body'], (string) $message['html']] as $content) {
            $this->assertStringContainsString($institution, $content);
            $this->assertStringContainsString('IA-2026-SEND01', $content);
            $this->assertStringContainsString('Identity summary', $content);
            $this->assertStringContainsString('Current residence', $content);
            $this->assertStringNotContainsString('Tenancy history', $content);
            $this->assertStringContainsString(format_date((string) $request['decided_at']), $content);
            $this->assertStringContainsString(format_date((string) $request['closed_at']), $content);
            $this->assertStringContainsString('/tenant/notices', $content);
            $secrets = [
                ZrpFactory::DOCKET, 'CR 123', ZrpFactory::PURPOSE, 'armed robbery', ZrpFactory::BASIS, 'warrant',
                'Sgt. Test Officer', 'Insp. Test Supervisor', 'informant Bravo', 'Witness Alpha', $resident['address'],
            ];
            foreach ($secrets as $secret) {
                $this->assertStringNotContainsString($secret, $content);
            }
        }

        $this->assertAudited('zrp.notice.sent', 'success', $grant['request_id']);
        $entry = $this->auditEntries('zrp.notice.sent')[0];
        $this->assertSame('system', $entry['actor_role']);
        $context = json_decode((string) $entry['context'], true);
        $this->assertSame('sent', $context['email_status']);
        $this->assertSame($noticeId, $context['notice_id']);
        $this->assertStringNotContainsString('tendai.notice', (string) $entry['context']);

        // A second run sends nothing more.
        [$again, $none] = $this->runSendJob();
        $this->assertSame('sent 0 tenant notice(s)', $again);
        $this->assertSame([], $none);
        $this->assertSame(1, $this->auditCount('zrp.notice.sent'));
    }

    public function testNoticesAreNotSentBeforeTheyAreDueOrWhileDeferred(): void
    {
        $notYetDue = $this->viewedGrant();
        $this->closeCase($notYetDue['request_id']);

        $deferred = $this->dueNotice();
        $this->db->run(
            'UPDATE investigative_access_notices SET status = \'deferred\', deferred_until = ?, deferral_reason_encrypted = ?,
                    deferred_by = ?, deferred_at = NOW(), deferral_count = 1 WHERE id = ?',
            [date('Y-m-d H:i:s', strtotime('+10 days')), $this->factory->crypto()->encrypt('Ongoing arrests planned.'),
                $this->team['supervisor_id'], $deferred['notice_id']],
        );

        $deferralOver = $this->dueNotice();
        $this->db->run(
            'UPDATE investigative_access_notices SET status = \'deferred\', due_at = ?, deferred_until = ?, deferral_reason_encrypted = ?,
                    deferred_by = ?, deferred_at = NOW(), deferral_count = 2 WHERE id = ?',
            [date('Y-m-d H:i:s', strtotime('-40 days')), date('Y-m-d H:i:s', strtotime('-1 hour')),
                $this->factory->crypto()->encrypt('Ongoing arrests planned.'), $this->team['supervisor_id'], $deferralOver['notice_id']],
        );

        [$summary] = $this->runSendJob();

        $this->assertSame('sent 1 tenant notice(s)', $summary);
        $this->assertSame('scheduled', $this->noticeFor($notYetDue['subject_id'])['status']);
        $this->assertSame('deferred', $this->noticeFor($deferred['subject_id'])['status']);
        $this->assertSame('sent', $this->noticeFor($deferralOver['subject_id'])['status']);
    }

    public function testDeliveryStatusIsStoredForReservedAndNonEmailIdentifiers(): void
    {
        $reserved = $this->dueNotice();
        $phoneResident = $this->zrp->residentTenant('Phone Only Tenant');
        $this->useIdentifier($phoneResident['tenant']['user_id'], '+263771234567');
        $phone = $this->dueNotice($phoneResident);

        [, $mail] = $this->runSendJob();

        $this->assertSame(Mailer::STATUS_SUPPRESSED, $this->noticeFor($reserved['subject_id'])['email_status']);
        $this->assertNull($this->noticeFor($phone['subject_id'])['email_status']);
        $this->assertSame('sent', $this->noticeFor($phone['subject_id'])['status']);
        $this->assertCount(1, $mail, 'Only the email identifier is passed to the Mailer.');
        $statuses = array_map(
            static fn (array $e): string => (string) json_decode((string) $e['context'], true)['email_status'],
            $this->auditEntries('zrp.notice.sent'),
        );
        sort($statuses);
        $this->assertSame(['not_emailed', 'suppressed'], $statuses);
    }

    public function testTheJobIsDiscoveredByCronAndAudited(): void
    {
        $this->dueNotice();
        $container = $this->cliContainer('send-investigative-notices');
        $runner = new JobRunner($container, self::BASE_PATH . '/app/Jobs');
        $this->assertArrayHasKey('send-investigative-notices', $runner->discover());
        $job = $container->get(SendInvestigativeNoticesJob::class);
        [$ok, $summary] = $runner->run($job);

        $this->assertTrue($ok);
        $this->assertSame('sent 1 tenant notice(s)', $summary);
        $this->assertAudited('cron.run', 'success', 'send-investigative-notices');
    }
}
