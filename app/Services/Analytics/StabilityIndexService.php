<?php

declare(strict_types=1);

namespace App\Services\Analytics;

/**
 * The Residential Stability Index (RSI): an AREA-level score from 0 to 100, never a score about a person
 * (plan §3 "defined, documented indices, not black boxes"; TC50). Every dashboard that shows it shows
 * this formula beside it (FORMULA, COMPONENTS).
 *
 *   RSI = 100 × (0.35 × T + 0.25 × (1 − M) + 0.15 × (1 − D) + 0.25 × P)
 *
 *   T  tenure:      mean length of the area's current tenancies in months, capped at 60, divided by 60
 *   M  turnover:    household members who left in the last 12 months ÷ (members now + members who left),
 *                   capped at 1
 *   D  disputes:    tenancies disputed in the last 12 months ÷ tenancies lived in during those months,
 *                   capped at 1
 *   P  proof:       share of the area's active households holding a current proof of residence (a valid
 *                   household proof or the head's valid certificate for that tenancy)
 *
 * The index is computed only where the area has at least k (5) active households AND at least k current
 * tenancies; otherwise there is not enough data and it reads "Not enough data" (null). It is rounded to a
 * whole number, so it cannot be inverted to recover a small component.
 */
final class StabilityIndexService
{
    public const WEIGHT_TENURE = 0.35;
    public const WEIGHT_TURNOVER = 0.25;
    public const WEIGHT_DISPUTES = 0.15;
    public const WEIGHT_PROOF = 0.25;

    /** Tenure beyond this many months counts as fully settled. */
    public const TENURE_CAP_MONTHS = 60;

    public const FORMULA = 'RSI = 100 × (0.35 × T + 0.25 × (1 − M) + 0.15 × (1 − D) + 0.25 × P)';

    /** The formula's terms, as each page explains them. */
    public const COMPONENTS = [
        'T' => 'Tenure: mean length of current tenancies in months, capped at 60, ÷ 60',
        'M' => 'Member turnover: members who left in the last 12 months ÷ (members now + members who left)',
        'D' => 'Disputes: tenancies disputed in the last 12 months ÷ tenancies lived in during them',
        'P' => 'Proof of residence: share of households holding a current proof',
    ];

    /**
     * The index and its four components for one area.
     *
     * @param array{households: int, current_tenancies: int, tenure_mean_months: float, members_now: int,
     *     member_exits_12m: int, disputes_12m: int, tenancies_12m: int, por_current: int} $in
     * @return array{score: int|null, t: float|null, m: float|null, d: float|null, p: float|null}
     */
    public function compute(array $in): array
    {
        $households = (int) $in['households'];
        $tenancies = (int) $in['current_tenancies'];
        if ($households < SuppressionPolicy::K || $tenancies < SuppressionPolicy::K) {
            return ['score' => null, 't' => null, 'm' => null, 'd' => null, 'p' => null];
        }

        $t = min(max(0.0, (float) $in['tenure_mean_months']), (float) self::TENURE_CAP_MONTHS) / self::TENURE_CAP_MONTHS;
        $membersEver = (int) $in['members_now'] + (int) $in['member_exits_12m'];
        $m = $membersEver > 0 ? min(1.0, (int) $in['member_exits_12m'] / $membersEver) : 0.0;
        $d = (int) $in['tenancies_12m'] > 0 ? min(1.0, (int) $in['disputes_12m'] / (int) $in['tenancies_12m']) : 0.0;
        $p = min(1.0, (int) $in['por_current'] / $households);

        $score = 100 * (self::WEIGHT_TENURE * $t + self::WEIGHT_TURNOVER * (1 - $m) + self::WEIGHT_DISPUTES * (1 - $d)
            + self::WEIGHT_PROOF * $p);

        return ['score' => (int) round($score), 't' => $t, 'm' => $m, 'd' => $d, 'p' => $p];
    }

    /**
     * The band a score falls in, for the heat table's words (never a judgement of anyone living there).
     */
    public static function band(?int $score): string
    {
        return match (true) {
            $score === null => 'Not enough data',
            $score >= 75 => 'Settled',
            $score >= 55 => 'Steady',
            default => 'Changing',
        };
    }
}
