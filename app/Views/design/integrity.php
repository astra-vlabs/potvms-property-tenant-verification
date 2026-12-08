<?php
/**
 * Design gallery: the tamper-detection panel (chain/integrity/_panel.php; chain.css §5c; docs/CHAIN-INTEGRITY.md §7) in
 * each state, and the integrity seal, rendered inside /_design (?only=integrity). Sample data only: made-up hashes,
 * references and values; the demo forms point nowhere real (the gallery is development only).
 */
$ivHash = static fn (string $seed): string => '0x' . substr(hash('sha256', $seed) . hash('sha256', $seed . '2'), 0, 64);
$ivRecord = static function (string $state, array $over = []) use ($ivHash): array {
    $anchored = $ivHash('anchored');

    return $over + [
        'type' => 'tenancy',
        'id' => '00000000-0000-4000-8000-0000000000' . str_pad((string) strlen($state), 2, '0', STR_PAD_LEFT),
        'key' => $ivHash('key'),
        'action' => 'propose_tenancy',
        'anchor_id' => 'sample',
        'content_hash' => $anchored,
        'recomputed' => $state === 'mismatch' ? $ivHash('tampered') : $anchored,
        'block_number' => 1288,
        'tx_hash' => $ivHash('tx'),
        'confirmed_at' => '2026-09-26 16:24:00',
        'state' => $state,
        'findings' => [],
        'on_chain' => ['checked' => true, 'content_hash' => $anchored, 'status' => 'active'],
        'chain' => ['complete' => true, 'reachable' => true, 'problem' => null, 'chain_id' => 1337, 'genesis' => null, 'head_block' => 1301],
        'diff' => [],
        'anchors' => [],
        'label' => 'TN-7K2P-Q9XD',
    ];
};
$ivPanel = static fn (array $record, array $over = []): array => $over + [
    'type' => (string) $record['type'],
    'id' => (string) $record['id'],
    'mode' => 'full',
    'record' => $record,
    'demo' => true,
    'restorable' => $record['state'] === 'mismatch',
    'demo_field' => 'start_date',
    'demo_days' => 90,
    'fingerprint' => 'sample',
    'checked_at' => '2026-09-27 07:41:03',
];
$ivSamples = [
    'Matches the chain (demo mode offers "Simulate tampering")' => $ivPanel($ivRecord('match')),
    'Tampered: the field-level diff, and "Restore"' => $ivPanel($ivRecord('mismatch', [
        'findings' => [['code' => 'commitment_mismatch', 'fields' => ['start_date']]],
        'diff' => [['field' => 'start_date', 'committed' => '2026-04-01', 'current' => '2026-01-01']],
    ])),
    'Awaiting anchor (an edit on its way to the chain)' => $ivPanel($ivRecord('pending', [
        'recomputed' => $ivHash('newer'),
        'findings' => [['code' => 'awaiting_anchor', 'action' => 'renew_tenancy', 'fields' => ['end_date']]],
        'diff' => [['field' => 'end_date', 'committed' => '2027-03-31', 'current' => '2027-09-30']],
    ]), ['demo' => false]),
    'Embedded on a record page (a certificate), without a chain read' => $ivPanel($ivRecord('match', [
        'type' => 'certificate', 'label' => 'POR-2026-FSL376', 'chain' => null,
        'on_chain' => ['checked' => false, 'content_hash' => null, 'status' => null],
    ]), ['mode' => 'embed', 'demo' => false]),
];
?>
<section class="ds-section" id="integrity" aria-labelledby="ds-integrity">
<h2 id="ds-integrity">Integrity panels</h2>
<p class="ds-intro">One record against the chain, as a verdict you can read from across the room: a green shield when the
    register still hashes to the anchored commitment, red with the field-level diff when it does not, gold while a
    change is on its way. The three hashes are grouped in eights so a person can compare them by eye.</p>

<div class="ds-row">
    <?php foreach (['match', 'pending', 'mismatch', 'failed'] as $ivState): ?>
        <?php $seal = ['state' => $ivState, 'size' => 'xl', 'label' => ucfirst($ivState)]; require dirname(__DIR__) . '/chain/integrity/_seal.php'; ?>
    <?php endforeach; ?>
</div>

<div class="stack-lg">
    <?php foreach ($ivSamples as $ivTitle => $panel): ?>
        <h3 class="ds-label"><?= e($ivTitle) ?></h3>
        <?php require dirname(__DIR__) . '/chain/integrity/_panel.php'; ?>
    <?php endforeach; ?>
</div>
</section>
