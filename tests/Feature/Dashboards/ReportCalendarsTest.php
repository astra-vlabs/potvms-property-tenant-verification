<?php

declare(strict_types=1);

namespace Tests\Feature\Dashboards;

use Tests\Support\FeatureTestCase;
use Tests\Support\ReportsFactory;

/**
 * FR10, FR11 / POTVMS.md §5.12, §4.3 Oversight, §5.13: the calendar heatmaps on the report pages.
 *
 * - The oversight report draws institutional checks per day platform-wide over the 26 weeks to the end
 *   of the range, and the audit trail per day over the same weeks, but only over days the trail can
 *   speak for: from the week of its first entry, with a note instead of a calendar while it holds less
 *   than four weeks of history, and when it holds nothing in those weeks.
 * - The institution report draws a range of 8 weeks or more as a calendar of the whole weeks inside it,
 *   scoped to the viewer's own institution and the report's filters.
 *
 * Every figure below comes from factory rows dated far in the past, so they are the oldest rows in the
 * table (the audit trail's first entry is one of them) whatever else the test database holds.
 */
final class ReportCalendarsTest extends FeatureTestCase
{
    private ReportsFactory $reports;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reports = new ReportsFactory($this->factory);
    }

    public function testOversightCalendarCountsEveryInstitutionsChecksOverTheTwentySixWeeks(): void
    {
        $verifierA = $this->factory->user('institution.verifier');
        $verifierB = $this->factory->user('institution.verifier');
        $bankA = $this->reports->institutionOf($verifierA);
        $bankB = $this->reports->institutionOf($verifierB);
        for ($i = 0; $i < 3; $i++) {
            $this->reports->verificationRecord($bankA, $verifierA, 'verified_current', 'kyc', '2019-06-12 10:00:00');
        }
        // Inside the 26 weeks (they start on Monday 31 Dec 2018) but before the range: drawn, never counted in it.
        $this->reports->verificationRecord($bankB, $verifierB, 'no_match', 'kyc', '2019-02-04 09:00:00');
        $this->reports->verificationRecord($bankA, $verifierA, 'no_match', 'kyc', '2018-12-31 08:00:00');
        // The Sunday before the window: not drawn.
        $this->reports->verificationRecord($bankA, $verifierA, 'no_match', 'kyc', '2018-12-30 08:00:00');
        $auditor = $this->factory->user('institution.auditor');

        $body = $this->actingAs($auditor)->get('/audit/reports', ['from' => '2019-06-01', 'to' => '2019-06-30'])->assertOk()
            ->assertSee('Day by day: the 26 weeks to 30 Jun 2019')
            ->assertSee('Institutional checks per day, all institutions, 31 Dec 2018 – 30 Jun 2019')
            ->assertSee('3 of 182 days had checks')
            // The range itself still counts only its own checks.
            ->assertSee('Institutions ran 3 checks from 1 Jun to 30 Jun 2019')
            ->body();

        $calendar = $this->figure($body, 'rpt-cal-checks');
        $this->assertSummary($calendar, '5', 'checks in 26 weeks');
        $this->assertStringContainsString('aria-label="Wednesday 12 June 2019: 3 checks"', $calendar);
        $this->assertStringContainsString('aria-label="Monday 4 February 2019: 1 check"', $calendar);
        $this->assertStringContainsString('aria-label="Monday 31 December 2018: 1 check"', $calendar);
        $this->assertStringNotContainsString('30 December 2018', $calendar);
        $this->assertAudited('report.view');
    }

    public function testOversightAuditCalendarStartsWithTheTrailsFirstWeek(): void
    {
        $this->reports->auditEntry('rptcal.first', ['created_at' => '2019-03-04 10:00:00']);
        $this->reports->auditEntry('rptcal.later', ['created_at' => '2019-06-12 11:00:00']);
        $this->reports->auditEntry('rptcal.later', ['created_at' => '2019-06-12 12:00:00', 'outcome' => 'denied']);
        $auditor = $this->factory->user('institution.auditor');

        $body = $this->actingAs($auditor)->get('/audit/reports', ['from' => '2019-06-01', 'to' => '2019-06-30'])->assertOk()
            // The trail begins on Monday 4 March 2019: 17 weeks of the 26, not 9 weeks of invented quiet days.
            ->assertSee('Audit events per day, every area, 4 Mar – 30 Jun 2019, since the audit trail began on 4 Mar 2019')
            ->body();

        $calendar = $this->figure($body, 'rpt-cal-audit');
        $this->assertSummary($calendar, '3', 'events in 17 weeks');
        $this->assertStringContainsString('aria-label="Wednesday 12 June 2019: 2 events"', $calendar);
        $this->assertStringContainsString('aria-label="Monday 4 March 2019: 1 event"', $calendar);
        $this->assertStringNotContainsString('February 2019', $calendar);
    }

    public function testOversightAuditCalendarWithLittleHistoryCountsWhatThereIs(): void
    {
        $this->reports->auditEntry('rptcal.first', ['created_at' => '2017-06-20 10:00:00']);
        $this->reports->auditEntry('rptcal.later', ['created_at' => '2017-06-27 09:00:00']);
        $this->reports->auditEntry('rptcal.later', ['created_at' => '2017-06-27 15:00:00']);
        $auditor = $this->factory->user('institution.auditor');

        $body = $this->actingAs($auditor)->get('/audit/reports', ['from' => '2017-06-01', 'to' => '2017-06-30'])->assertOk()
            ->assertSee('The audit trail began on 20 Jun 2017')
            ->assertSee('Audit events per day, every area, since 20 Jun 2017')
            ->assertSee('It holds 3 events over 11 days. A calendar needs 4 weeks of history to show a rhythm')
            ->assertSeeRaw('<div><dt>Busiest day</dt><dd>Tue 27 Jun<span>2 events</span></dd></div>')
            ->body();

        $this->assertStringNotContainsString('id="rpt-cal-audit"', $body);
    }

    public function testOversightAuditCalendarSaysWhenTheTrailBeginsAfterItsWeeks(): void
    {
        $this->reports->auditEntry('rptcal.first', ['created_at' => '2001-05-01 10:00:00']);
        $auditor = $this->factory->user('institution.auditor');

        $body = $this->actingAs($auditor)->get('/audit/reports', ['from' => '1990-01-01', 'to' => '1990-01-31'])->assertOk()
            ->assertSee('No audit events fall in these 26 weeks: the audit trail begins on 1 May 2001.')
            ->assertSee('Its charts (events by area, the most frequent actions, refused events and sign-ins) are left out of this report.')
            ->body();

        $this->assertStringNotContainsString('id="rpt-cal-audit"', $body);
        // A past range has no "today" to include.
        $this->assertStringNotContainsString('Include today so far</a>', substr($body, (int) strpos($body, 'rpt-cal-title')));
    }

    public function testInstitutionReportDrawsALongRangeAsACalendarOfItsOwnChecks(): void
    {
        $verifier = $this->factory->user('institution.verifier');
        $bank = $this->reports->institutionOf($verifier);
        $otherVerifier = $this->factory->user('institution.verifier');
        $otherBank = $this->reports->institutionOf($otherVerifier);
        $this->reports->verificationRecord($bank, $verifier, 'verified_current', 'kyc', '2019-04-03 09:00:00');
        $this->reports->verificationRecord($bank, $verifier, 'verified_current', 'kyc', '2019-04-03 11:00:00');
        for ($i = 0; $i < 4; $i++) {
            $this->reports->verificationRecord($bank, $verifier, 'verified_current', 'kyc', '2019-06-12 10:00:00');
        }
        $this->reports->verificationRecord($bank, $verifier, 'no_match', 'kyc', '2019-06-12 15:00:00');
        // Another institution's checks the same day: never counted.
        for ($i = 0; $i < 7; $i++) {
            $this->reports->verificationRecord($otherBank, $otherVerifier, 'verified_current', 'kyc', '2019-06-12 10:00:00');
        }

        // 1 Apr – 30 Jun 2019: 91 days, Monday to Sunday, so 13 whole weeks.
        $body = $this->actingAs($verifier)->get('/institution/reports', ['from' => '2019-04-01', 'to' => '2019-06-30'])->assertOk()
            ->assertSeeRaw('ws-rpt-focus-cal')
            ->assertSee('Checks per day, 1 Apr – 30 Jun 2019')
            ->assertSee('2 of 91 days had checks')
            // The calendar names the busiest day, so the fourth tile is the busiest week instead.
            ->assertSeeRaw('<span>Busiest week</span></div><div class="stat-value"><data value="5">5</data>')
            ->assertSee('Week of 10 Jun · 0.5 a week on average')
            ->body();

        $calendar = $this->figure($body, 'rpt-cal');
        $this->assertSummary($calendar, '7', 'checks in 13 weeks');
        $this->assertStringContainsString('aria-label="Wednesday 12 June 2019: 5 checks"', $calendar);
        $this->assertStringContainsString('aria-label="Wednesday 3 April 2019: 2 checks"', $calendar);
        // The daily line is not drawn beside it.
        $this->assertStringNotContainsString('id="rpt-checks"', $body);

        // The report's filters scope the calendar too.
        $filtered = $this->figure(
            $this->get('/institution/reports', ['from' => '2019-04-01', 'to' => '2019-06-30', 'outcome' => 'no_match'])->assertOk()->body(),
            'rpt-cal',
        );
        $this->assertStringContainsString('<span class="chart-summary-value">1</span>', $filtered);
        $this->assertStringContainsString('aria-label="Wednesday 12 June 2019: 1 check"', $filtered);
        $this->assertAudited('report.view', 'success', $bank);
    }

    public function testInstitutionCalendarLeavesOutALeadingPartWeek(): void
    {
        $verifier = $this->factory->user('institution.verifier');
        $bank = $this->reports->institutionOf($verifier);
        $this->reports->verificationRecord($bank, $verifier, 'verified_current', 'kyc', '2019-04-03 09:00:00');
        $this->reports->verificationRecord($bank, $verifier, 'verified_current', 'kyc', '2019-04-09 09:00:00');

        // Wednesday 3 April: the calendar starts on the first Monday inside the range, 8 April.
        $body = $this->actingAs($verifier)->get('/institution/reports', ['from' => '2019-04-03', 'to' => '2019-06-30'])->assertOk()
            ->assertSee('Checks per day, 8 Apr – 30 Jun 2019 (whole weeks only)')
            ->body();

        $calendar = $this->figure($body, 'rpt-cal');
        $this->assertSummary($calendar, '1', 'checks in 12 weeks');
        $this->assertStringNotContainsString('aria-label="Wednesday 3 April 2019', $calendar);
    }

    public function testABusiestWeekThatIsNotOverSaysSo(): void
    {
        $verifier = $this->factory->user('institution.verifier');
        $bank = $this->reports->institutionOf($verifier);
        $today = new \DateTimeImmutable('today');
        $monday = $today->modify('-' . ((int) $today->format('N') - 1) . ' days');
        for ($i = 0; $i < 3; $i++) {
            $this->reports->verificationRecord($bank, $verifier, 'verified_current', 'kyc', $today->format('Y-m-d') . ' 00:00:01');
        }
        $this->reports->verificationRecord($bank, $verifier, 'verified_current', 'kyc', $monday->modify('-3 weeks')->format('Y-m-d') . ' 09:00:00');

        // Ten weeks including today: the running week is the busiest, and says it is still running.
        $this->actingAs($verifier)->get('/institution/reports', [
            'from' => $today->modify('-69 days')->format('Y-m-d'),
            'to' => $today->format('Y-m-d'),
        ])->assertOk()
            ->assertSeeRaw('<span>Busiest week</span></div><div class="stat-value"><data value="3">3</data>')
            ->assertSee('Week of ' . $monday->format('j M') . ' (to date)');

        // A range that ends on a Wednesday: its last week is cut short at the range's end.
        for ($i = 0; $i < 5; $i++) {
            $this->reports->verificationRecord($bank, $verifier, 'verified_current', 'kyc', '2019-06-12 10:00:00');
        }
        $this->get('/institution/reports', ['from' => '2019-04-01', 'to' => '2019-06-12'])->assertOk()
            ->assertSee('Week of 10 Jun (to Wed 12 Jun)');
        // A complete week is named as it is.
        $this->get('/institution/reports', ['from' => '2019-04-01', 'to' => '2019-06-16'])->assertOk()
            ->assertSee('Week of 10 Jun · ')
            ->assertDontSee('Week of 10 Jun (');
    }

    public function testInstitutionReportUnderEightWeeksKeepsTheDailyLine(): void
    {
        $verifier = $this->factory->user('institution.verifier');
        $bank = $this->reports->institutionOf($verifier);
        $this->reports->verificationRecord($bank, $verifier, 'verified_current', 'kyc', '2019-06-12 10:00:00');

        $body = $this->actingAs($verifier)->get('/institution/reports', ['from' => '2019-06-01', 'to' => '2019-06-30'])->assertOk()
            ->assertSeeRaw('<span>Busiest day</span>')
            ->body();

        $this->assertStringContainsString('id="rpt-checks"', $body);
        $this->assertStringNotContainsString('id="rpt-cal"', $body);
        $this->assertStringNotContainsString('ws-rpt-focus-cal', $body);
    }

    public function testInstitutionCalendarForAnEmptyLongRangeIsTheEmptyFocus(): void
    {
        $verifier = $this->factory->user('institution.verifier');

        $body = $this->actingAs($verifier)->get('/institution/reports', ['from' => '1990-01-01', 'to' => '1990-06-30'])->assertOk()
            ->assertSee('Your institution ran no checks in this period.')
            ->body();

        $this->assertStringNotContainsString('id="rpt-cal"', $body);
        $this->assertStringNotContainsString('class="chart-hits', $body);
    }

    /**
     * The caption's summary of a calendar: its total and what it counts.
     */
    private function assertSummary(string $calendar, string $value, string $label): void
    {
        $this->assertStringContainsString(
            '<span class="chart-summary-value">' . $value . '</span><span class="chart-summary-label">' . $label . '</span>',
            $calendar,
        );
    }

    /**
     * The markup of one chart figure, by its id.
     */
    private function figure(string $body, string $id): string
    {
        $start = strpos($body, '<figure class="chart chart--calendar');
        while ($start !== false && !str_contains(substr($body, $start, 200), 'id="' . $id . '"')) {
            $start = strpos($body, '<figure class="chart chart--calendar', $start + 1);
        }
        $this->assertNotFalse($start, 'No calendar figure with id ' . $id);
        $end = strpos($body, '</figure>', (int) $start);

        return substr($body, (int) $start, (int) $end - (int) $start);
    }
}
