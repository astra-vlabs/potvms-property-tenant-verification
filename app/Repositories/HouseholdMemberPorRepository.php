<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * household_member_por: individual (member) proofs of residence (migration 196).
 * Rows are immutable snapshots (a trigger refuses changes to what they certify and keeps revoked
 * and archived final); only the PDF file reference, the download counter and the end markers change.
 *
 * Detailed rows carry what HouseholdGuard needs: head_user_id (the head's account) and
 * member_user_id (the account linked to the membership, directly or through household_persons;
 * null for a person without an account).
 */
final class HouseholdMemberPorRepository
{
    /** A member proof with its household, its membership and the two accounts the guard compares. */
    private const DETAILED = 'SELECT r.*, h.reference AS household_reference, h.status AS household_status,
                    tp.user_id AS head_user_id, m.status AS member_status,
                    COALESCE(mtp.user_id, ptp.user_id) AS member_user_id
               FROM household_member_por r
               JOIN households h ON h.id = r.household_id
               JOIN tenant_profiles tp ON tp.id = h.head_tenant_profile_id
               JOIN household_members m ON m.id = r.member_id
               LEFT JOIN tenant_profiles mtp ON mtp.id = m.tenant_profile_id
               LEFT JOIN household_persons hp ON hp.id = m.household_person_id
               LEFT JOIN tenant_profiles ptp ON ptp.id = hp.tenant_profile_id';

    /** The list columns (no ciphertext). */
    private const LISTED = 'SELECT r.id, r.reference, r.member_id, r.relationship, r.status, r.revoked_at, r.revocation_reason,
                    r.archived_at, r.valid_from, r.valid_to, r.issued_at, r.issued_by_role, r.download_count,
                    r.last_downloaded_at, h.status AS household_status, m.status AS member_status,
                    m.full_name_encrypted AS member_name_encrypted, m.dependent_role
               FROM household_member_por r
               JOIN households h ON h.id = r.household_id
               JOIN household_members m ON m.id = r.member_id';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findDetailed(string $id): ?array
    {
        return $this->db->fetchOne(self::DETAILED . ' WHERE r.id = ?', [$id]);
    }

    /**
     * A membership of a household with the account linked to it (for the guard and the snapshot).
     *
     * @return array<string, mixed>|null
     */
    public function findMemberWithAccount(string $householdId, string $memberId): ?array
    {
        return $this->db->fetchOne(
            'SELECT m.*, COALESCE(mtp.user_id, ptp.user_id) AS member_user_id
               FROM household_members m
               LEFT JOIN tenant_profiles mtp ON mtp.id = m.tenant_profile_id
               LEFT JOIN household_persons hp ON hp.id = m.household_person_id
               LEFT JOIN tenant_profiles ptp ON ptp.id = hp.tenant_profile_id
              WHERE m.id = ? AND m.household_id = ?',
            [$memberId, $householdId],
        );
    }

    /**
     * The public answer for a verify token hash: no ciphertext, no names, no address.
     *
     * @return array<string, mixed>|null
     */
    public function findPublicByTokenHash(string $tokenHash): ?array
    {
        return $this->db->fetchOne(
            'SELECT r.id, r.reference, r.relationship, r.status, r.revoked_at, r.archived_at, r.valid_from, r.valid_to, r.issued_at,
                    h.reference AS household_reference, h.status AS household_status, m.status AS member_status
               FROM household_member_por r
               JOIN households h ON h.id = r.household_id
               JOIN household_members m ON m.id = r.member_id
              WHERE r.token_hash = ?',
            [$tokenHash],
        );
    }

    /**
     * Every member proof of a household, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function forHousehold(string $householdId): array
    {
        return $this->db->fetchAll(self::LISTED . ' WHERE r.household_id = ? ORDER BY r.issued_at DESC, r.id', [$householdId]);
    }

    /**
     * Every proof of one membership, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function forMember(string $memberId): array
    {
        return $this->db->fetchAll(self::LISTED . ' WHERE r.member_id = ? ORDER BY r.issued_at DESC, r.id', [$memberId]);
    }

    /**
     * @param array<string, mixed> $row
     */
    public function insert(array $row): void
    {
        $this->db->insert('household_member_por', $row);
    }

    public function referenceExists(string $reference): bool
    {
        return $this->db->fetchValue('SELECT 1 FROM household_member_por WHERE reference = ?', [$reference]) !== null;
    }

    public function setPdf(string $id, string $path, string $sha256): void
    {
        $this->db->run('UPDATE household_member_por SET pdf_path = ?, document_sha256 = ? WHERE id = ?', [$path, $sha256, $id]);
    }

    public function countDownload(string $id): void
    {
        $this->db->run('UPDATE household_member_por SET download_count = download_count + 1, last_downloaded_at = NOW() WHERE id = ?', [$id]);
    }

    /**
     * Revoke every live proof of one membership (the member was delisted or transferred).
     *
     * @return int proofs revoked
     */
    public function revokeForMember(string $memberId, string $reason): int
    {
        return $this->db->run(
            'UPDATE household_member_por SET status = \'revoked\', revoked_at = NOW(), revocation_reason = ?
              WHERE member_id = ? AND status = \'generated\'',
            [$reason, $memberId],
        )->rowCount();
    }

    /**
     * Revoke every live proof of a household (it was dissolved).
     *
     * @return int proofs revoked
     */
    public function revokeForHousehold(string $householdId, string $reason): int
    {
        return $this->db->run(
            'UPDATE household_member_por SET status = \'revoked\', revoked_at = NOW(), revocation_reason = ?
              WHERE household_id = ? AND status = \'generated\'',
            [$reason, $householdId],
        )->rowCount();
    }

    /**
     * Archive every live proof of a household that was suspended (they read as expired from now).
     *
     * @return int proofs archived
     */
    public function archiveForHousehold(string $householdId): int
    {
        return $this->db->run(
            'UPDATE household_member_por SET status = \'archived\', archived_at = NOW() WHERE household_id = ? AND status = \'generated\'',
            [$householdId],
        )->rowCount();
    }
}
