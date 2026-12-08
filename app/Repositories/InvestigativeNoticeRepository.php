<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * investigative_access_notices (migration 010): the notice a tenant receives after ZRP
 * investigative access to their record has ended (§5.9). Owned by the ZRP module. Encrypted
 * columns (the deferral reason, request labels) are returned as stored.
 *
 * It also reads the `zrp.access.view` audit trail of a request, which is the authoritative
 * record of whose data an officer actually saw (InvestigativeCaseService::viewCase).
 */
final class InvestigativeNoticeRepository
{
    /** Status of a notice as its effective release time: the deferral date wins over due_at. */
    private const EFFECTIVE_DUE = '(CASE WHEN n.status = \'deferred\' THEN n.deferred_until ELSE n.due_at END)';

    /** Notices the job must send now. */
    private const DUE = '((n.status = \'scheduled\' AND n.due_at <= NOW()) OR (n.status = \'deferred\' AND n.deferred_until <= NOW()))';

    /** Columns every presented notice needs: the notice, its request, institution and tenant account. */
    private const DETAIL_COLUMNS = 'n.*, ' . self::EFFECTIVE_DUE . ' AS effective_due_at,
        r.reference AS request_reference, r.institution_id, r.officer_user_id, r.status AS request_status,
        r.approved_scope, r.decided_at AS request_decided_at, r.expires_at AS request_expires_at,
        r.revoked_at AS request_revoked_at, r.closed_at AS request_closed_at,
        i.name AS institution_name, i.contact_email AS institution_contact_email,
        i.contact_phone AS institution_contact_phone,
        tp.user_id AS tenant_user_id, tu.identifier AS tenant_identifier, tu.display_name AS tenant_display_name';

    private const DETAIL_JOINS = 'FROM investigative_access_notices n
        JOIN investigative_access_requests r ON r.id = n.request_id
        JOIN institutions i ON i.id = r.institution_id
        JOIN tenant_profiles tp ON tp.id = n.tenant_profile_id
        JOIN users tu ON tu.id = tp.user_id';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * JSON contexts of the successful `zrp.access.view` entries of a request, oldest first.
     *
     * @return list<string>
     */
    public function accessViewContexts(string $requestId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT context FROM audit_logs
              WHERE subject_type = ? AND subject_id = ? AND action = ? AND outcome = ?
              ORDER BY created_at, id',
            ['investigative_access_request', $requestId, 'zrp.access.view', 'success'],
        );

