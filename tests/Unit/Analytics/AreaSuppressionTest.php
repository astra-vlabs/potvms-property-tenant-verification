<?php

declare(strict_types=1);

namespace Tests\Unit\Analytics;

use App\Services\Analytics\AreaSuppression;
use App\Services\Analytics\SuppressionPolicy;
use PHPUnit\Framework\TestCase;

/**
 * TC54: the coordinated suppression across the area hierarchy (AreaSuppression). A hidden area can never be worked
 * out as "the total minus the other areas", a hidden part of a distribution never as "the total minus the other
 * parts", and the decision is the same every time.
 */
final class AreaSuppressionTest extends TestCase
{
    private const PARTITIONS = [['platform', 'province'], ['province', 'district'], ['district', 'city'], ['city', 'ward'], ['city', 'locality']];

    /**
     * A city with wards: the city's households and each ward's.
     *
     * @param array<string, int> $wards
     * @return array{0: array<string, array{level: string, key: string, parent: string}>, 1: array<string, array<string, int>>}
     */
    private static function city(int $total, array $wards): array
    {
        $areas = ['city|C' => ['level' => 'city', 'key' => 'C', 'parent' => '']];
        $counts = ['city|C' => ['households|' => $total]];
        foreach ($wards as $ward => $n) {
            $areas['ward|C|' . $ward] = ['level' => 'ward', 'key' => 'C|' . $ward, 'parent' => 'C'];
            $counts['ward|C|' . $ward] = ['households|' => $n];
        }

        return [$areas, $counts];
    }

    /**
     * @param array<string, array<string, int>> $state
     */
    private static function of(array $state, string $area, string $column = 'households|'): int
    {
        return $state[$area][$column];
    }

    public function testTc54APrimaryCellIsHiddenAndAZeroIsShown(): void
    {
        [$areas, $counts] = self::city(20, ['A' => 3, 'B' => 9, 'C' => 8, 'D' => 0]);
        $state = AreaSuppression::decide($areas, $counts, self::PARTITIONS);

        $this->assertSame(AreaSuppression::PRIMARY, self::of($state, 'ward|C|A'));
        $this->assertSame(AreaSuppression::SHOWN, self::of($state, 'ward|C|D'), 'nobody there reveals no one');
        $this->assertSame(AreaSuppression::SHOWN, self::of($state, 'city|C'));
    }

    public function testTc54ALoneHiddenWardTakesTheNextSmallestWithIt(): void
    {
        // 20 − 9 − 8 = 3: with only A hidden, A is the city minus the others.
        [$areas, $counts] = self::city(20, ['A' => 3, 'B' => 9, 'C' => 8]);
        $state = AreaSuppression::decide($areas, $counts, self::PARTITIONS);

        $this->assertSame(AreaSuppression::PRIMARY, self::of($state, 'ward|C|A'));
        $this->assertSame(AreaSuppression::SECONDARY, self::of($state, 'ward|C|C'), 'the next-smallest ward');
        $this->assertSame(AreaSuppression::SHOWN, self::of($state, 'ward|C|B'));
        $this->assertSame(AreaSuppression::SHOWN, self::of($state, 'city|C'), 'the total is never hidden to protect its own parts');
    }

    public function testTc54TwoHiddenWardsThatTogetherAreStillUnderKTakeAThird(): void
    {
        // A + B = 3: hiding both would still publish "these two hold 3".
        [$areas, $counts] = self::city(20, ['A' => 1, 'B' => 2, 'C' => 8, 'D' => 9]);
        $state = AreaSuppression::decide($areas, $counts, self::PARTITIONS);

        $this->assertSame(AreaSuppression::SECONDARY, self::of($state, 'ward|C|C'));
        $this->assertSame(AreaSuppression::SHOWN, self::of($state, 'ward|C|D'));
    }

    public function testTc54ASmallResidualIsProtectedLikeAHiddenWard(): void
    {
        // 2 households have no ward recorded: the city minus every ward would say so.
        [$areas, $counts] = self::city(20, ['A' => 9, 'B' => 9]);
        $state = AreaSuppression::decide($areas, $counts, self::PARTITIONS);

        $this->assertSame(1, count(array_filter(
            [self::of($state, 'ward|C|A'), self::of($state, 'ward|C|B')],
            static fn (int $s): bool => $s === AreaSuppression::SECONDARY
        )));

        // A large residual hides nothing: "11 households have no ward" names no small group.
        [$areas, $counts] = self::city(29, ['A' => 9, 'B' => 9]);
        $state = AreaSuppression::decide($areas, $counts, self::PARTITIONS);
        $this->assertSame(AreaSuppression::SHOWN, self::of($state, 'ward|C|A'));
        $this->assertSame(AreaSuppression::SHOWN, self::of($state, 'ward|C|B'));
    }

