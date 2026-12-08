<?php

declare(strict_types=1);

namespace App\Repositories\Analytics;

use App\Core\Database;

/**
 * The live, own-institution activity the insight pages show beside the area snapshot, and the analytics access
 * log (plan §2 rule 4). Counts and codes only: an institution's own checks (verification_records) and its own
 * investigative requests, which its staff already see on their existing pages; and who opened which analytics
 * page when (audit_logs, read-only, action analytics.*).
 */
final class InsightsActivityRepository
{
    public const ACTIONS = ['analytics.view', 'analytics.export', 'analytics.refresh'];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * The institution's certificate checks per month since $fromDate: verified, and everything else.
     *
     * @return array<string, array{verified: int, other: int}> keyed 'YYYY-MM'
     */
    public function checksByMonth(string $institutionId, string $fromDate): array
    {
        $out = [];
        foreach (
            $this->db->fetchAll(
                'SELECT DATE_FORMAT(created_at, \'%Y-%m\') AS k,
                        SUM(outcome IN (\'verified_current\', \'verified_historical\')) AS verified_n, COUNT(*) AS total_n
                   FROM verification_records
                  WHERE institution_id = ? AND created_at >= ?
                  GROUP BY k',
                [$institutionId, $fromDate],
            ) as $row
        ) {
            $out[(string) $row['k']] = ['verified' => (int) $row['verified_n'], 'other' => (int) $row['total_n'] - (int) $row['verified_n']];
        }

        return $out;
    }

    /**
     * The institution's investigative-access requests per month of submission since $fromDate, by where they
     * stand now: approved (in force, expired or closed), refused, pending (or revoked, counted with refused).
     *
     * @return array<string, array{approved: int, pending: int, refused: int}> keyed 'YYYY-MM'
     */
    public function investigativeByMonth(string $institutionId, string $fromDate): array
    {
        $out = [];
        foreach (
            $this->db->fetchAll(
                'SELECT DATE_FORMAT(created_at, \'%Y-%m\') AS k,
                        SUM(status IN (\'approved\', \'expired\')) AS approved_n,
                        SUM(status = \'pending\') AS pending_n,
                        SUM(status NOT IN (\'approved\', \'expired\', \'pending\')) AS refused_n
                   FROM investigative_access_requests
                  WHERE institution_id = ? AND created_at >= ?
                  GROUP BY k',
                [$institutionId, $fromDate],
            ) as $row
        ) {
            $out[(string) $row['k']] = [
                'approved' => (int) $row['approved_n'],
                'pending' => (int) $row['pending_n'],
                'refused' => (int) $row['refused_n'],
            ];
        }

        return $out;
    }

    /**
     * The latest analytics audit entries: when, who (role, display name, institution), what and the context
     * (dashboard, scope, suppressed cells; never a value).
     *
     * @return list<array{created_at: string, action: string, outcome: string, actor_role: string|null,
     *     actor_name: string|null, institution_name: string|null, context: string|null}>
     */
    public function accessLog(int $limit): array
    {
        return array_map(static fn (array $r): array => [
            'created_at' => (string) $r['created_at'],
            'action' => (string) $r['action'],
            'outcome' => (string) $r['outcome'],
            'actor_role' => $r['actor_role'] !== null ? (string) $r['actor_role'] : null,
            'actor_name' => $r['actor_name'] !== null ? (string) $r['actor_name'] : null,
            'institution_name' => $r['institution_name'] !== null ? (string) $r['institution_name'] : null,
            'context' => $r['context'] !== null ? (string) $r['context'] : null,
        ], $this->db->fetchAll(
            'SELECT a.created_at, a.action, a.outcome, a.actor_role, a.context, u.display_name AS actor_name, i.name AS institution_name
               FROM audit_logs a
               LEFT JOIN users u ON u.id = a.actor_user_id
               LEFT JOIN institutions i ON i.id = a.actor_institution_id
              WHERE a.action IN (' . Database::placeholders(self::ACTIONS) . ')
              ORDER BY a.created_at DESC
              LIMIT ' . max(1, min(100, $limit)),
            self::ACTIONS,
        ));
    }

    /**
     * Analytics views and exports per day since $fromDate.
     *
     * @return array<string, int> keyed 'YYYY-MM-DD'
     */
    public function accessPerDay(string $fromDate): array
    {
        $out = [];
        foreach (
            $this->db->fetchAll(
                'SELECT DATE_FORMAT(created_at, \'%Y-%m-%d\') AS k, COUNT(*) AS n FROM audit_logs
                  WHERE action IN (\'analytics.view\', \'analytics.export\') AND created_at >= ?
                  GROUP BY k',
                [$fromDate],
            ) as $row
        ) {
            $out[(string) $row['k']] = (int) $row['n'];
        }

        return $out;
    }
}