        return array_values(array_map(static fn (array $row): string => (string) ($row['context'] ?? ''), $rows));
    }

    /**
     * Approved subjects of a request (id and the profile resolved at submission, if any).
     *
     * @return list<array<string, mixed>>
     */
    public function approvedSubjects(string $requestId): array
    {
        return $this->db->fetchAll(
            'SELECT id, tenant_profile_id FROM investigative_access_subjects
              WHERE request_id = ? AND status = \'approved\'
              ORDER BY created_at, id',
            [$requestId],
        );
    }

    /**
     * Subject ids of a request that already have a notice (scheduling is idempotent).
     *
     * @return list<string>
     */
    public function subjectIdsWithNotice(string $requestId): array
    {
        return array_values(array_map(
            static fn (array $row): string => (string) $row['subject_id'],
            $this->db->fetchAll('SELECT subject_id FROM investigative_access_notices WHERE request_id = ?', [$requestId]),
        ));
    }

    /**
     * Whether the tenant profile still exists (a notice needs somebody to tell).
     */
    public function profileExists(string $profileId): bool
    {
        return $this->db->fetchValue('SELECT 1 FROM tenant_profiles WHERE id = ?', [$profileId]) !== null;
    }

    /**
     * @param array<string, mixed> $row
     */
    public function insert(array $row): void
    {
        $this->db->insert('investigative_access_notices', $row);
    }

    /**
     * @param array<string, mixed> $changes
     */
    public function update(string $id, array $changes): void
    {
        $this->db->updateById('investigative_access_notices', $id, $changes);
    }

    /**
     * Every notice of an institution's requests: waiting ones (soonest release first), then
     * sent ones (newest first). The subject label is included for the supervisor.
     *
     * @return list<array<string, mixed>>
     */
    public function forInstitution(string $institutionId, int $limit): array
    {
        return $this->db->fetchAll(
            'SELECT n.id, n.request_id, n.subject_id, n.status, n.due_at, n.deferred_until, n.deferral_count,
                    n.deferred_at, n.deferral_reason_encrypted, n.sent_at, n.email_status, n.created_at,
                    ' . self::EFFECTIVE_DUE . ' AS effective_due_at,
                    r.reference AS request_reference, r.institution_id, r.officer_user_id,
                    s.subject_label_encrypted, d.display_name AS deferred_by_name
               FROM investigative_access_notices n
               JOIN investigative_access_requests r ON r.id = n.request_id
               JOIN investigative_access_subjects s ON s.id = n.subject_id
               LEFT JOIN users d ON d.id = n.deferred_by
              WHERE r.institution_id = ?
              ORDER BY (n.status = \'sent\'), (CASE WHEN n.status = \'sent\' THEN NULL ELSE ' . self::EFFECTIVE_DUE . ' END),
                       n.sent_at DESC, r.reference, n.id
              LIMIT ?',
            [$institutionId, $limit],
        );
    }

    /**
     * One notice with its request's institution and owner (for the deferral guard), locked.
     *
     * @return array<string, mixed>|null
     */
    public function findForUpdate(string $id): ?array
    {
        return $this->db->fetchOne(
            'SELECT n.*, ' . self::EFFECTIVE_DUE . ' AS effective_due_at,
                    r.reference AS request_reference, r.institution_id, r.officer_user_id
               FROM investigative_access_notices n
               JOIN investigative_access_requests r ON r.id = n.request_id
              WHERE n.id = ?
              FOR UPDATE',
            [$id],
        );
    }

    /**
     * Ids of the notices due for sending now.
     *
     * @return list<string>
     */
    public function dueIds(int $limit): array
    {
        return array_values(array_map(
            static fn (array $row): string => (string) $row['id'],
            $this->db->fetchAll(
                'SELECT n.id FROM investigative_access_notices n WHERE ' . self::DUE . ' ORDER BY ' . self::EFFECTIVE_DUE . ', n.id LIMIT ?',
                [$limit],
            ),
        ));
    }

    /**
     * Lock one notice while it is still due; false when another run has sent it meanwhile.
     * Only the notice row is locked (MariaDB 10.4 has no `FOR UPDATE OF`), so the joined
     * detail is read separately with findDetailed().
     */
    public function lockIfDue(string $id): bool
    {
        return $this->db->fetchValue(
            'SELECT n.id FROM investigative_access_notices n WHERE n.id = ? AND ' . self::DUE . ' FOR UPDATE',
            [$id],
        ) !== null;
    }

    /**
     * Sent notices of the tenant account's own profile, newest first. Scheduled and deferred
     * notices are never returned (no tipping-off).
     *
     * @return list<array<string, mixed>>
     */
    public function sentForTenantUser(string $userId): array
    {
        return $this->db->fetchAll(
            'SELECT ' . self::DETAIL_COLUMNS . ' ' . self::DETAIL_JOINS . '
              WHERE tp.user_id = ? AND n.status = \'sent\'
              ORDER BY n.sent_at DESC, n.id',
            [$userId],
        );
    }

    /**
     * One notice with its tenant account and presentation data (any status: the caller
     * guards ownership and refuses anything not yet sent).
     *
     * @return array<string, mixed>|null
     */
    public function findDetailed(string $id): ?array
    {
        return $this->db->fetchOne('SELECT ' . self::DETAIL_COLUMNS . ' ' . self::DETAIL_JOINS . ' WHERE n.id = ?', [$id]);
    }

    /**
     * Record the first time the tenant opened the notice; returns affected rows.
     */
    public function markRead(string $id): int
    {
        return $this->db->run(
            'UPDATE investigative_access_notices SET read_at = NOW() WHERE id = ? AND status = \'sent\' AND read_at IS NULL',
            [$id],
        )->rowCount();
    }
}
