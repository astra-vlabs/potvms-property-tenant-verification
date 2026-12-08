<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * ratings. Owned by the Ratings & Documents module.
 *
 * Detail rows are joined with the tenancy (reference, property, unit), the rating institution,
 * the rated tenant's profile (tenant_user_id for RatingGuard, TV reference, encrypted name) and
 * the rater, and carry an `outside_retention` flag computed against the retention period.
 * Status literals are bound as parameters; SQL strings are single-quoted (bin/lint.php).
 */
final class RatingRepository
{
    /** Tenancy statuses that can be rated, once the tenant has confirmed (confirmed_at set). */
    public const RATEABLE_TENANCY_STATUSES = ['active', 'ended', 'terminated'];

    private const DETAIL_SELECT = 'SELECT r.id, r.tenancy_id, r.landlord_institution_id, r.tenant_profile_id, r.rated_by,
            r.rent_payment, r.property_care, r.lease_compliance, r.comment, r.comment_status, r.moderated_at,
            r.tenant_reply, r.tenant_replied_at, r.dispute_status, r.dispute_reason, r.disputed_at,
            r.dispute_resolved_at, r.dispute_resolution_note, r.created_at,
            (r.created_at < NOW() - INTERVAL ? MONTH) AS outside_retention,
            t.reference AS tenancy_reference, t.status AS tenancy_status, t.start_date, t.end_date,
            p.stand_number, p.city, un.label AS unit_label, i.name AS institution_name,
            tp.user_id AS tenant_user_id, tp.tvms_reference, tp.full_name_encrypted,
            ru.display_name AS rated_by_name
       FROM ratings r
       JOIN tenancies t ON t.id = r.tenancy_id
       JOIN properties p ON p.id = t.property_id
       LEFT JOIN units un ON un.id = t.unit_id
       JOIN institutions i ON i.id = r.landlord_institution_id
       JOIN tenant_profiles tp ON tp.id = r.tenant_profile_id
       JOIN users ru ON ru.id = r.rated_by';

    private const TENANCY_SELECT = 'SELECT t.id, t.reference, t.status, t.start_date, t.end_date, t.confirmed_at,
            t.landlord_institution_id, t.tenant_profile_id, p.stand_number, p.city, un.label AS unit_label,
            tp.tvms_reference, tp.full_name_encrypted
       FROM tenancies t
       JOIN properties p ON p.id = t.property_id
       LEFT JOIN units un ON un.id = t.unit_id
       LEFT JOIN tenant_profiles tp ON tp.id = t.tenant_profile_id';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Aggregate of a tenant's ratings for landlord lookup: excludes removed ratings and
     * ratings older than the retention period; counts disputed ones separately.
     *
     * @return array{count: int, disputed: int, avg_rent_payment: float|null, avg_property_care: float|null, avg_lease_compliance: float|null}
     */
    public function summaryForTenant(string $tenantProfileId, int $retentionMonths): array
    {
        $row = $this->db->fetchOne(
            'SELECT COUNT(*) AS cnt,
                    SUM(dispute_status = ?) AS disputed,
                    AVG(CASE WHEN dispute_status <> ? THEN rent_payment END) AS avg_rent_payment,
                    AVG(CASE WHEN dispute_status <> ? THEN property_care END) AS avg_property_care,
                    AVG(CASE WHEN dispute_status <> ? THEN lease_compliance END) AS avg_lease_compliance
               FROM ratings
              WHERE tenant_profile_id = ?
                AND dispute_status <> ?
                AND created_at >= NOW() - INTERVAL ? MONTH',
            ['disputed', 'disputed', 'disputed', 'disputed', $tenantProfileId, 'removed', $retentionMonths],
        ) ?? [];

        $avg = static fn (mixed $v): ?float => $v === null ? null : round((float) $v, 1);

        return [
            'count' => (int) ($row['cnt'] ?? 0),
            'disputed' => (int) ($row['disputed'] ?? 0),
            'avg_rent_payment' => $avg($row['avg_rent_payment'] ?? null),
            'avg_property_care' => $avg($row['avg_property_care'] ?? null),
            'avg_lease_compliance' => $avg($row['avg_lease_compliance'] ?? null),
        ];
    }

    /**
     * One rating with its tenancy, institution and tenant context.
     *
     * @return array<string, mixed>|null
     */
    public function findDetailed(string $id, int $retentionMonths): ?array
    {
        return $this->db->fetchOne(self::DETAIL_SELECT . ' WHERE r.id = ?', [$retentionMonths, $id]);
    }