    public function testTc54AHiddenAreaKeepsItsChildrenFromAddingUpToIt(): void
    {
        // Province P2 (8) is hidden to protect P3 (3); its only city must then not show 8 either.
        $areas = [
            'platform|all' => ['level' => 'platform', 'key' => 'all', 'parent' => ''],
            'province|P1' => ['level' => 'province', 'key' => 'P1', 'parent' => ''],
            'province|P2' => ['level' => 'province', 'key' => 'P2', 'parent' => ''],
            'province|P3' => ['level' => 'province', 'key' => 'P3', 'parent' => ''],
            'district|D2' => ['level' => 'district', 'key' => 'D2', 'parent' => 'P2'],
            'city|C2' => ['level' => 'city', 'key' => 'C2', 'parent' => 'D2'],
        ];
        $counts = [
            'platform|all' => ['households|' => 43],
            'province|P1' => ['households|' => 32],
            'province|P2' => ['households|' => 8],
            'province|P3' => ['households|' => 3],
            'district|D2' => ['households|' => 8],
            'city|C2' => ['households|' => 8],
        ];
        $state = AreaSuppression::decide($areas, $counts, self::PARTITIONS);

        $this->assertSame(AreaSuppression::SECONDARY, self::of($state, 'province|P2'));
        $this->assertSame(AreaSuppression::SECONDARY, self::of($state, 'district|D2'));
        $this->assertSame(AreaSuppression::SECONDARY, self::of($state, 'city|C2'));
        $this->assertSame(AreaSuppression::SHOWN, self::of($state, 'province|P1'));
        $this->assertSame(AreaSuppression::SHOWN, self::of($state, 'platform|all'));
    }

    public function testTc54DistributionsInsideAnAreaAreCoordinatedToo(): void
    {
        $areas = ['city|C' => ['level' => 'city', 'key' => 'C', 'parent' => '']];
        $counts = ['city|C' => ['households|' => 20, 'hh_size|1' => 2, 'hh_size|2' => 10, 'hh_size|3' => 8]];
        $state = AreaSuppression::decide($areas, $counts, self::PARTITIONS, [], [
            ['total' => 'households|', 'parts' => ['hh_size|1', 'hh_size|2', 'hh_size|3']],
        ]);

        $this->assertSame(AreaSuppression::PRIMARY, $state['city|C']['hh_size|1']);
        $this->assertSame(AreaSuppression::SECONDARY, $state['city|C']['hh_size|3']);
        $this->assertSame(AreaSuppression::SHOWN, $state['city|C']['hh_size|2']);
    }

    public function testTc54MeasuresThatDoNotAddUpTakeNoPartAndTheDecisionIsStable(): void
    {
        [$areas, $counts] = self::city(20, ['A' => 3, 'B' => 9, 'C' => 8]);
        foreach ($counts as $id => $cells) {
            $counts[$id]['landlords|'] = $cells['households|'];
        }
        $state = AreaSuppression::decide($areas, $counts, self::PARTITIONS, ['landlords']);
        $this->assertSame(AreaSuppression::SHOWN, $state['ward|C|C']['landlords|'], 'landlords are not additive: no secondary');
        $this->assertSame(AreaSuppression::PRIMARY, $state['ward|C|A']['landlords|']);
        $this->assertSame($state, AreaSuppression::decide($areas, $counts, self::PARTITIONS, ['landlords']));
    }

    public function testTc54NoHiddenWardCanBeRecoveredBySubtractionOnRandomCities(): void
    {
        mt_srand(54);
        for ($run = 0; $run < 200; $run++) {
            $wards = [];
            for ($w = 0; $w < mt_rand(2, 7); $w++) {
                $wards['W' . $w] = mt_rand(0, 12);
            }
            $total = array_sum($wards) + mt_rand(0, 6);
            [$areas, $counts] = self::city($total, $wards);
            $state = AreaSuppression::decide($areas, $counts, self::PARTITIONS);
            $hidden = 0;
            $unknown = $total - array_sum($wards);
            $residual = $unknown;
            foreach ($wards as $ward => $n) {
                if ($n > 0 && $state['ward|C|' . $ward]['households|'] !== AreaSuppression::SHOWN) {
                    $hidden++;
                    $unknown += $n;
                }
            }
            if ($state['city|C']['households|'] === AreaSuppression::SHOWN && $unknown > 0) {
                $this->assertGreaterThanOrEqual(SuppressionPolicy::K, $unknown, json_encode($wards) . ' total ' . $total);
                $this->assertTrue(
                    $hidden >= 2 || ($hidden >= 1 && $residual > 0) || ($hidden === 0 && $residual >= SuppressionPolicy::K),
                    json_encode($wards)
                );
            }
        }
    }
}
