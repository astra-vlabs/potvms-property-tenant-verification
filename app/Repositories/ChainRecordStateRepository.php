<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * Read-only views of chain_anchors per POTVMS record for the property, endorsement and tenancy pages
 * (chain-tenancy; docs/CHAIN-ARCHITECTURE.md §16): every anchor of a set of records in one query, without the
 * large columns (calldata, canonical JSON), so a queue of properties costs one round trip. The only write here
 * closes steps nobody sent, when the record they were prepared for has moved on (closeUnsent).
 */
final class ChainRecordStateRepository
{
    private const COLUMNS = 'id, record_type, record_id, action, record_key, content_hash, salt, expected_digest, signing_path,
        signer_address, actor_user_id, tx_hash, chain_id, genesis_hash, block_number, block_timestamp, event_id, status,
        last_error, applied_at, apply_error, created_at, submitted_at, confirmed_at, updated_at';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Every anchor of the given records, oldest first, grouped by record id.
     *
     * @param list<string> $recordIds
     * @return array<string, list<array<string, mixed>>> record id => anchors
     */
    public function anchorsFor(string $recordType, array $recordIds): array
    {
        $recordIds = array_values(array_unique($recordIds));
        $out = array_fill_keys($recordIds, []);
        foreach (array_chunk($recordIds, 200) as $chunk) {
            $rows = $this->db->fetchAll(
                'SELECT ' . self::COLUMNS . ' FROM chain_anchors
                  WHERE record_type = ? AND record_id IN (' . Database::placeholders($chunk) . ')
                  ORDER BY created_at, id',
                array_merge([$recordType], $chunk),
            );
            foreach ($rows as $row) {
                $out[(string) $row['record_id']][] = $row;
            }
        }

        return $out;
    }

    /**
     * The decoded arguments of the events that confirmed anchors (event id => args).
     *
     * @param list<int> $eventIds
     * @return array<int, array<string, mixed>>
     */
    public function eventArgs(array $eventIds): array
    {
        $eventIds = array_values(array_unique(array_map('intval', $eventIds)));
        if ($eventIds === []) {
            return [];
        }
        $out = [];
        foreach (
            $this->db->fetchAll(
                'SELECT id, args_json FROM chain_events WHERE id IN (' . Database::placeholders($eventIds) . ')',
                $eventIds,
            ) as $row
        ) {
            $args = json_decode((string) $row['args_json'], true);
            $out[(int) $row['id']] = is_array($args) ? $args : [];
        }

        return $out;
    }

    /**
     * Closes the record's Path A steps that were prepared but never sent (pending, no transaction hash) because
     * the record reached a state in which they can no longer apply: pending → failed 'superseded'.
     *
     * @param list<string> $actions
     * @return int how many were closed
     */
    public function closeUnsent(string $recordType, string $recordId, array $actions): int
    {
        if ($actions === []) {
            return 0;
        }

        return $this->db->run(
            'UPDATE chain_anchors SET status = ?, last_error = ?, next_attempt_at = NULL
              WHERE record_type = ? AND record_id = ? AND signing_path = ? AND status = ? AND tx_hash IS NULL
                AND action IN (' . Database::placeholders($actions) . ')',
            array_merge(['failed', 'superseded', $recordType, $recordId, 'A', 'pending'], $actions),
        )->rowCount();
    }
}
