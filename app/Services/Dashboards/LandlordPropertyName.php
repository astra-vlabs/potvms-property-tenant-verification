<?php

declare(strict_types=1);

namespace App\Services\Dashboards;

/**
 * How a property's stand number reads as a name on the landlord and tenant screens.
 *
 * Stand numbers are stored in capitals, as on the council or deeds record ("STAND 1187
 * HIGHFIELD"), and that registry spelling stays wherever the stand is shown as an identifier (a
 * `.ref` chip, a form, the property page's reference line). Where it is shown as a name (a card or
 * record title, a chart row, a timeline label, a sentence) it reads in sentence form instead,
 * because the design system never sets type in capitals (docs/design-system.md §1):
 * "Stand 1187, Highfield". A stand typed in mixed case is kept exactly as the landlord typed it.
 *
 * A pure formatter (no I/O), like InstitutionCheckLabels, so views may call it directly.
 */
final class LandlordPropertyName
{
    /**
     * "STAND 1187 HIGHFIELD" → "Stand 1187, Highfield"; "ERF 12/3 BORROWDALE WEST" → "Erf 12/3,
     * Borrowdale West"; tokens holding a digit ("12A", "D1") keep their spelling.
     */
    public static function display(?string $standNumber): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) $standNumber));
        if ($name === '' || preg_match('/\p{Ll}/u', $name) === 1) {
            return $name;
        }
        $words = array_map(
            static fn (string $word): string => preg_match('/\d/', $word) === 1
                ? $word
                : mb_convert_case(mb_strtolower($word, 'UTF-8'), MB_CASE_TITLE, 'UTF-8'),
            explode(' ', $name),
        );

        // A comma between the stand's number and the place that follows it.
        return (string) preg_replace('/^(\p{L}+\.? \S*\d\S*) (?=\p{L})/u', '$1, ', implode(' ', $words));
    }

    /**
     * The name with its unit, when there is one: "Stand 3342, Hatfield · Flat 7".
     */
    public static function withUnit(?string $standNumber, ?string $unitLabel): string
    {
        $unit = trim((string) $unitLabel);

        return self::display($standNumber) . ($unit !== '' ? ' · ' . $unit : '');
    }
}
