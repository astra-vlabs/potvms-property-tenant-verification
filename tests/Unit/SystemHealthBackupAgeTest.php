<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\SystemHealthService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The newest backup's age on the system health page (§5.14, §10 Reliability): a figure and unit that
 * never contradict the "more than a day old" check beside it. Hours are rounded up once a dump is a
 * day old, so 24.6 hours reads "25 h", never a rounded-down "24 h".
 */
final class SystemHealthBackupAgeTest extends TestCase
{
    /**
     * @return iterable<string, array{float, int, string, bool}>
     */
    public static function ages(): iterable
    {
        yield 'minutes under an hour' => [0.5, 30, 'min', false];
        yield 'whole hours under a day' => [5.9, 5, 'h', false];
        yield 'just under a day' => [23.99, 23, 'h', false];
        yield 'a day exactly is not yet overdue' => [24.0, 24, 'h', false];
        yield 'just over a day rounds up' => [24.6, 25, 'h', true];
        yield 'two days in hours' => [49.2, 50, 'h', true];
        yield 'three days and more in days' => [80.0, 3, 'days', true];
        yield 'a clock skew never goes negative' => [-2.0, 0, 'min', false];
    }

    #[DataProvider('ages')]
    public function testBackupAgeReadsTheSameAsTheOverdueCheck(float $hours, int $value, string $unit, bool $overdue): void
    {
        $this->assertSame(['value' => $value, 'unit' => $unit, 'overdue' => $overdue], SystemHealthService::backupAge($hours));
    }
}
