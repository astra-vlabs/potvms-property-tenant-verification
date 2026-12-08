<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * lookup_records (migration 195): one row per stakeholder lookup, matched or not (new-upgrade/LOOKUPS-PLAN.md).
 * Who looked, through which gate, by what kind of key, for which purpose and with what outcome; never the query
 * and never the result. The free-text purpose is stored encrypted.
 */
final class LookupRecordRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param array<string, mixed> $row
     */
    public function insert(array $row): void
    {
        $this->db->insert('lookup_records', $row);
    }

    /**
     * The activity page: newest first, with the actor's display name and institution (never the query or result).
     *
     * @param array{kind?: string|null, outcome?: string|null, since?: string|null} $filters
     * @return list<array<string, mixed>>
     */
    public function activity(array $filters, int $limit, int $offset): array
    {
        [$where, $params] = $this->where($filters);

        return $this->db->fetchAll(
            'SELECT lr.reference, lr.lookup_kind, lr.actor_role, lr.gate, lr.search_by, lr.purpose_code,
                    (lr.purpose_text_encrypted IS NOT NULL) AS has_purpose_text, lr.outcome, lr.created_at,
                    u.display_name AS actor_name, i.name AS institution_name, i.type AS institution_type,
                    r.reference AS request_reference
               FROM lookup_records lr
               JOIN users u ON u.id = lr.actor_user_id
               LEFT JOIN institutions i ON i.id = lr.actor_institution_id
               LEFT JOIN investigative_access_requests r ON r.id = lr.request_id
              WHERE ' . $where . '
              ORDER BY lr.created_at DESC, lr.reference DESC
              LIMIT ? OFFSET ?',
            [...$params, max(1, $limit), max(0, $offset)],
        );
    }

    /**
     * @param array{kind?: string|null, outcome?: string|null, since?: string|null} $filters
     */
    public function count(array $filters): int
    {
        [$where, $params] = $this->where($filters);

        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM lookup_records lr WHERE ' . $where, $params);
    }

    /**
     * Lookups per kind and outcome since a moment (the page's summary tiles and chips).
     *
     * @return list<array{lookup_kind: string, outcome: string, n: int}>
     */
    public function totals(string $since): array
    {
        /** @var list<array{lookup_kind: string, outcome: string, n: int}> */
        return array_map(static fn (array $r): array => [
            'lookup_kind' => (string) $r['lookup_kind'],
            'outcome' => (string) $r['outcome'],
            'n' => (int) $r['n'],
        ], $this->db->fetchAll(
            'SELECT lookup_kind, outcome, COUNT(*) AS n FROM lookup_records WHERE created_at >= ? GROUP BY lookup_kind, outcome',
            [$since],
        ));
    }

    /**
     * @param array{kind?: string|null, outcome?: string|null, since?: string|null} $filters
     * @return array{0: string, 1: list<string>}
     */
    private function where(array $filters): array
    {
        $where = ['1 = 1'];
        $params = [];
        if (($filters['kind'] ?? null) !== null) {
            $where[] = 'lr.lookup_kind = ?';
            $params[] = (string) $filters['kind'];
        }
        if (($filters['outcome'] ?? null) !== null) {
            $where[] = 'lr.outcome = ?';
            $params[] = (string) $filters['outcome'];
        }
        if (($filters['since'] ?? null) !== null) {
            $where[] = 'lr.created_at >= ?';
            $params[] = (string) $filters['since'];
        }

        return [implode(' AND ', $where), $params];
    }
}
