<?php

declare(strict_types=1);

namespace App\Repositories\Analytics;

use App\Core\Database;

/**
 * Read-only aggregates behind the ZRP officer and supervisor dashboards (§5.9, FR13–FR16).
 *
 * Scope follows InvestigativeAccessGuard: officer methods take the officer's own user id (an
 * officer sees only requests they submitted); institution methods take the supervisor's own
 * institution id. Results are counts, references, timestamps and display names that the same
 * user already sees on the request, grant, approval and notice screens: never a docket,
 * purpose, subject identifier or any other encrypted field.
 */
final class ZrpAnalyticsRepository
{
    /** An approved grant in force right now (same rule as InvestigativeAccessRepository). */
    private const ACTIVE = 'r.status = \'approved\' AND r.closed_at IS NULL AND r.expires_at > NOW()';

    /** Columns of a lifecycle row: every timestamp a request event can come from, with names. */
    private const EVENT_COLUMNS = 'r.id, r.reference, r.status, r.officer_user_id, r.decided_by, r.revoked_by, r.approved_scope,
        r.created_at, r.decided_at, r.revoked_at, r.closed_at, r.expires_at, o.display_name AS officer_name,
        d.display_name AS decided_by_name, v.display_name AS revoked_by_name';

    /**
     * A grant that gave access and has ended (revoked, closed by its officer, or past its expiry whether
     * or not the expiry job has run), with the moment access ended: the revocation, the close, or the
     * expiry, whichever came first.
     */
    private const ENDED_GRANT = 'r.status IN (\'approved\', \'expired\', \'revoked\') AND r.decided_at IS NOT NULL
        AND r.expires_at IS NOT NULL
        AND NOT (r.status = \'approved\' AND r.closed_at IS NULL AND r.expires_at > NOW())';
    private const ENDED_AT = 'LEAST(r.expires_at, COALESCE(r.revoked_at, r.expires_at), COALESCE(r.closed_at, r.expires_at))';

    /** Most rows an access-windows timeline reads back (ended grants; pending extensions). */
    private const WINDOW_LIMIT = 12;

    public function __construct(private readonly Database $db)
    {
    }

    // ------------------------------------------------------------------ officer (own requests only)

    /**
     * Subject additions and extensions the officer asked for on their active grants that still
     * await a supervisor.
     *
     * @return array{subjects: int, extensions: int}
     */
    public function officerPendingFollowUps(string $officerId): array
    {
        $subjects = (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM investigative_access_subjects s
               JOIN investigative_access_requests r ON r.id = s.request_id
              WHERE r.officer_user_id = ? AND s.status = \'pending\' AND ' . self::ACTIVE,
            [$officerId],
        );
        $extensions = (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM investigative_extensions e
               JOIN investigative_access_requests r ON r.id = e.request_id
              WHERE r.officer_user_id = ? AND e.status = \'pending\' AND ' . self::ACTIVE,
            [$officerId],
        );

        return ['subjects' => $subjects, 'extensions' => $extensions];
    }

    /**
     * The officer's requests that ended at or after $since: denied, revoked, closed by the
     * officer, or expired (whether or not the expiry job has run yet).
     */
    public function officerEndedSince(string $officerId, string $since): int
    {
        return (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM investigative_access_requests r
              WHERE r.officer_user_id = ?
                AND ((r.status = \'denied\' AND r.decided_at >= ?)
                  OR (r.status = \'revoked\' AND r.revoked_at >= ?)
                  OR (r.status IN (\'approved\', \'expired\') AND r.closed_at IS NOT NULL AND r.closed_at >= ?)
                  OR (r.status IN (\'approved\', \'expired\') AND r.closed_at IS NULL AND r.expires_at >= ? AND r.expires_at <= NOW()))',
            [$officerId, $since, $since, $since, $since],
        );
    }

    /**
     * The officer's requests with any lifecycle event at or after $since (for the activity feed).
     *
     * @return list<array<string, mixed>>
     */
    public function officerRecentLifecycle(string $officerId, string $since, int $limit): array
    {
        return $this->db->fetchAll(
            'SELECT ' . self::EVENT_COLUMNS . '
               FROM investigative_access_requests r
               JOIN users o ON o.id = r.officer_user_id
               LEFT JOIN users d ON d.id = r.decided_by
               LEFT JOIN users v ON v.id = r.revoked_by
              WHERE r.officer_user_id = ? AND ' . $this->recentClause() . '
              ORDER BY r.created_at DESC, r.reference DESC
              LIMIT ?',
            [$officerId, $since, $since, $since, $since, $since, $limit],
        );
    }

    /**
     * The officer's grants that ended at or after $since (the access-windows timeline): when access began
     * (the decision), when it ended, and why. Newest end first, at most WINDOW_LIMIT rows.
     *
     * @return list<array<string, mixed>>
     */
    public function officerEndedGrants(string $officerId, string $since): array
    {
        return $this->db->fetchAll(
            'SELECT r.id, r.reference, r.status, r.decided_at, r.expires_at, r.revoked_at, r.closed_at,
                    ' . self::ENDED_AT . ' AS ended_at, o.display_name AS officer_name
               FROM investigative_access_requests r
               JOIN users o ON o.id = r.officer_user_id
              WHERE r.officer_user_id = ? AND ' . self::ENDED_GRANT . ' AND ' . self::ENDED_AT . ' >= ?
              ORDER BY ended_at DESC, r.reference
              LIMIT ' . self::WINDOW_LIMIT,
            [$officerId, $since],
        );
    }

    /**
     * Extensions the officer asked for on their active grants that still await a supervisor: the expiry
     * each would move to.
     *
     * @return list<array{request_id: string, reference: string, requested_expires_at: string, created_at: string, requested_by_name: string}>
     */
    public function officerPendingExtensions(string $officerId): array
    {
        return $this->pendingExtensions(true, $officerId);
    }

    // ------------------------------------------------------------------ supervisor (own institution only)

    /**
     * The institution's grants that ended at or after $since (the access-windows timeline), newest end
     * first, at most WINDOW_LIMIT rows.
     *
     * @return list<array<string, mixed>>
     */
    public function institutionEndedGrants(string $institutionId, string $since): array
    {
        return $this->db->fetchAll(
            'SELECT r.id, r.reference, r.status, r.decided_at, r.expires_at, r.revoked_at, r.closed_at,
                    ' . self::ENDED_AT . ' AS ended_at, o.display_name AS officer_name
               FROM investigative_access_requests r
               JOIN users o ON o.id = r.officer_user_id
              WHERE r.institution_id = ? AND ' . self::ENDED_GRANT . ' AND ' . self::ENDED_AT . ' >= ?
              ORDER BY ended_at DESC, r.reference
              LIMIT ' . self::WINDOW_LIMIT,
            [$institutionId, $since],
        );
    }

    /**
     * Extensions asked for on the institution's active grants that still await a supervisor.
     *
     * @return list<array{request_id: string, reference: string, requested_expires_at: string, created_at: string, requested_by_name: string}>
     */
    public function institutionPendingExtensions(string $institutionId): array
    {
        return $this->pendingExtensions(false, $institutionId);
    }

    /**
     * Pending requests of the institution, split into those this supervisor may decide (not
     * their own submission: separation of duties) and the rest.
     *
     * @return array{total: int, decidable: int, oldest_decidable: string|null, urgent_decidable: int}
     */
    public function pendingSummary(string $institutionId, string $supervisorId): array
    {
        $row = $this->db->fetchOne(
            'SELECT COUNT(*) AS total,
                    COALESCE(SUM(r.officer_user_id <> ?), 0) AS decidable,
                    MIN(CASE WHEN r.officer_user_id <> ? THEN r.created_at END) AS oldest_decidable,
                    COALESCE(SUM(r.officer_user_id <> ? AND EXISTS (
                        SELECT 1 FROM investigative_flags f
                         WHERE f.request_id = r.id AND f.status = \'open\' AND f.flag_type = \'urgent\')), 0) AS urgent_decidable
               FROM investigative_access_requests r
              WHERE r.institution_id = ? AND r.status = \'pending\'',
            [$supervisorId, $supervisorId, $supervisorId, $institutionId],
        ) ?? [];

        return [
            'total' => (int) ($row['total'] ?? 0),
            'decidable' => (int) ($row['decidable'] ?? 0),
            'oldest_decidable' => isset($row['oldest_decidable']) ? (string) $row['oldest_decidable'] : null,
            'urgent_decidable' => (int) ($row['urgent_decidable'] ?? 0),
        ];
    }

    /**
     * Requests of the institution submitted at or after $from, per month ('Y-m') and outcome
     * bucket: granted (approved, including grants that have since expired or been closed),
     * pending, revoked, denied.
     *
     * @return list<array{month: string, bucket: string, n: int}>
     */
    public function monthlyOutcomes(string $institutionId, string $from): array
    {
        $rows = $this->db->fetchAll(
            'SELECT DATE_FORMAT(r.created_at, \'%Y-%m\') AS month,
                    CASE WHEN r.status IN (\'approved\', \'expired\') THEN \'granted\' ELSE r.status END AS bucket,
                    COUNT(*) AS n
               FROM investigative_access_requests r
              WHERE r.institution_id = ? AND r.created_at >= ?
              GROUP BY month, bucket',
            [$institutionId, $from],
        );

        return array_map(static fn (array $r): array => [
            'month' => (string) $r['month'],
            'bucket' => (string) $r['bucket'],
            'n' => (int) $r['n'],
        ], $rows);
    }

    /**
     * Tenant notices of the institution's requests per status (scheduled, deferred, sent).
     *
     * @return array<string, int>
     */
    public function noticeCounts(string $institutionId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT n.status, COUNT(*) AS n
               FROM investigative_access_notices n
               JOIN investigative_access_requests r ON r.id = n.request_id
              WHERE r.institution_id = ?
              GROUP BY n.status',
            [$institutionId],
        );
        $out = ['scheduled' => 0, 'deferred' => 0, 'sent' => 0];
        foreach ($rows as $row) {
            $out[(string) $row['status']] = (int) $row['n'];
        }

        return $out;
    }

    /**
     * Requests of the institution with any lifecycle event at or after $since (activity feed).
     *
     * @return list<array<string, mixed>>
     */
    public function institutionRecentLifecycle(string $institutionId, string $since, int $limit): array
    {
        return $this->db->fetchAll(
            'SELECT ' . self::EVENT_COLUMNS . '
               FROM investigative_access_requests r
               JOIN users o ON o.id = r.officer_user_id
               LEFT JOIN users d ON d.id = r.decided_by
               LEFT JOIN users v ON v.id = r.revoked_by
              WHERE r.institution_id = ? AND ' . $this->recentClause() . '
              ORDER BY r.created_at DESC, r.reference DESC
              LIMIT ?',
            [$institutionId, $since, $since, $since, $since, $since, $limit],
        );
    }

    /**
     * Pending extensions on active grants within one scope: the officer's own grants, or the institution's
     * (the id is bound).
     *
     * @return list<array{request_id: string, reference: string, requested_expires_at: string, created_at: string, requested_by_name: string}>
     */
    private function pendingExtensions(bool $byOfficer, string $id): array
    {
        $scope = $byOfficer ? 'r.officer_user_id = ?' : 'r.institution_id = ?';
        $rows = $this->db->fetchAll(
            'SELECT e.request_id, r.reference, e.requested_expires_at, e.created_at, u.display_name AS requested_by_name
               FROM investigative_extensions e
               JOIN investigative_access_requests r ON r.id = e.request_id
               JOIN users u ON u.id = e.requested_by
              WHERE ' . $scope . ' AND e.status = \'pending\' AND ' . self::ACTIVE . '
              ORDER BY e.created_at, r.reference
              LIMIT ' . self::WINDOW_LIMIT,
            [$id],
        );

        return array_map(static fn (array $r): array => [
            'request_id' => (string) $r['request_id'],
            'reference' => (string) $r['reference'],
            'requested_expires_at' => (string) $r['requested_expires_at'],
            'created_at' => (string) $r['created_at'],
            'requested_by_name' => (string) $r['requested_by_name'],
        ], $rows);
    }

    /**
     * A request touched since the (five times bound) cut-off: submitted, decided, revoked,
     * closed or lapsed.
     */
    private function recentClause(): string
    {
        return '(r.created_at >= ? OR r.decided_at >= ? OR r.revoked_at >= ? OR r.closed_at >= ?
                 OR (r.expires_at >= ? AND r.expires_at <= NOW()))';
    }
}
