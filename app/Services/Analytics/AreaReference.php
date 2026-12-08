<?php

declare(strict_types=1);

namespace App\Services\Analytics;

/**
 * The small area reference behind the analytics hierarchy (plan §1 A: "district and province, derived from
 * the city"). POTVMS records a property's city and locality (and, since migration 191, an optional ward);
 * the district and the province are looked up here, so a landlord never types them and they never disagree
 * with the city. A city the table does not know gets no district or province (null): the dashboards then
 * group it under its city only, and the admin's data-completeness panel counts it.
 *
 * The same table backfills existing properties in migration 191. Keep the two in step.
 */
final class AreaReference
{
    /** City (as properties.city stores it) → [district, province]. */
    public const CITIES = [
        'Harare' => ['Harare', 'Harare Metropolitan'],
        'Epworth' => ['Harare', 'Harare Metropolitan'],
        'Chitungwiza' => ['Chitungwiza', 'Harare Metropolitan'],
        'Bulawayo' => ['Bulawayo', 'Bulawayo Metropolitan'],
        'Gweru' => ['Gweru', 'Midlands'],
        'Kwekwe' => ['Kwekwe', 'Midlands'],
        'Mutare' => ['Mutare', 'Manicaland'],
        'Masvingo' => ['Masvingo', 'Masvingo'],
        'Marondera' => ['Marondera', 'Mashonaland East'],
        'Chinhoyi' => ['Chinhoyi', 'Mashonaland West'],
        'Kadoma' => ['Kadoma', 'Mashonaland West'],
        'Bindura' => ['Bindura', 'Mashonaland Central'],
        'Victoria Falls' => ['Hwange', 'Matabeleland North'],
        'Gwanda' => ['Gwanda', 'Matabeleland South'],
        'Beitbridge' => ['Beitbridge', 'Matabeleland South'],
    ];

    /**
     * The district and province of a city, matched without regard to case or surrounding spaces.
     *
     * @return array{district: string|null, province: string|null}
     */
    public static function forCity(?string $city): array
    {
        $wanted = mb_strtolower(trim((string) $city));
        foreach (self::CITIES as $name => [$district, $province]) {
            if (mb_strtolower($name) === $wanted) {
                return ['district' => $district, 'province' => $province];
            }
        }

        return ['district' => null, 'province' => null];
    }

    /**
     * A ward as the dashboards group it: "7", "ward 7" and "Ward 07" all become "Ward 7"; a named ward
     * keeps its words (collapsed spaces, first letter upper case); blank is null.
     */
    public static function normaliseWard(?string $ward): ?string
    {
        $ward = trim((string) preg_replace('/\s+/u', ' ', (string) $ward));
        if ($ward === '') {
            return null;
        }
        if (preg_match('/^(?:ward\s*)?0*(\d{1,3})$/i', $ward, $m) === 1) {
            return 'Ward ' . $m[1];
        }

        return mb_substr(mb_strtoupper(mb_substr($ward, 0, 1)) . mb_substr($ward, 1), 0, 40);
    }

    /**
     * The key of a locality or ward row: the city and the area, so "Avondale" in two cities never merges.
     */
    public static function key(string $city, string $area): string
    {
        return $city . '|' . $area;
    }
}
