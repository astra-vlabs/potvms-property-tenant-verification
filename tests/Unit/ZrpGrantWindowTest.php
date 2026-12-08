<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Dashboards\ZrpGrantWindow;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * The time left on an investigative grant (§5.9) as a meter in whole units: whole days of the
 * grant's own window, whole hours in its last day, and the words the views print.
 */
final class ZrpGrantWindowTest extends TestCase
{
    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->now = new DateTimeImmutable('2026-09-25 12:00:00');
    }

    public function testDaysAreWholeDaysOfTheGrantsOwnWindow(): void
    {
        // Decided 8.3 days ago, 5.7 days left: a 14-day window with 5 whole days left, as the words say,
        // never "5.7 of 14 days".
        $window = $this->window('-8 days -7 hours', '+5 days +17 hours');

        $this->assertSame(5, $window['value']);
        $this->assertSame(14, $window['max']);
        $this->assertSame('days', $window['unit']);
        $this->assertSame('5 days', $window['left_text']);
        $this->assertSame('14-day window', $window['window_text']);
    }

    public function testTheLastDayCountsInWholeHoursNeverZeroWhileTimeIsLeft(): void
    {
        // 20 minutes left of a 14-day window: 1 of 336 hours, not 0 of 14 days.
        $window = $this->window('-14 days +20 minutes', '+20 minutes');

        $this->assertSame(1, $window['value']);
        $this->assertSame(336, $window['max']);
        $this->assertSame('hours', $window['unit']);
        $this->assertSame('20 minutes', $window['left_text']);
        $this->assertSame('14-day window', $window['window_text']);
    }

    public function testAShortWindowIsMeasuredInHours(): void
    {
        $window = $this->window('-6 hours', '+30 hours');

        $this->assertSame(30, $window['value']);
        $this->assertSame(36, $window['max']);
        $this->assertSame('hours', $window['unit']);
        $this->assertSame('36-hour window', $window['window_text']);
    }

    public function testAnEndedWindowIsEmptyAndNeverExceedsItsLimit(): void
    {
        $ended = $this->window('-10 days', '-1 hour');
        $this->assertSame(0, $ended['value']);
        $this->assertSame(0, $ended['left_seconds']);

        // A decision recorded after "now" (clock skew) never shows more left than the window.
        $skewed = $this->window('+1 hour', '+3 days');
        $this->assertLessThanOrEqual($skewed['max'], $skewed['value']);
    }

    /**
     * @return array<string, mixed>
     */
    private function window(string $decided, string $expires): array
    {
        return ZrpGrantWindow::of([
            'decided_at' => $this->now->modify($decided)->format('Y-m-d H:i:s'),
            'created_at' => $this->now->modify('-30 days')->format('Y-m-d H:i:s'),
            'expires_at' => $this->now->modify($expires)->format('Y-m-d H:i:s'),
            'expiring_soon' => false,
        ], $this->now);
    }
}
