<?php

declare(strict_types=1);

namespace Tests\Unit\Analytics;

use App\Services\Analytics\StabilityIndexService;
use PHPUnit\Framework\TestCase;

/**
 * TC50: the Residential Stability Index follows its documented formula
 * RSI = 100 × (0.35 × T + 0.25 × (1 − M) + 0.15 × (1 − D) + 0.25 × P), and is withheld below k.
 */
final class StabilityIndexTest extends TestCase
{
    private function inputs(array $overrides = []): array
    {
        return $overrides + [
            'households' => 10,
            'current_tenancies' => 10,
            'tenure_mean_months' => 30.0,
            'members_now' => 30,
            'member_exits_12m' => 10,
            'disputes_12m' => 1,
            'tenancies_12m' => 20,
            'por_current' => 6,
        ];
    }

    public function testTheScoreIsTheDocumentedFormula(): void
    {
        $out = (new StabilityIndexService())->compute($this->inputs());
        $t = 30 / 60;
        $m = 10 / 40;
        $d = 1 / 20;
        $p = 6 / 10;
        $expected = (int) round(100 * (0.35 * $t + 0.25 * (1 - $m) + 0.15 * (1 - $d) + 0.25 * $p));
        $this->assertSame($expected, $out['score']);
        $this->assertSame(66, $out['score']); // 100 × (0.175 + 0.1875 + 0.1425 + 0.15) = 65.5
        $this->assertEqualsWithDelta($t, $out['t'], 1e-9);
        $this->assertEqualsWithDelta($m, $out['m'], 1e-9);
        $this->assertEqualsWithDelta($d, $out['d'], 1e-9);
        $this->assertEqualsWithDelta($p, $out['p'], 1e-9);
        $this->assertSame('RSI = 100 × (0.35 × T + 0.25 × (1 − M) + 0.15 × (1 − D) + 0.25 × P)', StabilityIndexService::FORMULA);
        $this->assertEqualsWithDelta(1.0, StabilityIndexService::WEIGHT_TENURE + StabilityIndexService::WEIGHT_TURNOVER
            + StabilityIndexService::WEIGHT_DISPUTES + StabilityIndexService::WEIGHT_PROOF, 1e-9);
    }

    public function testTenureIsCappedAtSixtyMonthsAndTheScoreAtAHundred(): void
    {
        $out = (new StabilityIndexService())->compute($this->inputs([
            'tenure_mean_months' => 240.0, 'member_exits_12m' => 0, 'disputes_12m' => 0, 'por_current' => 10,
        ]));
        $this->assertSame(100, $out['score']);
        $this->assertSame(1.0, $out['t']);
    }

    public function testNoScoreBelowFiveHouseholdsOrFiveTenancies(): void
    {
        $service = new StabilityIndexService();
        $this->assertNull($service->compute($this->inputs(['households' => 4]))['score']);
        $this->assertNull($service->compute($this->inputs(['current_tenancies' => 4]))['score']);
        $this->assertSame('Not enough data', StabilityIndexService::band(null));
        $this->assertSame('Settled', StabilityIndexService::band(80));
        $this->assertSame('Steady', StabilityIndexService::band(60));
        $this->assertSame('Changing', StabilityIndexService::band(40));
    }
}
