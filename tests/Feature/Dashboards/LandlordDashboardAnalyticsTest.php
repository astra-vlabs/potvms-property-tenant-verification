<?php

declare(strict_types=1);

namespace Tests\Feature\Dashboards;

use App\Core\AuthUser;
use App\Core\RequestContext;
use App\Core\Uuid;
use App\Repositories\UserRepository;
use App\Services\Dashboards\LandlordDashboardService;
use Tests\Support\FeatureTestCase;
use Tests\Support\TenancyFactory;

/**
 * The landlord dashboard's analytics (POTVMS.md §7, O5; TC15): occupancy is the focal figure
 * (spaces = active units + single-occupancy properties; occupied = a space holding an
 * active/disputed tenancy that has STARTED — an upcoming tenancy is not current residence),
 * then the queues, the move-in/move-out trend, open tenancies per property and the activity
 * feed. Every figure belongs to the landlord's OWN institution: another landlord's properties,
 * tenancies and history are never counted or listed.
 */
final class LandlordDashboardAnalyticsTest extends FeatureTestCase
{
    private TenancyFactory $tenancies;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenancies = new TenancyFactory($this->factory);
    }

    public function testOccupancyCountsStartedTenanciesOnActiveSpacesOnly(): void
    {
        // Single-occupancy property (1 space) with a current tenant.
        $l = $this->tenancies->landlord(['stand_number' => 'STAND 10 SINGLE']);
        $this->tenancies->tenancy($l['property_id'], $this->factory->tenant()['profile_id']);
        // Multi-occupancy property: 3 active units + 1 inactive (4 + 1 = 4 spaces in all).
        $multi = $this->tenancies->multiProperty($l['institution_id'], $l['landlord_id']);
        $flat1 = $this->tenancies->unit($multi, $l['landlord_id'], 'Flat 1');
        $flat2 = $this->tenancies->unit($multi, $l['landlord_id'], 'Flat 2', 'shared');
        $flat3 = $this->tenancies->unit($multi, $l['landlord_id'], 'Flat 3');
        $flat4 = $this->tenancies->unit($multi, $l['landlord_id'], 'Flat 4', 'single', 'inactive');
        // A tenancy left on a unit that was taken out of letting fills no lettable space.
        $this->tenancies->tenancy($multi, $this->factory->tenant()['profile_id'], ['unit_id' => $flat4]);
        $this->tenancies->tenancy($multi, $this->factory->tenant()['profile_id'], ['unit_id' => $flat1, 'status' => 'disputed']);
        // A shared unit with two tenants is still ONE occupied space.
        $this->tenancies->tenancy($multi, $this->factory->tenant()['profile_id'], ['unit_id' => $flat2]);
        $this->tenancies->tenancy($multi, $this->factory->tenant()['profile_id'], ['unit_id' => $flat2]);
        // Confirmed but starting in ten days: upcoming, not occupying.
        $this->tenancies->tenancy($multi, $this->factory->tenant()['profile_id'], [
            'unit_id' => $flat3,
            'start_date' => date('Y-m-d', strtotime('+10 days')),
        ]);
        $this->tenancies->tenancy($multi, $this->factory->tenant()['profile_id'], ['unit_id' => $flat3, 'status' => 'awaiting_tenant_confirmation']);

        // Another landlord: a full portfolio that must not change our figures.
        $other = $this->tenancies->landlord(['stand_number' => 'STAND 99 OTHER']);
        $this->tenancies->tenancy($other['property_id'], $this->factory->tenant()['profile_id']);
        $otherMulti = $this->tenancies->multiProperty($other['institution_id'], $other['landlord_id']);
        $this->tenancies->unit($otherMulti, $other['landlord_id'], 'Room 1');

        $data = $this->build($l['landlord_id']);

        $this->assertSame(4, $data['occupancy']['spaces']);
        $this->assertSame(3, $data['occupancy']['occupied']);
        $this->assertSame(75, $data['occupancy']['percent']);
        $this->assertSame(1, $data['occupancy']['properties_with_vacancy']);
        $this->assertSame(1, $data['upcoming']);
        $this->assertSame(['properties' => 2, 'endorsed' => 2, 'units' => 4, 'multi' => 1, 'cities' => 1], $data['portfolio']);
        // Current tenancies today: the single, the disputed flat, the two sharers and the one on the
        // inactive unit (not the upcoming one).
        $this->assertSame(5, $data['current_tenancies']);

        $this->actingAs($l['landlord_id'])->get('/landlord')->assertOk()
            ->assertSeeRaw('class="focus-panel')
            ->assertSeeRaw('<figure class="chart')
            ->assertSee('3 of 4 lettable spaces')
            ->assertSee('1 space has no tenant living there yet: a confirmed tenant moves in later.')
            ->assertDontSee('STAND 99 OTHER')
            ->assertDontSee('Stand 99, Other');
        $this->assertAudited('landlord.dashboard', 'success', $l['institution_id']);
    }

    public function testQueuesAndOpenTenanciesChartUseOnlyTheOwnInstitution(): void
    {
        $l = $this->tenancies->landlord(['stand_number' => 'STAND 20 QUEUE']);
        $this->tenancies->tenancy($l['property_id'], null, ['status' => 'draft', 'start_date' => date('Y-m-d', strtotime('+40 days'))]);
        $this->tenancies->tenancy($l['property_id'], null, ['status' => 'awaiting_tenant_confirmation']);
        $this->tenancies->tenancy($l['property_id'], null, ['status' => 'awaiting_tenant_confirmation']);
        $this->tenancies->tenancy($l['property_id'], $this->factory->tenant()['profile_id'], ['status' => 'disputed']);

        $other = $this->tenancies->landlord(['stand_number' => 'STAND 21 ELSEWHERE']);
        foreach (['draft', 'awaiting_tenant_confirmation', 'disputed', 'active'] as $status) {
            $invited = in_array($status, ['draft', 'awaiting_tenant_confirmation'], true);
            $this->tenancies->tenancy($other['property_id'], $invited ? null : $this->factory->tenant()['profile_id'], ['status' => $status]);
        }

        $data = $this->build($l['landlord_id']);
        $this->assertSame(1, $data['drafts']);
        $this->assertSame(2, $data['awaiting_confirmation']);
        $this->assertSame(1, $data['disputed']);
        $this->assertSame(['STAND 20 QUEUE'], $data['open_chart']['categories']);
        $this->assertSame([0], $data['open_chart']['current']);
        $this->assertSame([2], $data['open_chart']['awaiting']);
        $this->assertSame([1], $data['open_chart']['disputed']);
        $this->assertSame(3, $data['open_chart']['total']);

        $this->actingAs($l['landlord_id'])->get('/landlord')->assertOk()
            ->assertSee('Drafts to send')
            ->assertSee('3 open tenancies across 1 property')
            ->assertSeeRaw('class="stat is-attention')
            ->assertDontSee('STAND 21 ELSEWHERE')
            ->assertDontSee('Stand 21, Elsewhere');
    }

    public function testMoveInsAndMoveOutsTrendCountsThisMonthsConfirmedMoves(): void
    {
        $l = $this->tenancies->landlord();
        $today = date('Y-m-d');
        // Moved in today (counted), moved out today (counted), confirmed but starting later (not a move-in).
        $this->tenancies->tenancy($l['property_id'], $this->factory->tenant()['profile_id'], ['start_date' => $today]);
        $this->tenancies->tenancy($l['property_id'], $this->factory->tenant()['profile_id'], [
            'status' => 'ended',
            'start_date' => date('Y-m-d', strtotime('-400 days')),
            'end_date' => $today,
            'moved_out_on' => $today,
            'ended_at' => date('Y-m-d H:i:s'),
        ]);
        $this->tenancies->tenancy($l['property_id'], $this->factory->tenant()['profile_id'], ['start_date' => date('Y-m-d', strtotime('+5 days'))]);
        // An invitation never confirmed is not a move-in either.
        $this->tenancies->tenancy($l['property_id'], null, ['status' => 'awaiting_tenant_confirmation', 'start_date' => $today]);
        // Another landlord's move-in this month is not ours.
        $other = $this->tenancies->landlord();
        $this->tenancies->tenancy($other['property_id'], $this->factory->tenant()['profile_id'], ['start_date' => $today]);

        $trend = $this->build($l['landlord_id'])['trend'];

        $this->assertCount(LandlordDashboardService::TREND_MONTHS, $trend['labels']);
        $this->assertSame(date('M Y'), end($trend['labels']));
        $this->assertSame(1, end($trend['in']));
        $this->assertSame(1, end($trend['out']));
        $this->assertSame(1, array_sum($trend['in']));

        $this->actingAs($l['landlord_id'])->get('/landlord')->assertOk()
            ->assertSee('Move-ins and move-outs level at 1 each')
            ->assertSeeRaw('id="ll-moves"');
    }

    public function testActivityFeedListsTheLatestChangePerTenancyNewestFirst(): void
    {
        $l = $this->tenancies->landlord(['stand_number' => 'STAND 30 FEED']);
        $sent = $this->tenancies->tenancy($l['property_id'], null, ['status' => 'awaiting_tenant_confirmation']);
        $confirmed = $this->tenancies->tenancy($l['property_id'], $this->factory->tenant()['profile_id']);
        $this->history($sent, null, 'draft', $l['landlord_id'], '-3 hours');
        $this->history($sent, 'draft', 'awaiting_tenant_confirmation', $l['landlord_id'], '-2 hours');
        $this->history($confirmed, 'awaiting_tenant_confirmation', 'active', null, '-10 minutes');

        $other = $this->tenancies->landlord(['stand_number' => 'STAND 31 NOT MINE']);
        $theirs = $this->tenancies->tenancy($other['property_id'], $this->factory->tenant()['profile_id']);
        $this->history($theirs, 'awaiting_tenant_confirmation', 'active', null, '-1 minute');

        $feed = $this->build($l['landlord_id'])['feed'];

        $this->assertSame([$confirmed, $sent], array_column($feed, 'tenancy_id'));
        $this->assertSame('draft', $feed[1]['from_status']);
        $this->assertSame('10 min ago', $feed[0]['ago']);

        $body = $this->actingAs($l['landlord_id'])->get('/landlord')->assertOk()
            ->assertSee('sent to the tenant')
            ->assertDontSee('STAND 31 NOT MINE')
            ->assertDontSee('Stand 31, Not Mine')
            ->assertDontSee((string) $this->tenancies->row($theirs)['reference'])
            ->body();
        $this->assertLessThan(
            strpos($body, (string) $this->tenancies->row($sent)['reference']),
            strpos($body, (string) $this->tenancies->row($confirmed)['reference']),
        );
    }

    public function testAFreshLandlordGetsTheStartStateWithoutCharts(): void
    {
        $institutionId = $this->factory->institution('managing_agency');
        $landlordId = $this->factory->user('landlord', ['institution_id' => $institutionId]);

        $data = $this->build($landlordId);
        $this->assertSame(0, $data['occupancy']['spaces']);
        $this->assertNull($data['occupancy']['percent']);
        $this->assertSame([], $data['feed']);

        $body = $this->actingAs($landlordId)->get('/landlord')->assertOk()
            ->assertSee('Register your first property.')
            ->assertSee('No tenancies yet.')
            ->body();
        $this->assertStringNotContainsString('<figure class="chart', $body);
        $this->assertStringNotContainsString('class="kpi-row', $body);
    }

    public function testPortfolioCardsAndPropertyPageShowOccupancyOfTheOwnInstitution(): void
    {
        $l = $this->tenancies->landlord(['stand_number' => 'STAND 40 CARDS']);
        $multi = $this->factory->property($l['institution_id'], $l['landlord_id'], ['occupancy_type' => 'multi', 'stand_number' => 'STAND 41 MULTI']);
        $flat1 = $this->tenancies->unit($multi, $l['landlord_id'], 'Flat 1');
        $flat2 = $this->tenancies->unit($multi, $l['landlord_id'], 'Flat 2');
        $flat10 = $this->tenancies->unit($multi, $l['landlord_id'], 'Flat 10');
        $this->tenancies->unit($multi, $l['landlord_id'], 'Flat 3');
        $this->tenancies->tenancy($multi, $this->factory->tenant()['profile_id'], ['unit_id' => $flat1]);
        $this->tenancies->tenancy($multi, null, ['unit_id' => $flat2, 'status' => 'awaiting_tenant_confirmation']);
        $start = date('Y-m-d', strtotime('+10 days'));
        $this->tenancies->tenancy($multi, $this->factory->tenant()['profile_id'], ['unit_id' => $flat10, 'start_date' => $start]);

        $this->actingAs($l['landlord_id'])->get('/landlord/properties')->assertOk()
            ->assertSeeRaw('class="ws-ll-props"')
            ->assertSeeRaw('role="meter"')
            ->assertSee('1 of 4 spaces · 3 vacant')
            ->assertSee('0 of 1 space · 1 vacant');

        $body = $this->get('/landlord/properties/' . $multi)->assertOk()
            ->assertSeeRaw('class="record-hero is-valid')
            ->assertSee('1 of 4 lettable spaces with a tenant living there')
            ->assertSee('Occupied')
            ->assertSee('Invitation open')
            ->assertSee('Starts ' . format_date($start))
            ->assertSee('Vacant')
            ->body();
        // Units read in natural order: Flat 2 before Flat 10.
        $this->assertLessThan(strpos($body, '>Flat 10<'), strpos($body, '>Flat 2<'));

        $outsider = $this->tenancies->landlord();
        $this->actingAs($outsider['landlord_id'])->get('/landlord/properties/' . $multi)->assertForbidden();
    }

    /**
     * The dashboard data as the service builds it for this landlord.
     *
     * @return array<string, mixed>
     */
    private function build(string $userId): array
    {
        $user = AuthUser::fromRow((array) $this->container()->get(UserRepository::class)->findAuthRow($userId));
        $container = $this->container();
        $container->get(RequestContext::class)->setUser($user);

        return $container->get(LandlordDashboardService::class)->build($user);
    }

    private function history(string $tenancyId, ?string $from, string $to, ?string $by, string $when): void
    {
        $this->db->insert('tenancy_status_history', [
            'id' => Uuid::v4(),
            'tenancy_id' => $tenancyId,
            'from_status' => $from,
            'to_status' => $to,
            'changed_by' => $by,
            'created_at' => date('Y-m-d H:i:s', strtotime($when)),
        ]);
    }
}
