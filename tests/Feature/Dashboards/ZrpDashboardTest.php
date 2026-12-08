<?php

declare(strict_types=1);

namespace Tests\Feature\Dashboards;

use Tests\Support\FeatureTestCase;
use Tests\Support\ZrpFactory;

/**
 * The ZRP workspace home (§5.9; FR13–FR16; TC15). An officer's dashboard counts ONLY the
 * requests that officer submitted (never a colleague's); a supervisor's counts only their own
 * institution's, and "waiting for your decision" leaves out the supervisor's own requests
 * (separation of duties). Each view is still audited as zrp.dashboard.view, and nothing on
 * either dashboard shows a docket, purpose, basis or subject.
 */
final class ZrpDashboardTest extends FeatureTestCase
{
    private ZrpFactory $zrp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->zrp = new ZrpFactory($this->factory);
    }

    public function testOfficerSeesOnlyOwnRequestsWithGrantWindowsAndStatusChart(): void
    {
        $team = $this->zrp->team();
        $officer = $team['officer_id'];
        $soon = $this->zrp->approvedRequest($officer, $team['supervisor_id'], [
            'reference' => 'IA-2026-SOON01',
            'expires_at' => date('Y-m-d H:i:s', strtotime('+30 hours')),
            'decided_at' => date('Y-m-d H:i:s', strtotime('-5 days')),
        ]);
        $this->zrp->approvedRequest($officer, $team['supervisor_id'], ['reference' => 'IA-2026-LATE01']);
        $this->zrp->request($officer, ['reference' => 'IA-2026-WAIT01']);
        $this->zrp->request($officer, [
            'reference' => 'IA-2026-DENY01',
            'status' => 'denied',
            'decided_by' => $team['supervisor_id'],
            'decided_at' => date('Y-m-d H:i:s', strtotime('-3 days')),
        ]);
        $this->zrp->subject($soon, $officer, ['national_id' => '63-111111 A 11', 'status' => 'pending']);
        $this->zrp->extension($soon, $officer, date('Y-m-d H:i:s', strtotime('+6 days')));
        // A colleague's requests in the same institution are not this officer's.
        foreach (['IA-2026-COLL01', 'IA-2026-COLL02', 'IA-2026-COLL03'] as $reference) {
            $this->zrp->request($team['officer2_id'], ['reference' => $reference]);
        }
        $this->zrp->approvedRequest($team['officer2_id'], $team['supervisor_id'], ['reference' => 'IA-2026-COLL04']);

        $body = $this->actingAs($officer)->get('/zrp')->assertOk()
            ->assertSeeRaw('class="focus-panel')
            ->assertSee('2 grants are active; the next ends in 1 day.')
            ->assertSee('1 grant ends within 72 hours.')
            ->assertSee('New access request')
            ->assertSee('IA-2026-SOON01')
            ->assertSee('IA-2026-LATE01')
            ->assertSee('1 subject and 1 extension waiting for a supervisor')
            ->assertDontSee('IA-2026-COLL')
            ->assertDontSee(ZrpFactory::DOCKET)
            ->body();

        // Queue counts: 1 awaiting a decision, 2 active grants, 2 follow-ups, 1 ended (denied 3 days ago).
        $this->assertQueue($body, 'Awaiting supervisor decision', '1');
        $this->assertQueue($body, 'Active grants', '2');
        $this->assertQueue($body, 'Subject additions and extensions', '2');
        $this->assertQueue($body, 'Ended in the last 30 days', '1');
        // Requests by status count the officer's 4 requests only, titled by the takeaway. Each status is its
        // own pill (a denial never in the success colour) with its count, linking to that status's list.
        $this->assertStringContainsString('2 of your 4 requests are active', $body);
        $this->assertStringContainsString('All 4 requests you have submitted, by status', $body);
        $this->assertStatusRow($body, 'pending', 'badge-warning', '1');
        $this->assertStatusRow($body, 'approved', 'badge-success', '2');
        $this->assertStatusRow($body, 'denied', 'badge-danger', '1');
        $this->assertStatusRow($body, 'revoked', 'badge-danger', '0');
        // The access windows (the focus panel's timeline) replace the meters: one bar per active grant, soonest
        // end first, with the time left in the focus headline's words and the window in the row's note (5 days +
        // 30 hours ≈ 6 days); the extension the officer asked for runs on from the current expiry, undecided.
        $this->assertSame(0, substr_count($body, 'role="meter"'));
        $this->assertStringContainsString('data-chart="timeline"', $body);
        $this->assertStringContainsString('>1 day left</text>', $body);
        $this->assertStringContainsString('6-day window, ends ', $body);
        $this->assertStringContainsString('Ends within 72 hours.', $body);
        $this->assertStringContainsString('IA-2026-SOON01 extension', $body);
        $this->assertStringContainsString('>Awaiting decision</text>', $body);
        $this->assertLessThan(strpos($body, '>IA-2026-LATE01</text>'), strpos($body, '>IA-2026-SOON01</text>'));

        $this->assertAudited('zrp.dashboard.view');
        $this->assertSame(1, $this->auditCount('zrp.dashboard.view'));
    }

    public function testOfficerWithoutRequestsGetsEmptyStates(): void
    {
        $team = $this->zrp->team();
        $this->zrp->request($team['officer2_id'], ['reference' => 'IA-2026-OTHER1']);

        $body = $this->actingAs($team['officer_id'])->get('/zrp')->assertOk()
            ->assertSee('No investigative access is active.')
            ->assertSee('You have not submitted any requests yet.')
            ->assertDontSee('IA-2026-OTHER1')
            ->body();
        $this->assertStringContainsString('empty-state-compact', $body);
        // No window to draw: the focus panel keeps its drawing instead of an empty timeline.
        $this->assertStringNotContainsString('data-chart="timeline"', $body);
        $this->assertStringNotContainsString('role="meter"', $body);
        $this->assertQueue($body, 'Awaiting supervisor decision', 'Clear');
    }

    public function testSupervisorSeesOwnInstitutionDecisionsExcludingOwnRequests(): void
    {
        $team = $this->zrp->team();
        $urgent = $this->zrp->request($team['officer_id'], [
            'reference' => 'IA-2026-PEND01',
            'created_at' => date('Y-m-d H:i:s', strtotime('-50 hours')),
        ]);
        $this->zrp->flag($urgent, $team['officer_id']);
        $this->zrp->request($team['officer_id'], ['reference' => 'IA-2026-PEND02']);
        $this->zrp->request($team['officer2_id'], ['reference' => 'IA-2026-PEND03']);
        // The supervisor's own pending request: another supervisor must decide it.
        $this->zrp->request($team['supervisor_id'], ['reference' => 'IA-2026-OWN001']);
        $grant = $this->zrp->approvedRequest($team['officer_id'], $team['supervisor2_id'], ['reference' => 'IA-2026-GRANT1']);
        $this->zrp->extension($grant, $team['officer_id'], date('Y-m-d H:i:s', strtotime('+9 days')));
        // Another police institution's requests never reach this supervisor.
        $other = $this->zrp->team();
        for ($i = 1; $i <= 4; $i++) {
            $this->zrp->request($other['officer_id'], ['reference' => 'IA-2026-ELSE0' . $i]);
        }
        $this->zrp->approvedRequest($other['officer_id'], $other['supervisor_id'], ['reference' => 'IA-2026-ELSE05']);

        $body = $this->actingAs($team['supervisor_id'])->get('/zrp')->assertOk()
            ->assertSeeRaw('class="focus-panel')
            ->assertSee('3 requests are waiting for your decision.')
            ->assertSee('The oldest has waited 2 days.')
            ->assertSee('1 is flagged urgent.')
            ->assertSee('1 of yours waits for another supervisor')
            ->assertSee('Review requests')
            ->assertSee('IA-2026-GRANT1')
            ->assertDontSee('IA-2026-ELSE')
            ->assertDontSee(ZrpFactory::DOCKET)
            ->body();

        $this->assertQueue($body, 'Awaiting your decision', '3');
        $this->assertQueue($body, 'Extensions and subject additions', '1');
        $this->assertQueue($body, 'Open flags', '1');
        // Only one queue row carries the attention state: the decisions.
        $this->assertSame(1, substr_count($body, '<li class="is-attention">'));
        // Requests by month: this institution's 5 requests, all submitted this month.
        $this->assertStringContainsString('<figure class="chart', $body);
        if ((int) date('j') > 3) { // the oldest request (50 hours ago) is in this month too
            // The running month is a period still in progress, so its row reads "(to date)".
            $this->assertMatchesRegularExpression(
                '#<th scope="row">' . preg_quote(date('M') . ' (to date)', '#') . '</th><td>1</td><td>4</td><td>0</td><td>0</td>#',
                $body,
            );
        }
        // The access windows: the institution's one grant and the extension waiting on it (never another
        // institution's grant), the extension linking to where a supervisor decides it.
        $this->assertStringContainsString('data-chart="timeline"', $body);
        $this->assertStringContainsString('IA-2026-GRANT1 extension', $body);
        $this->assertStringContainsString(e(url('/zrp/approvals')) . '#extension-requests', $body);
        $this->assertSame(0, substr_count($body, 'role="meter"'));
        $this->assertAudited('zrp.dashboard.view');
    }

    public function testSupervisorWithNothingWaitingSeesACalmState(): void
    {
        $team = $this->zrp->team();
        $this->zrp->request($team['supervisor_id'], ['reference' => 'IA-2026-MINE01']);

        $body = $this->actingAs($team['supervisor_id'])->get('/zrp')->assertOk()
            ->assertSee('No requests are waiting for your decision.')
            ->assertDontSee('Review requests')
            ->assertSee('No active grants in your institution.')
            ->body();
        $this->assertStringContainsString('focus-panel-canvas', $body);
        $this->assertStringNotContainsString('<li class="is-attention">', $body);
        $this->assertQueue($body, 'Awaiting your decision', 'Clear');
    }

    public function testDashboardRolesAreEnforced(): void
    {
        $this->actingAs($this->factory->user('institution.verifier'))->get('/zrp')->assertForbidden();
        $this->actingAs($this->factory->user('tenant'))->get('/zrp')->assertForbidden();
        $this->actingAs($this->factory->user('landlord'))->get('/zrp')->assertForbidden();
    }

    private function assertStatusRow(string $body, string $status, string $tone, string $count): void
    {
        $this->assertMatchesRegularExpression(
            '#<a href="[^"]*/zrp/requests\?status=' . $status . '">\s*<span class="ws-zrp-status-name"><span class="badge ' . $tone
                . '[^"]*">.*?<span class="ws-zrp-status-count">' . $count . '<#s',
            $body,
            "Status '{$status}' should show {$count} as a {$tone} pill.",
        );
    }

    private function assertQueue(string $body, string $label, string $count): void
    {
        $this->assertMatchesRegularExpression(
            '#<strong>' . preg_quote(e($label), '#') . '</strong>.*?<span class="queue-count">' . preg_quote($count, '#') . '</span>#s',
            $body,
            "Queue '{$label}' should show {$count}.",
        );
    }
}
