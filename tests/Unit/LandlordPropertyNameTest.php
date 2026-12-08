<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Dashboards\LandlordPropertyName;
use PHPUnit\Framework\TestCase;

/**
 * Stand numbers read as names in sentence form (design-system §1: no capitals), while a stand
 * typed in mixed case is left exactly as the landlord typed it.
 */
final class LandlordPropertyNameTest extends TestCase
{
    public function testRegistryCapitalsReadAsAName(): void
    {
        self::assertSame('Stand 1187, Highfield', LandlordPropertyName::display('STAND 1187 HIGHFIELD'));
        self::assertSame('Stand 889, Belvedere', LandlordPropertyName::display('STAND 889 BELVEDERE'));
        self::assertSame('Erf 12/3, Borrowdale West', LandlordPropertyName::display('ERF 12/3  BORROWDALE WEST'));
        self::assertSame('Stand D1, Dash', LandlordPropertyName::display('STAND D1 DASH'));
        self::assertSame('Plot 7A, Mount-Pleasant', LandlordPropertyName::display('PLOT 7A MOUNT-PLEASANT'));
    }

    public function testNamesWithoutALeadingWordAreOnlyRecased(): void
    {
        self::assertSame('4521 Avondale', LandlordPropertyName::display('4521 AVONDALE'));
        self::assertSame('Stand', LandlordPropertyName::display('STAND'));
        self::assertSame('', LandlordPropertyName::display(null));
        self::assertSame('', LandlordPropertyName::display('   '));
    }

    public function testMixedCaseIsKeptAsTyped(): void
    {
        self::assertSame('Stand 12 Avondale', LandlordPropertyName::display('Stand 12 Avondale'));
        self::assertSame('Other properties (3)', LandlordPropertyName::display('Other properties (3)'));
    }

    public function testUnitIsAppendedOnlyWhenPresent(): void
    {
        self::assertSame('Stand 3342, Hatfield · Flat 7', LandlordPropertyName::withUnit('STAND 3342 HATFIELD', 'Flat 7'));
        self::assertSame('Stand 3342, Hatfield', LandlordPropertyName::withUnit('STAND 3342 HATFIELD', null));
        self::assertSame('Stand 3342, Hatfield', LandlordPropertyName::withUnit('STAND 3342 HATFIELD', ''));
    }
}
