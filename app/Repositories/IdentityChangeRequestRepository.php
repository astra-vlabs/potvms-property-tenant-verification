<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * identity_change_requests (§5.4): a tenant never edits a verified identity field directly;
 * the proposed value is stored encrypted until an administrator approves or rejects it.
 */
final class IdentityChangeRequestRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param array<string, mixed> $row
     */
    public function insert(array $row): void
    {
        $this->db->insert('identity_change_requests', $row);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM identity_change_requests WHERE id = ?', [$id]);
    }

    /**
     * Locking read for a decision inside a transaction.
     *
     * @return array<string, mixed>|null
     */
    public function findForUpdate(string $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM identity_change_requests WHERE id = ? FOR UPDATE', [$id]);
    }

    /**
     * A tenant's own requests, newest first (the proposed value stays encrypted).
     *
     * @return list<array<string, mixed>>
     */
    public function forProfile(string $tenantProfileId): array
    {
        return $this->db->fetchAll(
            'SELECT id, field, reason, status, review_note, reviewed_at, created_at
               FROM identity_change_requests WHERE tenant_profile_id = ?
              ORDER BY created_at DESC',
            [$tenantProfileId],
        );
    }

    /**
     * Whether the profile already has an undecided request for this field.
     */
    public function hasPendingForField(string $tenantProfileId, string $field): bool
    {
        return $this->db->fetchValue(
            'SELECT 1 FROM identity_change_requests WHERE tenant_profile_id = ? AND field = ? AND status = \'pending\'',
            [$tenantProfileId, $field],
        ) !== null;
    }

    /**
     * Pending requests for the administrator's queue, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function pendingQueue(int $limit): array
    {
        return $this->db->fetchAll(
            'SELECT c.id, c.field, c.created_at, p.tvms_reference, p.trust_tier
               FROM identity_change_requests c
               JOIN tenant_profiles p ON p.id = c.tenant_profile_id
              WHERE c.status = \'pending\'
              ORDER BY c.created_at
              LIMIT ?',
            [$limit],
        );
    }

    /**
     * Number of change requests waiting for a decision.
     */
    public function countPending(): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM identity_change_requests WHERE status = \'pending\'');
    }

    /**
     * Record the administrator's decision.
     */
    public function decide(string $id, string $status, string $reviewerId, ?string $note): void
    {
        $this->db->run(
            'UPDATE identity_change_requests SET status = ?, reviewed_by = ?, reviewed_at = NOW(), review_note = ?
              WHERE id = ? AND status = \'pending\'',
            [$status, $reviewerId, $note, $id],
        );
    }
}
