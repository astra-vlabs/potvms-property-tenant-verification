<?php

declare(strict_types=1);

namespace App\Services\Analytics;

/**
 * The bands every dashboard groups people, households and tenancies into (plan §2 rule 6; TC51). Pure
 * functions: the refresh job and the landlord's live figures use the same ones, so a band means the same
 * thing on every page.
 *
 * Age comes only from the dates of birth a head of household already registered for members, reduced to
 * a band on the day of the snapshot. The date itself is never stored, shown or exported. A head of
 * household's date of birth is not captured by POTVMS (the household form asks it of members only), so
 * heads count as "age not recorded".
 */
final class HouseholdDemographics
{
    /** Age bands, youngest first (UN dependency-ratio bands, with 15–24 split out for youth planning). */
    public const AGE_BANDS = ['0-14' => '0–14', '15-24' => '15–24', '25-64' => '25–64', '65+' => '65 and over'];

    public const AGE_UNKNOWN = 'unknown';

    public const SIZES = ['1' => '1 person', '2' => '2 people', '3' => '3 people', '4' => '4 people', '5+' => '5 or more'];

    public const COMPOSITIONS = [
        'single' => 'Living alone',
        'couple' => 'Couple',
        'with_children' => 'With children',
        'extended' => 'Extended family or dependants',
    ];

    public const DEPENDANTS = ['0' => 'None', '1' => '1', '2' => '2', '3+' => '3 or more'];

    public const TENURE_BANDS = [
        'lt6m' => 'Under 6 months',
        '6-12m' => '6–12 months',
        '1-2y' => '1–2 years',
        '2-5y' => '2–5 years',
        '5y+' => '5 years or more',
    ];

    /** Relationship groups in the age chart (gender is not captured, plan §3). */
    public const AGE_GROUPS = ['child' => 'Children of the head', 'other' => 'Spouses, extended family and dependants'];

    /**
     * The age band on $asOf of someone born on $dateOfBirth, or null for no (or an unreadable, or a
     * future) date.
     */
    public static function ageBand(?string $dateOfBirth, string $asOf): ?string
    {
        if ($dateOfBirth === null || preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateOfBirth) !== 1) {
            return null;
        }
        try {
            $born = new \DateTimeImmutable($dateOfBirth);
            $on = new \DateTimeImmutable(substr($asOf, 0, 10));
        } catch (\Exception) {
            return null;
        }
        if ($born > $on) {
            return null;
        }
        $age = $born->diff($on)->y;

        return match (true) {
            $age <= 14 => '0-14',
            $age <= 24 => '15-24',
            $age <= 64 => '25-64',
            default => '65+',
        };
    }

    /**
     * A household's composition from its ACTIVE members' relationships to the head: extended family or a
     * dependant makes it "extended"; otherwise a child makes it "with children"; otherwise a spouse makes
     * it a "couple"; the head alone is "living alone".
     *
     * @param list<string> $relationships
     */
    public static function composition(array $relationships): string
    {
        return match (true) {
            array_intersect($relationships, ['extended_family', 'dependent']) !== [] => 'extended',
            in_array('child', $relationships, true) => 'with_children',
            in_array('spouse', $relationships, true) => 'couple',
            default => 'single',
        };
    }

    public static function sizeBand(int $members): string
    {
        return $members >= 5 ? '5+' : (string) max(1, $members);
    }

    /**
     * Children and dependants in a household (the head's children and people registered as dependants).
     *
     * @param list<string> $relationships
     */
    public static function dependantsBand(array $relationships): string
    {
        $n = count(array_filter($relationships, static fn (string $r): bool => $r === 'child' || $r === 'dependent'));

        return $n >= 3 ? '3+' : (string) $n;
    }

    /**
     * The tenure band of a tenancy that has lasted $months so far.
     */
    public static function tenureBand(float $months): string
    {
        return match (true) {
            $months < 6 => 'lt6m',
            $months < 12 => '6-12m',
            $months < 24 => '1-2y',
            $months < 60 => '2-5y',
            default => '5y+',
        };
    }

    /**
     * Whole and part months between two dates (30.44-day months), never negative.
     */
    public static function monthsBetween(string $from, string $to): float
    {
        $days = (strtotime(substr($to, 0, 10)) - strtotime(substr($from, 0, 10))) / 86400;

        return max(0.0, $days / 30.4375);
    }

    /**
     * The dependency ratio: people aged 0–14 and 65+ per 100 people aged 15–64, or null when the working-age
     * group is empty.
     *
     * @param array<string, int> $bands counts keyed by AGE_BANDS keys
     */
    public static function dependencyRatio(array $bands): ?float
    {
        $working = ($bands['15-24'] ?? 0) + ($bands['25-64'] ?? 0);
        if ($working === 0) {
            return null;
        }

        return round((($bands['0-14'] ?? 0) + ($bands['65+'] ?? 0)) / $working * 100, 1);
    }
}
