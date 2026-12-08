<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * household_por: household proofs of residence (migration 181; plan §2, §3 rule 5).
 * Rows are immutable snapshots (a trigger refuses changes to what they certify); only the PDF
 * file reference, the download counter and the archive marker change.
 */
final class HouseholdPorRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * A proof with its household's status, reference and head account (for the guard).
     *
     * @return array<string, mixed>|null
     */
    public function findDetailed(string $id): ?array
    {
        return $this->db->fetchOne(
            'SELECT r.*, h.reference AS household_reference, h.status AS household_status,
                    h.head_tenant_profile_id, tp.user_id AS head_user_id
               FROM household_por r
               JOIN households h ON h.id = r.household_id
               JOIN tenant_profiles tp ON tp.id = h.head_tenant_profile_id
              WHERE r.id = ?',
            [$id],
        );
    }

    /**
     * The public answer for a verify token hash: no ciphertext, no names.
     *
     * @return array<string, mixed>|null
     */
    public function findPublicByTokenHash(string $tokenHash): ?array
    {
        return $this->db->fetchOne(
            'SELECT r.id, r.reference, r.status, r.archived_at, r.valid_from, r.valid_to, r.member_count, r.issued_at,
                    h.reference AS household_reference, h.status AS household_status
               FROM household_por r JOIN households h ON h.id = r.household_id
              WHERE r.token_hash = ?',
            [$tokenHash],
        );
    }

    /**
     * Every proof of a household, newest first (no ciphertext).
     *
     * @return list<array<string, mixed>>
     */
    public function forHousehold(string $householdId): array
    {
        return $this->db->fetchAll(
            'SELECT r.id, r.reference, r.status, r.archived_at, r.valid_from, r.valid_to, r.member_count, r.issued_at,
                    r.download_count, r.last_downloaded_at, u.display_name AS issued_by_name
               FROM household_por r LEFT JOIN users u ON u.id = r.issued_by
              WHERE r.household_id = ?
              ORDER BY r.issued_at DESC, r.id',
            [$householdId],
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    public function insert(array $row): void
    {
        $this->db->insert('household_por', $row);
    }

    public function referenceExists(string $reference): bool
    {
        return $this->db->fetchValue('SELECT 1 FROM household_por WHERE reference = ?', [$reference]) !== null;
    }

    public function setPdf(string $id, string $path, string $sha256): void
    {
        $this->db->run('UPDATE household_por SET pdf_path = ?, document_sha256 = ? WHERE id = ?', [$path, $sha256, $id]);
    }

    public function countDownload(string $id): void
    {
        $this->db->run('UPDATE household_por SET download_count = download_count + 1, last_downloaded_at = NOW() WHERE id = ?', [$id]);
    }

    /**
     * Archive every proof of a household that stopped being active (they read as expired from now).
     *
     * @return int proofs archived
     */
    public function archiveForHousehold(string $householdId): int
    {
        return $this->db->run(
            'UPDATE household_por SET status = \'archived\', archived_at = NOW() WHERE household_id = ? AND status <> \'archived\'',
            [$householdId],
        )->rowCount();
    }
}
