<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * documents, plus the read-only owner lookups the document workspace needs. Owned by the
 * Ratings & Documents module.
 *
 * Document rows are returned with their owner context so DocumentGuard can decide access
 * without further queries:
 *   owner_label           human reference of the owner (stand number, TN-/VR-/TV- reference)
 *   owner_institution_id  managing institution (property) or landlord institution (tenancy)
 *   tenant_user_id        the tenant behind a profile, a verification request or a tenancy
 * SQL strings are single-quoted and literals are bound (bin/lint.php).
 */
final class DocumentRepository
{
    private const DOCUMENT_SELECT = 'SELECT d.id, d.owner_type, d.owner_id, d.document_type, d.original_name, d.storage_path,
            d.mime_type, d.size_bytes, d.sha256, d.uploaded_by, d.created_at,
            COALESCE(p.stand_number, t.reference, vr.reference, tp_own.tvms_reference) AS owner_label,
            COALESCE(p.managed_by_institution_id, t.landlord_institution_id) AS owner_institution_id,
            COALESCE(tp_own.user_id, tp_vr.user_id, tp_t.user_id) AS tenant_user_id,
            tp_stand.stand_number AS tenancy_stand_number,
            u.display_name AS uploaded_by_name, ui.name AS uploaded_by_institution
       FROM documents d
       LEFT JOIN properties p ON d.owner_type = ? AND p.id = d.owner_id
       LEFT JOIN tenancies t ON d.owner_type = ? AND t.id = d.owner_id
       LEFT JOIN properties tp_stand ON tp_stand.id = t.property_id
       LEFT JOIN tenant_profiles tp_t ON tp_t.id = t.tenant_profile_id
       LEFT JOIN verification_requests vr ON d.owner_type = ? AND vr.id = d.owner_id
       LEFT JOIN tenant_profiles tp_vr ON tp_vr.id = vr.tenant_profile_id
       LEFT JOIN tenant_profiles tp_own ON d.owner_type = ? AND tp_own.id = d.owner_id
       JOIN users u ON u.id = d.uploaded_by
       LEFT JOIN institutions ui ON ui.id = u.institution_id';

    /** Parameters for the owner-type literals in DOCUMENT_SELECT, in order. */
    private const DOCUMENT_SELECT_PARAMS = ['property', 'tenancy', 'verification_request', 'tenant_profile'];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param array<string, mixed> $row
     */
    public function insert(array $row): void
    {
        $this->db->insert('documents', $row);
    }

    /**
     * One document with its owner context.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        return $this->db->fetchOne(
            self::DOCUMENT_SELECT . ' WHERE d.id = ?',
            array_merge(self::DOCUMENT_SELECT_PARAMS, [$id]),
        );
    }

    /**
     * Documents a tenant can see: those on their own profile and verification requests, plus
     * lease agreements on their tenancies. Newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function forTenantUser(string $userId): array
    {
        return $this->db->fetchAll(
            self::DOCUMENT_SELECT . ' WHERE (d.owner_type IN (?, ?) AND COALESCE(tp_own.user_id, tp_vr.user_id) = ?)
                OR (d.owner_type = ? AND d.document_type = ? AND tp_t.user_id = ?)
              ORDER BY d.created_at DESC, d.id',
            array_merge(self::DOCUMENT_SELECT_PARAMS, [
                'tenant_profile', 'verification_request', $userId, 'tenancy', 'lease_agreement', $userId,
            ]),
        );
    }

    /**
     * Documents on a landlord institution's properties and tenancies. Newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function forInstitution(string $institutionId): array
    {
        return $this->db->fetchAll(
            self::DOCUMENT_SELECT . ' WHERE (d.owner_type = ? AND p.managed_by_institution_id = ?)
                OR (d.owner_type = ? AND t.landlord_institution_id = ?)
              ORDER BY d.created_at DESC, d.id',
            array_merge(self::DOCUMENT_SELECT_PARAMS, ['property', $institutionId, 'tenancy', $institutionId]),
        );
    }

    /**
     * Documents attached to one owner record, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function forOwner(string $ownerType, string $ownerId): array
    {
        return $this->db->fetchAll(
            self::DOCUMENT_SELECT . ' WHERE d.owner_type = ? AND d.owner_id = ? ORDER BY d.created_at DESC, d.id',
            array_merge(self::DOCUMENT_SELECT_PARAMS, [$ownerType, $ownerId]),
        );
    }

    /**
     * Platform-wide list for the admin, optionally filtered by owner type. Newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function recent(?string $ownerType, int $limit, int $offset): array
    {
        [$where, $params] = $this->ownerTypeFilter($ownerType);

        return $this->db->fetchAll(
            self::DOCUMENT_SELECT . $where . ' ORDER BY d.created_at DESC, d.id LIMIT ? OFFSET ?',
            array_merge(self::DOCUMENT_SELECT_PARAMS, $params, [$limit, $offset]),
        );
    }

    /**
     * Total for the admin list.
     */
    public function count(?string $ownerType): int
    {
        [$where, $params] = $this->ownerTypeFilter($ownerType);

        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM documents d' . $where, $params);
    }

