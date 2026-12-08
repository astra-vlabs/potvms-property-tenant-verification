<?php

declare(strict_types=1);

namespace Tests\Unit\Analytics;

use App\Services\Analytics\SnapshotSet;
use App\Services\Analytics\SuppressionPolicy;
use PHPUnit\Framework\TestCase;

/**
 * TC46: small-cell suppression (k = 5). A cell derived from 1–4 people or households never shows its value
 * or feeds a rate that could reveal it; a distribution with one hidden cell hides a second (secondary
 * suppression); a true zero is shown.
 */
final class SuppressionPolicyTest extends TestCase
{
    public function testKIsFiveAndOnlyOneToFourIsSuppressed(): void
    {
        $this->assertSame(5, SuppressionPolicy::K);
        $this->assertFalse(SuppressionPolicy::suppressed(0), 'a true zero reveals no one');
        foreach ([1, 2, 3, 4] as $n) {
            $this->assertTrue(SuppressionPolicy::suppressed($n));
            $this->assertNull(SuppressionPolicy::value($n, $n));
        }
        $this->assertSame(5, SuppressionPolicy::value(5, 5));
        $this->assertNull(SuppressionPolicy::value(30.5, 3), 'a mean over 3 tenancies is suppressed by its n, not its value');
    }

    public function testRatesNeedAFullDenominatorAndNeitherSideSmall(): void
    {
        $this->assertNull(SuppressionPolicy::rate(2, 4), 'denominator below k');
        $this->assertNull(SuppressionPolicy::rate(3, 20), 'the numerator is a small group');
        $this->assertNull(SuppressionPolicy::rate(18, 20), 'the complement (2) is a small group');
        $this->assertSame(90.0, SuppressionPolicy::rate(18, 20, false), 'a rate about spaces may skip the complement rule');
        $this->assertSame(0.0, SuppressionPolicy::rate(0, 20));
        $this->assertSame(100.0, SuppressionPolicy::rate(20, 20));
        $this->assertSame(50.0, SuppressionPolicy::rate(10, 20));
    }

    public function testASingleHiddenCellHidesTheNextSmallestSoItCannotBeSubtracted(): void
    {
        $out = SuppressionPolicy::distribution(['1' => 12, '2' => 3, '3' => 9, '4' => 0]);
        $this->assertNull($out['cells']['2'], 'primary');
        $this->assertNull($out['cells']['3'], 'secondary: the smallest other non-zero cell');
        $this->assertSame(12, $out['cells']['1']);
        $this->assertSame(0, $out['cells']['4'], 'zeros stay');
        $this->assertSame(24, $out['total']);
        $this->assertSame(2, $out['suppressed']);
    }

    public function testATotalBelowKHidesTheWholeDistribution(): void
    {
        $out = SuppressionPolicy::distribution(['a' => 3, 'b' => 0]);
        $this->assertNull($out['cells']['a']);
        $this->assertNull($out['cells']['b'], 'a zero beside the hidden cell would say where all of them are');
        $this->assertNull($out['total']);
        $this->assertSame(1, $out['suppressed']);
    }

    public function testCellsWithTheirOwnN(): void
    {
        $out = SuppressionPolicy::distribution(['mean' => [30.5, 3], 'other' => [12.0, 40]]);
        $this->assertNull($out['cells']['mean']);
    }

    public function testTheTextOfASuppressedFigureNeverCarriesItsValue(): void
    {
        $this->assertSame('Fewer than 5', SuppressionPolicy::text(null));
        $this->assertSame('12.5%', SuppressionPolicy::text(12.5, 1, '%'));
    }

    public function testASnapshotSetSuppressesAndCountsWhatItHides(): void
    {
        $row = static fn (string $metric, string $dim, float $value, int $n): array => [
            'metric' => $metric, 'area_level' => 'city', 'area_key' => 'Testville', 'area_label' => 'Testville', 'parent_key' => '',
            'dimension' => $dim, 'value' => $value, 'n' => $n,
        ];
        $set = new SnapshotSet([
            $row('households', '', 3, 3),
            $row('residents', '', 11, 3),
            $row('por_current', '', 2, 3),
            $row('hh_size', '1', 1, 1),
            $row('hh_size', '2', 2, 2),
        ]);
        $area = $set->area('city', 'Testville');
        $this->assertNotNull($area);
        $this->assertNull($set->value($area, 'households'));
        $this->assertNull($set->value($area, 'residents'), 'a resident count describes its 3 households');
        $this->assertNull($set->rate($area, 'por_current', 'households'));
        $this->assertNull($set->mean($area, 'residents', 'households'));
        $this->assertNull($set->optional($area, 'rsi'), 'an index that was never computed is absent, not zero');
        $this->assertSame(['1' => null, '2' => null], $set->distribution($area, 'hh_size', ['1', '2'])['cells']);
        $this->assertGreaterThanOrEqual(5, $set->suppressedCount());
    }
}
