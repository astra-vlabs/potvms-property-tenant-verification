<?php

declare(strict_types=1);

namespace App\Services\Dashboards;

use App\Core\AuthUser;
use App\Core\Database;
use App\Repositories\Analytics\AdminAnalyticsRepository;
use App\Services\Guards\PlatformGuard;

/**
 * The check activity panel on the administrator's institution page (§5.2 with the §5.12 verification
 * activity figures): one checking institution's checks per week and their outcomes over the last 12
 * complete weeks. Counts only — the same institution breakdown the administrator already sees in the
 * management reports — so nothing here is audited separately (the page itself records
 * institution.view).
 */
final class AdminDashboardInstitutionChecks
{
    public const WEEKS = 12;

    /**
     * Outcome => [series name, status], in stacking order; verified outcomes are summarised, not drawn.
     * The words and statuses are InstitutionCheckLabels' (the badge decides the colour: no match is grey).
     */
    public const NOT_VERIFIED = [
        'certificate_expired' => [InstitutionCheckLabels::NOT_VERIFIED['certificate_expired'][0], 'warning'],
        'no_match' => [InstitutionCheckLabels::NOT_CONFIRMED, 'none'],
        'certificate_revoked' => [InstitutionCheckLabels::NOT_VERIFIED['certificate_revoked'][0], 'critical'],
    ];

    public function __construct(
        private readonly AdminAnalyticsRepository $analytics,
        private readonly PlatformGuard $guard,
        private readonly Database $db,
    ) {
    }

    /**
     * Null for institutions that do not check certificates (landlords, agencies, ZRP, oversight).
     *
     * @param array<string, mixed> $institution the institutions row the page shows
     * @return array{labels: list<string>, totals: list<int>, series: array<string, list<int>>, total: int, verified: int,
     *     from: string, to: string}|null
     */
    public function forInstitution(AuthUser $admin, array $institution): ?array
    {
        $this->guard->authorize($admin, 'dashboard.view', []);
        if (!in_array($institution['access_level'] ?? null, ['validity', 'confirmation'], true)) {
            return null;
        }

        $today = (new \DateTimeImmutable($this->db->now()))->setTime(0, 0);
        $monday = $today->modify('-' . ((int) $today->format('N') - 1) . ' days');
        $from = $monday->modify('-' . (7 * self::WEEKS) . ' days');
        $index = [];
        $labels = [];
        for ($i = 0; $i < self::WEEKS; $i++) {
            $week = $from->modify('+' . (7 * $i) . ' days');
            $index[$week->format('Y-m-d')] = $i;
            $labels[] = $week->format('j M');
        }
        $totals = array_fill(0, self::WEEKS, 0);
        $series = array_fill_keys(array_keys(self::NOT_VERIFIED), array_fill(0, self::WEEKS, 0));
        $verified = 0;
        $rows = $this->analytics->institutionOutcomesPerWeek(
            (string) $institution['id'],
            $from->format('Y-m-d H:i:s'),
            $monday->format('Y-m-d H:i:s'),
        );
        foreach ($rows as $row) {
            $i = $index[$row['week']] ?? null;
            if ($i === null) {
                continue;
            }
            $totals[$i] += $row['n'];
            if (in_array($row['outcome'], AdminAnalyticsRepository::VERIFIED, true)) {
                $verified += $row['n'];
            } else {
                // not_verified (a consent check that did not confirm residence) shares the no-match series.
                $key = isset($series[$row['outcome']]) ? $row['outcome'] : 'no_match';
                $series[$key][$i] += $row['n'];
            }
        }

        return [
            'labels' => $labels,
            'totals' => $totals,
            'series' => $series,
            'total' => array_sum($totals),
            'verified' => $verified,
            'from' => $from->format('Y-m-d'),
            'to' => $monday->modify('-1 day')->format('Y-m-d'),
        ];
    }
}
