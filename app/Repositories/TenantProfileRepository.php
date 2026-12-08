<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * tenant_profiles (and identity_change_requests). Owned by the Accounts & Identity module.
 * Encrypted columns are returned as stored; services decrypt only what a view needs.
 */
final class TenantProfileRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM tenant_profiles WHERE id = ?', [$id]);
    }

    /**
     * Locking read for status changes inside a transaction.
     *
     * @return array<string, mixed>|null
     */
    public function findForUpdate(string $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM tenant_profiles WHERE id = ? FOR UPDATE', [$id]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByUserId(string $userId): ?array
    {
        return $this->db->fetchOne('SELECT * FROM tenant_profiles WHERE user_id = ?', [$userId]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByReference(string $tvmsReference): ?array
    {
        return $this->db->fetchOne('SELECT * FROM tenant_profiles WHERE tvms_reference = ?', [strtoupper(trim($tvmsReference))]);
    }

    public function updateTrustTier(string $id, string $tier): void
    {
        $this->db->run('UPDATE tenant_profiles SET trust_tier = ? WHERE id = ?', [$tier, $id]);
    }

    /**
     * Whether the tenant has at least one active (two-sided confirmed) tenancy.
     */
    public function hasActiveTenancy(string $id): bool
    {
        return $this->db->fetchValue(
            'SELECT 1 FROM tenancies WHERE tenant_profile_id = ? AND status = \'active\' LIMIT 1',
            [$id],
        ) !== null;
    }

    /**
     * @param array<string, mixed> $row
     */
    public function insert(array $row): void
    {
        $this->db->insert('tenant_profiles', $row);
    }

    /**
     * Whether a national ID hash already belongs to a profile (other than $exceptId).
     */
    public function nationalIdHashTaken(string $hash, ?string $exceptId = null): bool
    {
        return $this->db->fetchValue(
            'SELECT 1 FROM tenant_profiles WHERE national_id_hash = ? AND (? IS NULL OR id <> ?)',
            [$hash, $exceptId, $exceptId],
        ) !== null;
    }

    /**
     * Whether a passport hash already belongs to a profile (other than $exceptId).
     */
    public function passportHashTaken(string $hash, ?string $exceptId = null): bool
    {
        return $this->db->fetchValue(
            'SELECT 1 FROM tenant_profiles WHERE passport_hash = ? AND (? IS NULL OR id <> ?)',
            [$hash, $exceptId, $exceptId],
        ) !== null;
    }

    /**
     * Whether a TVMS reference is already taken.
     */
    public function referenceExists(string $tvmsReference): bool
    {
        return $this->db->fetchValue('SELECT 1 FROM tenant_profiles WHERE tvms_reference = ?', [$tvmsReference]) !== null;
    }

    /**
     * Profiles awaiting an identity check (encrypted columns as stored): open identity conflicts
     * first, then oldest registration first. Self-registrations that have not confirmed their
     * email address yet are left out (nobody has shown they own the account; the purge job
     * deletes them if they never do).
     *
     * @return list<array<string, mixed>>
     */
    public function pendingIdentityQueue(int $limit, int $offset): array
    {
        return $this->db->fetchAll(
            'SELECT p.id, p.tvms_reference, p.full_name_encrypted, p.national_id_encrypted, p.passport_encrypted,
                    p.identity_review_note, p.identity_reviewed_at, p.identity_conflict_status, p.created_at,
                    (SELECT COUNT(*) FROM documents d WHERE d.owner_type = \'tenant_profile\' AND d.owner_id = p.id) AS document_count
               FROM tenant_profiles p JOIN users u ON u.id = p.user_id
              WHERE p.trust_tier = \'pending\'
                AND NOT (u.status = \'pending\' AND u.email_verified_at IS NULL)
              ORDER BY CASE WHEN p.identity_conflict_status = \'open\' THEN 0 ELSE 1 END, p.created_at, p.id
              LIMIT ? OFFSET ?',
            [$limit, $offset],
        );
    }

    /**
     * Number of profiles waiting for an identity check (unconfirmed self-registrations excluded,
     * as in pendingIdentityQueue()).
     */
    public function countPendingIdentity(): int
    {
        return (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM tenant_profiles p JOIN users u ON u.id = p.user_id
              WHERE p.trust_tier = \'pending\' AND NOT (u.status = \'pending\' AND u.email_verified_at IS NULL)',
        );
    }

    /**
     * Number of open identity conflicts in the queue (unconfirmed self-registrations excluded).
     */
    public function countOpenConflicts(): int
    {
        return (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM tenant_profiles p JOIN users u ON u.id = p.user_id
              WHERE p.identity_conflict_status = \'open\' AND NOT (u.status = \'pending\' AND u.email_verified_at IS NULL)',
        );
    }

    /**
     * Profile joined with its account's sign-in identifier and status (identity review page).
     *
     * @return array<string, mixed>|null
     */
    public function findWithAccount(string $id): ?array
    {
        return $this->db->fetchOne(
            'SELECT p.*, u.identifier, u.display_name, u.status AS account_status, u.created_at AS account_created_at,
                    u.email_verified_at AS account_email_verified_at, u.created_by AS account_created_by
               FROM tenant_profiles p JOIN users u ON u.id = p.user_id WHERE p.id = ?',
            [$id],
        );
    }

    /**
     * Identity documents the tenant uploaded (documents owned by the tenant profile).
     *
     * @return list<array<string, mixed>>
     */
    public function identityDocuments(string $id): array
    {
        return $this->db->fetchAll(
            'SELECT id, document_type, original_name, mime_type, size_bytes, created_at
               FROM documents WHERE owner_type = \'tenant_profile\' AND owner_id = ?
              ORDER BY created_at DESC',
            [$id],
        );
    }

    /**
     * Record a successful identity check (pending → identity_checked or tenancy_confirmed).
     */
    public function markIdentityChecked(string $id, string $tier, string $checkedBy): void
    {
        $this->db->run(
            'UPDATE tenant_profiles
                SET trust_tier = ?, identity_checked_by = ?, identity_checked_at = NOW(),
                    identity_review_note = NULL, identity_reviewed_at = NOW()
              WHERE id = ?',
            [$tier, $checkedBy, $id],
        );
    }

    /**
     * Record an identity review that did not pass; the profile stays pending.
     */
    public function recordReviewNote(string $id, string $note): void
    {
        $this->db->run(
            'UPDATE tenant_profiles SET identity_review_note = ?, identity_reviewed_at = NOW() WHERE id = ?',
            [$note, $id],
        );
    }

    /**
     * The profile holding an identity number hash (in national_id_hash / passport_hash; any
     * account status, verified or not), joined with its account's sign-in identifier and status.
     * $idType is 'national_id' or 'passport'.
     *
     * @return array<string, mixed>|null
     */
    public function findHolderOfIdentity(string $idType, string $hash): ?array
    {
        $sql = $idType === 'passport'
            ? 'SELECT p.id, p.user_id, p.tvms_reference, p.trust_tier, p.created_at, u.identifier, u.status AS account_status,
                      u.email_verified_at AS account_email_verified_at, u.created_at AS account_created_at
                 FROM tenant_profiles p JOIN users u ON u.id = p.user_id WHERE p.passport_hash = ?'
            : 'SELECT p.id, p.user_id, p.tvms_reference, p.trust_tier, p.created_at, u.identifier, u.status AS account_status,
                      u.email_verified_at AS account_email_verified_at, u.created_at AS account_created_at
                 FROM tenant_profiles p JOIN users u ON u.id = p.user_id WHERE p.national_id_hash = ?';

        return $this->db->fetchOne($sql, [$hash]);
    }

    /**
     * The oldest OPEN identity conflict claiming this number (registration: a number nobody
     * holds any more but somebody still claims is not free either), with its account's sign-in
     * identifier and status.
     *
     * @return array<string, mixed>|null
     */
    public function findOpenClaimOfIdentity(string $idType, string $hash): ?array
    {
        return $this->db->fetchOne(
            'SELECT p.id, p.user_id, p.tvms_reference, p.trust_tier, p.created_at, u.identifier, u.status AS account_status,
                    u.email_verified_at AS account_email_verified_at, u.created_at AS account_created_at
               FROM tenant_profiles p JOIN users u ON u.id = p.user_id
              WHERE p.claimed_identity_hash = ? AND p.claimed_identity_kind = ? AND p.identity_conflict_status = \'open\'
              ORDER BY p.created_at, p.id
              LIMIT 1',
            [$hash, $idType],
        );
    }

    /**
     * Set the identity conflict status of a profile ('open', 'rejected' or 'resolved').
     */
    public function setConflictStatus(string $id, string $status): void
    {
        $this->db->run('UPDATE tenant_profiles SET identity_conflict_status = ? WHERE id = ?', [$status, $id]);
    }

    /**
     * Resolve a claim for the registrant: the claimed lookup hash moves into national_id_hash
     * (or passport_hash, by claimed_identity_kind) and the conflict is 'resolved'. The unique
     * key on that column refuses the move while another profile holds the number.
     * claimed_identity_kind and identity_conflict_profile_id stay as the record of the conflict.
     */
    public function moveClaimToIdentity(string $id, string $kind): void
    {
        $sql = $kind === 'passport'
            ? 'UPDATE tenant_profiles SET passport_hash = claimed_identity_hash, claimed_identity_hash = NULL,
                      identity_conflict_status = \'resolved\'
                WHERE id = ? AND claimed_identity_hash IS NOT NULL'
            : 'UPDATE tenant_profiles SET national_id_hash = claimed_identity_hash, claimed_identity_hash = NULL,
                      identity_conflict_status = \'resolved\'
                WHERE id = ? AND claimed_identity_hash IS NOT NULL';
        $this->db->run($sql, [$id]);
    }

    /**
     * Drop a claim that no longer applies (an approved change replaced the claimed number): the
     * conflict is 'resolved' and nothing is claimed any more.
     */
    public function withdrawClaim(string $id): void
    {
        $this->db->run(
            'UPDATE tenant_profiles SET claimed_identity_hash = NULL, identity_conflict_status = \'resolved\' WHERE id = ?',
            [$id],
        );
    }

    /**
     * Clear the note of the last identity review (a later decision superseded it).
     */
    public function clearReviewNote(string $id): void
    {
        $this->db->run('UPDATE tenant_profiles SET identity_review_note = NULL WHERE id = ?', [$id]);
    }

    /**
     * A profile by national ID hash, but only once a platform administrator has checked its
     * identity (trust tier above 'pending') and the account is active. Use it wherever another
     * party resolves a tenant by national ID (tenancy invitations, landlord lookups): an
     * unchecked registration — which may have typed someone else's number — must behave exactly
     * like an unknown number, so invitations wait by hash and are linked at the identity check
     * (IdentityReviewService → TenancyService::linkInvitesForNewTenant), and lookups find nothing.
     *
     * @return array<string, mixed>|null
     */
    public function findCheckedByNationalIdHash(string $hash): ?array
    {
        return $this->db->fetchOne(
            'SELECT p.* FROM tenant_profiles p JOIN users u ON u.id = p.user_id
              WHERE p.national_id_hash = ? AND p.trust_tier <> \'pending\' AND u.status = \'active\'',
            [$hash],
        );
    }

    /**
     * Delete the profile of a self-registration that was never verified (purge job). Foreign
     * keys refuse the delete when anything references the profile.
     *
     * @return int number of rows deleted (0 or 1)
     */
    public function deleteUnverified(string $id): int
    {
        return $this->db->run(
            'DELETE p FROM tenant_profiles p JOIN users u ON u.id = p.user_id
              WHERE p.id = ? AND u.status = \'pending\' AND u.email_verified_at IS NULL',
            [$id],
        )->rowCount();
    }

    /**
     * Replace identity columns after an approved change request. Column names come from code.
     *
     * @param array<string, string|null> $changes
     */
    public function updateIdentity(string $id, array $changes): void
    {
        $this->db->updateById('tenant_profiles', $id, $changes);
    }
}
