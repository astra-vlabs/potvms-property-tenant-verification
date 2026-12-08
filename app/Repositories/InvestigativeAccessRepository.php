<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * investigative_access_requests, investigative_access_subjects and investigative_extensions
 * (§5.9). Owned by the ZRP module. Encrypted columns are returned as stored; the services
 * decrypt only what a screen needs.
 *
 * `display_status` folds the derived states into one value: a grant whose case was closed is
 * "closed" (also after the expiry job has marked it expired), and one past its expiry that
 * the job has not processed yet is already "expired".
 */
final class InvestigativeAccessRepository
{
    public const DISPLAY_STATUSES = ['pending', 'approved', 'denied', 'revoked', 'expired', 'closed'];

    private const DISPLAY_STATUS = '(CASE WHEN r.status IN (\'approved\', \'expired\') AND r.closed_at IS NOT NULL THEN \'closed\'
        WHEN r.status = \'approved\' AND r.expires_at <= NOW() THEN \'expired\' ELSE r.status END)';

    private const ACTIVE = 'r.status = \'approved\' AND r.closed_at IS NULL AND r.expires_at > NOW()';

    private const LIST_COLUMNS = 'r.id, r.reference, r.officer_user_id, r.institution_id, r.docket_reference_encrypted,
        r.requested_scope, r.approved_scope, r.requested_expires_at, r.expires_at, r.status, r.decided_at,
        r.revoked_at, r.closed_at, r.created_at, o.display_name AS officer_name,
        (SELECT COUNT(*) FROM investigative_access_subjects s WHERE s.request_id = r.id) AS subject_count,
        (SELECT COUNT(*) FROM investigative_access_subjects s
          WHERE s.request_id = r.id AND s.status = \'approved\') AS approved_subject_count,
        (SELECT COUNT(*) FROM investigative_flags f
          WHERE f.request_id = r.id AND f.status = \'open\' AND f.flag_type = \'urgent\') AS urgent_flag_count';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * One request with the names of the people involved.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        return $this->db->fetchOne(
            'SELECT r.*, ' . self::DISPLAY_STATUS . ' AS display_status, o.display_name AS officer_name,
                    d.display_name AS decided_by_name, v.display_name AS revoked_by_name
               FROM investigative_access_requests r
               JOIN users o ON o.id = r.officer_user_id
               LEFT JOIN users d ON d.id = r.decided_by
               LEFT JOIN users v ON v.id = r.revoked_by
              WHERE r.id = ?',
            [$id],
        );
    }

    /**
     * Locking read for decisions and state changes inside a transaction.
     *
     * @return array<string, mixed>|null
     */
    public function findForUpdate(string $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM investigative_access_requests WHERE id = ? FOR UPDATE', [$id]);
    }

    /**
     * @param array<string, mixed> $row
     */
    public function insertRequest(array $row): void
    {
        $this->db->insert('investigative_access_requests', $row);
    }

    /**
     * @param array<string, mixed> $changes
     */
    public function updateRequest(string $id, array $changes): void
    {
        $this->db->updateById('investigative_access_requests', $id, $changes);
    }

    /**
     * Whether a human reference (IA-YYYY-XXXXXX) is already taken.
     */
    public function referenceExists(string $reference): bool
    {
        return $this->db->fetchValue('SELECT 1 FROM investigative_access_requests WHERE reference = ?', [$reference]) !== null;
    }

    /**
     * An officer's own requests, newest first, optionally filtered by display status.
     *
     * @return list<array<string, mixed>>
     */
    public function forOfficer(string $officerId, ?string $status, int $limit, int $offset): array
    {
        [$where, $params] = $this->officerWhere($officerId, $status);
        $params[] = $limit;
        $params[] = $offset;

        return $this->db->fetchAll(
            'SELECT ' . self::LIST_COLUMNS . ', ' . self::DISPLAY_STATUS . ' AS display_status
               FROM investigative_access_requests r
               JOIN users o ON o.id = r.officer_user_id
              ' . $where . '
              ORDER BY r.created_at DESC, r.reference DESC
              LIMIT ? OFFSET ?',
            $params,
        );
    }

    /**
     * Number of an officer's requests, optionally with one display status (for pagination).
     */
    public function countForOfficer(string $officerId, ?string $status): int
    {
        [$where, $params] = $this->officerWhere($officerId, $status);

        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM investigative_access_requests r ' . $where, $params);
    }

    /**
     * Number of an officer's requests per display status.
     *
     * @return array<string, int>
     */
    public function statusCountsForOfficer(string $officerId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT ' . self::DISPLAY_STATUS . ' AS display_status, COUNT(*) AS total
               FROM investigative_access_requests r
              WHERE r.officer_user_id = ?
              GROUP BY display_status',
            [$officerId],
        );
        $counts = array_fill_keys(self::DISPLAY_STATUSES, 0);
        foreach ($rows as $row) {
            $counts[(string) $row['display_status']] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * An officer's active cases (approved, not closed, not yet expired), soonest expiry first.
     *
     * @return list<array<string, mixed>>
     */
    public function activeForOfficer(string $officerId): array
    {
        return $this->db->fetchAll(
            'SELECT ' . self::LIST_COLUMNS . ', \'approved\' AS display_status
               FROM investigative_access_requests r
               JOIN users o ON o.id = r.officer_user_id
              WHERE r.officer_user_id = ? AND ' . self::ACTIVE . '
              ORDER BY r.expires_at, r.reference',
            [$officerId],
        );
    }

    /**
     * Pending requests of one institution (the supervisor's review queue), oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function pendingForInstitution(string $institutionId): array
    {
        return $this->db->fetchAll(
            'SELECT ' . self::LIST_COLUMNS . ', \'pending\' AS display_status
               FROM investigative_access_requests r
               JOIN users o ON o.id = r.officer_user_id
              WHERE r.institution_id = ? AND r.status = \'pending\'
              ORDER BY urgent_flag_count DESC, r.created_at, r.reference',
            [$institutionId],
        );
    }

    /**
     * Active grants of one institution, soonest expiry first.
     *
     * @return list<array<string, mixed>>
     */
    public function activeForInstitution(string $institutionId): array
    {
        return $this->db->fetchAll(
            'SELECT ' . self::LIST_COLUMNS . ', \'approved\' AS display_status
               FROM investigative_access_requests r
               JOIN users o ON o.id = r.officer_user_id
              WHERE r.institution_id = ? AND ' . self::ACTIVE . '
              ORDER BY r.expires_at, r.reference',
            [$institutionId],
        );
    }

    /**
     * The grant monitor's rows (stage 7, docs/CHAIN-ZRP.md): every grant of one institution that is approved now, or
     * that ended (expired, revoked or closed) within the last $endedWithinDays days, soonest expiry first. A request
     * that was never approved is not a grant and is left out.
     *
     * @return list<array<string, mixed>>
     */
    public function monitorForInstitution(string $institutionId, int $endedWithinDays): array
    {
        return $this->db->fetchAll(
            'SELECT ' . self::LIST_COLUMNS . ', ' . self::DISPLAY_STATUS . ' AS display_status
               FROM investigative_access_requests r
               JOIN users o ON o.id = r.officer_user_id
              WHERE r.institution_id = ? AND r.decided_at IS NOT NULL AND r.approved_scope IS NOT NULL
                AND r.status IN (\'approved\', \'revoked\', \'expired\')
                AND (' . self::ACTIVE . ' OR COALESCE(r.revoked_at, r.closed_at, r.expires_at) >= DATE_SUB(NOW(), INTERVAL ? DAY))
              ORDER BY r.expires_at, r.reference',
            [$institutionId, max(0, $endedWithinDays)],
        );
    }

    /**
     * How many other requests of the institution cite the same docket (shown to the reviewer).
     */
    public function countByDocketHash(string $institutionId, string $docketHash, string $excludeId): int
    {
        return (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM investigative_access_requests
              WHERE institution_id = ? AND docket_reference_hash = ? AND id <> ?',
            [$institutionId, $docketHash, $excludeId],
        );
    }

    /**
     * Approved grants whose expiry has passed (for the expiry job), locked.
     *
     * @return list<array<string, mixed>>
     */
    public function dueForExpiryForUpdate(): array
    {
        return $this->db->fetchAll(
            'SELECT id, reference, institution_id, expires_at, closed_at FROM investigative_access_requests
              WHERE status = \'approved\' AND expires_at <= NOW()
              ORDER BY expires_at
              FOR UPDATE',
        );
    }

    /**
     * Mark one approved grant expired; returns affected rows (0 if something else changed it).
     */
    public function markExpired(string $id): int
    {
        return $this->db->run(
            'UPDATE investigative_access_requests SET status = \'expired\' WHERE id = ? AND status = \'approved\'',
            [$id],
        )->rowCount();
    }

    // ------------------------------------------------------------------ subjects

    /**
     * @param array<string, mixed> $row
     */
    public function insertSubject(array $row): void
    {
        $this->db->insert('investigative_access_subjects', $row);
    }

    /**
     * Subjects of a request in the order they were added.
     *
     * @return list<array<string, mixed>>
     */
    public function subjects(string $requestId): array
    {
        return $this->db->fetchAll(
            'SELECT s.*, a.display_name AS added_by_name, d.display_name AS decided_by_name
               FROM investigative_access_subjects s
               JOIN users a ON a.id = s.added_by
               LEFT JOIN users d ON d.id = s.decided_by
              WHERE s.request_id = ?
              ORDER BY s.created_at, s.id',
            [$requestId],
        );
    }

    /**
     * Whether the request already names a subject with this identifier hash.
     */
    public function subjectExists(string $requestId, ?string $nationalIdHash, ?string $passportHash): bool
    {
        return $this->db->fetchValue(
            'SELECT 1 FROM investigative_access_subjects
              WHERE request_id = ? AND (subject_national_id_hash = ? OR subject_passport_hash = ?) LIMIT 1',
            [$requestId, $nationalIdHash, $passportHash],
        ) !== null;
    }

    /**
     * Decide every still-pending subject of a request at once (initial subjects follow the
     * request decision).
     *
     * @return int subjects changed
     */
    public function decidePendingSubjects(string $requestId, string $status, string $decidedBy): int
    {
        return $this->db->run(
            'UPDATE investigative_access_subjects SET status = ?, decided_by = ?, decided_at = NOW()
              WHERE request_id = ? AND status = \'pending\'',
            [$status, $decidedBy, $requestId],
        )->rowCount();
    }

    /**
     * A subject joined with its request's owner, institution and state, locked.
     *
     * @return array<string, mixed>|null
     */
    public function findSubjectForUpdate(string $subjectId): ?array
    {
        return $this->db->fetchOne(
            'SELECT s.*, r.institution_id, r.officer_user_id, r.reference AS request_reference, r.status AS request_status,
                    r.closed_at AS request_closed_at, r.expires_at AS request_expires_at
               FROM investigative_access_subjects s
               JOIN investigative_access_requests r ON r.id = s.request_id
              WHERE s.id = ?
              FOR UPDATE',
            [$subjectId],
        );
    }

    /**
     * @param array<string, mixed> $changes
     */
    public function updateSubject(string $id, array $changes): void
    {
        $this->db->updateById('investigative_access_subjects', $id, $changes);
    }

    /**
     * Subjects added to active grants of an institution that await a supervisor.
     *
     * @return list<array<string, mixed>>
     */
    public function pendingSubjectsForInstitution(string $institutionId): array
    {
        return $this->db->fetchAll(
            'SELECT s.id, s.request_id, s.subject_label_encrypted, s.subject_national_id_hash, s.subject_passport_hash,
                    s.added_by, s.created_at, r.reference AS request_reference, r.officer_user_id, r.institution_id,
                    r.expires_at AS request_expires_at, a.display_name AS added_by_name
               FROM investigative_access_subjects s
               JOIN investigative_access_requests r ON r.id = s.request_id
               JOIN users a ON a.id = s.added_by
              WHERE r.institution_id = ? AND s.status = \'pending\' AND ' . self::ACTIVE . '
              ORDER BY s.created_at, s.id',
            [$institutionId],
        );
    }

    // ------------------------------------------------------------------ extensions

    /**
     * @param array<string, mixed> $row
     */
    public function insertExtension(array $row): void
    {
        $this->db->insert('investigative_extensions', $row);
    }

    /**
     * Extensions of a request, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function extensions(string $requestId): array
    {
        return $this->db->fetchAll(
            'SELECT e.*, q.display_name AS requested_by_name, d.display_name AS decided_by_name
               FROM investigative_extensions e
               JOIN users q ON q.id = e.requested_by
               LEFT JOIN users d ON d.id = e.decided_by
              WHERE e.request_id = ?
              ORDER BY e.created_at DESC, e.id',
            [$requestId],
        );
    }

    /**
     * Whether an extension of this request is still awaiting a supervisor.
     */
    public function hasPendingExtension(string $requestId): bool
    {
        return $this->db->fetchValue(
            'SELECT 1 FROM investigative_extensions WHERE request_id = ? AND status = \'pending\' LIMIT 1',
            [$requestId],
        ) !== null;
    }

    /**
     * An extension joined with its request's owner, institution and state, locked.
     *
     * @return array<string, mixed>|null
     */
    public function findExtensionForUpdate(string $extensionId): ?array
    {
        return $this->db->fetchOne(
            'SELECT e.*, r.institution_id, r.officer_user_id, r.reference AS request_reference, r.status AS request_status,
                    r.closed_at AS request_closed_at, r.expires_at AS request_expires_at
               FROM investigative_extensions e
               JOIN investigative_access_requests r ON r.id = e.request_id
              WHERE e.id = ?
              FOR UPDATE',
            [$extensionId],
        );
    }

    /**
     * @param array<string, mixed> $changes
     */
    public function updateExtension(string $id, array $changes): void
    {
        $this->db->updateById('investigative_extensions', $id, $changes);
    }

    /**
     * Extension requests on active grants of an institution that await a supervisor.
     *
     * @return list<array<string, mixed>>
     */
    public function pendingExtensionsForInstitution(string $institutionId): array
    {
        return $this->db->fetchAll(
            'SELECT e.id, e.request_id, e.requested_by, e.requested_expires_at, e.reason_encrypted, e.created_at,
                    r.reference AS request_reference, r.officer_user_id, r.institution_id,
                    r.expires_at AS request_expires_at, q.display_name AS requested_by_name
               FROM investigative_extensions e
               JOIN investigative_access_requests r ON r.id = e.request_id
               JOIN users q ON q.id = e.requested_by
              WHERE r.institution_id = ? AND e.status = \'pending\' AND ' . self::ACTIVE . '
              ORDER BY e.created_at, e.id',
            [$institutionId],
        );
    }

    /**
     * @return array{0: string, 1: list<mixed>}
     */
    private function officerWhere(string $officerId, ?string $status): array
    {
        $where = 'WHERE r.officer_user_id = ?';
        $params = [$officerId];
        if ($status !== null) {
            $where .= ' AND ' . self::DISPLAY_STATUS . ' = ?';
            $params[] = $status;
        }

        return [$where, $params];
    }
}
