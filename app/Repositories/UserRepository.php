<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * users table. Identifiers are stored normalised (lowercase, no whitespace).
 */
final class UserRepository
{
    private const AUTH_COLUMNS = 'u.id, u.identifier, u.registry_number, u.display_name, u.password_hash, u.role,
        u.institution_id, u.institution_role, u.status, u.session_version, u.must_change_password,
        i.name AS institution_name, i.type AS institution_type, i.access_level, i.status AS institution_status';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * User joined with their institution, as needed by AuthMiddleware / AuthUser::fromRow.
     *
     * @return array<string, mixed>|null
     */
    public function findAuthRow(string $userId): ?array
    {
        return $this->db->fetchOne(
            'SELECT ' . self::AUTH_COLUMNS . ' FROM users u LEFT JOIN institutions i ON i.id = u.institution_id WHERE u.id = ?',
            [$userId],
        );
    }

    /**
     * Find by login identifier (email/phone/username) or registry number.
     *
     * @return array<string, mixed>|null
     */
    public function findByLogin(string $normalisedIdentifier): ?array
    {
        return $this->db->fetchOne(
            'SELECT ' . self::AUTH_COLUMNS . ' FROM users u LEFT JOIN institutions i ON i.id = u.institution_id
              WHERE u.identifier = ? OR u.registry_number = ? LIMIT 1',
            [$normalisedIdentifier, strtoupper($normalisedIdentifier)],
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        return $this->db->fetchOne(
            'SELECT u.*, i.name AS institution_name, i.type AS institution_type
               FROM users u LEFT JOIN institutions i ON i.id = u.institution_id WHERE u.id = ?',
            [$id],
        );
    }

    public function identifierExists(string $normalisedIdentifier): bool
    {
        return $this->db->fetchValue('SELECT 1 FROM users WHERE identifier = ?', [$normalisedIdentifier]) !== null;
    }

    /**
     * @param array<string, mixed> $row
     */
    public function insert(array $row): void
    {
        $this->db->insert('users', $row);
    }

    /**
     * @param array<string, mixed> $changes
     */
    public function update(string $id, array $changes): void
    {
        $this->db->updateById('users', $id, $changes);
    }

    public function recordLogin(string $id): void
    {
        $this->db->run('UPDATE users SET last_login_at = NOW(), review_flagged_at = NULL WHERE id = ?', [$id]);
    }

    public function updatePasswordHash(string $id, string $hash): void
    {
        $this->db->run('UPDATE users SET password_hash = ?, password_changed_at = NOW() WHERE id = ?', [$hash, $id]);
    }

    /**
     * Invalidate every session of this user (deactivation, password change).
     */
    public function bumpSessionVersion(string $id): void
    {
        $this->db->run('UPDATE users SET session_version = session_version + 1 WHERE id = ?', [$id]);
    }

    /**
     * Users belonging to an institution.
     *
     * @return list<array<string, mixed>>
     */
    public function forInstitution(string $institutionId): array
    {
        return $this->db->fetchAll(
            'SELECT id, identifier, registry_number, display_name, role, institution_role, status, status_reason,
                    last_login_at, review_flagged_at, created_at
               FROM users WHERE institution_id = ? ORDER BY display_name',
            [$institutionId],
        );
    }

    /**
     * Paginated list for platform administration.
     *
     * @return list<array<string, mixed>>
     */
    public function search(?string $role, ?string $status, ?string $term, int $limit, int $offset): array
    {
        [$where, $params] = $this->searchWhere($role, $status, $term);
        $params[] = $limit;
        $params[] = $offset;

        return $this->db->fetchAll(
            'SELECT u.id, u.identifier, u.registry_number, u.display_name, u.role, u.institution_role, u.status,
                    u.last_login_at, u.review_flagged_at, u.created_at, i.name AS institution_name
               FROM users u LEFT JOIN institutions i ON i.id = u.institution_id
               ' . $where . ' ORDER BY u.created_at DESC LIMIT ? OFFSET ?',
            $params,
        );
    }

    public function count(?string $role, ?string $status, ?string $term): int
    {
        [$where, $params] = $this->searchWhere($role, $status, $term);

        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM users u ' . $where, $params);
    }

    /**
     * Active accounts with no login in the given number of days that are not yet flagged.
     *
     * @return list<array<string, mixed>>
     */
    public function inactiveUnflagged(int $days): array
    {
        return $this->db->fetchAll(
            'SELECT id, identifier, role FROM users
              WHERE status = \'active\' AND review_flagged_at IS NULL
                AND COALESCE(last_login_at, created_at) < NOW() - INTERVAL ? DAY',
            [$days],
        );
    }

    public function flagForReview(string $id): void
    {
        $this->db->run('UPDATE users SET review_flagged_at = NOW() WHERE id = ?', [$id]);
    }

    /**
     * Locking read of one account with its institution (status, role and review changes).
     *
     * @return array<string, mixed>|null
     */
    public function findForUpdate(string $id): ?array
    {
        return $this->db->fetchOne(
            'SELECT u.*, i.name AS institution_name, i.code AS institution_code, i.type AS institution_type,
                    i.access_level, i.status AS institution_status
               FROM users u LEFT JOIN institutions i ON i.id = u.institution_id WHERE u.id = ? FOR UPDATE',
            [$id],
        );
    }

    /**
     * One account with institution details and the name of the admin who created it.
     *
     * @return array<string, mixed>|null
     */
    public function findDetailed(string $id): ?array
    {
        return $this->db->fetchOne(
            'SELECT u.id, u.identifier, u.registry_number, u.display_name, u.role, u.institution_id, u.institution_role,
                    u.status, u.status_reason, u.session_version, u.must_change_password, u.last_login_at,
                    u.password_changed_at, u.review_flagged_at, u.created_at, u.updated_at,
                    i.name AS institution_name, i.code AS institution_code, i.type AS institution_type,
                    i.access_level, i.status AS institution_status, c.display_name AS created_by_name
               FROM users u
               LEFT JOIN institutions i ON i.id = u.institution_id
               LEFT JOIN users c ON c.id = u.created_by
              WHERE u.id = ?',
            [$id],
        );
    }

    /**
     * Whether a registry/staff number is already used (stored upper case).
     */
    public function registryNumberExists(string $registryNumber): bool
    {
        return $this->db->fetchValue('SELECT 1 FROM users WHERE registry_number = ?', [strtoupper($registryNumber)]) !== null;
    }

    /**
     * Active accounts flagged by the inactive-account job, oldest flag first.
     *
     * @return list<array<string, mixed>>
     */
    public function flaggedForReview(int $limit, int $offset): array
    {
        return $this->db->fetchAll(
            'SELECT u.id, u.identifier, u.display_name, u.role, u.institution_role, u.last_login_at,
                    u.review_flagged_at, u.created_at, i.name AS institution_name
               FROM users u LEFT JOIN institutions i ON i.id = u.institution_id
              WHERE u.status = \'active\' AND u.review_flagged_at IS NOT NULL
              ORDER BY u.review_flagged_at, u.id
              LIMIT ? OFFSET ?',
            [$limit, $offset],
        );
    }

    /**
     * Number of active accounts waiting for the access review.
     */
    public function countFlagged(): int
    {
        return (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM users WHERE status = \'active\' AND review_flagged_at IS NOT NULL'
        );
    }

    /**
     * Clear the access-review flag (the administrator confirmed the account is still needed).
     */
    public function clearReviewFlag(string $id): void
    {
        $this->db->run('UPDATE users SET review_flagged_at = NULL WHERE id = ?', [$id]);
    }

    /**
     * Change the account status and record why.
     */
    public function setStatus(string $id, string $status, string $reason): void
    {
        $this->db->run('UPDATE users SET status = ?, status_reason = ? WHERE id = ?', [$status, $reason, $id]);
    }

    /**
     * Change an institution user's role within their institution.
     */
    public function setInstitutionRole(string $id, string $institutionRole): void
    {
        $this->db->run('UPDATE users SET institution_role = ? WHERE id = ?', [$institutionRole, $id]);
    }

    /**
     * Set a new password chosen by the account holder (clears any forced-change flag).
     */
    public function setPassword(string $id, string $hash): void
    {
        $this->db->run(
            'UPDATE users SET password_hash = ?, password_changed_at = NOW(), must_change_password = 0 WHERE id = ?',
            [$hash, $id],
        );
    }

    /**
     * Account by its exact sign-in identifier (not the registry number), with the columns the
     * registration flow needs to decide what to tell the address owner.
     *
     * @return array<string, mixed>|null
     */
    public function findByIdentifier(string $normalisedIdentifier): ?array
    {
        return $this->db->fetchOne(
            'SELECT id, identifier, display_name, role, status, email_verified_at, created_by, created_at
               FROM users WHERE identifier = ?',
            [$normalisedIdentifier],
        );
    }

    /**
     * Finish a self-registration: a pending, unverified account becomes active with its email
     * confirmed. Returns 1 when the account changed, 0 when it was not in that state.
     */
    public function activateVerifiedEmail(string $id): int
    {
        return $this->db->run(
            'UPDATE users SET status = \'active\', email_verified_at = NOW()
              WHERE id = ? AND status = \'pending\' AND email_verified_at IS NULL',
            [$id],
        )->rowCount();
    }

    /**
     * Delete a self-registered account that was never verified (purge job). Only a pending,
     * unverified account can be deleted this way; foreign keys refuse any referenced account.
     *
     * @return int number of rows deleted (0 or 1)
     */
    public function deleteUnverified(string $id): int
    {
        return $this->db->run(
            'DELETE FROM users WHERE id = ? AND status = \'pending\' AND email_verified_at IS NULL',
            [$id],
        )->rowCount();
    }

    /**
     * @return array{0: string, 1: list<mixed>}
     */
    private function searchWhere(?string $role, ?string $status, ?string $term): array
    {
        $clauses = [];
        $params = [];
        if ($role !== null) {
            $clauses[] = 'u.role = ?';
            $params[] = $role;
        }
        if ($status !== null) {
            $clauses[] = 'u.status = ?';
            $params[] = $status;
        }
        if ($term !== null) {
            $clauses[] = '(u.identifier LIKE ? OR u.display_name LIKE ?)';
            $like = '%' . addcslashes($term, '%_\\') . '%';
            $params[] = $like;
            $params[] = $like;
        }

        return [$clauses === [] ? '' : 'WHERE ' . implode(' AND ', $clauses), $params];
    }
}