    /**
     * Locking read of a rating (plus tenant_user_id for the guard) before a state change.
     *
     * @return array<string, mixed>|null
     */
    public function findForUpdate(string $id): ?array
    {
        return $this->db->fetchOne(
            'SELECT r.*, tp.user_id AS tenant_user_id
               FROM ratings r JOIN tenant_profiles tp ON tp.id = r.tenant_profile_id
              WHERE r.id = ? FOR UPDATE',
            [$id],
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    public function insert(array $row): void
    {
        $this->db->insert('ratings', $row);
    }

    /**
     * Whether the institution has already rated this tenancy (one rating per tenancy per institution).
     */
    public function existsForTenancy(string $tenancyId, string $institutionId): bool
    {
        return $this->db->fetchValue(
            'SELECT 1 FROM ratings WHERE tenancy_id = ? AND landlord_institution_id = ?',
            [$tenancyId, $institutionId],
        ) !== null;
    }

    /**
     * Ratings given by a landlord institution, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function givenByInstitution(string $institutionId, int $retentionMonths): array
    {
        return $this->db->fetchAll(
            self::DETAIL_SELECT . ' WHERE r.landlord_institution_id = ? ORDER BY r.created_at DESC, r.id',
            [$retentionMonths, $institutionId],
        );
    }

    /**
     * Every rating about the tenant behind a user account, newest first (the tenant sees all of them).
     *
     * @return list<array<string, mixed>>
     */
    public function aboutTenantUser(string $userId, int $retentionMonths): array
    {
        return $this->db->fetchAll(
            self::DETAIL_SELECT . ' WHERE tp.user_id = ? ORDER BY r.created_at DESC, r.id',
            [$retentionMonths, $userId],
        );
    }

    /**
     * Comments awaiting moderation, oldest first (first in, first out).
     *
     * @return list<array<string, mixed>>
     */
    public function pendingComments(int $retentionMonths): array
    {
        return $this->db->fetchAll(
            self::DETAIL_SELECT . ' WHERE r.comment_status = ? ORDER BY r.created_at, r.id',
            [$retentionMonths, 'pending'],
        );
    }

    /**
     * Open disputes, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function openDisputes(int $retentionMonths): array
    {
        return $this->db->fetchAll(
            self::DETAIL_SELECT . ' WHERE r.dispute_status = ? ORDER BY r.disputed_at, r.id',
            [$retentionMonths, 'disputed'],
        );
    }

    /**
     * Most recently moderated or resolved ratings (admin history panel).
     *
     * @return list<array<string, mixed>>
     */
    public function recentlyDecided(int $retentionMonths, int $limit): array
    {
        return $this->db->fetchAll(
            self::DETAIL_SELECT . ' WHERE r.moderated_at IS NOT NULL OR r.dispute_resolved_at IS NOT NULL
              ORDER BY GREATEST(COALESCE(r.moderated_at, r.created_at), COALESCE(r.dispute_resolved_at, r.created_at)) DESC, r.id
              LIMIT ?',
            [$retentionMonths, $limit],
        );
    }

    /**
     * A tenancy with the context a rating form needs (property, unit, tenant reference).
     *
     * @return array<string, mixed>|null
     */
    public function findTenancy(string $tenancyId): ?array
    {
        return $this->db->fetchOne(self::TENANCY_SELECT . ' WHERE t.id = ?', [$tenancyId]);
    }

    /**
     * Locking read of the tenancy being rated, so its status cannot change mid-rating.
     *
     * @return array<string, mixed>|null
     */
    public function findTenancyForUpdate(string $tenancyId): ?array
    {
        return $this->db->fetchOne(
            'SELECT id, reference, status, confirmed_at, landlord_institution_id, tenant_profile_id
               FROM tenancies WHERE id = ? FOR UPDATE',
            [$tenancyId],
        );
    }

    /**
     * Confirmed tenancies of an institution (active, ended or terminated) that it has not rated yet.
     *
     * @return list<array<string, mixed>>
     */
    public function rateableTenancies(string $institutionId): array
    {
        $statuses = self::RATEABLE_TENANCY_STATUSES;

        return $this->db->fetchAll(
            self::TENANCY_SELECT . ' WHERE t.landlord_institution_id = ?
                AND t.confirmed_at IS NOT NULL
                AND t.tenant_profile_id IS NOT NULL
                AND t.status IN (' . Database::placeholders($statuses) . ')
                AND NOT EXISTS (
                    SELECT 1 FROM ratings r WHERE r.tenancy_id = t.id AND r.landlord_institution_id = t.landlord_institution_id)
              ORDER BY t.start_date DESC, t.reference',
            array_merge([$institutionId], $statuses),
        );
    }

    /**
     * Record the tenant's right of reply (only once).
     *
     * @return int affected rows (0 when a reply already exists)
     */
    public function saveReply(string $id, string $reply): int
    {
        return $this->db->run(
            'UPDATE ratings SET tenant_reply = ?, tenant_replied_at = NOW() WHERE id = ? AND tenant_reply IS NULL',
            [$reply, $id],
        )->rowCount();
    }

    /**
     * Mark a rating as disputed by the tenant (only from dispute status none).
     *
     * @return int affected rows
     */
    public function markDisputed(string $id, string $reason): int
    {
        return $this->db->run(
            'UPDATE ratings SET dispute_status = ?, dispute_reason = ?, disputed_at = NOW()
              WHERE id = ? AND dispute_status = ?',
            ['disputed', $reason, $id, 'none'],
        )->rowCount();
    }

    /**
     * Approve or remove a pending comment.
     *
     * @return int affected rows (0 when the comment was no longer pending)
     */
    public function moderateComment(string $id, string $commentStatus, string $moderatorId): int
    {
        return $this->db->run(
            'UPDATE ratings SET comment_status = ?, moderated_by = ?, moderated_at = NOW()
              WHERE id = ? AND comment_status = ?',
            [$commentStatus, $moderatorId, $id, 'pending'],
        )->rowCount();
    }

    /**
     * Close an open dispute with an outcome and note. When $removeComment is true a comment
     * (if any) is removed at the same time, recorded as a moderation by the same admin.
     *
     * @return int affected rows (0 when the rating was no longer disputed)
     */
    public function resolveDispute(string $id, string $outcome, string $note, string $adminId, bool $removeComment): int
    {
        if ($removeComment) {
            $this->db->run(
                'UPDATE ratings SET comment_status = ?, moderated_by = ?, moderated_at = NOW()
                  WHERE id = ? AND dispute_status = ? AND comment_status <> ?',
                ['removed', $adminId, $id, 'disputed', 'none'],
            );
        }

        return $this->db->run(
            'UPDATE ratings SET dispute_status = ?, dispute_resolution_note = ?, dispute_resolved_by = ?, dispute_resolved_at = NOW()
              WHERE id = ? AND dispute_status = ?',
            [$outcome, $note, $adminId, $id, 'disputed'],
        )->rowCount();
    }
}
