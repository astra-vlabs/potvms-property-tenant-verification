<?php

declare(strict_types=1);

namespace Tests\Feature\Dashboards;

use App\Core\Uuid;
use DateTimeImmutable;
use Tests\Support\CertificateFactory;
use Tests\Support\FeatureTestCase;
use Tests\Support\ZrpFactory;

/**
 * The signature visuals of the institution and ZRP workspaces (FR9, FR13–FR16; TC15).
 *
 * Verifier: "Every check, day by day" is a 26-week calendar of the viewer's OWN institution's checks
 * (whole days, ending yesterday); beside it the 30-day headline is drawn as the two periods it compares;
 * the checks that did not verify share the checks-per-week scale.
 *
 * ZRP: "Access windows" is a timeline of grants against today. An officer sees only their own grants; a
 * supervisor every grant of their own institution. Each shows active grants (soonest end first, with any
 * extension still waiting), then grants that ended in the last 30 days; never a denied request, a grant
 * that ended earlier, another officer's (officer) or another institution's (supervisor) grant. The
 * dashboard view is still audited once, and no docket reaches the page.
 */
final class InstzrpSignatureVisualsTest extends FeatureTestCase
{
    private CertificateFactory $certs;
    private ZrpFactory $zrp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->certs = new CertificateFactory($this->factory);
        $this->zrp = new ZrpFactory($this->factory);
    }

    // ------------------------------------------------------------------ verifier

    public function testCalendarCountsEveryOwnCheckDayByDayForTwentySixWeeks(): void
    {
        $bank = $this->certs->verifier('confirmation');
        $rival = $this->certs->verifier('confirmation');
        $today = (new DateTimeImmutable())->setTime(0, 0);
        $yesterday = $today->modify('-1 day');
        $at = static fn (DateTimeImmutable $day): string => $day->format('Y-m-d') . ' 10:00:00';

        $this->bulk($bank, $at($yesterday), 'verified_current', 3);
        $this->bulk($bank, $at($today->modify('-10 days')), 'no_match', 2);
        $this->bulk($bank, $at($today->modify('-25 weeks')), 'verified_current', 1);   // inside the 26 weeks
        $this->bulk($bank, $at($today->modify('-27 weeks')), 'verified_current', 5);   // before the calendar
        $this->bulk($bank, date('Y-m-d H:i:s'), 'verified_current', 4);                 // today: its own tile
        $this->bulk($rival, $at($yesterday), 'certificate_revoked', 9);                 // never the bank's

        $body = $this->actingAs($bank['user_id'])->get('/institution')->assertOk()->body();
        $calendar = $this->figure($body, 'inst-calendar');

        $this->assertStringContainsString('data-chart="calendar"', $calendar);
        $this->assertStringContainsString('<h2 class="chart-title">Every check, day by day</h2>', $calendar);
        // 3 + 2 + 1: not today's 4, not the 5 before the calendar, none of the rival's 9.
        $this->assertStringContainsString(
            '<span class="chart-summary-value">6</span><span class="chart-summary-label">checks in 26 weeks</span>',
            $calendar,
        );
        $this->assertStringContainsString('data-tip="' . e($yesterday->format('D j M')) . ' · 3 checks"', $calendar);
        $this->assertStringContainsString('data-tip="' . e($today->modify('-10 days')->format('D j M')) . ' · 2 checks"', $calendar);
        // It ends yesterday: today is not a cell (its checks are the "Checks today" tile).
        $this->assertStringNotContainsString('data-tip="' . e($today->format('D j M')) . ' ·', $calendar);
        $this->assertMatchesRegularExpression(
            '#<span>Checks today</span></div>(<div class="stat-figure">)?<div class="stat-value"><data value="4">4</data>#',
            $body,
        );
        $this->assertAudited('verification_record.list', 'success', $bank['institution_id']);
        $this->assertSame(1, $this->auditCount('verification_record.list'));
    }

    public function testThirtyDayHeadlineIsDrawnAsTheTwoPeriodsItCompares(): void
    {
        $bank = $this->certs->verifier('confirmation');
        $today = (new DateTimeImmutable())->setTime(0, 0);
        // The last 30 whole days: 5 checks. The 30 before: 4. Up 25%.
        $this->bulk($bank, $today->modify('-3 days')->format('Y-m-d') . ' 10:00:00', 'verified_current', 5);
        $this->bulk($bank, $today->modify('-40 days')->format('Y-m-d') . ' 10:00:00', 'verified_current', 4);

        $body = $this->actingAs($bank['user_id'])->get('/institution')->assertOk()->body();
        $compare = $this->figure($body, 'inst-compare');

        $this->assertStringContainsString('<h2 class="chart-title">Checks are up 25% on the previous 30 days</h2>', $compare);
        $range = static fn (DateTimeImmutable $from, DateTimeImmutable $to): string => e($from->format('j M') . ' – ' . $to->format('j M'));
        $this->assertStringContainsString(
            '<th scope="row">Last 30 days, ' . $range($today->modify('-30 days'), $today->modify('-1 day')) . '</th><td>5</td>',
            $compare,
        );
        $this->assertStringContainsString(
            '<th scope="row">Previous 30 days, ' . $range($today->modify('-60 days'), $today->modify('-31 days')) . '</th><td>4</td>',
            $compare,
        );
    }

    public function testChecksThatDidNotVerifyShareTheChecksPerWeekScale(): void
    {
        $bank = $this->certs->verifier('confirmation');
        $today = (new DateTimeImmutable())->setTime(0, 0);
        $monday = $today->modify('-' . ((int) $today->format('N') - 1) . ' days');
        $lastWeek = $monday->modify('-7 days')->format('Y-m-d') . ' 10:00:00';
        // The busiest complete week: 10 checks, 1 of them expired.
        $this->bulk($bank, $lastWeek, 'verified_current', 9);
        $this->bulk($bank, $lastWeek, 'certificate_expired', 1);

        $body = $this->actingAs($bank['user_id'])->get('/institution')->assertOk()->body();
        $checks = $this->figure($body, 'inst-trend');
        $failed = $this->figure($body, 'inst-weekly');

        // 10 checks in 12 weeks is under one a week: the title says the total instead of "About 1 check a week".
        $this->assertStringContainsString('<h2 class="chart-title">10 checks in 12 weeks</h2>', $checks);
        $this->assertStringContainsString('<h2 class="chart-title">1 in 10 checks did not verify</h2>', $failed);
        // One scale (the busiest week, 10 checks, is the top of both 200px plots): the 10 checks reach the top
        // (their value sits 8px above it), and the 1 check that did not verify rises 20px (its value at 200 − 20 − 8).
        $this->assertStringContainsString('<text class="chart-cap" x="0" y="-8" text-anchor="middle">10</text>', $checks);
        $this->assertStringContainsString('<text class="chart-cap" x="0" y="172" text-anchor="middle">1</text>', $failed);
        $this->assertStringContainsString('on the same scale as all checks', $failed);
    }

    public function testCalendarIsCalmWhenEveryCheckIsOlderThanTwentySixWeeks(): void
    {
        $bank = $this->certs->verifier('validity', 'school');
        $this->bulk($bank, (new DateTimeImmutable('-30 weeks'))->format('Y-m-d') . ' 10:00:00', 'verified_current', 2);

        $body = $this->actingAs($bank['user_id'])->get('/institution')->assertOk()->body();
        $calendar = $this->figure($body, 'inst-calendar');

        $this->assertStringContainsString('No checks in the last 26 weeks.', $calendar);
        $this->assertStringNotContainsString('chart-cal-svg', $calendar);
        // Nothing in 60 days or 12 weeks either: calm empty states, never zero bars on a bare axis.
        $this->assertStringContainsString('No checks in the last 60 days.', $this->figure($body, 'inst-compare'));
        $this->assertStringContainsString('No checks in the last 12 complete weeks.', $this->figure($body, 'inst-trend'));
        $this->assertStringNotContainsString('class="chart-grid', $body);
        $this->assertStringNotContainsString('class="chart-baseline', $body);
    }

    // ------------------------------------------------------------------ ZRP access windows

    public function testOfficerAccessWindowsShowOnlyTheOfficersOwnGrants(): void
    {
        $team = $this->zrp->team();
        $officer = $team['officer_id'];
        $sup = $team['supervisor_id'];
        $when = static fn (string $relative): string => date('Y-m-d H:i:s', strtotime($relative));

        $active = $this->zrp->approvedRequest($officer, $sup, [
            'reference' => 'IA-2026-TLACT1',
            'decided_at' => $when('-5 days'),
            'expires_at' => $when('+9 days +2 hours'),
        ]);
        $this->zrp->extension($active, $officer, $when('+20 days'));
        $this->zrp->approvedRequest($officer, $sup, [
            'reference' => 'IA-2026-TLREV1',
            'status' => 'revoked',
            'decided_at' => $when('-20 days'),
            'expires_at' => $when('+10 days'),
            'revoked_by' => $sup,
            'revoked_at' => $when('-3 days'),
        ]);
        $this->zrp->approvedRequest($officer, $sup, [
            'reference' => 'IA-2026-TLCLS1',
            'decided_at' => $when('-12 days'),
            'expires_at' => $when('+8 days'),
            'closed_at' => $when('-6 days'),
        ]);
        // Ended 40 days ago: outside the 30 days. Denied: never a window. A colleague's grant: not this officer's.
        $this->zrp->approvedRequest($officer, $sup, [
            'reference' => 'IA-2026-TLOLD1',
            'status' => 'expired',
            'decided_at' => $when('-70 days'),
            'expires_at' => $when('-40 days'),
        ]);
        $this->zrp->request($officer, [
            'reference' => 'IA-2026-TLDNY1',
            'status' => 'denied',
            'decided_by' => $sup,
            'decided_at' => $when('-2 days'),
        ]);
        $this->zrp->approvedRequest($team['officer2_id'], $sup, ['reference' => 'IA-2026-TLCOL1']);

        $body = $this->actingAs($officer)->get('/zrp')->assertOk()->assertDontSee(ZrpFactory::DOCKET)->body();
        $timeline = $this->figure($body, 'zrp-windows');

        $this->assertStringContainsString('data-chart="timeline"', $timeline);
        $this->assertStringContainsString('class="chart-today"', $timeline);
        foreach (['IA-2026-TLACT1', 'IA-2026-TLREV1', 'IA-2026-TLCLS1'] as $reference) {
            $this->assertStringContainsString('>' . $reference . '</text>', $timeline);
        }
        foreach (['IA-2026-TLOLD1', 'IA-2026-TLDNY1', 'IA-2026-TLCOL1'] as $reference) {
            $this->assertStringNotContainsString($reference, $timeline);
        }
        // What each bar means now, in the focus headline's words; the extension runs on from the current expiry.
        $this->assertStringContainsString('>9 days left</text>', $timeline);
        $this->assertStringContainsString('IA-2026-TLACT1 extension', $timeline);
        $this->assertStringContainsString('>Awaiting decision</text>', $timeline);
        $this->assertStringContainsString('>Revoked ' . date('j M', strtotime('-3 days')) . '</text>', $timeline);
        $this->assertStringContainsString('>Closed ' . date('j M', strtotime('-6 days')) . '</text>', $timeline);
        // Active first (its extension right after it), then the ended grants, newest end first.
        $order = array_map(
            static fn (string $label): int|false => strpos($timeline, '>' . $label . '</text>'),
            ['IA-2026-TLACT1', 'IA-2026-TLACT1 extension', 'IA-2026-TLREV1', 'IA-2026-TLCLS1'],
        );
        $this->assertNotContains(false, $order);
        $sorted = $order;
        sort($sorted);
        $this->assertSame($sorted, $order);
        // The table view links each row to its request; an officer's notes never name another officer.
        $this->assertStringContainsString('href="' . e(url('/zrp/requests/' . $active)) . '"', $timeline);
        $this->assertStringNotContainsString('Cst. Second Officer', $timeline);

        $this->assertAudited('zrp.dashboard.view');
        $this->assertSame(1, $this->auditCount('zrp.dashboard.view'));
    }

    public function testSupervisorAccessWindowsCoverTheOwnInstitutionOnly(): void
    {
        $team = $this->zrp->team();
        $other = $this->zrp->team();
        $when = static fn (string $relative): string => date('Y-m-d H:i:s', strtotime($relative));

        $grant = $this->zrp->approvedRequest($team['officer2_id'], $team['supervisor_id'], [
            'reference' => 'IA-2026-TSACT1',
            'decided_at' => $when('-2 days'),
            'expires_at' => $when('+30 hours'),
        ]);
        $this->zrp->extension($grant, $team['officer2_id'], $when('+12 days'));
        $this->zrp->approvedRequest($team['officer_id'], $team['supervisor_id'], [
            'reference' => 'IA-2026-TSEXP1',
            'status' => 'expired',
            'decided_at' => $when('-24 days'),
            'expires_at' => $when('-10 days'),
        ]);
        $this->zrp->approvedRequest($other['officer_id'], $other['supervisor_id'], ['reference' => 'IA-2026-TSELS1']);

        $body = $this->actingAs($team['supervisor_id'])->get('/zrp')->assertOk()->assertDontSee(ZrpFactory::DOCKET)->body();
        $timeline = $this->figure($body, 'zrp-windows');

        $this->assertStringContainsString('>IA-2026-TSACT1</text>', $timeline);
        $this->assertStringContainsString('>1 day left</text>', $timeline);
        $this->assertStringContainsString('>Expired ' . date('j M', strtotime('-10 days')) . '</text>', $timeline);
        $this->assertStringNotContainsString('IA-2026-TSELS1', $timeline);
        // A supervisor reads which officer holds each grant; the extension links to where it is decided.
        $this->assertStringContainsString('Cst. Second Officer', $timeline);
        $this->assertStringContainsString('href="' . e(url('/zrp/approvals')) . '#extension-requests"', $timeline);
        $this->assertStringContainsString('1 grant is active, 1 extension waits for a decision.', $timeline);
        $this->assertStringContainsString(
            '<span class="chart-summary-value">1</span><span class="chart-summary-label">grant active now</span>',
            $timeline,
        );
        $this->assertSame(1, $this->auditCount('zrp.dashboard.view'));
    }

    public function testTimelineIsTheOfficersFocalMediaAndTheSupervisorsBandBelowTheFocus(): void
    {
        $team = $this->zrp->team();
        $this->zrp->approvedRequest($team['officer_id'], $team['supervisor_id'], ['reference' => 'IA-2026-TLPOS1']);

        // Officer: the timeline is the focus panel's media, beside the headline it explains.
        $officer = $this->actingAs($team['officer_id'])->get('/zrp')->assertOk()->body();
        $this->assertMatchesRegularExpression(
            '#<div class="focus-media ws-zrp-focus-timeline">\s*<figure [^>]*id="zrp-windows"#',
            $officer,
        );
        $this->assertStringNotContainsString('role-police', $officer);

        // Supervisor: the focus panel (the decisions) first, then the timeline as the next full-width band.
        $supervisor = $this->actingAs($team['supervisor_id'])->get('/zrp')->assertOk()->body();
        $focusEnd = strpos($supervisor, '</section>', (int) strpos($supervisor, 'class="focus-panel'));
        $this->assertNotFalse($focusEnd);
        $this->assertMatchesRegularExpression(
            '#^</section>\s*<section class="span-12" aria-label="Access windows">\s*<figure [^>]*id="zrp-windows"#',
            substr($supervisor, (int) $focusEnd),
        );
    }

    public function testOfficerWhoseGrantsHaveAllEndedStillSeesTheirWindows(): void
    {
        $team = $this->zrp->team();
        $when = static fn (string $relative): string => date('Y-m-d H:i:s', strtotime($relative));
        $this->zrp->approvedRequest($team['officer_id'], $team['supervisor_id'], [
            'reference' => 'IA-2026-TLEND1',
            'status' => 'expired',
            'decided_at' => $when('-16 days'),
            'expires_at' => $when('-2 days'),
        ]);

        $body = $this->actingAs($team['officer_id'])->get('/zrp')->assertOk()
            ->assertSee('No investigative access is active.')
            ->body();
        $timeline = $this->figure($body, 'zrp-windows');

        // Nothing open: an expired grant in the neutral "Expired" key, its end text the day it ended.
        $this->assertStringContainsString('>IA-2026-TLEND1</text>', $timeline);
        $this->assertStringContainsString('>Expired ' . date('j M', strtotime('-2 days')) . '</text>', $timeline);
        $this->assertStringContainsString('chart-span s-other', $timeline);
        $this->assertStringContainsString('0 open now.', $timeline);
        $this->assertStringNotContainsString('st-good', $timeline);
    }

    public function testGrantAndCaseCardsAreCompactActiveRecordsInScope(): void
    {
        $team = $this->zrp->team();
        $other = $this->zrp->team();
        $own = $this->zrp->approvedRequest($team['officer_id'], $team['supervisor_id'], ['reference' => 'IA-2026-CDOWN1']);
        $this->zrp->approvedRequest($team['officer2_id'], $team['supervisor_id'], ['reference' => 'IA-2026-CDCOL1']);
        $this->zrp->approvedRequest($other['officer_id'], $other['supervisor_id'], ['reference' => 'IA-2026-CDELS1']);

        // Supervisor: every grant of the institution as a compact record with the active edge, its reference
        // the heading's link to the request. Never another institution's grant.
        $grants = $this->actingAs($team['supervisor_id'])->get('/zrp/grants')->assertOk()->body();
        $this->assertSame(2, substr_count($grants, '<article class="record-hero record-hero-compact is-valid ws-zrp-grant'));
        $this->assertStringContainsString(
            '<a class="record-ref" href="' . e(url('/zrp/requests/' . $own)) . '">IA-2026-CDOWN1</a>',
            $grants,
        );
        $this->assertStringContainsString('IA-2026-CDCOL1', $grants);
        $this->assertStringNotContainsString('IA-2026-CDELS1', $grants);
        $this->assertSame(1, $this->auditCount('zrp.grant.list'));

        // Officer: only their own case, whose reference opens the case itself.
        $cases = $this->actingAs($team['officer_id'])->get('/zrp/cases')->assertOk()->body();
        $this->assertSame(1, substr_count($cases, '<article class="record-hero record-hero-compact is-valid ws-zrp-grant'));
        $this->assertStringContainsString(
            '<a class="record-ref" href="' . e(url('/zrp/cases/' . $own)) . '">IA-2026-CDOWN1</a>',
            $cases,
        );
        $this->assertStringNotContainsString('IA-2026-CDCOL1', $cases);
        $this->assertSame(1, $this->auditCount('zrp.case.list'));
    }

    // ------------------------------------------------------------------ helpers

    /**
     * One chart figure of the page, by id.
     */
    private function figure(string $body, string $id): string
    {
        $this->assertSame(1, preg_match('#<figure [^>]*id="' . preg_quote($id, '#') . '".*?</figure>#s', $body, $m), "Figure #{$id} is on the page.");

        return $m[0];
    }

    /**
     * Insert $count verification records with one outcome at one time, in a single statement.
     *
     * @param array{user_id: string, institution_id: string} $verifier
     */
    private function bulk(array $verifier, string $createdAt, string $outcome, int $count): void
    {
        $rows = [];
        $params = [];
        for ($i = 0; $i < $count; $i++) {
            $id = Uuid::v4();
            $rows[] = '(?, ?, NULL, NULL, ?, ?, ?, NULL, ?, ?, ?, ?)';
            array_push(
                $params,
                $id,
                'VF-' . strtoupper(bin2hex(random_bytes(2))) . '-' . strtoupper(bin2hex(random_bytes(2))),
                $verifier['user_id'],
                $verifier['institution_id'],
                'kyc',
                'certificate_reference',
                hash('sha256', $id),
                $outcome,
                $createdAt,
            );
        }
        $this->db->run(
            'INSERT INTO verification_records (id, reference, certificate_id, tenant_profile_id, requester_user_id, institution_id,'
                . ' purpose_code, purpose_text, lookup_type, query_digest, outcome, created_at) VALUES ' . implode(', ', $rows),
            $params,
        );
    }
}
