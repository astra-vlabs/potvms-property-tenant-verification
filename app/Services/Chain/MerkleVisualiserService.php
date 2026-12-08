<?php

declare(strict_types=1);

namespace App\Services\Chain;

use App\Core\AuthUser;
use App\Core\Database;
use App\Core\HttpException;
use App\Repositories\ChainRecordRepository;
use App\Repositories\IntegrityRepository;
use App\Services\Audit;
use App\Services\Dashboards\AuditActionLabel;
use App\Services\Guards\ChainIntegrityGuard;

/**
 * The Merkle visualiser (stage 7; docs/CHAIN-ARCHITECTURE.md §8, docs/CHAIN-INTEGRITY.md §7; TC33): one audit entry's
 * proof as a page, /audit/proofs/{id}, for whoever may read the audit log (ChainIntegrityGuard proof.view: the platform
 * admin, or an oversight auditor).
 *
 * It returns what ProofService proves (the leaf recomputed from the audit row as stored now, the stored path, each
 * recomputation step, the batch, the anchoring transaction and AuditAnchor.verifyEntry's answer), and in addition:
 *   - the entry itself as the RCS-1 audit_entry record, so the page's script recomputes the leaf and the whole path
 *     in the browser from the entry it shows (canonical.js + merkle.js), not from values the server computed;
 *   - the entry for reading: its fields in canonical order, internal record identifiers masked (an id is never shown,
 *     as on the audit log; the record handed to the script still carries them, because they are part of what was
 *     hashed);
 *   - the path's geometry (MerklePathLayout) and the plain-words steps.
 * The IP address and user agent are shown as the audit log shows them to the same viewers. Viewing is audited
 * (chain.proof.view, view "visualiser") with hashes-only context, like ProofService::forAuditEntry.
 */
final class MerkleVisualiserService
{
    /** Where a proof stands (the page's verdict). */
    public const PROVEN = 'proven';
    public const AWAITING_ANCHOR = 'awaiting_anchor';
    public const NOT_BATCHED = 'not_batched';
    public const ALTERED = 'altered';
    public const INVALID = 'invalid';
    public const CHAIN_REJECTS = 'chain_rejects';

