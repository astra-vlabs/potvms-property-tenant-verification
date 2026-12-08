<?php

declare(strict_types=1);

namespace App\Repositories\Analytics;

use App\Core\Database;
use App\Services\ReportService;

/**
 * Aggregate queries behind the report charts (FR11, POTVMS.md §5.12): per-day series and small
 * rankings over a bounded, half-open date range ($start inclusive, $end exclusive, 'Y-m-d H:i:s').
 *
 * Counts only: nothing here returns names of people, addresses or identity numbers. Every value is
 * a bound parameter. Scope is the caller's job (ReportService passes the viewer's own institution
 * for institution reports); a null institution means platform-wide and is only used by the
 * oversight and management reports.
 *
 * Index use (checked with EXPLAIN on MariaDB 10.4):
 * - verification_records per institution: idx_vrec_institution (institution_id, created_at).
 * - verification_records platform-wide: the outcome list (every controlled outcome, which the
 *   chk_vrec_outcome constraint guarantees covers every row) turns the scan into ranges on
 *   idx_vrec_outcome (outcome, created_at) instead of a full table scan.
 * - audit_logs: idx_audit_created (created_at); the calendar's per-day count reads only that index,
 *   and the trail's first entry is one end of it.
 * - The calendar heatmaps' checks per day come from ReportRepository::verificationCounts('day', …),
 *   which follows the same two index rules as above.
 */
