<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * households, household_members, household_persons and household_active_identities
 * (migration 181; new-upgrade/IMPLEMENTATION-PLAN.md §2). Owned by the Households module.
 * Encrypted columns are returned as stored; HouseholdService decrypts only what a view needs.
 *
 * Every households row read here carries head_user_id (the head's account), which
 * HouseholdGuard checks.
 */
final class HouseholdRepository
{
    /** A household row plus its head's account id (for the guard). */
    private const HOUSEHOLD = 'SELECT h.*, tp.user_id AS head_user_id FROM households h JOIN tenant_profiles tp ON tp.id = h.head_tenant_profile_id';

    /** Statuses in which a household still exists (it has not been dissolved). */
    public const OPEN_STATUSES = ['pending_verification', 'active', 'suspended'];

    public function __construct(private readonly Database $db)
    {
    }

    // ------------------------------------------------------------------ households

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        return $this->db->fetchOne(self::HOUSEHOLD . ' WHERE h.id = ?', [$id]);
    }

    /**
     * Locking read of a household (member changes, verification, suspension). The spouse limit
     * and the member count are checked under this lock.
     *
     * @return array<string, mixed>|null
     */
    public function findForUpdate(string $id): ?array
    {
        return $this->db->fetchOne(self::HOUSEHOLD . ' WHERE h.id = ? FOR UPDATE', [$id]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByReference(string $reference): ?array
    {
        return $this->db->fetchOne(self::HOUSEHOLD . ' WHERE h.reference = ?', [strtoupper(trim($reference))]);
    }

    /**
     * The household a tenant heads that is not dissolved (one household per head, plan §3 rule 2).
     *
     * @return array<string, mixed>|null
     */
    public function findOpenForHead(string $tenantProfileId): ?array
    {
        return $this->db->fetchOne(
            self::HOUSEHOLD . ' WHERE h.head_tenant_profile_id = ? AND h.status <> \'dissolved\' ORDER BY h.created_at DESC LIMIT 1',
            [$tenantProfileId],
        );
    }

    /**
     * A household with its head (encrypted name, TVMS reference, trust tier) and the tenancy it
     * lives in (reference, status, dates, property and unit).
     *
     * @return array<string, mixed>|null
     */
    public function findDetailed(string $id): ?array
    {
        return $this->db->fetchOne(
            'SELECT h.*, tp.user_id AS head_user_id, tp.full_name_encrypted AS head_name_encrypted,
                    tp.tvms_reference AS head_tvms_reference, tp.trust_tier AS head_trust_tier,
                    t.reference AS tenancy_reference, t.status AS tenancy_status, t.start_date AS tenancy_start_date,
                    t.end_date AS tenancy_end_date, t.tenant_profile_id AS tenancy_tenant_profile_id,
                    p.stand_number, p.city, p.address_encrypted, un.label AS unit_label,
                    vu.display_name AS verified_by_name
               FROM households h
               JOIN tenant_profiles tp ON tp.id = h.head_tenant_profile_id
               JOIN tenancies t ON t.id = h.tenancy_id
               JOIN properties p ON p.id = t.property_id
               LEFT JOIN units un ON un.id = t.unit_id
               LEFT JOIN users vu ON vu.id = h.verified_by
              WHERE h.id = ?',
            [$id],
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    public function insert(array $row): void
    {
        $this->db->insert('households', $row);
    }

    /**
     * @param array<string, mixed> $changes
     */
    public function update(string $id, array $changes): void
    {
        $this->db->updateById('households', $id, $changes);
    }

    public function referenceExists(string $reference): bool
    {
        return $this->db->fetchValue('SELECT 1 FROM households WHERE reference = ?', [$reference]) !== null;
    }

    /**
     * The tenant's CURRENT tenancies (active or disputed, started: docs/architecture-and-domain-rules.md "current residence"),
     * with the property and unit, newest first. A household can live only in one of these.
     *
     * @return list<array<string, mixed>>
     */
    public function currentTenancies(string $tenantProfileId): array
    {
        return $this->db->fetchAll(
            'SELECT t.id, t.reference, t.status, t.start_date, t.end_date, p.stand_number, p.city, p.address_encrypted,
                    un.label AS unit_label
               FROM tenancies t
               JOIN properties p ON p.id = t.property_id
               LEFT JOIN units un ON un.id = t.unit_id
              WHERE t.tenant_profile_id = ? AND t.status IN (\'active\', \'disputed\') AND t.start_date <= CURDATE()
              ORDER BY t.start_date DESC, t.reference',
            [$tenantProfileId],
        );
    }

    /**
     * Lock a tenancy and say whether it is a current tenancy of this tenant (lock order: the
     * tenancy row before the household row, as TenancyService's end paths take them).
     */
    public function lockCurrentTenancyOf(string $tenancyId, string $tenantProfileId): bool
    {
        return $this->db->fetchValue(
            'SELECT 1 FROM tenancies WHERE id = ? AND tenant_profile_id = ? AND status IN (\'active\', \'disputed\')
                AND start_date <= CURDATE() FOR UPDATE',
            [$tenancyId, $tenantProfileId],
        ) !== null;
    }

    /**
     * Whether a household's tenancy is still current and still held by its head.
     */
    public function tenancyIsCurrent(string $tenancyId, string $headProfileId): bool
    {
        return $this->db->fetchValue(
            'SELECT 1 FROM tenancies WHERE id = ? AND tenant_profile_id = ? AND status IN (\'active\', \'disputed\')
                AND start_date <= CURDATE()',
            [$tenancyId, $headProfileId],
        ) !== null;
    }

    /**
     * Households living in a tenancy that are not suspended or dissolved yet (the tenancy-end hook).
     *
     * @return list<string>
     */
    public function liveIdsForTenancy(string $tenancyId): array
    {
        return array_map(
            static fn (array $r): string => (string) $r['id'],
            $this->db->fetchAll(
                'SELECT id FROM households WHERE tenancy_id = ? AND status IN (\'pending_verification\', \'active\') ORDER BY id',
                [$tenancyId],
            ),
        );
    }

    /**
     * Households still pending or active whose tenancy is no longer current for their head
     * (ended, terminated or rejected, or now held by someone else): the daily job's work.
     *
     * @return list<string>
     */
    public function liveIdsWithEndedTenancy(): array
    {
        return array_map(
            static fn (array $r): string => (string) $r['id'],
            $this->db->fetchAll(
                'SELECT h.id FROM households h JOIN tenancies t ON t.id = h.tenancy_id
                  WHERE h.status IN (\'pending_verification\', \'active\')
                    AND (t.status NOT IN (\'active\', \'disputed\') OR t.tenant_profile_id IS NULL
                         OR t.tenant_profile_id <> h.head_tenant_profile_id)
                  ORDER BY h.id',
            ),
        );
    }

    /**
     * Households waiting for verification, oldest first, with the head's encrypted name and
     * reference, the tenancy reference and the number of active members.
     *
     * @return list<array<string, mixed>>
     */
    public function pendingQueue(int $limit, int $offset): array
    {
        return $this->db->fetchAll(
            'SELECT h.id, h.reference, h.status, h.created_at, tp.full_name_encrypted AS head_name_encrypted,
                    tp.tvms_reference AS head_tvms_reference, t.reference AS tenancy_reference, p.city,
                    (SELECT COUNT(*) FROM household_members m WHERE m.household_id = h.id AND m.status = \'active\') AS active_members
               FROM households h
               JOIN tenant_profiles tp ON tp.id = h.head_tenant_profile_id
               JOIN tenancies t ON t.id = h.tenancy_id
               JOIN properties p ON p.id = t.property_id
              WHERE h.status = \'pending_verification\'
              ORDER BY h.created_at, h.id
              LIMIT ? OFFSET ?',
            [$limit, $offset],
        );
    }

    /**
     * Recently changed households that are not pending (the admin's "recent" list).
     *
     * @return list<array<string, mixed>>
     */
    public function recent(int $limit): array
    {
        return $this->db->fetchAll(
            'SELECT h.id, h.reference, h.status, h.updated_at, h.verified_at, tp.full_name_encrypted AS head_name_encrypted,
                    t.reference AS tenancy_reference, p.city,
                    (SELECT COUNT(*) FROM household_members m WHERE m.household_id = h.id AND m.status = \'active\') AS active_members
               FROM households h
               JOIN tenant_profiles tp ON tp.id = h.head_tenant_profile_id
               JOIN tenancies t ON t.id = h.tenancy_id
               JOIN properties p ON p.id = t.property_id
              WHERE h.status <> \'pending_verification\'
              ORDER BY h.updated_at DESC, h.id
              LIMIT ?',
            [$limit],
        );
    }

    /**
     * Number of households per status.
     *
     * @return array<string, int>
     */
    public function countByStatus(): array
    {
        $counts = array_fill_keys([...self::OPEN_STATUSES, 'dissolved'], 0);
        foreach ($this->db->fetchAll('SELECT status, COUNT(*) AS n FROM households GROUP BY status') as $row) {
            $counts[(string) $row['status']] = (int) $row['n'];
        }

        return $counts;
    }

    // ------------------------------------------------------------------ members

    /**
     * Members of a household (every status, or only $status), the head first, then by registration.
     *
     * @return list<array<string, mixed>>
     */
    public function members(string $householdId, ?string $status = null): array
    {
        return $this->db->fetchAll(
            'SELECT m.*, hp.tenant_profile_id AS person_profile_id, du.display_name AS delisted_by_name
               FROM household_members m
               LEFT JOIN household_persons hp ON hp.id = m.household_person_id
               LEFT JOIN users du ON du.id = m.delisted_by
              WHERE m.household_id = ? AND (? IS NULL OR m.status = ?)
              ORDER BY CASE WHEN m.relationship = \'head_of_household\' THEN 0 ELSE 1 END, m.registered_at, m.id',
            [$householdId, $status, $status],
        );
    }

    /**
     * A membership, locked (delisting).
     *
     * @return array<string, mixed>|null
     */
    public function findMemberForUpdate(string $memberId): ?array
    {
        return $this->db->fetchOne('SELECT * FROM household_members WHERE id = ? FOR UPDATE', [$memberId]);
    }

    /**
     * @param array<string, mixed> $row
     */
    public function insertMember(array $row): void
    {
        $this->db->insert('household_members', $row);
    }

    /**
     * End an active membership (delisted or transferred), keeping the row as history.
     */
    public function endMember(string $memberId, string $status, ?string $by, string $role, ?string $reasonEncrypted): int
    {
        return $this->db->run(
            'UPDATE household_members
                SET status = ?, delisted_at = GREATEST(NOW(), registered_at), delisted_by = ?, delisted_by_role = ?,
                    delisting_reason_encrypted = ?
              WHERE id = ? AND status = \'active\'',
            [$status, $by, $role, $reasonEncrypted, $memberId],
        )->rowCount();
    }

    /**
     * Active members of a relationship (the one-spouse rule), counted under the household lock.
     */
    public function countActive(string $householdId, ?string $relationship = null): int
    {
        return (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM household_members WHERE household_id = ? AND status = \'active\' AND (? IS NULL OR relationship = ?)',
            [$householdId, $relationship, $relationship],
        );
    }

    /**
     * Every membership an identity has ever had (newest first), with its household, the
     * tenancy, the head's encrypted name and who delisted it: the admin's person history.
     *
     * @return list<array<string, mixed>>
     */
    public function historyByIdentity(string $identityHash): array
    {
        return $this->db->fetchAll(
            'SELECT m.id, m.household_id, m.relationship, m.dependent_role, m.status, m.registered_at, m.delisted_at,
                    m.delisted_by_role, m.delisting_reason_encrypted, m.full_name_encrypted, m.identity_kind,
                    m.identity_number_encrypted, du.display_name AS delisted_by_name,
                    h.reference AS household_reference, h.status AS household_status,
                    tp.full_name_encrypted AS head_name_encrypted, t.reference AS tenancy_reference, p.city
               FROM household_members m
               JOIN households h ON h.id = m.household_id
               JOIN tenant_profiles tp ON tp.id = h.head_tenant_profile_id
               JOIN tenancies t ON t.id = h.tenancy_id
               JOIN properties p ON p.id = t.property_id
               LEFT JOIN users du ON du.id = m.delisted_by
              WHERE m.identity_hash = ?
              ORDER BY CASE WHEN m.status = \'active\' THEN 0 ELSE 1 END, m.registered_at DESC, m.id',
            [$identityHash],
        );
    }

    /**
     * The active membership of a tenant account in a household it does not head (the member's
     * limited view): linked directly, or through a household_persons row the account was matched to.
     *
     * @return array<string, mixed>|null
     */
    public function activeMembershipOfProfile(string $tenantProfileId): ?array
    {
        return $this->db->fetchOne(
            'SELECT m.id, m.relationship, m.dependent_role, m.status, m.registered_at, m.household_id,
                    h.reference AS household_reference, h.status AS household_status, h.verified_at,
                    tp.full_name_encrypted AS head_name_encrypted, tp.user_id AS head_user_id, p.city
               FROM household_members m
               LEFT JOIN household_persons hp ON hp.id = m.household_person_id
               JOIN households h ON h.id = m.household_id
               JOIN tenant_profiles tp ON tp.id = h.head_tenant_profile_id
               JOIN tenancies t ON t.id = h.tenancy_id
               JOIN properties p ON p.id = t.property_id
              WHERE m.status = \'active\' AND m.relationship <> \'head_of_household\'
                AND (m.tenant_profile_id = ? OR hp.tenant_profile_id = ?)
              ORDER BY m.registered_at DESC
              LIMIT 1',
            [$tenantProfileId, $tenantProfileId],
        );
    }

    // ------------------------------------------------------------------ one active household per identity (plan §1 A4)

    /**
     * Reserve an identity for an active membership. False when the identity is already active in
     * a household (the primary key refuses it): the database-level half of TC37.
     */
    public function reserveIdentity(string $identityHash, string $householdId, string $memberId): bool
    {
        try {
            $this->db->insert('household_active_identities', [
                'identity_hash' => $identityHash,
                'household_id' => $householdId,
                'member_id' => $memberId,
            ]);
        } catch (\PDOException $e) {
            if (($e->errorInfo[1] ?? null) === 1062) {
                return false;
            }
            throw $e;
        }

        return true;
    }

    /**
     * Whether an identity is active in any household (the application-level half of TC37).
     */
    public function identityIsActive(string $identityHash): bool
    {
        return $this->db->fetchValue('SELECT 1 FROM household_active_identities WHERE identity_hash = ?', [$identityHash]) !== null;
    }

    /**
     * The household an identity is active in, or null (admin search only; never shown to a head).
     */
    public function activeHouseholdIdOf(string $identityHash): ?string
    {
        $id = $this->db->fetchValue('SELECT household_id FROM household_active_identities WHERE identity_hash = ?', [$identityHash]);

        return $id === null ? null : (string) $id;
    }

    /**
     * Free the identity of a membership that ended.
     */
    public function releaseIdentity(string $memberId): void
    {
        $this->db->run('DELETE FROM household_active_identities WHERE member_id = ?', [$memberId]);
    }

    // ------------------------------------------------------------------ people without an account

    /**
     * @return array<string, mixed>|null
     */
    public function findPersonByHash(string $idHash): ?array
    {
        return $this->db->fetchOne('SELECT * FROM household_persons WHERE id_hash = ? FOR UPDATE', [$idHash]);
    }

    /**
     * @param array<string, mixed> $row
     */
    public function insertPerson(array $row): void
    {
        $this->db->insert('household_persons', $row);
    }

    /**
     * @param array<string, mixed> $changes
     */
    public function updatePerson(string $id, array $changes): void
    {
        $this->db->updateById('household_persons', $id, $changes);
    }

    /**
     * Link people registered by identity number to a tenant account whose identity was checked
     * with that number (so the account sees its limited membership view).
     */
    public function linkPersonsToProfile(string $idHash, string $tenantProfileId): int
    {
        return $this->db->run(
            'UPDATE household_persons SET tenant_profile_id = ? WHERE id_hash = ? AND tenant_profile_id IS NULL',
            [$tenantProfileId, $idHash],
        )->rowCount();
    }

    /**
     * Members registered in a verified household after its verification (plan §1 A10: the
     * administrator is told), newest first: references, relationships and dates only.
     *
     * @return list<array<string, mixed>>
     */
    public function additionsAfterVerification(int $limit): array
    {
        return $this->db->fetchAll(
            'SELECT m.id, m.relationship, m.dependent_role, m.registered_at, m.status, h.id AS household_id,
                    h.reference AS household_reference
               FROM household_members m JOIN households h ON h.id = m.household_id
              WHERE h.verified_at IS NOT NULL AND m.registered_at > h.verified_at AND m.relationship <> \'head_of_household\'
              ORDER BY m.registered_at DESC, m.id
              LIMIT ?',
            [$limit],
        );
    }

    // ------------------------------------------------------------------ attempts (audit trail)

    /**
     * Refused duplicate registrations in the last $days days (the admin queue's figure).
     */
    public function recentDuplicateAttemptCount(int $days): int
    {
        return (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM audit_logs WHERE action = \'household.member.duplicate_attempt\'
                AND created_at >= NOW() - INTERVAL ? DAY',
            [$days],
        );
    }

    /**
     * Refused duplicate registrations recorded against a household or an identity digest
     * (household.member.duplicate_attempt), newest first: ids, dates and outcomes only.
     *
     * @return list<array<string, mixed>>
     */
    public function duplicateAttempts(?string $householdId, ?string $queryDigest, int $limit = 20): array
    {
        return $this->db->fetchAll(
            'SELECT a.created_at, a.subject_id, a.actor_role, h.reference AS household_reference
               FROM audit_logs a
               LEFT JOIN households h ON h.id = a.subject_id
              WHERE a.action = \'household.member.duplicate_attempt\'
                AND ((? IS NOT NULL AND a.subject_id = ?) OR (? IS NOT NULL AND a.query_digest = ?))
              ORDER BY a.created_at DESC
              LIMIT ?',
            [$householdId, $householdId, $queryDigest, $queryDigest, $limit],
        );
    }
}
