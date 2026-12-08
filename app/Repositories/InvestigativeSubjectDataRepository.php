<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * Read-only access to the residence data an approved investigative grant may disclose
 * (§5.9): identity summary, current residence and tenancy history of a tenant profile, plus
 * resolving an officer-supplied identifier hash to a profile. Owned by the ZRP module.
 *
 * Only the ZRP services call this, and only after the grant, scope and subject checks.
 * Encrypted columns are returned as stored.
 */
final class InvestigativeSubjectDataRepository
{
    /** Tenancies that were confirmed by the tenant at some point, i.e. evidence of residence. */
    private const RESIDENCE_STATUSES = '(\'active\', \'ended\', \'terminated\', \'disputed\')';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Tenant profile id for a national ID lookup hash (Hasher::KIND_NATIONAL_ID), or null.
     *
     * Only a profile whose identity a platform administrator has checked (trust tier above
     * 'pending') on an active account counts as a POTVMS record of that person. An unchecked
     * self-registration may have typed someone else's number: treating it as the subject would
     * show the officer the registrant's typed name and later send the §5.9 access notice to the
     * registrant instead of the real person — and tell the registrant the number was free when
     * they registered it (registration oracle, RegistrationService). It is "no POTVMS record"
     * until checked; subjects are re-resolved when viewed, so it appears once checked.
     */
    public function profileIdByNationalIdHash(string $hash): ?string
    {
        return $this->checkedProfileId('national_id_hash', $hash);
    }

    /**
     * Tenant profile id for a passport lookup hash (Hasher::KIND_PASSPORT), or null. Same rule
     * as profileIdByNationalIdHash(): identity-checked profiles on active accounts only.
     */
    public function profileIdByPassportHash(string $hash): ?string
    {
        return $this->checkedProfileId('passport_hash', $hash);
    }

    /**
     * @param 'national_id_hash'|'passport_hash' $column
     */
    private function checkedProfileId(string $column, string $hash): ?string
    {
        $sql = $column === 'passport_hash'
            ? "SELECT p.id FROM tenant_profiles p JOIN users u ON u.id = p.user_id
                WHERE p.passport_hash = ? AND p.trust_tier <> 'pending' AND u.status = 'active'"
            : "SELECT p.id FROM tenant_profiles p JOIN users u ON u.id = p.user_id
                WHERE p.national_id_hash = ? AND p.trust_tier <> 'pending' AND u.status = 'active'";
        $id = $this->db->fetchValue($sql, [$hash]);

        return $id === null ? null : (string) $id;
    }

    /**
     * identity_summary scope: name (encrypted), POTVMS reference and trust tier.
     *
     * @return array<string, mixed>|null
     */
    public function identity(string $profileId): ?array
    {
        return $this->db->fetchOne(
            'SELECT id, full_name_encrypted, tvms_reference, trust_tier FROM tenant_profiles WHERE id = ?',
            [$profileId],
        );
    }

    /**
     * current_residence scope: the profile's active tenancy that is in force today (started
     * on or before today and not past its end date), with its property and unit. An active
     * tenancy that has not started yet is not a current residence; it appears only in the
     * tenancy history, as `upcoming`.
     *
     * @return array<string, mixed>|null
     */
    public function currentResidence(string $profileId): ?array
    {
        return $this->db->fetchOne(
            'SELECT t.start_date, t.end_date, p.address_encrypted, p.city, p.locality, un.label AS unit_label
               FROM tenancies t
               JOIN properties p ON p.id = t.property_id
               LEFT JOIN units un ON un.id = t.unit_id
              WHERE t.tenant_profile_id = ? AND t.status = \'active\'
                AND t.start_date <= CURDATE() AND (t.end_date IS NULL OR t.end_date >= CURDATE())
              ORDER BY t.start_date DESC, t.created_at DESC
              LIMIT 1',
            [$profileId],
        );
    }

    /**
     * tenancy_history scope: every tenancy the tenant confirmed, newest first, with the landlord institution that
     * created it (new-upgrade/LOOKUPS-PLAN.md: the full residence timeline). Unconfirmed
     * invitations (draft, awaiting confirmation, rejected) are not evidence of residence and
     * are excluded. An active tenancy that has not started yet is reported with the status
     * `upcoming`, so it is never read as the place the tenant lives now.
     *
     * @return list<array<string, mixed>>
     */
    public function tenancyHistory(string $profileId): array
    {
        return $this->db->fetchAll(
            'SELECT t.start_date, t.end_date, t.moved_out_on, DATE(t.ended_at) AS ended_on, li.name AS landlord_name,
                    CASE WHEN t.status = \'active\' AND t.start_date > CURDATE() THEN \'upcoming\' ELSE t.status END AS status,
                    p.address_encrypted, p.city, p.locality, un.label AS unit_label
               FROM tenancies t
               JOIN properties p ON p.id = t.property_id
               LEFT JOIN units un ON un.id = t.unit_id
               JOIN institutions li ON li.id = t.landlord_institution_id
              WHERE t.tenant_profile_id = ? AND t.status IN ' . self::RESIDENCE_STATUSES . '
              ORDER BY t.start_date DESC, t.created_at DESC',
            [$profileId],
        );
    }
}
