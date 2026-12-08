<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Core\Uuid;

/**
 * chain_tenancy_intents (migration 174): what a user-signed tenancy step carries that the chain must not (the
 * free-text reason, encrypted) or does not (the move-out date), kept per chain_anchors row until
 * ChainSyncService applies the confirmed anchor. Written by TenancyChainService in the same transaction as the
 * anchor it belongs to; read by the tenancy effects. Never holds a key, a hash or an address.
 */
final class ChainTenancyIntentRepository
{
    public const KINDS = ['reject', 'withdraw', 'move_out', 'terminate', 'dispute_end'];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param array{anchor_id: string, tenancy_id: string, kind: string, reason_code: int|null,
     *     reason_encrypted: string|null, moved_out_on: string|null, created_by: string} $row
     */
    public function insert(array $row): void
    {
        if (!in_array($row['kind'], self::KINDS, true)) {
            throw new \InvalidArgumentException('Unknown tenancy intent "' . $row['kind'] . '".');
        }
        $this->db->insert('chain_tenancy_intents', ['id' => Uuid::v4()] + $row);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function forAnchor(string $anchorId): ?array
    {
        return $this->db->fetchOne('SELECT * FROM chain_tenancy_intents WHERE anchor_id = ?', [$anchorId]);
    }
}
