<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * Read-only aggregate counts for the platform administrator's dashboard and the system
 * health page (§5.14). Every method is a COUNT or metadata query: no personal record content.
 */
final class AdminStatsRepository
{
    /**
     * The administrator's work queues: key => [population SQL, the column that dates its oldest item].
     * Each population is exactly the one its queue page lists, so a dashboard count always matches
     * the page it links to (identity: IdentityReviewService::queue; certificate requests: the "open"
     * filter; endorsements: pending first, oldest change first; ratings: the moderation page; access
     * review: UserRepository::flaggedForReview). Disputed tenancies are shown for oversight only:
     * administrators cannot edit tenancies (§4.2).
     */
    private const QUEUES = [
        'identity_checks' => [
            'FROM tenant_profiles p JOIN users u ON u.id = p.user_id
              WHERE p.trust_tier = \'pending\' AND NOT (u.status = \'pending\' AND u.email_verified_at IS NULL)',
            // Waiting since the profile entered the queue (email confirmed, or registered when there
            // was nothing to confirm), as the dashboard's turnaround measures it.
            'GREATEST(p.created_at, COALESCE(u.email_verified_at, p.created_at))',
        ],
        'identity_changes' => ['FROM identity_change_requests WHERE status = \'pending\'', 'created_at'],
        'certificate_requests' => ['FROM verification_requests WHERE status IN (\'requested\', \'under_review\')', 'created_at'],
        'endorsements' => ['FROM properties WHERE endorsement_status = \'pending\'', 'updated_at'],
        'rating_comments' => ['FROM ratings WHERE comment_status = \'pending\'', 'created_at'],
        'rating_disputes' => ['FROM ratings WHERE dispute_status = \'disputed\'', 'disputed_at'],
        'flagged_accounts' => ['FROM users WHERE status = \'active\' AND review_flagged_at IS NOT NULL', 'review_flagged_at'],
        'tenancy_disputes' => ['FROM tenancies WHERE status = \'disputed\'', 'updated_at'],
    ];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Accounts per role key (institution users split by institution role) and status.
     *
     * @return list<array{role: string, institution_role: string|null, status: string, n: int}>
     */
    public function usersByRoleAndStatus(): array
    {
        /** @var list<array{role: string, institution_role: string|null, status: string, n: int}> */
        return $this->db->fetchAll(
            'SELECT role, institution_role, status, COUNT(*) AS n FROM users GROUP BY role, institution_role, status'
        );
    }

    /**
     * Accounts per status for one role column value (tenant, landlord, institution, platform_admin;
     * null for every role), with how many of each status are flagged for the access review.
     *
     * @return list<array{status: string, n: int, flagged: int}>
     */
    public function accountsByStatus(?string $role): array
    {
        $rows = $this->db->fetchAll(
            'SELECT status, COUNT(*) AS n, SUM(CASE WHEN review_flagged_at IS NOT NULL THEN 1 ELSE 0 END) AS flagged
               FROM users WHERE (? IS NULL OR role = ?) GROUP BY status',
            [$role, $role],
        );

        return array_map(static fn (array $row): array => [
            'status' => (string) $row['status'],
            'n' => (int) $row['n'],
            'flagged' => (int) $row['flagged'],
        ], $rows);
    }

    /**
     * @return list<array{status: string, n: int}>
     */
    public function institutionsByStatus(): array
    {
        /** @var list<array{status: string, n: int}> */
        return $this->db->fetchAll('SELECT status, COUNT(*) AS n FROM institutions GROUP BY status');
    }

    /**
     * Every work queue's size and the date of its oldest item (null when the queue is empty). The date
     * may be an expression over the population's columns; both fragments come from QUEUES.
     *
     * @return array<string, array{count: int, oldest: string|null}>
     */
    public function queueSummaries(): array
    {
        $out = [];
        foreach (self::QUEUES as $key => [$population, $dateColumn]) {
            // Both fragments come from the QUEUES constant, never from input.
            $row = $this->db->fetchOne('SELECT COUNT(*) AS n, MIN(' . $dateColumn . ') AS oldest ' . $population);
            $out[$key] = [
                'count' => (int) ($row['n'] ?? 0),
                'oldest' => isset($row['oldest']) ? (string) $row['oldest'] : null,
            ];
        }

        return $out;
    }

    /**
     * Database server version string, e.g. 10.4.32-MariaDB.
     */
    public function databaseVersion(): string
    {
        return (string) $this->db->fetchValue('SELECT VERSION()');
    }

    /**
     * Size of this application's database (data and indexes, bytes) and its table count, from the
     * server's own statistics (approximate for InnoDB).
     *
     * @return array{bytes: int, tables: int}
     */
    public function databaseSize(): array
    {
        $row = $this->db->fetchOne(
            'SELECT COALESCE(SUM(data_length + index_length), 0) AS bytes, COUNT(*) AS tables
               FROM information_schema.tables WHERE table_schema = DATABASE()'
        );

        return ['bytes' => (int) ($row['bytes'] ?? 0), 'tables' => (int) ($row['tables'] ?? 0)];
    }

    /**
     * This database's largest tables by data and index size, from the server's own statistics
     * (approximate for InnoDB): table names, bytes and estimated row counts only.
     *
     * @return list<array{name: string, bytes: int, rows: int}>
     */
    public function largestTables(int $limit): array
    {
        $rows = $this->db->fetchAll(
            'SELECT table_name AS name, COALESCE(data_length + index_length, 0) AS bytes, COALESCE(table_rows, 0) AS row_estimate
               FROM information_schema.tables
              WHERE table_schema = DATABASE() AND table_type = \'BASE TABLE\'
              ORDER BY bytes DESC, table_name
              LIMIT ?',
            [max(1, $limit)],
        );

        return array_map(static fn (array $row): array => [
            'name' => (string) $row['name'],
            'bytes' => (int) $row['bytes'],
            'rows' => (int) $row['row_estimate'],
        ], $rows);
    }

    /**
     * The most recent cron.run audit entry per job (the scheduler's own accountability trail).
     *
     * @return list<array{job: string, outcome: string, created_at: string, context: string|null}>
     */
    public function latestCronRuns(): array
    {
        /** @var list<array{job: string, outcome: string, created_at: string, context: string|null}> */
        return $this->db->fetchAll(
            'SELECT a.subject_id AS job, a.outcome, a.created_at, a.context
               FROM audit_logs a
               JOIN (SELECT subject_id, MAX(created_at) AS latest FROM audit_logs
                      WHERE action = \'cron.run\' GROUP BY subject_id) m
                 ON m.subject_id = a.subject_id AND m.latest = a.created_at
              WHERE a.action = \'cron.run\'
              ORDER BY a.subject_id'
        );
    }
}
