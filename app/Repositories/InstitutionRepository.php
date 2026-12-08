<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * institutions table (§5.2, §9.1). Institutions are created only by the platform
 * administrator; landlords are one-person (individual_landlord) or agency institutions.
 */
final class InstitutionRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM institutions WHERE id = ?', [$id]);
    }

    /**
     * Locking read for status and profile changes inside a transaction.
     *
     * @return array<string, mixed>|null
     */
    public function findForUpdate(string $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM institutions WHERE id = ? FOR UPDATE', [$id]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByCode(string $code): ?array
    {
        return $this->db->fetchOne('SELECT * FROM institutions WHERE code = ?', [strtoupper(trim($code))]);
    }

    /**
     * Whether another institution already uses this code.
     */
    public function codeExists(string $code, ?string $exceptId = null): bool
    {
        return $this->db->fetchValue(
            'SELECT 1 FROM institutions WHERE code = ? AND (? IS NULL OR id <> ?)',
            [strtoupper(trim($code)), $exceptId, $exceptId],
        ) !== null;
    }

    /**
     * @param array<string, mixed> $row
     */
    public function insert(array $row): void
    {
        $this->db->insert('institutions', $row);
    }

    /**
     * @param array<string, mixed> $changes
     */
    public function update(string $id, array $changes): void
    {
        $this->db->updateById('institutions', $id, $changes);
    }

    /**
     * Filtered, paginated list with member counts.
     *
     * @param array{type?: string|null, status?: string|null, term?: string|null} $filters
     * @return list<array<string, mixed>>
     */
    public function search(array $filters, int $limit, int $offset): array
    {
        [$where, $params] = $this->where($filters);
        $params[] = $limit;
        $params[] = $offset;

        return $this->db->fetchAll(
            'SELECT i.id, i.name, i.code, i.type, i.access_level, i.status, i.created_at,
                    (SELECT COUNT(*) FROM users u WHERE u.institution_id = i.id) AS user_count
               FROM institutions i
              ' . $where . '
              ORDER BY i.name
              LIMIT ? OFFSET ?',
            $params,
        );
    }

    /**
     * @param array{type?: string|null, status?: string|null, term?: string|null} $filters
     */
    public function count(array $filters): int
    {
        [$where, $params] = $this->where($filters);

        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM institutions i ' . $where, $params);
    }

    /**
     * Institutions an administrator can attach new accounts to (select lists).
     *
     * @return list<array<string, mixed>>
     */
    public function activeForSelect(): array
    {
        return $this->db->fetchAll(
            'SELECT code, name, type, access_level FROM institutions WHERE status = \'active\' ORDER BY name'
        );
    }

    /**
     * Role shape of every account attached to an institution that is not deactivated, used to
     * check that a type or access-level change stays compatible with its members.
     *
     * @return list<array{role: string, institution_role: string|null, n: int}>
     */
    public function memberRoles(string $institutionId): array
    {
        /** @var list<array{role: string, institution_role: string|null, n: int}> */
        return $this->db->fetchAll(
            'SELECT role, institution_role, COUNT(*) AS n FROM users
              WHERE institution_id = ? AND status <> \'deactivated\'
              GROUP BY role, institution_role',
            [$institutionId],
        );
    }

    /**
     * Number of landlord accounts (not deactivated) attached to an institution.
     */
    public function landlordCount(string $institutionId, ?string $exceptUserId = null): int
    {
        return (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM users
              WHERE institution_id = ? AND role = \'landlord\' AND status <> \'deactivated\' AND (? IS NULL OR id <> ?)',
            [$institutionId, $exceptUserId, $exceptUserId],
        );
    }

    /**
     * Number of properties the institution currently manages (shown on the detail page).
     */
    public function managedPropertyCount(string $institutionId): int
    {
        return (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM properties WHERE managed_by_institution_id = ?',
            [$institutionId],
        );
    }

    /**
     * @param array{type?: string|null, status?: string|null, term?: string|null} $filters
     * @return array{0: string, 1: list<mixed>}
     */
    private function where(array $filters): array
    {
        $clauses = [];
        $params = [];
        if (($filters['type'] ?? null) !== null) {
            $clauses[] = 'i.type = ?';
            $params[] = $filters['type'];
        }
        if (($filters['status'] ?? null) !== null) {
            $clauses[] = 'i.status = ?';
            $params[] = $filters['status'];
        }
        if (($filters['term'] ?? null) !== null) {
            $clauses[] = '(i.name LIKE ? OR i.code LIKE ?)';
            $like = '%' . addcslashes((string) $filters['term'], '%_\\') . '%';
            $params[] = $like;
            $params[] = $like;
        }

        return [$clauses === [] ? '' : 'WHERE ' . implode(' AND ', $clauses), $params];
    }
}
