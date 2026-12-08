<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Dashboards\ReportPeriods;
use PHPUnit\Framework\TestCase;

/**
 * FR11 / POTVMS.md §5.12: the report periods are honest. Presets are whole days ending yesterday
 * (the dashboards' window); buckets longer than a day are equal windows that end on the range's last
 * day, so the latest bucket is never a part week; a leading remainder is left out of the chart and
 * said so; a range that includes today is compared with an equally elapsed previous period.
 */
final class ReportPeriodsTest extends TestCase
{
    private const RANGE_30 = [
        'from' => '2026-08-26',
        'to' => '2026-09-24',
        'start' => '2026-08-26 00:00:00',
        'end' => '2026-09-25 00:00:00',
        'days' => 30,
    ];

    public function testPresetsAreWholeDaysEndingYesterday(): void
    {
        $presets = ReportPeriods::presets(self::RANGE_30, '2026-09-25');
        $this->assertSame(['Last 7 days', 'Last 30 days', 'Last 90 days', 'Last 12 months'], array_column($presets, 'label'));
        $this->assertSame('2026-09-24', $presets[1]['to']);
        $this->assertSame('2026-08-26', $presets[1]['from']);
        $this->assertSame([false, true, false, false], array_column($presets, 'active'));

        // The same 30 days moved on to include today still marks "Last 30 days".
        $moved = ReportPeriods::presets(['from' => '2026-08-27', 'to' => '2026-09-25', 'days' => 30], '2026-09-25');
        $this->assertTrue($moved[1]['active']);
    }

    public function testTodaySwitchMovesTheRangeByOneDay(): void
    {
        $this->assertSame(
            ['label' => 'Include today so far', 'from' => '2026-08-27', 'to' => '2026-09-25', 'active' => false],
            ReportPeriods::todaySwitch(self::RANGE_30, '2026-09-25'),
        );
        $this->assertSame(
            ['label' => 'Include today so far', 'from' => '2026-08-26', 'to' => '2026-09-24', 'active' => true],
            ReportPeriods::todaySwitch(['from' => '2026-08-27', 'to' => '2026-09-25'], '2026-09-25'),
        );
        $this->assertNull(ReportPeriods::todaySwitch(['from' => '2021-03-01', 'to' => '2021-03-31'], '2026-09-25'));
    }

    public function testWeeksAreWholeSevenDayWindowsEndingOnTheLastDay(): void
    {
        $buckets = ReportPeriods::buckets('2026-08-26', '2026-09-24', ReportPeriods::WEEK);
        $this->assertCount(4, $buckets);
        $this->assertSame(['from' => '2026-09-18', 'to' => '2026-09-24', 'label' => '24 Sep'], $buckets[3]);
        $this->assertSame(['from' => '2026-08-28', 'to' => '2026-09-03', 'label' => '3 Sep'], $buckets[0]);
        // 26 and 27 Aug make no whole week: they are left out of the chart, and said so.
        $this->assertSame(['from' => '2026-08-26', 'to' => '2026-08-27'], ReportPeriods::uncharted(self::RANGE_30, $buckets));
        $this->assertStringEndsWith('(whole weeks only)', ReportPeriods::subtitle(self::RANGE_30, ReportPeriods::WEEK, $buckets, '2026-09-25'));
        $this->assertSame('Week', ReportPeriods::xLabel(ReportPeriods::WEEK));
        // The readout names the exact days of each window; a day names its weekday.
        $this->assertSame("28 Aug \u{2013} 3 Sep", ReportPeriods::tips($buckets)[0]);
        $this->assertSame("18 \u{2013} 24 Sep", ReportPeriods::tips($buckets)[3]);
        $this->assertSame(['Thu 24 Sep'], ReportPeriods::tips(ReportPeriods::buckets('2026-09-24', '2026-09-24', ReportPeriods::DAY)));
        $this->assertSame(
            ["29 Dec 2025 \u{2013} 4 Jan 2026"],
            ReportPeriods::tips(ReportPeriods::buckets('2025-12-29', '2026-01-04', ReportPeriods::WEEK)),
        );
    }

