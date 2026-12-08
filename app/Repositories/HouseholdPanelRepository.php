<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * Read-only queries behind the household panel (HouseholdPanelService; new-upgrade/LOOKUPS-NOTES.md "Household panel"):
 * which household a person belongs to now, where it is registered and who is in it. Encrypted columns are returned
 * as stored; the service decides, per role, which of them is decrypted for a screen.
 */
final class HouseholdPanelRepository
{
    /**
     * A household with its head, the tenancy it is registered in (reference, status, landlord institution) and that
     * tenancy's property (address, city, locality, unit).
     */
    private const HOUSEHOLD = 'SELECT h.id, h.reference, h.status, h.verified_at, h.created_at, h.suspended_at, h.suspension_reason,
                h.dissolved_at, h.tenancy_id, h.head_tenant_profile_id, tp.user_id AS head_user_id,
                tp.full_name_encrypted AS head_name_encrypted, tp.tvms_reference AS head_tvms_reference,
                t.reference AS tenancy_reference, t.status AS tenancy_status, t.landlord_institution_id,
                p.address_encrypted, p.city, p.locality, un.label AS unit_label
           FROM households h
           JOIN tenant_profiles tp ON tp.id = h.head_tenant_profile_id
           JOIN tenancies t ON t.id = h.tenancy_id
           JOIN properties p ON p.id = t.property_id
           LEFT JOIN units un ON un.id = t.unit_id';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $householdId): ?array
    {
        return $this->db->fetchOne(self::HOUSEHOLD . ' WHERE h.id = ?', [$householdId]);
    }

    /**
     * The household a person heads in one tenancy: an open one first (pending, active, suspended), else the newest
     * dissolved one (the history of who lived there).
     *
     * @return array<string, mixed>|null
     */
    public function headedInTenancy(string $tenantProfileId, string $tenancyId, bool $openOnly): ?array
    {
        return $this->db->fetchOne(
            self::HOUSEHOLD . ' WHERE h.head_tenant_profile_id = ? AND h.tenancy_id = ? AND (? = 0 OR h.status <> \'dissolved\')
              ORDER BY CASE WHEN h.status = \'dissolved\' THEN 1 ELSE 0 END, h.created_at DESC, h.id
              LIMIT 1',
            [$tenantProfileId, $tenancyId, $openOnly ? 1 : 0],
        );
    }

    /**
     * The open household a person heads, wherever it is registered (one per head).
     *
     * @return array<string, mixed>|null
     */
    public function openHeadedBy(string $tenantProfileId): ?array
    {
        return $this->db->fetchOne(
            self::HOUSEHOLD . ' WHERE h.head_tenant_profile_id = ? AND h.status <> \'dissolved\' ORDER BY h.created_at DESC, h.id LIMIT 1',
            [$tenantProfileId],
        );
    }

    /**
     * The open household a tenant account is an ACTIVE member of without heading it (linked directly, or through a
     * household_persons row matched to the account), with that membership's id.
     *
     * @return array<string, mixed>|null
     */
    public function openMembershipOf(string $tenantProfileId): ?array
    {
        return $this->db->fetchOne(
            str_replace('SELECT h.id,', 'SELECT m.id AS membership_id, h.id,', self::HOUSEHOLD)
            . ' JOIN household_members m ON m.household_id = h.id
                LEFT JOIN household_persons hp ON hp.id = m.household_person_id
              WHERE m.status = \'active\' AND m.relationship <> \'head_of_household\' AND h.status <> \'dissolved\'
                AND (m.tenant_profile_id = ? OR hp.tenant_profile_id = ?)
              ORDER BY m.registered_at DESC, m.id
              LIMIT 1',
            [$tenantProfileId, $tenantProfileId],
        );
    }

    /**
     * The household an identity (lookup hash) is active in now, or null.
     */
    public function activeHouseholdIdOfIdentity(string $identityHash): ?string
    {
        $id = $this->db->fetchValue('SELECT household_id FROM household_active_identities WHERE identity_hash = ?', [$identityHash]);

        return $id === null ? null : (string) $id;
    }

    /**
     * Every membership of a household (current and former), the head first, then by registration.
     *
     * @return list<array<string, mixed>>
     */
    public function members(string $householdId): array
    {
        return $this->db->fetchAll(
            'SELECT m.id, m.person_type, m.tenant_profile_id, hp.tenant_profile_id AS person_profile_id, m.relationship,
                    m.dependent_role, m.full_name_encrypted, m.date_of_birth_encrypted, m.identity_kind,
                    m.identity_number_encrypted, m.status, m.registered_at, m.delisted_at, m.delisted_by_role,
                    m.delisting_reason_encrypted, du.display_name AS delisted_by_name
               FROM household_members m
               LEFT JOIN household_persons hp ON hp.id = m.household_person_id
               LEFT JOIN users du ON du.id = m.delisted_by
              WHERE m.household_id = ?
              ORDER BY CASE WHEN m.status = \'active\' THEN 0 ELSE 1 END,
                       CASE WHEN m.relationship = \'head_of_household\' THEN 0 ELSE 1 END, m.registered_at, m.id',
            [$householdId],
        );
    }

    /**
     * The household's best proof of residence: a live one (not archived, still within its dates) with the latest end,
     * else the newest one. Null when none was ever generated.
     *
     * @return array<string, mixed>|null
     */
    public function bestProof(string $householdId): ?array
    {
        return $this->db->fetchOne(
            'SELECT id, reference, valid_from, valid_to, status, archived_at, issued_at, member_count
               FROM household_por
              WHERE household_id = ?
              ORDER BY CASE WHEN status <> \'archived\' AND valid_to >= CURDATE() THEN 0 ELSE 1 END, valid_to DESC, issued_at DESC
              LIMIT 1',
            [$householdId],
        );
    }
}
