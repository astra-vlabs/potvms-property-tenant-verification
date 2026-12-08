<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * units of multi-occupancy properties (§5.3 [Blueprint decision]). Tenancy counts are read-only
 * queries on the Tenancy module's table.
 */
final class UnitRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Units of a property with the number of open tenancies each holds (statuses given).
     *
     * @param list<string> $openStatuses
     * @return list<array<string, mixed>>
     */
    public function forProperty(string $propertyId, array $openStatuses): array
    {
        $params = array_merge($openStatuses, [$propertyId]);

        return $this->db->fetchAll(
            'SELECT u.id, u.label, u.occupancy_type, u.status, u.created_at, u.updated_at,
                    (SELECT COUNT(*) FROM tenancies t
                      WHERE t.unit_id = u.id AND t.status IN (' . Database::placeholders($openStatuses) . ')) AS open_tenancies
               FROM units u
              WHERE u.property_id = ?
              ORDER BY u.label',
            $params,
        );
    }

    /**
     * A unit row, locked for the rest of the transaction.
     *
     * @return array<string, mixed>|null
     */
    public function findForUpdate(string $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM units WHERE id = ? FOR UPDATE', [$id]);
    }

    /**
     * Whether the label is already used by another unit of the property. The column collation
     * is case-insensitive, so Flat 1 and FLAT 1 count as the same label.
     */
    public function labelExists(string $propertyId, string $label): bool
    {
        return $this->db->fetchValue(
            'SELECT 1 FROM units WHERE property_id = ? AND label = ?',
            [$propertyId, $label],
        ) !== null;
    }

    /**
     * Number of units recorded for a property (any status).
     */
    public function countForProperty(string $propertyId): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM units WHERE property_id = ?', [$propertyId]);
    }

    /**
     * @param array<string, mixed> $row
     */
    public function insert(array $row): void
    {
        $this->db->insert('units', $row);
    }

    public function setStatus(string $id, string $status): void
    {
        $this->db->updateById('units', $id, ['status' => $status]);
    }

    /**
     * Number of tenancies on the unit in any of the given statuses.
     *
     * @param list<string> $statuses
     */
    public function tenancyCount(string $unitId, array $statuses): int
    {
        return (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM tenancies WHERE unit_id = ? AND status IN (' . Database::placeholders($statuses) . ')',
            array_merge([$unitId], $statuses),
        );
    }
}
