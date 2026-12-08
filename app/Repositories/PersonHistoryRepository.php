<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * Read-only residence history of one person, for the stakeholder lookups (new-upgrade/LOOKUPS-PLAN.md): confirmed
 * tenancies, household memberships (and a household's members), certificates and household proofs of residence.
 *
 * Only the lookup services call this, after their gate passed; each decides which of these columns reaches a
 * screen (a verifier sees cities, never addresses or names; ZRP sees what the approved scope allows; the
 * administrator sees all). Encrypted columns are returned as stored.
 */
final class PersonHistoryRepository
{
    /** Tenancies the tenant confirmed at some point: evidence of residence (as InvestigativeSubjectDataRepository). */
    private const RESIDENCE_STATUSES = '(\'active\', \'ended\', \'terminated\', \'disputed\')';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * A tenant profile with its account status (any trust tier; callers apply their own rule).
     *
     * @return array<string, mixed>|null
     */
    public function profile(string $profileId): ?array
    {
        return $this->db->fetchOne(
            'SELECT p.*, u.status AS account_status FROM tenant_profiles p JOIN users u ON u.id = p.user_id WHERE p.id = ?',
            [$profileId],
        );
    }

    /**
     * Whether a profile counts as a POTVMS record of a person for third parties: identity checked, account active.
     */
    public function isCheckedAndActive(string $profileId): bool
    {
        return $this->db->fetchValue(
            'SELECT 1 FROM tenant_profiles p JOIN users u ON u.id = p.user_id
              WHERE p.id = ? AND p.trust_tier <> \'pending\' AND u.status = \'active\'',
            [$profileId],
        ) !== null;
    }

    /**
     * Profile ids holding a national ID or passport lookup hash (any trust tier: the administrator's registry view).
     */
    public function profileIdByIdentityHash(string $column, string $hash): ?string
    {
        $sql = $column === 'passport_hash'
            ? 'SELECT id FROM tenant_profiles WHERE passport_hash = ?'
            : 'SELECT id FROM tenant_profiles WHERE national_id_hash = ?';
        $id = $this->db->fetchValue($sql, [$hash]);

        return $id === null ? null : (string) $id;
    }

    /**
     * Every confirmed tenancy of a profile, newest first, with its place, landlord institution, whether a
     * certificate was ever issued for it and whether it was ever disputed. An active tenancy that has not started
     * is reported as `upcoming`.
     *
     * @return list<array<string, mixed>>
     */
    public function tenancies(string $profileId): array
    {
        return $this->db->fetchAll(
            'SELECT t.id, t.reference, t.start_date, t.end_date, t.moved_out_on, DATE(t.ended_at) AS ended_on, t.status AS stored_status,
                    CASE WHEN t.status = \'active\' AND t.start_date > CURDATE() THEN \'upcoming\' ELSE t.status END AS status,
                    p.id AS property_id, p.stand_number, p.address_encrypted, p.city, p.locality, un.label AS unit_label,
                    li.name AS landlord_name, li.type AS landlord_type,
                    EXISTS (SELECT 1 FROM certificates c WHERE c.tenancy_id = t.id) AS has_certificate,
                    (t.status = \'disputed\' OR EXISTS (SELECT 1 FROM tenancy_status_history h
                        WHERE h.tenancy_id = t.id AND h.to_status = \'disputed\')) AS ever_disputed
               FROM tenancies t
               JOIN properties p ON p.id = t.property_id
               LEFT JOIN units un ON un.id = t.unit_id
               JOIN institutions li ON li.id = t.landlord_institution_id
              WHERE t.tenant_profile_id = ? AND t.status IN ' . self::RESIDENCE_STATUSES . '
              ORDER BY t.start_date DESC, t.created_at DESC',
            [$profileId],
        );
    }

    /**
     * Every household membership of a person, newest first: linked to the profile directly, through a
     * household_persons row matched to it, or by identity hash (a membership registered before the account).
     *
     * @param list<string> $identityHashes the person's identity lookup hashes (may be empty)
     * @return list<array<string, mixed>>
     */
    public function memberships(?string $profileId, array $identityHashes): array
    {
        $conditions = [];
        $params = [];
        if ($profileId !== null) {
            $conditions[] = 'm.tenant_profile_id = ?';
            $conditions[] = 'hp.tenant_profile_id = ?';
            $params[] = $profileId;
            $params[] = $profileId;
        }
        if ($identityHashes !== []) {
            $conditions[] = 'm.identity_hash IN (' . Database::placeholders($identityHashes) . ')';
            array_push($params, ...$identityHashes);
        }
        if ($conditions === []) {
            return [];
        }

        return $this->db->fetchAll(
            'SELECT m.id, m.household_id, m.relationship, m.dependent_role, m.status, m.registered_at, m.delisted_at,
                    m.delisted_by_role, m.full_name_encrypted,
                    h.reference AS household_reference, h.status AS household_status, h.verified_at, h.dissolved_at,
                    tp.full_name_encrypted AS head_name_encrypted, t.reference AS tenancy_reference,
                    p.address_encrypted, p.city, p.locality, un.label AS unit_label
               FROM household_members m
               LEFT JOIN household_persons hp ON hp.id = m.household_person_id
               JOIN households h ON h.id = m.household_id
               JOIN tenant_profiles tp ON tp.id = h.head_tenant_profile_id
               JOIN tenancies t ON t.id = h.tenancy_id
               JOIN properties p ON p.id = t.property_id
               LEFT JOIN units un ON un.id = t.unit_id
              WHERE ' . implode(' OR ', $conditions) . '
              ORDER BY m.registered_at DESC, m.id',
            $params,
        );
    }

    /**
     * Households registered in a tenancy (every status), newest first: the landlord's view of who lives there.
     *
     * @return list<array<string, mixed>>
     */
    public function householdsOfTenancy(string $tenancyId): array
    {
        return $this->db->fetchAll(
            'SELECT h.id, h.reference, h.status, h.verified_at, h.dissolved_at, h.created_at, h.suspension_reason
               FROM households h
              WHERE h.tenancy_id = ?
              ORDER BY h.created_at DESC, h.id',
            [$tenancyId],
        );
    }

    /**
     * The members of a household, every status, the head first.
     *
     * @return list<array<string, mixed>>
     */
    public function householdMembers(string $householdId): array
    {
        return $this->db->fetchAll(
            'SELECT m.id, m.relationship, m.dependent_role, m.status, m.registered_at, m.delisted_at, m.full_name_encrypted
               FROM household_members m
              WHERE m.household_id = ?
              ORDER BY CASE WHEN m.relationship = \'head_of_household\' THEN 0 ELSE 1 END, m.registered_at, m.id',
            [$householdId],
        );
    }

    /**
     * Certificates of a profile, newest first, with their live status.
     *
     * @return list<array<string, mixed>>
     */
    public function certificates(string $profileId): array
    {
        return $this->db->fetchAll(
            'SELECT c.reference, c.issued_at, c.expires_at, c.revoked_at, c.revoked_reason, c.certified_city,
                    CASE WHEN c.status = \'valid\' AND c.expires_at <= NOW() THEN \'expired\' ELSE c.status END AS live_status,
                    t.reference AS tenancy_reference
               FROM certificates c JOIN tenancies t ON t.id = c.tenancy_id
              WHERE c.tenant_profile_id = ?
              ORDER BY c.issued_at DESC',
            [$profileId],
        );
    }

    /**
     * Household proofs of residence of the given households, newest first. `live` is valid only while the proof is
     * not archived and today is within its dates.
     *
     * @param list<string> $householdIds
     * @return list<array<string, mixed>>
     */
    public function householdProofs(array $householdIds): array
    {
        if ($householdIds === []) {
            return [];
        }

        return $this->db->fetchAll(
            'SELECT por.reference, por.valid_from, por.valid_to, por.status, por.issued_at, por.member_count,
                    h.reference AS household_reference,
                    CASE WHEN por.status <> \'archived\' AND por.valid_to >= CURDATE() THEN \'valid\' ELSE \'expired\' END AS live
               FROM household_por por JOIN households h ON h.id = por.household_id
              WHERE por.household_id IN (' . Database::placeholders($householdIds) . ')
              ORDER BY por.issued_at DESC',
            $householdIds,
        );
    }

    /**
     * Number of active members of the VERIFIED household the profile is an active member of now (head or not), or
     * null when there is none.
     */
    public function currentHouseholdSize(string $profileId): ?int
    {
        $value = $this->db->fetchValue(
            'SELECT (SELECT COUNT(*) FROM household_members x WHERE x.household_id = h.id AND x.status = \'active\')
               FROM household_members m
               LEFT JOIN household_persons hp ON hp.id = m.household_person_id
               JOIN households h ON h.id = m.household_id
              WHERE (m.tenant_profile_id = ? OR hp.tenant_profile_id = ?) AND m.status = \'active\' AND h.status = \'active\'
              LIMIT 1',
            [$profileId, $profileId],
        );

        return $value === null ? null : (int) $value;
    }

    /**
     * The latest expiry of the profile's certificates that are valid now, or null.
     */
    public function validCertificateUntil(string $profileId): ?string
    {
        $value = $this->db->fetchValue(
            'SELECT MAX(expires_at) FROM certificates WHERE tenant_profile_id = ? AND status = \'valid\' AND expires_at > NOW()',
            [$profileId],
        );

        return $value === null ? null : (string) $value;
    }
}
