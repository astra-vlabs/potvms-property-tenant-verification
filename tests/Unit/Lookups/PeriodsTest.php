<?php

declare(strict_types=1);

namespace Tests\Unit\Lookups;

use App\Services\Lookups\Periods;
use PHPUnit\Framework\TestCase;

/**
 * The date arithmetic behind every lookup history (new-upgrade/LOOKUPS-PLAN.md; TC64–TC67): when a tenancy ended,
 * durations in words, let and vacant periods, months let per year.
 */
final class PeriodsTest extends TestCase
{
    private const TODAY = '2026-10-01';

    public function testEndOfALivedInTenancyIsNullAndOfAnEndedOneItsMoveOut(): void
    {
        $this->assertNull(Periods::endOf(
            ['status' => 'active', 'start_date' => '2025-06-01', 'end_date' => null, 'moved_out_on' => null],
            self::TODAY,
        ));
        $this->assertNull(Periods::endOf(
            ['status' => 'disputed', 'start_date' => '2025-06-01', 'end_date' => '2027-01-01', 'moved_out_on' => null],
            self::TODAY,
        ));
        $this->assertSame(
            '2026-09-01',
            Periods::endOf(['status' => 'active', 'start_date' => '2025-06-01', 'end_date' => '2026-09-01', 'moved_out_on' => null], self::TODAY),
        );
        $this->assertSame(
            '2025-05-15',
            Periods::endOf(
                ['status' => 'ended', 'start_date' => '2024-01-01', 'end_date' => '2025-05-31', 'moved_out_on' => '2025-05-15'],
                self::TODAY,
            ),
        );
        $this->assertSame(
            '2025-04-30',
            Periods::endOf(
                ['status' => 'terminated', 'start_date' => '2024-01-01', 'end_date' => null, 'moved_out_on' => null, 'ended_on' => '2025-04-30'],
                self::TODAY,
            ),
        );
    }

    public function testStateOf(): void
    {
        $this->assertSame(
            'current',
            Periods::stateOf(['status' => 'active', 'start_date' => '2025-06-01', 'end_date' => null, 'moved_out_on' => null], self::TODAY),
        );
        $this->assertSame(
            'upcoming',
            Periods::stateOf(['status' => 'upcoming', 'start_date' => '2026-11-01', 'end_date' => null, 'moved_out_on' => null], self::TODAY),
        );
        $this->assertSame(
            'past',
            Periods::stateOf(['status' => 'ended', 'start_date' => '2024-01-01', 'end_date' => '2025-05-31', 'moved_out_on' => null], self::TODAY),
        );
    }

    public function testMonthsAndWords(): void
    {
        $this->assertSame(16, Periods::months('2025-06-01', null, self::TODAY));
        $this->assertSame(0, Periods::months('2026-11-01', null, self::TODAY));
        $this->assertSame('1 year 4 months', Periods::words(16));
        $this->assertSame('2 years', Periods::words(24));
        $this->assertSame('1 month', Periods::words(1));
        $this->assertSame('Under a month', Periods::words(0));
    }

    public function testMergeJoinsOverlappingAndTouchingPeriods(): void
    {
        $this->assertSame(
            [['2024-01-01', '2024-06-30'], ['2025-01-01', null]],
            Periods::merge([['2025-01-01', null], ['2024-01-01', '2024-03-31'], ['2024-04-01', '2024-06-30'], ['2025-03-01', '2025-04-01']]),
        );
    }

    public function testLetAndVacantPeriodsCoverTheWholeRecord(): void
    {
        $periods = Periods::letAndVacant([['2024-01-01', '2025-05-31'], ['2025-06-15', null]], '2023-06-01', self::TODAY);
        $this->assertSame(['vacant', 'let', 'vacant', 'let'], array_column($periods, 'state'));
        $this->assertSame('2023-12-31', $periods[0]['to']);
        $this->assertSame('2025-06-01', $periods[2]['from']);
        $this->assertSame('2025-06-14', $periods[2]['to']);
        $this->assertNull($periods[3]['to']);

        $vacantNow = Periods::letAndVacant([['2024-01-01', '2025-05-31']], '2024-01-01', self::TODAY);
        $this->assertSame(['let', 'vacant'], array_column($vacantNow, 'state'));
        $this->assertNull($vacantNow[1]['to']);
    }

    public function testMonthsLetPerYear(): void
    {
        $months = Periods::monthsLetPerYear([['2024-03-15', '2025-02-10'], ['2026-07-01', null]], [2024, 2025, 2026], self::TODAY);
        $this->assertSame([2024 => 10, 2025 => 2, 2026 => 4], $months);
    }

    public function testYearsAreCappedToTheLatest(): void
    {
        $this->assertSame([2021, 2022, 2023, 2024, 2025, 2026], Periods::years('2010-05-01', self::TODAY, 6));
        $this->assertSame([2025, 2026], Periods::years('2025-05-01', self::TODAY, 6));
        $this->assertSame([2026], Periods::years(null, self::TODAY));
    }
}
