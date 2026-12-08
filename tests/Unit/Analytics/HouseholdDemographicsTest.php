<?php

declare(strict_types=1);

namespace Tests\Unit\Analytics;

use App\Services\Analytics\AreaReference;
use App\Services\Analytics\HouseholdDemographics;
use PHPUnit\Framework\TestCase;

/**
 * TC51: age bands come from dates of birth (and nothing else), on the snapshot day; plus the other bands every
 * dashboard shares and the area reference (district and province from the city, normalised wards).
 */
final class HouseholdDemographicsTest extends TestCase
{
    public function testAgeBandsFromDatesOfBirth(): void
    {
        $on = '2026-09-30';
        $this->assertSame('0-14', HouseholdDemographics::ageBand('2016-08-02', $on));
        $this->assertSame('0-14', HouseholdDemographics::ageBand('2011-10-01', $on), '14 until the 15th birthday');
        $this->assertSame('15-24', HouseholdDemographics::ageBand('2011-09-30', $on), '15 on the birthday itself');
        $this->assertSame('25-64', HouseholdDemographics::ageBand('1990-11-02', $on));
        $this->assertSame('65+', HouseholdDemographics::ageBand('1961-09-30', $on));
        $this->assertNull(HouseholdDemographics::ageBand(null, $on));
        $this->assertNull(HouseholdDemographics::ageBand('not a date', $on));
        $this->assertNull(HouseholdDemographics::ageBand('2030-01-01', $on), 'a future date has no age');
        $this->assertSame(['0-14', '15-24', '25-64', '65+'], array_keys(HouseholdDemographics::AGE_BANDS));
    }

    public function testDependencyRatio(): void
    {
        $this->assertSame(50.0, HouseholdDemographics::dependencyRatio(['0-14' => 8, '15-24' => 6, '25-64' => 14, '65+' => 2]));
        $this->assertNull(HouseholdDemographics::dependencyRatio(['0-14' => 3]));
    }

    public function testCompositionSizeDependantsAndTenureBands(): void
    {
        $this->assertSame('single', HouseholdDemographics::composition([]));
        $this->assertSame('couple', HouseholdDemographics::composition(['spouse']));
        $this->assertSame('with_children', HouseholdDemographics::composition(['spouse', 'child']));
        $this->assertSame('extended', HouseholdDemographics::composition(['child', 'dependent']));
        $this->assertSame('5+', HouseholdDemographics::sizeBand(7));
        $this->assertSame('1', HouseholdDemographics::sizeBand(1));
        $this->assertSame('3+', HouseholdDemographics::dependantsBand(['child', 'child', 'dependent', 'spouse']));
        $this->assertSame('lt6m', HouseholdDemographics::tenureBand(2.5));
        $this->assertSame('1-2y', HouseholdDemographics::tenureBand(13));
        $this->assertSame('5y+', HouseholdDemographics::tenureBand(60));
        $this->assertEqualsWithDelta(12.0, HouseholdDemographics::monthsBetween('2025-09-30', '2026-09-30'), 0.1);
    }

    public function testAreaReferenceDerivesDistrictAndProvinceAndNormalisesWards(): void
    {
        $this->assertSame(['district' => 'Harare', 'province' => 'Harare Metropolitan'], AreaReference::forCity(' harare '));
        $this->assertSame(['district' => 'Gweru', 'province' => 'Midlands'], AreaReference::forCity('Gweru'));
        $this->assertSame(['district' => 'Mutare', 'province' => 'Manicaland'], AreaReference::forCity('Mutare'));
        $this->assertSame(['district' => null, 'province' => null], AreaReference::forCity('Atlantis'));
        $this->assertSame('Ward 7', AreaReference::normaliseWard('7'));
        $this->assertSame('Ward 7', AreaReference::normaliseWard(' ward 07 '));
        $this->assertSame('Ward 17', AreaReference::normaliseWard('Ward 17'));
        $this->assertSame('Hatcliffe extension', AreaReference::normaliseWard('hatcliffe  extension'));
        $this->assertNull(AreaReference::normaliseWard('  '));
    }
}
