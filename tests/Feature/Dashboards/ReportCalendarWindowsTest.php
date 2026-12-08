<?php

declare(strict_types=1);

namespace Tests\Feature\Dashboards;

use App\Services\Dashboards\ReportPeriods;
use PHPUnit\Framework\TestCase;

/**
 * FR11 / POTVMS.md §5.12, docs/design-system.md §3 "Report periods": the weeks a report calendar heatmap
 * draws. Pure (no database): whole Monday-to-Sunday weeks, never past today, at most 53.
 */
final class ReportCalendarWindowsTest extends TestCase
{
    public function testOversightWindowIsTwentySixWeeksToTheEndOfTheRangeOrTheWholeRange(): void
    {
        // Thursday 24 Sep 2026: the week of Monday 21 Sep, and 25 weeks before it.
        $window = ReportPeriods::calendarWindow(['from' => '2026-08-26', 'to' => '2026-09-24'], '2026-09-25', 26);
        $this->assertSame(['from' => '2026-03-30', 'to' => '2026-09-24', 'weeks' => 26, 'today' => false], array_intersect_key(
            $window,
            ['from' => 1, 'to' => 1, 'weeks' => 1, 'today' => 1],
        ));
        $this->assertSame('2026-03-30 00:00:00', $window['start']);
        $this->assertSame('2026-09-25 00:00:00', $window['end']);

        // Twelve months need 53 weeks to reach back to the range's first day.
        $year = ReportPeriods::calendarWindow(['from' => '2025-09-25', 'to' => '2026-09-24'], '2026-09-25', 26);
        $this->assertSame(53, $year['weeks']);
        $this->assertLessThanOrEqual('2025-09-25', $year['from']);

        // A range reaching past today ends today, drawn as today so far.
        $future = ReportPeriods::calendarWindow(['from' => '2026-09-01', 'to' => '2026-10-10'], '2026-09-25', 26);
        $this->assertSame('2026-09-25', $future['to']);
        $this->assertTrue($future['today']);
    }

    public function testRangeWindowKeepsTheWholeWeeksInsideTheRange(): void
    {
        // Monday 1 Apr to Sunday 30 Jun 2019: 13 whole weeks, nothing left out.
        $window = ReportPeriods::rangeCalendarWindow(['from' => '2019-04-01', 'to' => '2019-06-30'], '2026-09-25');
        $this->assertSame([13, '2019-04-01', false], [$window['weeks'], $window['from'], $window['trimmed']]);

        // From a Wednesday: the part-week before the first Monday is left out ("whole weeks only").
        $midweek = ReportPeriods::rangeCalendarWindow(['from' => '2019-04-03', 'to' => '2019-06-30'], '2026-09-25');
        $this->assertSame([12, '2019-04-08', true], [$midweek['weeks'], $midweek['from'], $midweek['trimmed']]);

        // The longest range (366 days) is at most 53 weeks, and every drawn day is inside it.
        $long = ReportPeriods::rangeCalendarWindow(['from' => '2025-09-24', 'to' => '2026-09-24'], '2026-09-25');
        $this->assertLessThanOrEqual(53, $long['weeks']);
        $this->assertGreaterThanOrEqual('2025-09-24', $long['from']);
        $this->assertSame('1', (new \DateTimeImmutable($long['from']))->format('N'));
    }
}
