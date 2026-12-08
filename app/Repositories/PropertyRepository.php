<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * properties and property_management_history (§5.3), plus the read-only portfolio statistics
 * the landlord workspace needs from tenancies and institutions. This repository never writes
 * to tenancies or institutions: those belong to the Tenancy and Onboarding modules.
 */
final class PropertyRepository
{
    /** Institution types that can manage properties (an individual landlord is a one-person institution). */
    public const LANDLORD_INSTITUTION_TYPES = ['individual_landlord', 'managing_agency'];

    private const LIST_COLUMNS = 'p.id, p.stand_number, p.city, p.locality, p.property_type, p.occupancy_type,
        p.endorsement_status, p.endorsement_note, p.endorsed_at, p.managed_by_institution_id, p.created_at, p.updated_at,
        i.name AS institution_name, i.type AS institution_type';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * A property with its managing institution's name and type.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        return $this->db->fetchOne(
            'SELECT p.*, i.name AS institution_name, i.type AS institution_type, i.code AS institution_code,
                    u.display_name AS endorsed_by_name
               FROM properties p
               JOIN institutions i ON i.id = p.managed_by_institution_id
               LEFT JOIN users u ON u.id = p.endorsed_by
              WHERE p.id = ?',
            [$id],
        );
    }

    /**
     * The property row, locked for the rest of the transaction (state changes).
     *
     * @return array<string, mixed>|null
     */
    public function findForUpdate(string $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM properties WHERE id = ? FOR UPDATE', [$id]);
    }

    /**
     * Whether a (normalised) stand number is already registered, optionally ignoring one property.
     */
    public function standNumberExists(string $standNumber, ?string $exceptId = null): bool
    {
        if ($exceptId === null) {
            return $this->db->fetchValue('SELECT 1 FROM properties WHERE stand_number = ?', [$standNumber]) !== null;
        }

        return $this->db->fetchValue(
            'SELECT 1 FROM properties WHERE stand_number = ? AND id <> ?',
            [$standNumber, $exceptId],
        ) !== null;
    }

    /**
     * @param array<string, mixed> $row
     */
    public function insert(array $row): void
    {
        $this->db->insert('properties', $row);
    }

    /**
     * @param array<string, mixed> $changes
     */
    public function update(string $id, array $changes): void
    {
        $this->db->updateById('properties', $id, $changes);
    }

    /**
     * One page of an institution's portfolio with unit and active-tenancy counts.
     *
     * @return list<array<string, mixed>>
     */
    public function forInstitution(string $institutionId, ?string $status, ?string $term, int $limit, int $offset): array
    {
        [$where, $params] = $this->searchWhere($institutionId, $status, null, $term);
        $params[] = $limit;
        $params[] = $offset;

        return $this->db->fetchAll(
            'SELECT ' . self::LIST_COLUMNS . ',
                    (SELECT COUNT(*) FROM tenancies t WHERE t.property_id = p.id AND t.status = \'active\') AS active_tenancies,
                    (SELECT COUNT(*) FROM units un WHERE un.property_id = p.id AND un.status = \'active\') AS active_units
               FROM properties p
               JOIN institutions i ON i.id = p.managed_by_institution_id
               ' . $where . '
              ORDER BY p.stand_number
              LIMIT ? OFFSET ?',
            $params,
        );
    }

    /**
     * Total for forInstitution() with the same filters.
     */
    public function countForInstitution(string $institutionId, ?string $status, ?string $term): int
    {
        [$where, $params] = $this->searchWhere($institutionId, $status, null, $term);

        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM properties p ' . $where, $params);
    }

    /**
     * One page of the platform-wide endorsement queue: pending first (oldest first, so the
     * queue is worked in order of submission), then decided properties, most recent first.
     *
     * @return list<array<string, mixed>>
     */
    public function adminSearch(?string $status, ?string $city, ?string $term, int $limit, int $offset): array
    {
        [$where, $params] = $this->searchWhere(null, $status, $city, $term);
        $params[] = $limit;
        $params[] = $offset;

        return $this->db->fetchAll(
            'SELECT ' . self::LIST_COLUMNS . ',
                    (SELECT COUNT(*) FROM tenancies t WHERE t.property_id = p.id AND t.status = \'active\') AS active_tenancies
               FROM properties p
               JOIN institutions i ON i.id = p.managed_by_institution_id
               ' . $where . '
              ORDER BY CASE p.endorsement_status WHEN \'pending\' THEN 0 WHEN \'rejected\' THEN 1 ELSE 2 END,
                       CASE WHEN p.endorsement_status = \'pending\' THEN p.updated_at END ASC,
                       p.updated_at DESC, p.stand_number
              LIMIT ? OFFSET ?',
            $params,
        );
    }

    /**
     * Total for adminSearch() with the same filters.
     */
    public function adminCount(?string $status, ?string $city, ?string $term): int
    {
        [$where, $params] = $this->searchWhere(null, $status, $city, $term);

        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM properties p ' . $where, $params);
    }

    /**
     * Number of properties per endorsement status, platform-wide.
     *
     * @return array<string, int>
     */
    public function endorsementCounts(): array
    {
        $rows = $this->db->fetchAll('SELECT endorsement_status, COUNT(*) AS n FROM properties GROUP BY endorsement_status');

        return $this->pairs($rows, 'endorsement_status');
    }

    /**
     * Number of an institution's properties per endorsement status.
     *
     * @return array<string, int>
     */
    public function endorsementCountsForInstitution(string $institutionId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT endorsement_status, COUNT(*) AS n FROM properties WHERE managed_by_institution_id = ? GROUP BY endorsement_status',
            [$institutionId],
        );

        return $this->pairs($rows, 'endorsement_status');
    }

    /**
     * Management history of a property, oldest first, with each institution's name and type.
     *
     * @return list<array<string, mixed>>
     */
    public function history(string $propertyId): array
    {
        return $this->db->fetchAll(
            'SELECT h.id, h.institution_id, h.from_date, h.to_date, h.reason, h.created_at,
                    i.name AS institution_name, i.type AS institution_type, u.display_name AS changed_by_name
               FROM property_management_history h
               JOIN institutions i ON i.id = h.institution_id
               LEFT JOIN users u ON u.id = h.changed_by
              WHERE h.property_id = ?
              ORDER BY h.from_date, h.created_at',
            [$propertyId],
        );
    }

    /**
     * The open (to_date IS NULL) management rows of a property, locked for update.
     *
     * @return list<array<string, mixed>>
     */
    public function openHistoryForUpdate(string $propertyId): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM property_management_history WHERE property_id = ? AND to_date IS NULL FOR UPDATE',
            [$propertyId],
        );
    }

    /**
     * Close a management period. History rows are closed, never rewritten or deleted (§1.3.5).
     */
    public function closeHistory(string $historyId, string $toDate): void
    {
        $this->db->run(
            'UPDATE property_management_history SET to_date = ? WHERE id = ? AND to_date IS NULL',
            [$toDate, $historyId],
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    public function insertHistory(array $row): void
    {
        $this->db->insert('property_management_history', $row);
    }

    /**
     * Number of the property's tenancies per status (read-only view of the Tenancy module's table).
     *
     * @return array<string, int>
     */
    public function tenancyStatusCounts(string $propertyId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT status, COUNT(*) AS n FROM tenancies WHERE property_id = ? GROUP BY status',
            [$propertyId],
        );

        return $this->pairs($rows, 'status');
    }

    /**
     * Number of the property's tenancies in any of the given statuses.
     *
     * @param list<string> $statuses
     */
    public function tenancyCount(string $propertyId, array $statuses): int
    {
        $params = array_merge([$propertyId], $statuses);

        return (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM tenancies WHERE property_id = ? AND status IN (' . Database::placeholders($statuses) . ')',
            $params,
        );
    }

    /**
     * Number of tenancies ever recorded against the property (any status).
     */
    public function tenancyTotal(string $propertyId): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM tenancies WHERE property_id = ?', [$propertyId]);
    }

    /**
     * Number of tenancies bound to an institution, per status (dashboard).
     *
     * @return array<string, int>
     */
    public function institutionTenancyCounts(string $institutionId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT status, COUNT(*) AS n FROM tenancies WHERE landlord_institution_id = ? GROUP BY status',
            [$institutionId],
        );

        return $this->pairs($rows, 'status');
    }

    /**
     * The institution's most recently changed tenancies (reference, property, unit, status only).
     *
     * @return list<array<string, mixed>>
     */
    public function recentTenancies(string $institutionId, int $limit): array
    {
        return $this->db->fetchAll(
            'SELECT t.id, t.reference, t.status, t.start_date, t.end_date, t.updated_at,
                    p.stand_number, un.label AS unit_label
               FROM tenancies t
               JOIN properties p ON p.id = t.property_id
               LEFT JOIN units un ON un.id = t.unit_id
              WHERE t.landlord_institution_id = ?
              ORDER BY t.updated_at DESC, t.reference
              LIMIT ?',
            [$institutionId, $limit],
        );
    }

    /**
     * Active landlord institutions that a property can be transferred to (read-only).
     *
     * @return list<array<string, mixed>>
     */
    public function landlordInstitutions(): array
    {
        $types = self::LANDLORD_INSTITUTION_TYPES;

        return $this->db->fetchAll(
            'SELECT id, name, code, type FROM institutions
              WHERE status = \'active\' AND type IN (' . Database::placeholders($types) . ')
              ORDER BY name',
            $types,
        );
    }

    /**
     * An institution row by its unique code (read-only), for validating a transfer target.
     *
     * @return array<string, mixed>|null
     */
    public function findInstitutionByCode(string $code): ?array
    {
        return $this->db->fetchOne('SELECT id, name, code, type, status FROM institutions WHERE code = ?', [$code]);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, int>
     */
    private function pairs(array $rows, string $keyColumn): array
    {
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row[$keyColumn]] = (int) $row['n'];
        }

        return $out;
    }

    /**
     * @return array{0: string, 1: list<mixed>}
     */
    private function searchWhere(?string $institutionId, ?string $status, ?string $city, ?string $term): array
    {
        $clauses = [];
        $params = [];
        if ($institutionId !== null) {
            $clauses[] = 'p.managed_by_institution_id = ?';
            $params[] = $institutionId;
        }
        if ($status !== null) {
            $clauses[] = 'p.endorsement_status = ?';
            $params[] = $status;
        }
        if ($city !== null) {
            $clauses[] = 'p.city = ?';
            $params[] = $city;
        }
        if ($term !== null) {
            $clauses[] = '(p.stand_number LIKE ? OR p.locality LIKE ?)';
            $like = '%' . addcslashes($term, '%_\\') . '%';
            $params[] = $like;
            $params[] = $like;
        }

        return [$clauses === [] ? '' : 'WHERE ' . implode(' AND ', $clauses), $params];
    }
}
