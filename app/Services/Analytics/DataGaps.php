<?php

declare(strict_types=1);

namespace App\Services\Analytics;

/**
 * What the analytics spec asks for that POTVMS does not build, said honestly on every dashboard
 * (new-upgrade/ANALYTICS-IMPLEMENTATION-PLAN.md §1 B and C; TC53).
 *
 * - NOT CAPTURED (category B): figures that need a data source POTVMS does not hold. A dashboard shows the
 *   topic, the figures that would need it and the integration that would provide it, and never a number.
 * - DECLINED (category C): person-level profiling the plan refuses, with the reason and the lawful path that
 *   exists instead.
 */
final class DataGaps
{
    /** Category B: missing source → [what it would give, where it would come from]. */
    public const NOT_CAPTURED = [
        'rent' => [
            'topic' => 'Rent payments and collection',
            'needs' => 'Payment performance, late payments and defaults, rent collected, area average rent.',
            'source' => 'A rent ledger or a payments integration (bank or mobile-money feeds) with tenants’ consent.',
        ],
        'crime' => [
            'topic' => 'Crime incident records',
            'needs' => 'Hotspots, crime rates and types, response times, repeat offences.',
            'source' => 'ZRP’s own incident system; POTVMS records residence, not crime.',
        ],
        'tax' => [
            'topic' => 'Tax assessments and payments',
            'needs' => 'Rental tax base in dollars, collection rate, arrears, compliance.',
            'source' => 'ZIMRA’s taxpayer records, matched on the landlord entity, not on tenants.',
        ],
        'valuation' => [
            'topic' => 'Property valuations and transactions',
            'needs' => 'Collateral values, value trends, loan-to-value ratios.',
            'source' => 'Deeds registry transfers and council or bank valuation rolls.',
        ],
        'services' => [
            'topic' => 'Infrastructure and service inventory',
            'needs' => 'Schools, clinics and water points per ward, service gaps, investment priority.',
            'source' => 'The council’s own asset register and the line ministries.',
        ],
        'demographics' => [
            'topic' => 'Gender, employment and education',
            'needs' => 'Gender splits and pyramids by sex, working members, education levels.',
            'source' => 'Not asked by POTVMS by design (data minimisation); ZimStat census data for planning.',
        ],
        'geography' => [
            'topic' => 'GPS positions, ward boundaries and area sizes',
            'needs' => 'Density per km², maps and heat maps by location.',
            'source' => 'Council ward boundary files and surveyed stand coordinates.',
        ],
    ];

    /** Which missing sources each dashboard names (in this order). */
    public const BY_DASHBOARD = [
        'landlord' => ['rent', 'valuation'],
        'bank' => ['valuation', 'rent', 'demographics', 'crime'],
        'zimra' => ['tax', 'valuation', 'rent'],
        'council' => ['services', 'demographics', 'geography'],
        'zrp' => ['crime', 'geography'],
        'platform' => ['rent', 'crime', 'tax', 'valuation', 'services', 'demographics', 'geography'],
    ];

    /** Category C: declined, with the reason and what exists instead. */
    public const DECLINED = [
        'landlord' => [
            'what' => 'Tenant risk scores, eviction probability and "evict" recommendations',
            'why' => 'Automated adverse decisions about identifiable people, beyond the purpose their data was collected for.',
            'instead' => 'Factual conduct ratings, which tenants can see and dispute.',
        ],
        'bank' => [
            'what' => 'Credit ratings and loan-approval likelihood per borrower',
            'why' => 'Scoring people on where and with whom they live is discriminatory proxy profiling.',
            'instead' => 'The consented Level 2 residence confirmation, and these area aggregates.',
        ],
        'zimra' => [
            'what' => 'Tenant lists or household data for tax enforcement',
            'why' => 'Rental tax attaches to the landlord entity; tenants are not the taxpayer.',
            'instead' => 'Property and rented-unit counts by area and landlord portfolio size.',
        ],
        'council' => [
            'what' => 'Lists of households or residents',
            'why' => 'Planning needs counts by ward, not people; minimum necessary disclosure.',
            'instead' => 'Ward and locality aggregates with small groups suppressed.',
        ],
        'zrp' => [
            'what' => 'Free person lookups, threat levels, associates and movement tracking',
            'why' => 'Open-ended surveillance of residents, which the platform exists to prevent.',
            'instead' => 'Supervised, time-limited, audited investigative access, with notice to the tenant.',
        ],
        'platform' => [
            'what' => 'Names, identity numbers or references in any institutional analytics',
            'why' => 'Institutions see aggregates, never people (minimum disclosure).',
            'instead' => 'De-identified area aggregates with small-cell suppression (k = 5).',
        ],
    ];

    /**
     * The category B entries a dashboard shows.
     *
     * @return list<array{key: string, topic: string, needs: string, source: string}>
     */
    public static function notCaptured(string $dashboard): array
    {
        return array_map(
            static fn (string $key): array => ['key' => $key] + self::NOT_CAPTURED[$key],
            self::BY_DASHBOARD[$dashboard] ?? [],
        );
    }

    /**
     * The category C statement a dashboard shows.
     *
     * @return array{what: string, why: string, instead: string}
     */
    public static function declined(string $dashboard): array
    {
        return self::DECLINED[$dashboard] ?? self::DECLINED['platform'];
    }
}
