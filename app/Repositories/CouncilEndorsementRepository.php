<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * The council endorser's read-only views of the property register (docs/CHAIN-ARCHITECTURE.md §2 C9): the queue
 * of properties awaiting endorsement and what the council has endorsed. Minimum disclosure: a queue row carries
 * the stand, the place and the kind of property, and the managing institution only by its type (an individual
 * landlord's institution name is a person's name). The street address is read only for the one property the
 * endorser opens (PropertyRepository::find, audited by the service).
 */
final class CouncilEndorsementRepository
{
    private const QUEUE_COLUMNS = 'p.id, p.stand_number, p.city, p.locality, p.property_type, p.occupancy_type, p.endorsement_status,
        p.endorsement_note, p.created_at, p.updated_at, i.type AS institution_type,
        (SELECT COUNT(*) FROM units u WHERE u.property_id = p.id AND u.status = \'active\') AS active_units';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Properties awaiting endorsement, oldest submission first (the queue is worked in order).
     *
     * @return list<array<string, mixed>>
     */
    public function queue(int $limit, int $offset): array
    {
        return $this->db->fetchAll(
            'SELECT ' . self::QUEUE_COLUMNS . '
               FROM properties p
               JOIN institutions i ON i.id = p.managed_by_institution_id
              WHERE p.endorsement_status = ?
              ORDER BY p.updated_at, p.stand_number, p.id
              LIMIT ? OFFSET ?',
            ['pending', $limit, $offset],
        );
    }

    public function queueCount(): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM properties WHERE endorsement_status = ?', ['pending']);
    }

    /**
     * Properties endorsed by staff of one council institution, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function endorsedBy(string $institutionId, int $limit): array
    {
        return $this->db->fetchAll(
            'SELECT p.id, p.stand_number, p.city, p.locality, p.property_type, p.endorsed_at
               FROM properties p
               JOIN users u ON u.id = p.endorsed_by
              WHERE p.endorsement_status = ? AND u.institution_id = ?
              ORDER BY p.endorsed_at DESC, p.id
              LIMIT ?',
            ['endorsed', $institutionId, $limit],
        );
    }

    /**
     * How many properties staff of one council institution have endorsed.
     */
    public function endorsedCount(string $institutionId): int
    {
        return (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM properties p JOIN users u ON u.id = p.endorsed_by
              WHERE p.endorsement_status = ? AND u.institution_id = ?',
            ['endorsed', $institutionId],
        );
    }
}
