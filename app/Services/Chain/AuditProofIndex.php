<?php

declare(strict_types=1);

namespace App\Services\Chain;

use App\Repositories\IntegrityRepository;

/**
 * The audit log's "Proof" links (stage 7, the Merkle visualiser; docs/CHAIN-INTEGRITY.md §7): for each entry on a
 * page of /audit, where it stands in the audit batches, so the list can link to /audit/proofs/{id}:
 *
 *   anchored   its batch is anchored on chain: the proof leads to a root the chain holds
 *   batched    its batch is built and on its way to the chain (the proof exists, the root is not confirmed yet)
 *   pending    not collected into a batch yet (the anchor-chain job collects entries every few minutes)
 *
 * While the chain layer is off nothing changes on the audit log (§7): every entry gets 'proof' => null. The caller
 * (AuditQueryService::search) has already authorised the viewer to read these entries; this reads batch states
 * (statuses and block numbers) only.
 */
final class AuditProofIndex
{
    public function __construct(private readonly ChainMode $mode, private readonly IntegrityRepository $repo)
    {
    }

    /**
     * @param list<array<string, mixed>> $entries presented audit entries, each with its 'id'
     * @return list<array<string, mixed>> the same entries with 'proof' (null while the layer is off)
     */
    public function annotate(array $entries): array
    {
        if (!$this->mode->enabled()) {
            return array_map(static fn (array $entry): array => $entry + ['proof' => null], $entries);
        }
        $ids = array_values(array_filter(array_map(static fn (array $e): string => (string) ($e['id'] ?? ''), $entries)));
        $states = $this->repo->proofStatesOf($ids);

        return array_map(static function (array $entry) use ($states): array {
            $id = (string) ($entry['id'] ?? '');
            if ($id === '') {
                return $entry + ['proof' => null];
            }
            $leaf = $states[$id] ?? null;
            $state = match (true) {
                $leaf === null => 'pending',
                $leaf['batch_status'] === 'anchored' && $leaf['anchor_status'] === 'confirmed' => 'anchored',
                default => 'batched',
            };

            return $entry + ['proof' => [
                'state' => $state,
                'block_number' => $state === 'anchored' ? $leaf['block_number'] : null,
            ]];
        }, $entries);
    }
}
