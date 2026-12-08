<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * ZRP investigative access on chain (docs/CHAIN-ZRP.md): the chain_anchors of investigative requests with
 * the events the indexer matched them to, and investigative_chain_steps (migration 176), the supervisor's
 * choices a decision or an extension carries besides what goes on chain (the written reason or note,
 * encrypted), kept until the confirmed step is applied.
 *
 * Read-only on chain_anchors and chain_events: the indexer and ChainSyncService own their state. Event
 * arguments come back decoded as 'args' (bytes32 and addresses lowercase hex, uints as decimal strings); no
 * event or anchor column carries personal data.
 */
final class InvestigativeChainRepository
{
    public const RECORD_TYPE = 'zrp_request';

    private const ANCHOR_COLUMNS = 'a.id, a.record_id, a.action, a.record_key, a.signing_path, a.status, a.tx_hash,
        a.block_number, a.block_timestamp, a.signer_address, a.actor_user_id, a.last_error, a.applied_at, a.apply_error,
        a.event_id, a.genesis_hash, a.created_at, a.submitted_at, a.confirmed_at, a.updated_at,
        e.args_json, e.tx_from, u.display_name AS actor_name';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Every anchor of the given investigative requests on one chain instance, with the matched event's
     * arguments: those the chain holds in chain order (block, then event), then the others in the order they
     * were prepared. Anchors of earlier chain instances (a reset development chain) are left out: the chain
     * they describe no longer exists.
     *
     * @param list<string> $requestIds
     * @return list<array<string, mixed>>
     */
    public function anchorsFor(array $requestIds, string $genesisHash): array
    {
        if ($requestIds === []) {
            return [];
        }

        return array_map([self::class, 'decode'], $this->db->fetchAll(
            'SELECT ' . self::ANCHOR_COLUMNS . '
               FROM chain_anchors a
               LEFT JOIN chain_events e ON e.id = a.event_id
               LEFT JOIN users u ON u.id = a.actor_user_id
              WHERE a.record_type = ? AND a.record_id IN (' . Database::placeholders($requestIds) . ')
                AND (a.genesis_hash IS NULL OR a.genesis_hash = ?)
              ORDER BY CASE WHEN a.block_number IS NULL THEN 1 ELSE 0 END, a.block_number, a.event_id, a.created_at, a.id',
            array_merge([self::RECORD_TYPE], $requestIds, [strtolower($genesisHash)]),
        ));
    }

    /**
     * One user's never-sent Path A steps on investigative requests of their institution (the newest per
     * request and action), with the request's reference, status and closed_at: "awaiting your signature".
     *
     * @return list<array<string, mixed>>
     */
    public function unsentStepsOf(string $userId, string $institutionId, string $genesisHash): array
    {
        return $this->db->fetchAll(
            'SELECT a.id, a.record_id, a.action, a.created_at, r.reference, r.status AS request_status,
                    r.closed_at AS request_closed_at
               FROM chain_anchors a
               JOIN investigative_access_requests r ON r.id = a.record_id
              WHERE a.record_type = ? AND a.actor_user_id = ? AND r.institution_id = ? AND a.signing_path = ?
                AND a.status = ? AND a.tx_hash IS NULL AND a.genesis_hash = ?
                AND NOT EXISTS (
                    SELECT 1 FROM chain_anchors b
                     WHERE b.record_type = a.record_type AND b.record_id = a.record_id AND b.action = a.action
                       AND b.actor_user_id = a.actor_user_id
                       AND (b.created_at > a.created_at OR (b.created_at = a.created_at AND b.id > a.id)))
              ORDER BY a.created_at DESC, a.id DESC',
            [self::RECORD_TYPE, $userId, $institutionId, 'A', 'pending', strtolower($genesisHash)],
        );
    }

    /**
     * The wallet binding of an address (its user and the role the indexer last saw on chain), or null.
     *
     * @return array{user_id: string, chain_role: int|null, display_name: string}|null
     */
    public function bindingOfAddress(string $address): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT c.user_id, c.chain_role, u.display_name
               FROM chain_accounts c JOIN users u ON u.id = c.user_id
              WHERE c.address = ?',
            [strtolower($address)],
        );

        return $row === null ? null : [
            'user_id' => (string) $row['user_id'],
            'chain_role' => $row['chain_role'] === null ? null : (int) $row['chain_role'],
            'display_name' => (string) $row['display_name'],
        ];
    }

    /**
     * @param array<string, mixed> $row investigative_chain_steps columns
     */
    public function insertStep(array $row): void
    {
        $this->db->insert('investigative_chain_steps', $row);
    }

    /**
     * The step a chain anchor carries, or null (e.g. an anchor the demo seed made for history MySQL holds).
     *
     * @return array<string, mixed>|null
     */
    public function stepForAnchor(string $anchorId): ?array
    {
        return $this->db->fetchOne('SELECT * FROM investigative_chain_steps WHERE anchor_id = ?', [$anchorId]);
    }

    public function markStepApplied(string $stepId): int
    {
        return $this->db->run(
            'UPDATE investigative_chain_steps SET applied_at = NOW() WHERE id = ? AND applied_at IS NULL',
            [$stepId],
        )->rowCount();
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function decode(array $row): array
    {
        $args = $row['args_json'] === null ? null : json_decode((string) $row['args_json'], true);
        $row['args'] = is_array($args) ? $args : [];
        unset($row['args_json']);

        return $row;
    }
}
