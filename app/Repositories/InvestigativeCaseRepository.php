<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * investigative_case_notes and investigative_flags: the case-management activity attached
 * to an investigative access request (§5.9). Owned by the ZRP module. Note text is stored
 * encrypted and returned as stored.
 */
final class InvestigativeCaseRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param array<string, mixed> $row
     */
    public function insertNote(array $row): void
    {
        $this->db->insert('investigative_case_notes', $row);
    }

    /**
     * Notes of a request, newest first, with the author's name and institution role.
     *
     * @return list<array<string, mixed>>
     */
    public function notes(string $requestId): array
    {
        return $this->db->fetchAll(
            'SELECT n.id, n.author_user_id, n.note_encrypted, n.created_at,
                    u.display_name AS author_name, u.institution_role AS author_role
               FROM investigative_case_notes n
               JOIN users u ON u.id = n.author_user_id
              WHERE n.request_id = ?
              ORDER BY n.created_at DESC, n.id',
            [$requestId],
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    public function insertFlag(array $row): void
    {
        $this->db->insert('investigative_flags', $row);
    }

    /**
     * Flags of a request, open ones first, then newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function flags(string $requestId): array
    {
        return $this->db->fetchAll(
            'SELECT f.*, r.display_name AS raised_by_name, s.display_name AS resolved_by_name
               FROM investigative_flags f
               JOIN users r ON r.id = f.raised_by
               LEFT JOIN users s ON s.id = f.resolved_by
              WHERE f.request_id = ?
              ORDER BY (f.status = \'open\') DESC, f.created_at DESC, f.id',
            [$requestId],
        );
    }

    /**
     * A flag joined with its request's owner and institution, locked.
     *
     * @return array<string, mixed>|null
     */
    public function findFlagForUpdate(string $flagId): ?array
    {
        return $this->db->fetchOne(
            'SELECT f.*, r.institution_id, r.officer_user_id, r.reference AS request_reference
               FROM investigative_flags f
               JOIN investigative_access_requests r ON r.id = f.request_id
              WHERE f.id = ?
              FOR UPDATE',
            [$flagId],
        );
    }

    /**
     * @param array<string, mixed> $changes
     */
    public function updateFlag(string $id, array $changes): void
    {
        $this->db->updateById('investigative_flags', $id, $changes);
    }

    /**
     * Open flags on any request of an institution, urgent first.
     *
     * @return list<array<string, mixed>>
     */
    public function openFlagsForInstitution(string $institutionId): array
    {
        return $this->db->fetchAll(
            'SELECT f.id, f.request_id, f.flag_type, f.note_encrypted, f.raised_by, f.created_at,
                    q.reference AS request_reference, q.status AS request_status, q.officer_user_id, q.institution_id,
                    u.display_name AS raised_by_name
               FROM investigative_flags f
               JOIN investigative_access_requests q ON q.id = f.request_id
               JOIN users u ON u.id = f.raised_by
              WHERE q.institution_id = ? AND f.status = \'open\'
              ORDER BY (f.flag_type = \'urgent\') DESC, f.created_at, f.id',
            [$institutionId],
        );
    }
}
