<?php
/**
 * Words for the integrity views (chain/integrity/index.php, show.php): record types, record states, run
 * statuses and finding codes (IntegrityChecker). Returned as an array; `$labels = require __DIR__ . '/_labels.php';`.
 * The states are the chain layer's own (no status_badge() domain covers them), each with its badge tone.
 */

$field = static fn (string $name): string => str_replace('_', ' ', $name);
$fieldList = static function (array $fields) use ($field): string {
    $names = array_map(static fn (mixed $f): string => $field((string) $f), array_values($fields));

    return match (count($names)) {
        0 => 'its content',
        1 => $names[0],
        default => implode(', ', array_slice($names, 0, -1)) . ' and ' . $names[count($names) - 1],
    };
};

return [
    'types' => [
        'property' => 'Property',
        'tenancy' => 'Tenancy',
        'certificate' => 'Certificate',
        'zrp_request' => 'ZRP request',
        'institution' => 'Institution',
    ],
    'states' => [
        'match' => ['Matches the chain', 'success'],
        'pending' => ['Awaiting anchor', 'warning'],
        'mismatch' => ['Tampered', 'danger'],
        'failed' => ['Not anchored', 'muted'],
    ],
    'runs' => [
        'clean' => ['Clean', 'success'],
        'pending' => ['Anchors pending', 'warning'],
        'mismatch' => ['Mismatch found', 'danger'],
        'error' => ['Chain not read', 'muted'],
        'running' => ['Running', 'info'],
    ],
    'triggers' => ['cron' => 'Nightly', 'manual' => 'Manual', 'demo' => 'Demo'],
    'field' => $field,
    // One finding in plain words (codes and field NAMES only; values are shown only in the record's diff).
    'finding' => static function (array $f) use ($fieldList): string {
        $status = static fn (?string $s): string => $s === null ? 'unknown' : str_replace('_', ' ', $s);

        return match ($f['code'] ?? '') {
            'commitment_mismatch' => 'Changed since it was anchored: ' . $fieldList($f['fields'] ?? []) . '.',
            'awaiting_anchor' => 'Edited in POTVMS; the new version waits for its anchor (' . str_replace('_', ' ', (string) ($f['action'] ?? '')) . ').',
            'not_anchored_yet' => 'Queued for the chain (' . str_replace('_', ' ', (string) ($f['action'] ?? '')) . ').',
            'anchor_failed' => 'The chain did not take it' . (($f['error'] ?? null) !== null ? ' (' . $f['error'] . ')' : '') . '.',
            'record_missing' => 'Deleted from the register after it was anchored.',
            'unencodable' => 'The stored row can no longer be encoded as it was anchored.',
            'chain_commitment_mismatch' => 'The chain holds a different commitment than the anchor table.',
            'not_on_chain' => 'Nothing is on chain under its key.',
            'status_mismatch' => 'Status differs: the register says ' . $status($f['db'] ?? null) . ', the chain ' . $status($f['chain'] ?? null) . '.',
            'status_pending' => 'Status change on its way to the chain (register ' . $status($f['db'] ?? null) . ', chain ' . $status($f['chain'] ?? null) . ').',
            'space_key_mismatch' => 'Its space on chain is not the unit the register holds.',
            'property_key_mismatch' => 'Its property on chain is not the one the register holds.',
            'stand_mismatch' => 'The stand hash on chain is not the register\'s stand number.',
            'stand_hash_unblinded' => 'Anchored with the unsalted stand hash used before §18.3, from which the stand can be worked out. Re-anchor it on a new chain instance.',
            'tenancy_key_mismatch' => 'It certifies another tenancy on chain.',
            'older_schema' => 'Matches what it committed under record schema v' . (int) ($f['schema_version'] ?? 1) . ', which did not pin the people a request covers.',
            default => 'Finding: ' . (string) ($f['code'] ?? 'unknown') . '.',
        };
    },
    'anomaly' => static function (array $a): string {
        return match ($a['code'] ?? '') {
            'unbound_role_grant' => 'A wallet holds the ' . strtolower(str_replace('_', ' ', (string) ($a['role'] ?? ''))) . ' role on chain but is linked to no POTVMS account.',
            'unanchored_event' => $a['contract'] . '.' . $a['event'] . ' was written to the chain by a transaction POTVMS never prepared.',
            'sender_mismatch' => $a['contract'] . '.' . $a['event'] . ' was sent by another wallet than the one expected.',
            'space_key_mismatch' => 'A tenancy was attested on chain for another space than the register holds.',
            'unapplied_anchor' => 'Confirmed on chain but not applied in POTVMS (' . str_replace('_', ' ', (string) ($a['action'] ?? '')) . ', ' . ($a['apply_error'] ?? '') . ').',
            default => 'Anomaly: ' . (string) ($a['code'] ?? 'unknown') . '.',
        };
    },
    'problem' => static function (string $code): string {
        [$name, $seq] = array_pad(explode(':', $code, 2), 2, null);

        return match ($name) {
            'leaf_count' => 'Its entries no longer add up to the anchored count.',
            'leaf_mismatch' => 'Audit entry ' . $seq . ' was altered after it was batched.',
            'proof_invalid' => 'The stored proof of entry ' . $seq . ' no longer leads to the root.',
            'unencodable' => 'Audit entry ' . $seq . ' can no longer be encoded.',
            'root_mismatch' => 'Its entries no longer hash to the anchored root.',
            'root_not_on_chain' => 'The chain holds no batch with this root.',
            'root_range_mismatch' => 'The chain anchored this root for another range.',
            'root_voided' => 'The chain has voided this root.',
            default => $code,
        };
    },
];
