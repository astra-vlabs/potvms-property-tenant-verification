<?php

declare(strict_types=1);

namespace Tests\Unit\Chain;

use App\Services\Chain\Zrp\GrantCountdown;
use PHPUnit\Framework\TestCase;

/**
 * The grant monitor's countdown (prompt feature 9): the ring is the part of the grant's own window still open,
 * the figure and the words say the time left, and a grant the contract no longer confirms is lapsed whatever the
 * clock says. zrp-monitor.js repeats the same arithmetic.
 */
final class GrantCountdownTest extends TestCase
{
    private const NOW = 1790000000;

    public function testTheRingIsThePartOfTheWindowStillOpen(): void
    {
        $cd = GrantCountdown::of(self::NOW - 5 * 86400, self::NOW + 9 * 86400 + 4 * 3600, self::NOW, true);

        $this->assertSame(9 * 86400 + 4 * 3600, $cd['remaining']);
        $this->assertSame(14 * 86400 + 4 * 3600, $cd['total']);
        $this->assertEqualsWithDelta(220 / 340, $cd['fraction'], 0.0001);
        $this->assertSame(64.71, $cd['dash']);
        $this->assertSame(['9d 4h', 'left'], [$cd['text'], $cd['unit']]);
        $this->assertSame('9 days 4 hours left', $cd['words']);
        $this->assertSame('ink', $cd['tone']);
        $this->assertFalse($cd['soon']);
    }

    public function testTheLastSeventyTwoHoursCarryTheWarning(): void
    {
        $cd = GrantCountdown::of(self::NOW - 10 * 86400, self::NOW + 30 * 3600 + 5 * 60, self::NOW, true);

        $this->assertSame(['1d 6h', 'warning', true], [$cd['text'], $cd['tone'], $cd['soon']]);
        $this->assertSame(['3h 12m', 'left'], GrantCountdown::short(3 * 3600 + 12 * 60 + 9));
        $this->assertSame(['12m 30s', 'left'], GrantCountdown::short(12 * 60 + 30));
        $this->assertSame('1 hour 1 minute', GrantCountdown::words(3660));
        $this->assertSame('1 day', GrantCountdown::words(86400));
        $this->assertSame('45 seconds', GrantCountdown::words(45));
    }

    public function testAGrantTheContractNoLongerConfirmsIsLapsedWhateverTheClock(): void
    {
        // The chain says no (revoked, or its clock is past the expiry) while this server's clock still has time.
        $refused = GrantCountdown::of(self::NOW - 86400, self::NOW + 5 * 86400, self::NOW, false);
        $this->assertSame(
            ['Ended', '', 'lapsed', 0.0, 0],
            [$refused['text'], $refused['unit'], $refused['tone'], $refused['dash'], $refused['remaining']],
        );
        $this->assertSame('no longer active on chain', $refused['words']);

        $past = GrantCountdown::of(self::NOW - 20 * 86400, self::NOW - 60, self::NOW, true);
        $this->assertSame('lapsed', $past['tone']);
        $this->assertFalse($past['soon']);
    }

    public function testAWindowWithoutAKnownStartIsMeasuredFromNow(): void
    {
        $cd = GrantCountdown::of(null, self::NOW + 3600, self::NOW, true);
        $this->assertSame(100.0, $cd['dash']);
        $this->assertSame(3600, $cd['total']);

        $noEnd = GrantCountdown::of(self::NOW - 3600, null, self::NOW, true);
        $this->assertSame('lapsed', $noEnd['tone'], 'no expiry on chain: nothing to count down');
    }
}
