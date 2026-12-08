<?php

declare(strict_types=1);

namespace Tests\Feature\Dashboards;

use App\Services\AuditQueryService;
use Tests\Support\FeatureTestCase;
use Tests\Support\ReportsFactory;

/**
 * FR10 / POTVMS.md §5.13: the audit log reads as days. A page holds AuditQueryService::PER_PAGE entries
 * (25, so a phone reads a page as one scroll), grouped under a heading per day that says how many entries
 * matching the search the day holds in all; the When column then shows the time. Every count on the page
 * (day totals, the outcome strip) is read before the search records its own audit.search entry.
 */
final class ReportAuditLogDaysTest extends FeatureTestCase
{
    private ReportsFactory $reports;
    private string $auditor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reports = new ReportsFactory($this->factory);
        $this->auditor = $this->factory->user('institution.auditor');
    }

    public function testEntriesAreGroupedByDayNewestFirst(): void
    {
        $this->reports->auditEntry('rptday.event', ['created_at' => '2019-03-04 10:00:00']);
        $this->reports->auditEntry('rptday.event', ['created_at' => '2019-03-04 10:05:00']);
        $this->reports->auditEntry('rptday.event', ['created_at' => '2019-03-05 09:00:00', 'outcome' => 'denied']);

        $body = $this->actingAs($this->auditor)->get('/audit', ['action' => 'rptday.event'])->assertOk()
            ->assertSee('3 matching entries')
            ->assertSeeRaw('<span>Tuesday 5 March 2019</span>')
            ->assertSeeRaw('<span>Monday 4 March 2019</span>')
            ->assertSeeRaw('<time class="ws-audit-time" datetime="2019-03-04T10:05:00">10:05:00</time>')
            ->body();

        $this->assertSame(2, substr_count($body, '<tbody class="ws-audit-day">'));
        $tuesday = (int) strpos($body, 'Tuesday 5 March 2019');
        $monday = (int) strpos($body, 'Monday 4 March 2019');
        $this->assertLessThan($monday, $tuesday, 'The newest day comes first.');
        // Each heading counts the day's matching entries.
        $this->assertMatchesRegularExpression('#Tuesday 5 March 2019</span>\s*</span>\s*<span class="ws-audit-day-count">1 entry</span>#', $body);
        $this->assertMatchesRegularExpression('#Monday 4 March 2019</span>\s*</span>\s*<span class="ws-audit-day-count">2 entries</span>#', $body);
    }

    public function testADayThatRunsOverTheNextPageSaysSo(): void
    {
        $count = AuditQueryService::PER_PAGE + 3;
        for ($i = 0; $i < $count; $i++) {
            $this->reports->auditEntry('rptday.long', ['created_at' => sprintf('2019-03-06 10:%02d:00', $i)]);
        }
        $this->actingAs($this->auditor);

        $this->assertSame(25, AuditQueryService::PER_PAGE);
        $this->get('/audit', ['action' => 'rptday.long'])->assertOk()
            ->assertSee($count . ' entries · ' . AuditQueryService::PER_PAGE . ' on this page')
            ->assertSee('Page 1 of 2');
        $this->get('/audit', ['action' => 'rptday.long', 'page' => 2])->assertOk()
            ->assertSee($count . ' entries · 3 on this page')
            ->assertSee('Page 2 of 2');
    }

    public function testTodayIsNamed(): void
    {
        $this->reports->auditEntry('rptday.today');

        $this->actingAs($this->auditor)->get('/audit', ['action' => 'rptday.today'])->assertOk()
            ->assertSeeRaw('<strong>Today</strong>')
            ->assertSee((new \DateTimeImmutable('today'))->format('l j F Y'));
    }

    public function testCountsDoNotIncludeTheSearchItself(): void
    {
        $this->reports->auditEntry('rptday.self', ['created_at' => '2019-03-07 10:00:00']);
        $this->actingAs($this->auditor);

        // An unfiltered search matches everything in the trail, but not the audit.search entry it writes.
        $body = $this->get('/audit')->assertOk()->body();
        $this->assertSame(1, preg_match('#<h2 id="audit-results">([\d,]+) matching entr#', $body, $match));
        $total = (int) str_replace(',', '', $match[1]);
        $strip = substr($body, (int) strpos($body, 'aria-label="Matching entries by outcome"'));
        $strip = substr($strip, 0, (int) strpos($strip, '</ul>'));
        preg_match_all('#<span class="ws-audit-outcome-count">([\d,]+)</span>#', $strip, $counts);
        $this->assertSame($total, array_sum(array_map(static fn (string $n): int => (int) str_replace(',', '', $n), $counts[1])));
        $this->assertAudited('audit.search');
    }
}