    private const UUID = '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i';
    private const UUID_EXACT = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    public function __construct(
        private readonly Database $db,
        private readonly ChainIntegrityGuard $guard,
        private readonly ChainMode $mode,
        private readonly ChainRecordRepository $records,
        private readonly IntegrityRepository $repo,
        private readonly ChainRecordBuilder $builder,
        private readonly ProofService $proofs,
        private readonly Audit $audit,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function page(AuthUser $viewer, string $auditLogId): array
    {
        $this->guard->authorize($viewer, 'proof.view', []);
        [$row, $leafRow] = $this->db->transaction(function () use ($auditLogId): array {
            $row = $this->records->auditLog($auditLogId) ?? throw HttpException::notFound('Audit entry not found.');

            return [$row, $this->repo->leafOf($auditLogId)];
        });
        $proof = $this->proofs->prove($row, $leafRow);
        $proof['on_chain'] = $this->proofs->verifyOnChain($proof);
        $state = self::state($proof);

        $record = null;
        $canonical = null;
        try {
            $record = $this->builder->auditEntry($row);
            $canonical = RecordCanonicaliser::canonicaliseRecord($record);
        } catch (ChainEncodingException) {
            // The page says the entry cannot be encoded (ProofService lists 'unencodable'); nothing to recompute.
        }

        $this->db->transaction(function () use ($auditLogId, $proof, $state): void {
            $this->audit->record('chain.proof.view', 'audit_log', $auditLogId, context: [
                'view' => 'visualiser',
                'state' => $state,
                'batched' => $proof['batched'],
                'batch_id' => $proof['batch']['id'] ?? null,
                'verified' => $proof['verified'],
                'on_chain' => $proof['on_chain']['verified'],
            ]);
        });

        return [
            'enabled' => $this->mode->enabled(),
            'state' => $state,
            'proof' => $proof,
            'entry' => [
                'action' => (string) $row['action'],
                'action_label' => AuditActionLabel::label((string) $row['action']),
                'outcome' => (string) $row['outcome'],
                'created_at' => (string) $row['created_at'],
                'record' => $record,
                'fields' => $record === null ? [] : self::fields($record),
                'bytes' => $canonical === null ? null : strlen($canonical),
                'canonical_masked' => $canonical === null ? null : (string) preg_replace(self::UUID, '[id]', $canonical),
            ],
            'tree' => $proof['batched'] && $proof['leaf'] !== null && !in_array('proof_malformed', $proof['problems'], true)
                ? MerklePathLayout::build($proof['steps'], (string) $proof['leaf'], (int) $proof['leaf_index'], (int) $proof['batch']['leaf_count'])
                : null,
            'steps' => self::stepWords($proof),
        ];
    }

    /**
     * The verdict: proven (verified locally, root anchored; the chain agrees or was not asked), awaiting its anchor,
     * not batched yet, altered after batching, a broken path, or a root the chain does not accept (voided, another
     * chain instance).
     *
     * @param array<string, mixed> $proof ProofService::prove() + on_chain
     */
    public static function state(array $proof): string
    {
        $anchored = ($proof['batch']['status'] ?? null) === 'anchored' && ($proof['anchor']['status'] ?? null) === 'confirmed';

        return match (true) {
            !$proof['batched'] => self::NOT_BATCHED,
            $proof['leaf'] === null, in_array('leaf_mismatch', $proof['problems'], true) => self::ALTERED,
            !$proof['verified'] => self::INVALID,
            !$anchored => self::AWAITING_ANCHOR,
            ($proof['on_chain']['checked'] ?? false) && ($proof['on_chain']['verified'] ?? null) === false => self::CHAIN_REJECTS,
            default => self::PROVEN,
        };
    }

    /**
     * The record's fields for reading, in canonical (key) order, as the bytes hash them: internal identifiers masked.
     *
     * @param array<string, mixed> $record the RCS-1 audit_entry record
     * @return list<array{field: string, value: string, kind: string}>
     */
    public static function fields(array $record): array
    {
        $keys = array_keys($record);
        sort($keys, SORT_STRING);
        $out = [];
        foreach ($keys as $key) {
            $value = $record[$key];
            [$text, $kind] = match (true) {
                $value === null => ['null', 'null'],
                is_int($value) => [(string) $value, 'number'],
                is_array($value) && isset($value['bytes']) => [
                    number_format(intdiv(strlen((string) $value['bytes']), 2)) . ' stored bytes that are not UTF-8, committed as hex',
                    'bytes',
                ],
                is_string($value) && preg_match(self::UUID_EXACT, $value) === 1 => ['Internal identifier', 'id'],
                is_string($value) => [(string) preg_replace(self::UUID, '[id]', $value), 'text'],
                default => [(string) json_encode($value), 'text'],
            };
            $out[] = ['field' => (string) $key, 'value' => $text, 'kind' => $kind];
        }

        return $out;
    }

    /**
     * The recomputation in plain words, one item per step: hash the entry, then each level, then compare.
     *
     * @param array<string, mixed> $proof
     * @return list<array{kind: string, text: string, hash: string|null, level: int}>
     */
    public static function stepWords(array $proof): array
    {
        if ($proof['leaf'] === null) {
            return [];
        }
        $steps = [['kind' => 'leaf', 'text' => 'Hash the canonical bytes of the entry: the leaf.', 'hash' => $proof['leaf'], 'level' => 0]];
        $count = (int) ($proof['batch']['leaf_count'] ?? 1);
        foreach ($proof['steps'] as $step) {
            $level = (int) $step['level'];
            if ($step['sibling'] === null) {
                $steps[] = [
                    'kind' => 'promote',
                    'text' => 'No partner at level ' . $level . ': the node is carried up unchanged.',
                    'hash' => (string) $step['parent'],
                    'level' => $level + 1,
                ];
                continue;
            }
            $covers = MerklePathLayout::covers((int) $step['sibling_index'], $level, $count);
            $steps[] = [
                'kind' => 'pair',
                'text' => 'Hash it with its sibling, which stands for ' . MerklePathLayout::coversText($covers) . '.',
                'hash' => (string) $step['parent'],
                'level' => $level + 1,
            ];
        }
        if ($proof['batched']) {
            $block = $proof['anchor']['block_number'] ?? null;
            $steps[] = [
                'kind' => 'compare',
                'text' => $block !== null
                    ? 'Compare with the root anchored in block ' . number_format((int) $block) . '.'
                    : 'Compare with the batch root (its anchor is not confirmed yet).',
                'hash' => $proof['root'],
                'level' => count($proof['steps']),
            ];
        }

        return $steps;
    }
}
