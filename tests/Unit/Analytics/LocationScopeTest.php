<?php

declare(strict_types=1);

namespace Tests\Unit\Analytics;

use App\Services\Analytics\AreaTree;
use App\Services\Analytics\LocationScope;
use PHPUnit\Framework\TestCase;

/**
 * TC56 (the resolver): the location filter applies from the top down, ignores anything outside the viewer's
 * scope or inconsistent with the level above, skips levels with a single area when it chooses what to compare,
 * and shows a ward among its siblings.
 */
final class LocationScopeTest extends TestCase
{
    private static function tree(): AreaTree
    {
        return AreaTree::fromProperties([
            ['city' => 'Harare', 'locality' => 'Avondale', 'ward' => 'Ward 17', 'district' => 'Harare', 'province' => 'Harare Metropolitan'],
            ['city' => 'Harare', 'locality' => 'Mbare', 'ward' => 'Ward 3', 'district' => 'Harare', 'province' => 'Harare Metropolitan'],
            ['city' => 'Epworth', 'locality' => 'Overspill', 'ward' => null, 'district' => 'Harare', 'province' => 'Harare Metropolitan'],
            ['city' => 'Bulawayo', 'locality' => 'Hillside', 'ward' => 'Ward 5', 'district' => 'Bulawayo', 'province' => 'Bulawayo Metropolitan'],
            ['city' => 'Nowhere', 'locality' => null, 'ward' => null, 'district' => null, 'province' => null],
        ]);
    }

    public function testTc56TheRootComparesProvincesIncludingUnrecordedOnes(): void
    {
        $scope = new LocationScope(self::tree(), []);
        $this->assertFalse($scope->filtered());
        $this->assertSame('children', $scope->mode);
        $this->assertSame('province', $scope->level);
        $this->assertContains('Province not recorded', array_column($scope->areas, 'label'));
    }

    public function testTc56AFilterAppliesTopDownAndIgnoresWhatDoesNotFit(): void
    {
        $tree = self::tree();
        $ward = new LocationScope($tree, ['city' => 'Harare', 'ward' => 'Ward 17']);
        $this->assertSame('ward|Harare|Ward 17', $ward->node['id']);
        $this->assertSame('siblings', $ward->mode, 'a ward is compared with the other wards of its city');
        $this->assertTrue($ward->isSelected('ward|Harare|Ward 17'));
        $this->assertSame(['city' => 'Harare', 'ward' => 'Ward 17'], array_intersect_key($ward->query($ward->node['id']), ['city' => 1,
            'ward' => 1]));

        // A district of another province is ignored; the province stays.
        $stale = new LocationScope($tree, ['province' => 'Bulawayo Metropolitan', 'district' => 'Harare']);
        $this->assertSame('province|Bulawayo Metropolitan', $stale->node['id']);
        // An invented name, or a ward without its city, leaves the filter where it was.
        $this->assertSame(AreaTree::ROOT, (new LocationScope($tree, ['city' => 'Atlantis']))->node['id']);
        $this->assertSame(AreaTree::ROOT, (new LocationScope($tree, ['ward' => 'Ward 17']))->node['id']);
        // The form's single "area" select names a ward or a locality.
        $this->assertSame('locality|Harare|Mbare', (new LocationScope($tree, ['city' => 'Harare', 'area' => 'locality:Mbare']))->node['id']);
    }

    public function testTc56SingleAreaLevelsAreSkippedAndACityHasTwoPartitions(): void
    {
        $tree = self::tree();
        // Bulawayo Metropolitan has one district with one city: straight to Bulawayo's wards or localities.
        $scope = new LocationScope($tree, ['province' => 'Bulawayo Metropolitan']);
        $this->assertSame('city|Bulawayo', $scope->parentId);
        $this->assertSame(['ward', 'locality'], $scope->partitions);

        $harare = new LocationScope($tree, ['city' => 'Harare', 'by' => 'locality']);
        $this->assertSame('locality', $harare->level);
        $this->assertSame(['Avondale', 'Mbare'], array_column($harare->areas, 'label'));
    }

    public function testTc56ACouncilRootNeverLeavesItsCity(): void
    {
        $tree = self::tree();
        $scope = new LocationScope($tree, ['city' => 'Bulawayo', 'ward' => 'Ward 5', 'province' => 'Bulawayo Metropolitan'], 'city|Harare');
        $this->assertSame('city|Harare', $scope->node['id'], 'another city and its ward are ignored');
        $this->assertFalse($scope->filtered());
        $inside = new LocationScope($tree, ['ward' => 'Ward 3'], 'city|Harare');
        $this->assertSame('ward|Harare|Ward 3', $inside->node['id']);
        $this->assertSame(['ward' => 'Ward 3'], $inside->query($inside->node['id']), 'the council\'s own city is never in its links');
        $this->assertSame(['area'], array_keys($inside->selects()));
        $this->assertSame(['Harare', 'Ward 3'], array_column($inside->crumbs(), 'label'));
    }
}
