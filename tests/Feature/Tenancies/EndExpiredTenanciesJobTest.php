<?php

declare(strict_types=1);

namespace Tests\Feature\Tenancies;

use App\Core\RequestContext;
use App\Jobs\EndExpiredTenanciesJob;
use App\Jobs\JobRunner;
use App\Services\TenancyService;
use Tests\Support\FeatureTestCase;
use Tests\Support\TenancyFactory;

/**
 * §8.5 scheduled jobs / §5.5 / §5.6 — "end-expired-tenancies": an active tenancy whose end
 * date has passed becomes ended as the system actor (history changed_by NULL), its
 * certificates are revoked and the change is audited; the run itself is audited as
 * cron.run. Open-ended, future-dated and non-active tenancies are untouched.
 */
final class EndExpiredTenanciesJobTest extends FeatureTestCase
{
    private TenancyFactory $tenancies;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenancies = new TenancyFactory($this->factory);
    }

    public function testEndsExpiredActiveTenanciesAndRevokesTheirCertificates(): void
    {
        $l = $this->tenancies->landlord();
        $tenant = $this->factory->tenant();
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        $expired = $this->tenancies->tenancy($l['property_id'], $tenant['profile_id'], ['start_date' => '2025-01-01', 'end_date' => $yesterday]);
        $cert = $this->tenancies->certificate($expired, $tenant['profile_id']);
        $property = fn (): string => $this->factory->property($l['institution_id'], $l['landlord_id']);
        $endsToday = $this->tenancies->tenancy($property(), $tenant['profile_id'], ['end_date' => date('Y-m-d')]);
        $openEnded = $this->tenancies->tenancy($property(), $tenant['profile_id'], ['end_date' => null]);
        $disputedPast = $this->tenancies->tenancy($property(), $tenant['profile_id'], [
            'status' => 'disputed',
            'start_date' => '2024-01-01',
            'end_date' => '2024-12-31',
        ]);

        $container = $this->container();
        $runner = new JobRunner($container, self::BASE_PATH . '/app/Jobs');
        $jobs = $runner->discover();
        $this->assertArrayHasKey('end-expired-tenancies', $jobs);
        $this->assertInstanceOf(EndExpiredTenanciesJob::class, $jobs['end-expired-tenancies']);

        [$ok, $summary] = $runner->run($jobs['end-expired-tenancies']);

        $this->assertTrue($ok, $summary);
        $this->assertSame('ended 1 tenancy(ies)', $summary);
        $row = $this->tenancies->row($expired);
        $this->assertSame('ended', $row['status']);
        $this->assertNull($row['ended_by']);
        $this->assertSame($row['end_date'], $row['moved_out_on']);
        $history = $this->tenancies->history($expired);
        $this->assertSame(['active', 'ended', null], [end($history)['from_status'], end($history)['to_status'], end($history)['changed_by']]);
        $this->assertSame('revoked', $this->tenancies->certificateStatus($cert));
        $this->assertNull($this->db->fetchValue('SELECT revoked_by FROM certificates WHERE id = ?', [$cert]));
        $this->assertSame('active', $this->tenancies->row($endsToday)['status']);
        $this->assertSame('active', $this->tenancies->row($openEnded)['status']);
        $this->assertSame('disputed', $this->tenancies->row($disputedPast)['status']);

        $this->assertAudited('tenancy.end', 'success', $expired);
        $entry = $this->auditEntries('tenancy.end')[0];
        $this->assertSame('system', $entry['actor_role']);
        $this->assertNull($entry['actor_user_id']);
        $this->assertAudited('cron.run', 'success', 'end-expired-tenancies');

        [, $again] = $runner->run($jobs['end-expired-tenancies']);
        $this->assertSame('ended 0 tenancy(ies)', $again);
    }

    public function testSystemPathRefusesToRunInsideAWebRequest(): void
    {
        $container = $this->container();
        $container->get(RequestContext::class)->setUser(\App\Core\AuthUser::fromRow([
            'id' => $this->factory->user('landlord'),
            'identifier' => 'x@test.local',
            'display_name' => 'X',
            'role' => 'landlord',
        ]));

        $this->expectException(\LogicException::class);
        $container->get(TenancyService::class)->endExpired();
    }
}
