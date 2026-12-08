<?php

declare(strict_types=1);

namespace Tests\Feature\Dashboards;

use App\Services\AuditQueryService;
use Tests\Support\FeatureTestCase;
use Tests\Support\ReportsFactory;

/**
 * FR10 / POTVMS.md §5.13: the audit trail at a glance above the audit log search.
 *
 * The trend is drawn only over time the trail can speak for: over the last 30 days when the trail is older;
 * from the day it began when it began inside them (earlier days would read as quiet days); and per hour
 * from its first entry when it began today or yesterday, so a new installation shows the rhythm of its
 * first day instead of one spike at the end of a flat month. The chart input is pure
 * (AuditQueryService::overviewChart), so the young-trail cases are tested with a fixed clock.
 */
final class ReportAuditOverviewTest extends FeatureTestCase
{
    public function testAnOlderTrailIsCountedOverTheLastThirtyDays(): void
    {
        $reports = new ReportsFactory($this->factory);
        // The oldest entry in the trail: the trail began long before the 30 days.
        $reports->auditEntry('rptov.old', ['created_at' => '2018-01-01 10:00:00']);
        $reports->auditEntry('rptov.recent');
        $auditor = $this->factory->user('institution.auditor');

        $body = $this->actingAs($auditor)->get('/audit')->assertOk()
            ->assertSee('Audit trail · last 30 days')
            ->assertSee('Audit events per day, last 30 days (today so far)')
            ->assertSee('recorded today so far')
            ->assertDontSee('since the audit trail began')
            ->body();

        $this->assertMatchesRegularExpression('#[\d,]+ events? in the last 30 days, #', $body);
        // One point per day of the 30, today (still running) last.
        $trend = substr($body, (int) strpos($body, 'id="audit-trend"'));
        $this->assertStringContainsString((new \DateTimeImmutable('today'))->format('D j M') . ' (to date)', $trend);
        $this->assertAudited('audit.search');
    }

    public function testATrailThatBeganTodayIsDrawnPerHourFromItsFirstEntry(): void
    {
        $chart = AuditQueryService::overviewChart(
            'hour',
            ['2026-09-25 02:00:00' => 10, '2026-09-25 14:00:00' => 329, '2026-09-25 20:00:00' => 5],
            '2026-09-25 02:33:08.454248',
            new \DateTimeImmutable('2026-09-25 20:13:00'),
            true,
        );

        // 02:00 to 20:00: 19 hours, the hours with nothing as zeros, the running hour last.
        $this->assertCount(19, $chart['values']);
        $this->assertSame(['02:00', '03:00'], array_slice($chart['labels'], 0, 2));
        $this->assertSame('20:00', $chart['labels'][18]);
        $this->assertSame([10, 0], array_slice($chart['values'], 0, 2));
        $this->assertSame(329, $chart['values'][12]);
        $this->assertSame(5, $chart['values'][18]);
        $this->assertSame("Fri 25 Sep, 14:00\u{2013}15:00", $chart['tips'][12]);
        $this->assertSame('Events peaked at 329 in the hour from 14:00', $chart['title']);
        $this->assertSame('Audit events per hour since the audit trail began at 02:33 today (this hour so far)', $chart['subtitle']);
        $this->assertSame('Hour', $chart['xLabel']);
    }

    public function testATrailThatBeganYesterdayRunsOverMidnight(): void
    {
        $chart = AuditQueryService::overviewChart(
            'hour',
            ['2026-09-24 23:00:00' => 7, '2026-09-25 01:00:00' => 2],
            '2026-09-24 23:10:00',
            new \DateTimeImmutable('2026-09-25 01:30:00'),
            true,
        );

        $this->assertSame(['23:00', '00:00', '01:00'], $chart['labels']);
        $this->assertSame([7, 0, 2], $chart['values']);
        $this->assertSame('Events peaked at 7 in the hour from 23:00 yesterday', $chart['title']);
        $this->assertSame('Audit events per hour since the audit trail began at 23:10 yesterday (this hour so far)', $chart['subtitle']);
    }

    public function testATrailThatBeganThisMonthIsDrawnFromItsFirstDay(): void
    {
        $chart = AuditQueryService::overviewChart(
            'day',
            ['2026-09-20' => 4, '2026-09-22' => 9, '2026-09-25' => 1],
            '2026-09-20 08:00:00',
            new \DateTimeImmutable('2026-09-25 20:13:00'),
            true,
        );

        $this->assertSame(['20 Sep', '21 Sep', '22 Sep', '23 Sep', '24 Sep', '25 Sep'], $chart['labels']);
        $this->assertSame([4, 0, 9, 0, 0, 1], $chart['values']);
        $this->assertSame('Events peaked at 9 on 22 Sep', $chart['title']);
        $this->assertSame('Audit events per day since the audit trail began on 20 Sep (today so far)', $chart['subtitle']);
        $this->assertSame('Tue 22 Sep', $chart['tips'][2]);
    }

    public function testAnEmptyWindowHasNoPeak(): void
    {
        $chart = AuditQueryService::overviewChart('day', [], '2026-08-27 00:00:00', new \DateTimeImmutable('2026-09-25 10:00:00'), false);

        $this->assertCount(AuditQueryService::OVERVIEW_DAYS, $chart['values']);
        $this->assertSame(0, array_sum($chart['values']));
        $this->assertSame('Audit events per day', $chart['title']);
        $this->assertSame('Audit events per day, last 30 days (today so far)', $chart['subtitle']);
    }
}
