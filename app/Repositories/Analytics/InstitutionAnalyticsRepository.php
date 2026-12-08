<?php

declare(strict_types=1);

namespace App\Repositories\Analytics;

use App\Core\Database;

/**
 * Read-only aggregates behind the institution verifier's dashboard (FR9, O4).
 *
 * Every method is scoped to ONE institution (`verification_records.institution_id = ?`), the
 * same scope as the verifier's own verification history: an institution never sees another's
 * checks. Date ranges are half-open (`$from` inclusive, `$to` exclusive, 'Y-m-d H:i:s') and
 * always bounded, so each query is a range scan of idx_vrec_institution (institution_id,
 * created_at). Results are counts only: no personal record content.
 */
final class InstitutionAnalyticsRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Checks in the range.
     */
    public function countBetween(string $institutionId, string $from, string $to): int
    {
        return (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM verification_records
              WHERE institution_id = ? AND created_at >= ? AND created_at < ?',
            [$institutionId, $from, $to],
        );
    }

    /**
     * Checks per calendar day in the range: 'Y-m-d' => count (days without checks are absent).
     *
     * @return array<string, int>
     */
    public function dailyCounts(string $institutionId, string $from, string $to): array
    {
        $rows = $this->db->fetchAll(
            'SELECT DATE_FORMAT(created_at, \'%Y-%m-%d\') AS day, COUNT(*) AS n
               FROM verification_records
              WHERE institution_id = ? AND created_at >= ? AND created_at < ?
              GROUP BY day',
            [$institutionId, $from, $to],
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['day']] = (int) $row['n'];
        }

        return $out;
    }

    /**
     * Checks per calendar day and outcome in the range.
     *
     * @return list<array{day: string, outcome: string, n: int}>
     */
    public function dailyOutcomes(string $institutionId, string $from, string $to): array
    {
        $rows = $this->db->fetchAll(
            'SELECT DATE_FORMAT(created_at, \'%Y-%m-%d\') AS day, outcome, COUNT(*) AS n
               FROM verification_records
              WHERE institution_id = ? AND created_at >= ? AND created_at < ?
              GROUP BY day, outcome',
            [$institutionId, $from, $to],
        );

        return array_map(static fn (array $r): array => [
            'day' => (string) $r['day'],
            'outcome' => (string) $r['outcome'],
            'n' => (int) $r['n'],
        ], $rows);
    }

    /**
     * Checks per lookup type and outcome in the range (for the verified and QR shares).
     *
     * @return list<array{lookup_type: string, outcome: string, n: int}>
     */
    public function lookupOutcomeCounts(string $institutionId, string $from, string $to): array
    {
        $rows = $this->db->fetchAll(
            'SELECT lookup_type, outcome, COUNT(*) AS n
               FROM verification_records
              WHERE institution_id = ? AND created_at >= ? AND created_at < ?
              GROUP BY lookup_type, outcome',
            [$institutionId, $from, $to],
        );

        return array_map(static fn (array $r): array => [
            'lookup_type' => (string) $r['lookup_type'],
            'outcome' => (string) $r['outcome'],
            'n' => (int) $r['n'],
        ], $rows);
    }

    /**
     * Checks per stated purpose in the range, largest first (the controlled purpose labels).
     *
     * @return list<array{code: string, label: string, n: int}>
     */
    public function purposeCounts(string $institutionId, string $from, string $to): array
    {
        $rows = $this->db->fetchAll(
            'SELECT r.purpose_code AS code, vp.label, COUNT(*) AS n
               FROM verification_records r
               JOIN verification_purposes vp ON vp.code = r.purpose_code
              WHERE r.institution_id = ? AND r.created_at >= ? AND r.created_at < ?
              GROUP BY r.purpose_code, vp.label, vp.sort_order
              ORDER BY n DESC, vp.sort_order, vp.label',
            [$institutionId, $from, $to],
        );

        return array_map(static fn (array $r): array => [
            'code' => (string) $r['code'],
            'label' => (string) $r['label'],
            'n' => (int) $r['n'],
        ], $rows);
    }

    /**
     * Whether the institution has ever recorded a check (an index probe, not a count).
     */
    public function hasAnyCheck(string $institutionId): bool
    {
        return $this->db->fetchValue(
            'SELECT 1 FROM verification_records WHERE institution_id = ? LIMIT 1',
            [$institutionId],
        ) !== null;
    }
}