    public function testDaysAndFourWeekWindows(): void
    {
        $this->assertCount(30, ReportPeriods::buckets('2026-08-26', '2026-09-24', ReportPeriods::DAY));
        // Twelve months: thirteen 4-week windows (364 days) and one uncharted day at the start.
        $year = ['from' => '2025-09-25', 'to' => '2026-09-24'];
        $buckets = ReportPeriods::buckets($year['from'], $year['to'], ReportPeriods::FOUR_WEEKS);
        $this->assertCount(13, $buckets);
        $this->assertSame('2026-08-28', $buckets[12]['from']);
        $this->assertSame(['from' => '2025-09-25', 'to' => '2025-09-25'], ReportPeriods::uncharted($year, $buckets));
        $this->assertSame(ReportPeriods::FOUR_WEEKS, ReportPeriods::unit(365, true));
        $this->assertSame(ReportPeriods::WEEK, ReportPeriods::unit(365));
        $this->assertSame(ReportPeriods::DAY, ReportPeriods::unit(90));
    }

    public function testFoldSumsDaysIntoTheirWindowAndIgnoresTheRest(): void
    {
        $buckets = ReportPeriods::buckets('2026-08-26', '2026-09-24', ReportPeriods::WEEK);
        $daily = ['2026-08-26' => 5, '2026-08-28' => 1, '2026-09-03' => 2, '2026-09-18' => 4, '2026-09-24' => 3, '2026-09-25' => 9];
        $totals = ReportPeriods::fold($daily, $buckets);
        $this->assertSame([3, 0, 0, 7], $totals);
    }

    public function testTodaySoFarIsSaidOnTheLatestBucket(): void
    {
        $range = ['from' => '2026-08-27', 'to' => '2026-09-25'];
        $days = ReportPeriods::buckets($range['from'], $range['to'], ReportPeriods::DAY);
        $this->assertStringEndsWith('(today so far)', ReportPeriods::subtitle($range, ReportPeriods::DAY, $days, '2026-09-25', 'Checks'));
        $weeks = ReportPeriods::buckets($range['from'], $range['to'], ReportPeriods::WEEK);
        $this->assertStringEndsWith(
            '(whole weeks only; the latest week includes today so far)',
            ReportPeriods::subtitle($range, ReportPeriods::WEEK, $weeks, '2026-09-25'),
        );
        $this->assertStringNotContainsString('today', ReportPeriods::subtitle(self::RANGE_30, ReportPeriods::DAY, [], '2026-09-25'));
    }

    public function testPreviousPeriodIsCutAtTheSameClockTimeWhenTheRangeIncludesToday(): void
    {
        $past = ReportPeriods::previous(self::RANGE_30, new \DateTimeImmutable('2026-09-25 14:30:00'));
        $this->assertSame(
            ['from' => '2026-07-27', 'to' => '2026-08-25', 'start' => '2026-07-27 00:00:00', 'end' => '2026-08-26 00:00:00', 'days' => 30],
            $past,
        );

        $running = ['from' => '2026-08-27', 'to' => '2026-09-25', 'start' => '2026-08-27 00:00:00', 'end' => '2026-09-26 00:00:00', 'days' => 30];
        $previous = ReportPeriods::previous($running, new \DateTimeImmutable('2026-09-25 14:30:00'));
        $this->assertSame('2026-07-28 00:00:00', $previous['start']);
        $this->assertSame('2026-08-26 14:30:00', $previous['end']);
    }

    public function testSpanWordsAndTrend(): void
    {
        $this->assertSame('from 26 Aug to 24 Sep', ReportPeriods::spanWords(self::RANGE_30, '2026-09-25'));
        $this->assertSame('from 27 Aug to today', ReportPeriods::spanWords(['from' => '2026-08-27', 'to' => '2026-09-25'], '2026-09-25'));
        $this->assertSame('from 1 Mar to 31 Mar 2021', ReportPeriods::spanWords(['from' => '2021-03-01', 'to' => '2021-03-31'], '2026-09-25'));
        $this->assertSame('from 25 Sep 2025 to 24 Sep', ReportPeriods::spanWords(['from' => '2025-09-25', 'to' => '2026-09-24'], '2026-09-25'));
        $this->assertSame('on 24 Sep', ReportPeriods::spanWords(['from' => '2026-09-24', 'to' => '2026-09-24'], '2026-09-25'));

        $this->assertSame('up 25% on the previous 30 days', ReportPeriods::trend(20, 16, 30));
        $this->assertSame('down 2% on the previous 30 days', ReportPeriods::trend(123, 125, 30));
        $this->assertSame('level with the previous 30 days', ReportPeriods::trend(400, 399, 30));
        $this->assertSame('', ReportPeriods::trend(5, 0, 30));
        // Rounded once, like the dashboards: 20.45% is 20%, never 20.5% then 21%.
        $this->assertSame('up 20% on the previous 30 days', ReportPeriods::trend(6023, 5000, 30));
    }
}
