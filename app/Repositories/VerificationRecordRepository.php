<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * verification_records: one row per institutional check, whatever the outcome (§5.7, TC07).
 * Every read here is scoped to one institution: an institution never sees another's records.
 */
final class VerificationRecordRepository
{
    public const OUTCOMES = [
        'verified_current', 'verified_historical', 'not_verified', 'no_match', 'certificate_expired', 'certificate_revoked',
    ];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param array<string, mixed> $row
     */
    public function insert(array $row): void
    {
        $this->db->insert('verification_records', $row);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM verification_records WHERE id = ?', [$id]);
    }

    /**
     * An institution's records, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function forInstitution(string $institutionId, ?string $outcome, int $limit, int $offset): array
    {
        [$where, $params] = $this->where($institutionId, $outcome);
        $params[] = $limit;
        $params[] = $offset;

        return $this->db->fetchAll(
            'SELECT r.id, r.reference, r.institution_id, r.lookup_type, r.outcome, r.purpose_code, r.purpose_text, r.created_at,
                    c.reference AS certificate_reference, u.display_name AS requester_name, vp.label AS purpose_label
               FROM verification_records r
               LEFT JOIN certificates c ON c.id = r.certificate_id
               JOIN users u ON u.id = r.requester_user_id
               JOIN verification_purposes vp ON vp.code = r.purpose_code
             ' . $where . '
              ORDER BY r.created_at DESC, r.reference DESC
              LIMIT ? OFFSET ?',
            $params,
        );
    }

    /**
     * Number of an institution's records (optionally of one outcome), for pagination.
     */
    public function countForInstitution(string $institutionId, ?string $outcome): int
    {
        [$where, $params] = $this->where($institutionId, $outcome);

        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM verification_records r ' . $where, $params);
    }

    /**
     * Number of an institution's records per outcome (every outcome present, zero if none).
     *
     * @return array<string, int>
     */
    public function outcomeCounts(string $institutionId): array
    {
        $counts = array_fill_keys(self::OUTCOMES, 0);
        $rows = $this->db->fetchAll(
            'SELECT outcome, COUNT(*) AS n FROM verification_records WHERE institution_id = ? GROUP BY outcome',
            [$institutionId],
        );
        foreach ($rows as $row) {
            $counts[(string) $row['outcome']] = (int) $row['n'];
        }

        return $counts;
    }

    /**
     * @return array{0: string, 1: list<mixed>}
     */
    private function where(string $institutionId, ?string $outcome): array
    {
        $clauses = ['r.institution_id = ?'];
        $params = [$institutionId];
        if ($outcome !== null) {
            $clauses[] = 'r.outcome = ?';
            $params[] = $outcome;
        }

        return ['WHERE ' . implode(' AND ', $clauses), $params];
    }
}