final class ReportAnalyticsRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    // ------------------------------------------------------------------ institutional checks

    /**
     * Checks per day and outcome, optionally for one institution, outcome and purpose.
     *
     * @return list<array{day: string, outcome: string, total: int}>
     */
    public function verificationDailyOutcomes(
        string $start,
        string $end,
        ?string $institutionId = null,
        ?string $outcome = null,
        ?string $purpose = null,
    ): array {
        [$where, $params] = $this->verificationWhere($start, $end, $institutionId, $outcome, $purpose);
        $rows = $this->db->fetchAll(
            'SELECT DATE(v.created_at) AS day, v.outcome, COUNT(*) AS total
               FROM verification_records v
              WHERE ' . $where . '
              GROUP BY DATE(v.created_at), v.outcome
              ORDER BY day',
            $params,
        );

        return array_map(static fn (array $r): array => [
            'day' => (string) $r['day'],
            'outcome' => (string) $r['outcome'],
            'total' => (int) $r['total'],
        ], $rows);
    }

    /**
     * Number of checks in the range with the same scope and filters (for period-on-period change).
     */
    public function verificationTotal(
        string $start,
        string $end,
        ?string $institutionId = null,
        ?string $outcome = null,
        ?string $purpose = null,
    ): int {
        [$where, $params] = $this->verificationWhere($start, $end, $institutionId, $outcome, $purpose);

        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM verification_records v WHERE ' . $where, $params);
    }

    /**
     * Checks per institution in the range, busiest first: every institution that made a check in
     * the range (whatever its status today), and every institution allowed to check that made none.
     * "Allowed to check" is the admin dashboard's definition (AdminAnalyticsRepository::
     * checkingInstitutions): an ACTIVE institution with validity or confirmation access, so a
     * suspended institution is never counted as idle. Institution codes and names only; oversight scope.
     *
     * @return list<array{code: string, name: string, status: string, total: int}>
     */
    public function verificationsByInstitution(string $start, string $end): array
    {
        $rows = $this->db->fetchAll(
            'SELECT i.code, i.name, i.status, COUNT(v.id) AS total
               FROM institutions i
               LEFT JOIN verification_records v
                      ON v.institution_id = i.id AND v.created_at >= ? AND v.created_at < ?
              WHERE (i.status = \'active\' AND i.access_level IN (\'validity\', \'confirmation\')) OR v.id IS NOT NULL
              GROUP BY i.id, i.code, i.name, i.status
              ORDER BY total DESC, i.name',
            [$start, $end],
        );

        return array_map(static fn (array $r): array => [
            'code' => (string) $r['code'],
            'name' => (string) $r['name'],
            'status' => (string) $r['status'],
            'total' => (int) $r['total'],
        ], $rows);
    }

    // ------------------------------------------------------------------ audit trail (oversight)

    /**
     * Audit entries per day and outcome.
     *
     * @return list<array{day: string, outcome: string, total: int}>
     */
    public function auditDailyOutcomes(string $start, string $end): array
    {
        $rows = $this->db->fetchAll(
            'SELECT DATE(created_at) AS day, outcome, COUNT(*) AS total
               FROM audit_logs
              WHERE created_at >= ? AND created_at < ?
              GROUP BY DATE(created_at), outcome
              ORDER BY day',
            [$start, $end],
        );

        return array_map(static fn (array $r): array => [
            'day' => (string) $r['day'],
            'outcome' => (string) $r['outcome'],
            'total' => (int) $r['total'],
        ], $rows);
    }

    /**
     * The most frequent audit actions in the range.
     *
     * @return array<string, int> action code => count
     */
    public function auditTopActions(string $start, string $end, int $limit = 10): array
    {
        $rows = $this->db->fetchAll(
            'SELECT action, COUNT(*) AS total
               FROM audit_logs
              WHERE created_at >= ? AND created_at < ?
              GROUP BY action
              ORDER BY total DESC, action
              LIMIT ?',
            [$start, $end, max(1, $limit)],
        );
        $map = [];
        foreach ($rows as $row) {
            $map[(string) $row['action']] = (int) $row['total'];
        }

        return $map;
    }

    /**
     * Number of audit entries in the range.
     */
    public function auditTotal(string $start, string $end): int
    {
        return (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM audit_logs WHERE created_at >= ? AND created_at < ?',
            [$start, $end],
        );
    }

    /**
     * Audit entries per day (the oversight calendar heatmap). An index range scan on
     * idx_audit_created (covering: only created_at is read).
     *
     * @return array<string, int> Y-m-d => count
     */
    public function auditDaily(string $start, string $end): array
    {
        return $this->daily(
            'SELECT DATE(created_at) AS day, COUNT(*) AS total
               FROM audit_logs
              WHERE created_at >= ? AND created_at < ?
              GROUP BY DATE(created_at)
              ORDER BY day',
            [$start, $end],
        );
    }

    /**
     * Audit entries per hour (the audit log overview of a trail that began today or yesterday: at most
     * 48 hours). An index range scan on idx_audit_created (covering: only created_at is read).
     *
     * @return array<string, int> 'Y-m-d H:00:00' => count
     */
    public function auditHourly(string $start, string $end): array
    {
        $map = [];
        $rows = $this->db->fetchAll(
            'SELECT DATE_FORMAT(created_at, \'%Y-%m-%d %H:00:00\') AS hour, COUNT(*) AS total
               FROM audit_logs
              WHERE created_at >= ? AND created_at < ?
              GROUP BY DATE_FORMAT(created_at, \'%Y-%m-%d %H:00:00\')
              ORDER BY hour',
            [$start, $end],
        );
        foreach ($rows as $row) {
            $map[(string) $row['hour']] = (int) $row['total'];
        }

        return $map;
    }

    /**
     * When the audit trail begins: the timestamp of its oldest entry, or null when it is empty. The
     * optimiser reads one end of idx_audit_created ("Select tables optimized away").
     */
    public function auditFirstEntry(): ?string
    {
        $first = $this->db->fetchValue('SELECT MIN(created_at) FROM audit_logs');

        return $first === null ? null : (string) $first;
    }

    /**
     * Audit entries per day and area (the part of the action code before the first dot).
     *
     * @return list<array{day: string, area: string, total: int}>
     */
    public function auditDailyAreas(string $start, string $end): array
    {
        $rows = $this->db->fetchAll(
            'SELECT DATE(created_at) AS day, SUBSTRING_INDEX(action, \'.\', 1) AS area, COUNT(*) AS total
               FROM audit_logs
              WHERE created_at >= ? AND created_at < ?
              GROUP BY DATE(created_at), SUBSTRING_INDEX(action, \'.\', 1)
              ORDER BY day',
            [$start, $end],
        );

        return array_map(static fn (array $r): array => [
            'day' => (string) $r['day'],
            'area' => (string) $r['area'],
            'total' => (int) $r['total'],
        ], $rows);
    }

    // ------------------------------------------------------------------ investigative access (oversight)

    /**
     * Investigative access requests submitted per day, by their stored status today (counts only;
     * no case content, officers or subjects).
     *
     * @return list<array{day: string, status: string, total: int}>
     */
    public function investigativeRequestsDaily(string $start, string $end): array
    {
        $rows = $this->db->fetchAll(
            'SELECT DATE(created_at) AS day, status, COUNT(*) AS total
               FROM investigative_access_requests
              WHERE created_at >= ? AND created_at < ?
              GROUP BY DATE(created_at), status
              ORDER BY day',
            [$start, $end],
        );

        return array_map(static fn (array $r): array => [
            'day' => (string) $r['day'],
            'status' => (string) $r['status'],
            'total' => (int) $r['total'],
        ], $rows);
    }

    // ------------------------------------------------------------------ accounts (management)

    /**
     * Accounts created in the range by role, with institution staff split by their institution role
     * ("institution.verifier" …). Counts only.
     *
     * @return array<string, int> role or role.institution_role => count
     */
    public function registrationsByRoleDetail(string $start, string $end): array
    {
        $rows = $this->db->fetchAll(
            'SELECT role, institution_role, COUNT(*) AS total FROM users
              WHERE created_at >= ? AND created_at < ?
              GROUP BY role, institution_role',
            [$start, $end],
        );
        $map = [];
        foreach ($rows as $row) {
            $key = (string) $row['role'] . ($row['institution_role'] !== null ? '.' . (string) $row['institution_role'] : '');
            $map[$key] = ($map[$key] ?? 0) + (int) $row['total'];
        }

        return $map;
    }

    // ------------------------------------------------------------------ certificate pipeline (management)

    /**
     * Certificate requests submitted per day.
     *
     * @return array<string, int> Y-m-d => count
     */
    public function requestsSubmittedDaily(string $start, string $end): array
    {
        return $this->daily(
            'SELECT DATE(created_at) AS day, COUNT(*) AS total FROM verification_requests
              WHERE created_at >= ? AND created_at < ? GROUP BY DATE(created_at) ORDER BY day',
            [$start, $end],
        );
    }

    /**
     * Certificates issued per day.
     *
     * @return array<string, int> Y-m-d => count
     */
    public function certificatesIssuedDaily(string $start, string $end): array
    {
        return $this->daily(
            'SELECT DATE(issued_at) AS day, COUNT(*) AS total FROM certificates
              WHERE issued_at >= ? AND issued_at < ? GROUP BY DATE(issued_at) ORDER BY day',
            [$start, $end],
        );
    }

    // ------------------------------------------------------------------ helpers

    /**
     * WHERE clause for verification_records aggregates. Platform-wide queries list every controlled
     * outcome so the optimiser can range-scan idx_vrec_outcome (see the class comment).
     *
     * @return array{0: string, 1: list<string>}
     */
    private function verificationWhere(string $start, string $end, ?string $institutionId, ?string $outcome, ?string $purpose): array
    {
        $clauses = [];
        $params = [];
        if ($institutionId !== null) {
            $clauses[] = 'v.institution_id = ?';
            $params[] = $institutionId;
        }
        if ($outcome !== null) {
            $clauses[] = 'v.outcome = ?';
            $params[] = $outcome;
        } elseif ($institutionId === null) {
            $clauses[] = 'v.outcome IN (' . Database::placeholders(ReportService::OUTCOMES) . ')';
            array_push($params, ...ReportService::OUTCOMES);
        }
        $clauses[] = 'v.created_at >= ?';
        $clauses[] = 'v.created_at < ?';
        array_push($params, $start, $end);
        if ($purpose !== null) {
            $clauses[] = 'v.purpose_code = ?';
            $params[] = $purpose;
        }

        return [implode(' AND ', $clauses), $params];
    }

    /**
     * @param list<mixed> $params
     * @return array<string, int>
     */
    private function daily(string $sql, array $params): array
    {
        $map = [];
        foreach ($this->db->fetchAll($sql, $params) as $row) {
            $map[(string) $row['day']] = (int) $row['total'];
        }

        return $map;
    }
}
