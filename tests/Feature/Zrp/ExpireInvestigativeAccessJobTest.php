<?php

declare(strict_types=1);

namespace Tests\Feature\Zrp;

use App\Core\RequestContext;
use App\Jobs\ExpireInvestigativeAccessJob;
use App\Jobs\JobRunner;
use Tests\Support\FeatureTestCase;
use Tests\Support\ZrpFactory;

/**
 * §5.9 / §8.5 — access ends automatically at expires_at: the expire-investigative-access job
 * marks approved grants past their expiry as expired, each audited (zrp.request.expire), and
 * the run itself is audited as cron.run.
 */
final class ExpireInvestigativeAccessJobTest extends FeatureTestCase
{
    public function testExpiresOnlyApprovedGrantsPastTheirExpiry(): void
    {
        $zrp = new ZrpFactory($this->factory);
        $team = $zrp->team();
        $due = $zrp->approvedRequest($team['officer_id'], $team['supervisor_id'], ['expires_at' => date('Y-m-d H:i:s', strtotime('-5 minutes'))]);
        $closedDue = $zrp->approvedRequest($team['officer_id'], $team['supervisor_id'], [
            'expires_at' => date('Y-m-d H:i:s', strtotime('-1 day')), 'closed_at' => date('Y-m-d H:i:s', strtotime('-2 days')),
        ]);
        $active = $zrp->approvedRequest($team['officer_id'], $team['supervisor_id'], ['expires_at' => date('Y-m-d H:i:s', strtotime('+1 day'))]);
        $pending = $zrp->request($team['officer_id'], ['requested_expires_at' => date('Y-m-d H:i:s', strtotime('-1 day'))]);

        $container = $this->container();
        $container->get(RequestContext::class)->setCli('expire-investigative-access');
        $job = $container->get(ExpireInvestigativeAccessJob::class);
        $this->assertSame('expire-investigative-access', $job->name());
        [$ok, $summary] = (new JobRunner($container, self::BASE_PATH . '/app/Jobs'))->run($job);

        $this->assertTrue($ok);
        $this->assertMatchesRegularExpression('/^expired \d+ investigative access grant\(s\)$/', $summary);
        $status = fn (string $id): string => (string) $this->db->fetchValue('SELECT status FROM investigative_access_requests WHERE id = ?', [$id]);
        $this->assertSame('expired', $status($due));
        $this->assertSame('expired', $status($closedDue));
        $this->assertSame('approved', $status($active));
        $this->assertSame('pending', $status($pending));
        $this->assertAudited('zrp.request.expire', 'success', $due);
        $this->assertAudited('zrp.request.expire', 'success', $closedDue);
        $entry = $this->auditEntries('zrp.request.expire')[0];
        $this->assertSame('system', $entry['actor_role']);
        $this->assertAudited('cron.run', 'success', 'expire-investigative-access');

        // Running again changes nothing for these grants.
        $job->run();
        $this->assertSame(2, $this->auditCount('zrp.request.expire'));

        // The officer is refused once the job has run, too.
        $this->actingAs($team['officer_id'])->get('/zrp/cases/' . $due)->assertForbidden();
        $this->actingAs($team['officer_id'])->get('/zrp/requests/' . $due)->assertOk()->assertSee('This access has expired');
    }

    /**
     * §5.9 lifecycle review: a case the officer closed stays "closed" after the job has marked
     * the grant expired (it used to be shown, and filtered, as expired).
     */
    public function testAClosedCaseStaysClosedAfterTheJobExpiresIt(): void
    {
        $zrp = new ZrpFactory($this->factory);
        $team = $zrp->team();
        $closed = $zrp->approvedRequest($team['officer_id'], $team['supervisor_id'], [
            'reference' => 'IA-2026-CLOSED',
            'expires_at' => date('Y-m-d H:i:s', strtotime('-1 hour')),
            'closed_at' => date('Y-m-d H:i:s', strtotime('-1 day')),
        ]);
        $container = $this->container();
        $container->get(RequestContext::class)->setCli('expire-investigative-access');
        $container->get(ExpireInvestigativeAccessJob::class)->run();
        $this->assertSame('expired', $this->db->fetchValue('SELECT status FROM investigative_access_requests WHERE id = ?', [$closed]));

        $this->actingAs($team['officer_id']);
        $this->get('/zrp/requests/' . $closed)->assertOk()->assertSee('This case is closed')->assertDontSee('This access has expired');
        $this->get('/zrp/requests', ['status' => 'closed'])->assertOk()->assertSee('IA-2026-CLOSED');
        $this->get('/zrp/requests', ['status' => 'expired'])->assertOk()->assertDontSee('IA-2026-CLOSED');
        $this->get('/zrp/cases/' . $closed)->assertForbidden();
        $this->assertStringContainsString('"reason":"closed"', (string) $this->auditEntries('zrp.access.view')[0]['context']);
    }
}