    /**
     * The record a document would be attached to, with the same owner context as a document
     * row (owner_label, owner_institution_id, tenant_user_id) plus its status where relevant.
     *
     * @return array<string, mixed>|null
     */
    public function ownerContext(string $ownerType, string $ownerId): ?array
    {
        $row = match ($ownerType) {
            'property' => $this->db->fetchOne(
                'SELECT id AS owner_id, stand_number AS owner_label, managed_by_institution_id AS owner_institution_id,
                        NULL AS tenant_user_id, endorsement_status AS status
                   FROM properties WHERE id = ?',
                [$ownerId],
            ),
            'tenancy' => $this->db->fetchOne(
                'SELECT t.id AS owner_id, t.reference AS owner_label, t.landlord_institution_id AS owner_institution_id,
                        tp.user_id AS tenant_user_id, t.status
                   FROM tenancies t LEFT JOIN tenant_profiles tp ON tp.id = t.tenant_profile_id
                  WHERE t.id = ?',
                [$ownerId],
            ),
            'verification_request' => $this->db->fetchOne(
                'SELECT vr.id AS owner_id, vr.reference AS owner_label, NULL AS owner_institution_id,
                        tp.user_id AS tenant_user_id, vr.status
                   FROM verification_requests vr JOIN tenant_profiles tp ON tp.id = vr.tenant_profile_id
                  WHERE vr.id = ?',
                [$ownerId],
            ),
            'tenant_profile' => $this->db->fetchOne(
                'SELECT id AS owner_id, tvms_reference AS owner_label, NULL AS owner_institution_id,
                        user_id AS tenant_user_id, trust_tier AS status
                   FROM tenant_profiles WHERE id = ?',
                [$ownerId],
            ),
            default => null,
        };

        return $row === null ? null : ['owner_type' => $ownerType] + $row;
    }

    /**
     * The tenant profile behind a user account (id and TV reference only).
     *
     * @return array<string, mixed>|null
     */
    public function tenantProfileForUser(string $userId): ?array
    {
        return $this->db->fetchOne('SELECT id, tvms_reference FROM tenant_profiles WHERE user_id = ?', [$userId]);
    }

    /**
     * A tenant's verification requests in the given statuses, newest first.
     *
     * @param list<string> $statuses
     * @return list<array<string, mixed>>
     */
    public function verificationRequestsForTenantUser(string $userId, array $statuses): array
    {
        return $this->db->fetchAll(
            'SELECT vr.id, vr.reference, vr.status, vr.created_at
               FROM verification_requests vr JOIN tenant_profiles tp ON tp.id = vr.tenant_profile_id
              WHERE tp.user_id = ? AND vr.status IN (' . Database::placeholders($statuses) . ')
              ORDER BY vr.created_at DESC',
            array_merge([$userId], $statuses),
        );
    }

    /**
     * Properties currently managed by an institution.
     *
     * @return list<array<string, mixed>>
     */
    public function propertiesForInstitution(string $institutionId): array
    {
        return $this->db->fetchAll(
            'SELECT id, stand_number, city FROM properties WHERE managed_by_institution_id = ? ORDER BY stand_number',
            [$institutionId],
        );
    }

    /**
     * Tenancies created by an institution, with their property and unit.
     *
     * @return list<array<string, mixed>>
     */
    public function tenanciesForInstitution(string $institutionId): array
    {
        return $this->db->fetchAll(
            'SELECT t.id, t.reference, t.status, p.stand_number, un.label AS unit_label
               FROM tenancies t
               JOIN properties p ON p.id = t.property_id
               LEFT JOIN units un ON un.id = t.unit_id
              WHERE t.landlord_institution_id = ?
              ORDER BY t.created_at DESC',
            [$institutionId],
        );
    }

    /**
     * @return array{0: string, 1: list<string>}
     */
    private function ownerTypeFilter(?string $ownerType): array
    {
        return $ownerType === null ? ['', []] : [' WHERE d.owner_type = ?', [$ownerType]];
    }
}
