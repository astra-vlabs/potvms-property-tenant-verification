<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * chain_events, read-only (CHAIN-ARCHITECTURE.md §6 Path C, §13: the Node indexer is its only writer). The
 * decoded arguments (args_json) are returned as 'args': bytes32 and addresses as lowercase hex, uints as
 * decimal strings, bools as booleans. No event carries personal data (keys, commitments, codes, addresses).
 */
final class ChainEventRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @return array<string, mixed>|null the row plus 'args' (decoded args_json)
     */
    public function find(int $id): ?array
    {
        $row = $this->db->fetchOne('SELECT * FROM chain_events WHERE id = ?', [$id]);

        return $row === null ? null : self::decode($row);
    }

    /**
     * Every event of one transaction, in log order.
     *
     * @return list<array<string, mixed>>
     */
    public function forTx(string $txHash): array
    {
        return array_map(
            [self::class, 'decode'],
            $this->db->fetchAll('SELECT * FROM chain_events WHERE tx_hash = ? ORDER BY log_index', [strtolower($txHash)]),
        );
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function decode(array $row): array
    {
        $args = json_decode((string) $row['args_json'], true);
        $row['args'] = is_array($args) ? $args : [];

        return $row;
    }
}
