<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * audit_logs is append-only: this repository has an insert and read methods, and no
 * update or delete. Database triggers additionally reject UPDATE and DELETE.
 */
final class AuditLogRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param array<string, mixed> $entry
     */
    public function insert(array $entry): void
    {
        $this->db->insert('audit_logs', $entry);
    }

    /**
     * Search the audit log (auditor / admin views). Filters are exact-match or ranges.
     *
     * @param array{action?: string|null, actor_user_id?: string|null, institution_id?: string|null,
     *              outcome?: string|null, from?: string|null, to?: string|null, subject_type?: string|null,
     *              subject_id?: string|null} $filters
     * @return list<array<string, mixed>>
     */
    public function search(array $filters, int $limit = 100, int $offset = 0): array
    {
        [$where, $params] = $this->where($filters);
        $params[] = $limit;
        $params[] = $offset;

        return $this->db->fetchAll(
            'SELECT a.*, u.identifier AS actor_identifier, u.display_name AS actor_name, i.name AS institution_name
               FROM audit_logs a
               LEFT JOIN users u ON u.id = a.actor_user_id
               LEFT JOIN institutions i ON i.id = a.actor_institution_id
              ' . $where . '
              ORDER BY a.created_at DESC, a.id DESC
              LIMIT ? OFFSET ?',
            $params,
        );
    }

    /**
     * @param array{action?: string|null, actor_user_id?: string|null, institution_id?: string|null,
     *              outcome?: string|null, from?: string|null, to?: string|null, subject_type?: string|null,
     *              subject_id?: string|null} $filters
     */
    public function count(array $filters): int
    {
        [$where, $params] = $this->where($filters);

        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM audit_logs a ' . $where, $params);
    }

    /**
     * Entries for one subject (e.g. every event on a ZRP access request).
     *
     * @return list<array<string, mixed>>
     */
    public function forSubject(string $subjectType, string $subjectId, int $limit = 200): array
    {
        return $this->search(['subject_type' => $subjectType, 'subject_id' => $subjectId], $limit);
    }

    /**
     * Count entries for an action (used by tests and the smoke test).
     */
    public function countByAction(string $action): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM audit_logs WHERE action = ?', [$action]);
    }

    /**
     * Most recent entry for an action, or null.
     *
     * @return array<string, mixed>|null
     */
    public function latestByAction(string $action): ?array
    {
        return $this->db->fetchOne(
            'SELECT * FROM audit_logs WHERE action = ? ORDER BY created_at DESC, id DESC LIMIT 1',
            [$action],
        );
    }

    /**
     * @param array<string, string|null> $filters
     * @return array{0: string, 1: list<mixed>}
     */
    private function where(array $filters): array
    {
        $clauses = [];
        $params = [];
        $exact = [
            'action' => 'a.action',
            'actor_user_id' => 'a.actor_user_id',
            'institution_id' => 'a.actor_institution_id',
            'outcome' => 'a.outcome',
            'subject_type' => 'a.subject_type',
            'subject_id' => 'a.subject_id',
        ];
        foreach ($exact as $key => $column) {
            if (($filters[$key] ?? null) !== null && $filters[$key] !== '') {
                $clauses[] = "{$column} = ?";
                $params[] = $filters[$key];
            }
        }
        if (($filters['from'] ?? null) !== null && $filters['from'] !== '') {
            $clauses[] = 'a.created_at >= ?';
            $params[] = $filters['from'] . ' 00:00:00';
        }
        if (($filters['to'] ?? null) !== null && $filters['to'] !== '') {
            $clauses[] = 'a.created_at <= ?';
            $params[] = $filters['to'] . ' 23:59:59.999999';
        }

        return [$clauses === [] ? '' : 'WHERE ' . implode(' AND ', $clauses), $params];
    }
}
