<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Uuid;
use App\Services\Chain\ChainActions;

/**
 * Test builders for the chain operations views (chain health, integrity heartbeat, block explorer): the rows the
 * indexer and the integrity job write, inserted as they would write them.
 *
 *   $ops = new ChainOpsFactory($this->factory, $chain);            // $chain = ChainFake::install(...)
 *   $a = $ops->confirmed(ChainActions::CONFIRM_TENANCY, 'tenancy', $tenancyId, ['key' => …, 'tenant' => …], 48, $wallet);
 *   $ops->anchor(ChainActions::ISSUE_CERTIFICATE, 'certificate', $id, 'pending');   // a queued anchor
 *   $ops->event('PropertyAnchor', 'PropertyAnchored', [...], 49, $stranger);       // an event no anchor prepared
 *   $ops->run('2026-09-26 02:00:00', 'cron', 'clean');                             // an integrity run
 */
final class ChainOpsFactory
{
    private int $logIndex = 0;

    public function __construct(private readonly Factory $factory, private readonly ChainFake $chain)
    {
    }

    /**
     * A confirmed anchor of this chain instance and the event the indexer recorded for its transaction.
     *
     * @param array<string, mixed> $args the event's decoded arguments (bytes32/addresses lowercase, uints as strings)
     * @return array{tx: string, anchor_id: string, key: string}
     */
    public function confirmed(
        string $action,
        string $recordType,
        string $recordId,
        array $args,
        int $block,
        ?string $from,
        int $gas = 120000,
        ?int $at = null,
    ): array {
        [$contract, , $event] = ChainActions::MAP[$action];
        $key = (string) ($args['key'] ?? ('0x' . bin2hex(random_bytes(32))));
        $tx = $this->chain->newTxHash();
        $anchorId = $this->anchor($action, $recordType, $recordId, 'confirmed', [
            'record_key' => $key, 'tx_hash' => $tx, 'block_number' => $block, 'gas_used' => $gas,
            'confirmed_at' => date('Y-m-d H:i:s'), 'signer_address' => $from,
        ]);
        $this->event($contract, $event, $args + ['key' => $key], $block, $from, $tx, $gas, $at);

        return ['tx' => $tx, 'anchor_id' => $anchorId, 'key' => $key];
    }

    /**
     * An anchor in any status (pending, submitted, failed, reverted, …) of this chain instance.
     *
     * @param array<string, mixed> $overrides chain_anchors columns
     */
    public function anchor(string $action, string $recordType, string $recordId, string $status, array $overrides = []): string
    {
        [$contract, $function, , , $path] = ChainActions::MAP[$action];
        $id = Uuid::v4();
        $this->factory->db->insert('chain_anchors', $overrides + [
            'id' => $id,
            'record_type' => $recordType,
            'record_id' => $recordId,
            'action' => $action,
            'record_key' => '0x' . bin2hex(random_bytes(32)),
            'signing_path' => $path,
            'contract_name' => $contract,
            'function_name' => $function,
            'calldata' => '0x12345678',
            'chain_id' => 1337,
            'genesis_hash' => $this->chain->deployment->genesisHash(),
            'status' => $status,
        ]);

        return $id;
    }

    /**
     * One indexed event (chain_events), as the indexer stores it.
     *
     * @param array<string, mixed> $args
     */
    public function event(
        string $contract,
        string $event,
        array $args,
        int $block,
        ?string $from,
        ?string $tx = null,
        ?int $gas = 90000,
        ?int $at = null,
    ): string {
        $tx ??= $this->chain->newTxHash();
        $this->factory->db->insert('chain_events', [
            'chain_id' => 1337,
            'contract_name' => $contract,
            'contract_address' => $this->chain->deployment->address($contract),
            'event_name' => $event,
            'tx_hash' => strtolower($tx),
            'log_index' => $this->logIndex++,
            'block_number' => $block,
            'block_hash' => '0x' . str_pad(dechex($block), 64, '0', STR_PAD_LEFT),
            'block_timestamp' => $at ?? time(),
            'tx_from' => $from === null ? null : strtolower($from),
            'record_key' => isset($args['key']) ? strtolower((string) $args['key']) : null,
            'args_json' => json_encode($args, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'gas_used' => $gas,
        ]);

        return strtolower($tx);
    }

    /**
     * A finished integrity run (integrity_checks), as IntegrityChecker records it; $report adds to its report_json
     * (e.g. 'chain' => ['genesis' => …], 'scope', 'records', 'counts').
     *
     * @param array<string, mixed> $report
     */
    public function run(
        string $runAt,
        string $trigger,
        string $status,
        int $records = 12,
        int $mismatches = 0,
        int $pending = 0,
        array $report = [],
    ): string {
        $id = Uuid::v4();
        $this->factory->db->insert('integrity_checks', [
            'id' => $id,
            'run_at' => $runAt,
            'finished_at' => $runAt,
            'trigger_source' => $trigger,
            'records_checked' => $records,
            'mismatches_found' => $mismatches,
            'pending_anchors' => $pending,
            'status' => $status,
            'report_json' => json_encode(['version' => 1, 'trigger' => $trigger] + $report, JSON_THROW_ON_ERROR),
        ]);

        return $id;
    }
}
