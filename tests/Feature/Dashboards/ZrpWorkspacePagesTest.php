<?php

declare(strict_types=1);

namespace Tests\Feature\Dashboards;

use Tests\Support\FeatureTestCase;
use Tests\Support\ZrpFactory;

/**
 * The ZRP workspace pages in the new patterns (§5.9; FR13–FR16; TC15): active cases and active
 * grants as cards with a time-left meter, and the request page head with its lifecycle rail.
 * Scope is unchanged: an officer's cases are their own grants only, a supervisor's grants are
 * their institution's only, and each list is still audited as before.
 */
final class ZrpWorkspacePagesTest extends FeatureTestCase
{
    private ZrpFactory $zrp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->zrp = new ZrpFactory($this->factory);
    }

    public function testOfficerCasesAreOwnGrantsWithTheTimeLeft(): void
    {
        $team = $this->zrp->team();
        $this->zrp->approvedRequest($team['officer_id'], $team['supervisor_id'], [
            'reference' => 'IA-2026-CASE01',
            'decided_at' => date('Y-m-d H:i:s', strtotime('-4 days')),
            'expires_at' => date('Y-m-d H:i:s', strtotime('+30 hours')),
        ]);
        $this->zrp->approvedRequest($team['officer_id'], $team['supervisor_id'], ['reference' => 'IA-2026-CASE02']);
        $this->zrp->request($team['officer_id'], ['reference' => 'IA-2026-WAIT01']);
        $this->zrp->approvedRequest($team['officer2_id'], $team['supervisor_id'], ['reference' => 'IA-2026-COLL01']);

        $body = $this->actingAs($team['officer_id'])->get('/zrp/cases')->assertOk()
            ->assertSee('IA-2026-CASE01')
            ->assertSee('IA-2026-CASE02')
            ->assertDontSee('IA-2026-WAIT01')
            ->assertDontSee('IA-2026-COLL01')
            ->assertSee('1 day left')
            ->assertSee('Ends within 72 hours')
            ->assertSee('Open case')
            ->body();

        // One meter per own active grant; the one ending within 72 hours carries the warning state.
        $this->assertSame(2, substr_count($body, 'role="meter"'));
        $this->assertSame(1, substr_count($body, 'chart-meter st-warning'));
        // Soonest end first.
        $this->assertLessThan(strpos($body, 'IA-2026-CASE02'), strpos($body, 'IA-2026-CASE01'));
        $this->assertAudited('zrp.case.list', 'success');
    }

    public function testOfficerWithoutActiveCasesGetsAnEmptyState(): void
    {
        $team = $this->zrp->team();
        $this->zrp->approvedRequest($team['officer2_id'], $team['supervisor_id'], ['reference' => 'IA-2026-COLL02']);

        $body = $this->actingAs($team['officer_id'])->get('/zrp/cases')->assertOk()
            ->assertSee('No active cases.')
            ->assertDontSee('IA-2026-COLL02')
            ->body();
        $this->assertStringContainsString('empty-state-compact', $body);
        $this->assertStringNotContainsString('role="meter"', $body);
    }

    public function testSupervisorGrantsAreTheInstitutionsOnlyWithRevocationWhereAllowed(): void
    {
        $team = $this->zrp->team();
        $this->zrp->approvedRequest($team['officer_id'], $team['supervisor_id'], ['reference' => 'IA-2026-GRNT01']);
        // The supervisor's own request, approved by a colleague: another supervisor must revoke it.
        $this->zrp->approvedRequest($team['supervisor_id'], $team['supervisor2_id'], ['reference' => 'IA-2026-GRNT02']);
        $other = $this->zrp->team();
        $this->zrp->approvedRequest($other['officer_id'], $other['supervisor_id'], ['reference' => 'IA-2026-ELSE01']);

        $body = $this->actingAs($team['supervisor_id'])->get('/zrp/grants')->assertOk()
            ->assertSee('IA-2026-GRNT01')
            ->assertSee('IA-2026-GRNT02')
            ->assertDontSee('IA-2026-ELSE01')
            ->assertSee('Sgt. Test Officer')
            ->assertSee('Your own request: another supervisor must revoke it.')
            ->body();

        $this->assertSame(2, substr_count($body, 'role="meter"'));
        // Only the grant this supervisor may revoke carries the revocation form.
        $this->assertSame(1, substr_count($body, '/revoke"'));
        $this->assertAudited('zrp.grant.list', 'success');
    }

    public function testRequestPageShowsTheLifecycleForEachOutcome(): void
    {
        $team = $this->zrp->team();
        $pending = $this->zrp->request($team['officer_id'], ['reference' => 'IA-2026-RAIL01']);
        $denied = $this->zrp->request($team['officer_id'], [
            'reference' => 'IA-2026-RAIL02',
            'status' => 'denied',
            'decided_by' => $team['supervisor_id'],
            'decided_at' => date('Y-m-d H:i:s', strtotime('-1 day')),
        ]);
        $active = $this->zrp->approvedRequest($team['officer_id'], $team['supervisor_id'], ['reference' => 'IA-2026-RAIL03']);
        $revoked = $this->zrp->approvedRequest($team['officer_id'], $team['supervisor_id'], [
            'reference' => 'IA-2026-RAIL04',
            'status' => 'revoked',
            'revoked_by' => $team['supervisor2_id'],
            'revoked_at' => date('Y-m-d H:i:s', strtotime('-10 minutes')),
        ]);
        $this->actingAs($team['officer_id']);

        $body = $this->get('/zrp/requests/' . $pending)->assertOk()->body();
        $this->assertStringContainsString('class="record-hero ws-zrp-hero is-expired"', $body);
        $this->assertMatchesRegularExpression(
            '#<li class="is-current" aria-current="step">\s*<span class="rail-label">Supervisor decision</span>#',
            $body,
        );
        $this->assertStringContainsString('Requested expiry', $body);
        $this->assertStringNotContainsString('Open case', $body);

        $body = $this->get('/zrp/requests/' . $denied)->assertOk()->body();
        $this->assertStringContainsString('ws-zrp-hero is-revoked', $body);
        $this->assertMatchesRegularExpression('#<li class="is-done">\s*<span class="rail-label">Denied</span>#', $body);

        $body = $this->get('/zrp/requests/' . $active)->assertOk()->assertSee('Open case')->body();
        $this->assertStringContainsString('ws-zrp-hero is-valid', $body);
        $this->assertMatchesRegularExpression('#<li class="is-current" aria-current="step">\s*<span class="rail-label">Active now</span>#', $body);
        $this->assertStringNotContainsString('Revoke access', $body);

        $body = $this->get('/zrp/requests/' . $revoked)->assertOk()->assertDontSee('Access ends')->body();
        $this->assertMatchesRegularExpression('#<li class="is-done">\s*<span class="rail-label">Revoked</span>#', $body);
        $this->assertStringNotContainsString('aria-current="step"', $body);

        // A supervisor of the institution may revoke the active grant from its page, folded in the head.
        $this->actingAs($team['supervisor_id'])->get('/zrp/requests/' . $active)->assertOk()
            ->assertSee('Revoke access')->assertDontSee('Open case');
        $this->assertSame(5, $this->auditCount('zrp.request.view'));
    }

    public function testRequestListShowsAccessDatesOnlyWhereAccessWasGranted(): void
    {
        $team = $this->zrp->team();
        $asked = date('Y-m-d H:i:00', strtotime('+10 days'));
        $this->zrp->request($team['officer_id'], ['reference' => 'IA-2026-LIST01', 'requested_expires_at' => $asked]);
        $this->zrp->request($team['officer_id'], [
            'reference' => 'IA-2026-LIST02',
            'status' => 'denied',
            'decided_by' => $team['supervisor_id'],
            'decided_at' => date('Y-m-d H:i:s', strtotime('-1 day')),
        ]);
        $closedAt = date('Y-m-d H:i:s', strtotime('-2 days'));
        $this->zrp->approvedRequest($team['officer_id'], $team['supervisor_id'], [
            'reference' => 'IA-2026-LIST03',
            'decided_at' => date('Y-m-d H:i:s', strtotime('-4 days')),
            'closed_at' => $closedAt,
        ]);

        $body = $this->actingAs($team['officer_id'])->get('/zrp/requests')->assertOk()->body();
        $row = static function (string $reference) use ($body): string {
            preg_match('#<tr>\s*<td><a class="ref"[^>]*>' . $reference . '</a></td>.*?</tr>#s', $body, $m);

            return $m[0] ?? '';
        };
        // Pending: the expiry it asks for, muted (nothing is granted yet), never "Until".
        $this->assertStringContainsString(
            '<td class="muted">Requested until <span class="nowrap">' . e(format_date($asked, true)),
            $row('IA-2026-LIST01'),
        );
        // Denied: never had access.
        $this->assertStringContainsString('<td class="muted">—</td>', $row('IA-2026-LIST02'));
        // Closed: access ended when the case was closed, not at the expiry it was granted.
        $this->assertStringContainsString('Ended <span class="nowrap">' . e(format_date($closedAt, true)), $row('IA-2026-LIST03'));
    }

    public function testApprovalsJumpListCountsTheInstitutionsQueues(): void
    {
        $team = $this->zrp->team();
        $grant = $this->zrp->approvedRequest($team['officer_id'], $team['supervisor_id'], ['reference' => 'IA-2026-APPR01']);
        $this->zrp->subject($grant, $team['officer_id'], ['national_id' => '63-222222 B 22', 'label' => 'Late witness', 'status' => 'pending']);
        $this->zrp->extension($grant, $team['officer_id'], date('Y-m-d H:i:s', strtotime('+12 days')));
        $other = $this->zrp->team();
        $elsewhere = $this->zrp->approvedRequest($other['officer_id'], $other['supervisor_id']);
        $this->zrp->flag($elsewhere, $other['officer_id']);

        $body = $this->actingAs($team['supervisor_id'])->get('/zrp/approvals')->assertOk()
            ->assertSee('Late witness')
            ->assertSee('No open flags.')
            ->body();
        $this->assertMatchesRegularExpression('#<strong>Subject additions</strong>.*?<span class="queue-count">1</span>#s', $body);
        $this->assertMatchesRegularExpression('#<strong>Extension requests</strong>.*?<span class="queue-count">1</span>#s', $body);
        $this->assertMatchesRegularExpression('#<strong>Open flags</strong>.*?<span class="queue-count">Clear</span>#s', $body);
    }
}
