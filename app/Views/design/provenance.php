<?php
/**
 * Design gallery: the Certificate Provenance Timeline and the public "Verify independently" panel (chain.css §5a;
 * chain/provenance/_timeline.php, _compact.php, verify/_chain-proof.php), in /_design (?only=provenance). Sample data
 * only, in the shapes ProvenanceService and PublicChainVerification return: every node state (signed, both parties,
 * imported, on its way, not anchored, computed by the contract, integrity verified and mismatch), the compact rail on
 * an ink hero, and the verify panel agreeing, disagreeing and with the chain unavailable. The samples point their
 * live status at nothing: they never poll (none is marked pending to the script: data-pv-status is empty).
 */

$pvTx = static fn (string $seed): string => '0x' . substr(hash('sha256', 'tx' . $seed) . hash('sha256', 'tx2' . $seed), 0, 64);
$pvHash = static fn (string $seed): string => '0x' . hash('sha256', $seed);
$pvStep = static function (array $over) use ($pvTx, $pvHash): array {
    $id = (string) ($over['id'] ?? 'n');
    $block = $over['block_number'] ?? null;

    return $over + [
        'kind' => 'event',
        'record' => 'property',
        'event' => null,
        'short' => 'Step',
        'subject' => null,
        'stage' => null,
        'actor' => ['label' => 'POTVMS', 'role' => 'system', 'you' => false, 'role_word' => 'system'],
        'time' => '2026-09-25 10:12:00',
        'tx_hash' => $block === null ? null : $pvTx($id),
        'committed' => $pvHash('c' . $id),
        'both_parties' => false,
        'imported' => false,
        'reenactment' => false,
        'note' => null,
        'details' => $block === null ? [] : [
            ['label' => 'Committed hash', 'value' => $pvHash('c' . $id), 'hash' => true, 'lead' => true],
            ['label' => 'Transaction', 'value' => $pvTx($id), 'hash' => true],
            ['label' => 'Block', 'value' => number_format((int) $block) . ' · 25 Sep 2026, 10:12:00', 'hash' => false],
            ['label' => 'Gas used', 'value' => '122,781', 'hash' => false],
        ],
        'line' => 'solid',
        'last' => false,
    ];
};
$pvSample = static function (string $type, array $nodes, array $summary, array $over = []): array {
    $count = count($nodes);
    foreach ($nodes as $i => $node) {
        $nodes[$i]['last'] = $i === $count - 1;
        $next = $nodes[$i + 1]['state'] ?? null;
        $nodes[$i]['line'] = in_array($node['state'], ['pending', 'failed'], true) || in_array($next, ['pending', 'failed'], true) ? 'faint' : 'solid';
    }

    return $over + [
        'type' => $type,
        'id' => '00000000-0000-4000-8000-0000000000' . str_pad((string) $count, 2, '0', STR_PAD_LEFT),
        'records' => [
            'property' => ['id' => 'p', 'key' => null, 'label' => null],
            'tenancy' => ['id' => 't', 'key' => null, 'label' => 'TN-7K2P-Q9XD'],
            'certificate' => ['id' => 'c', 'key' => null, 'label' => 'POR-2026-DEMO01'],
        ],
        'nodes' => $nodes,
        'summary' => $summary + ['steps' => 0, 'pending' => 0, 'failed' => 0, 'first_block' => null, 'latest_block' => null,
            'attestation' => 'none', 'endorsed' => false, 'reenactment' => false, 'integrity' => null],
        'available' => true,
        'chain_reachable' => true,
        'chain_id' => 1337,
        'status_url' => '',
        'pending' => false,
        'signature' => 'sample',
        'built_at' => '2026-09-27 14:32:00',
    ];
};
$landlord = ['label' => 'Landlord · Kopje Property Managers', 'role' => 'landlord', 'you' => false, 'role_word' => 'landlord'];
$council = ['label' => 'Harare City Council', 'role' => 'council', 'you' => false, 'role_word' => 'council'];
$tenant = ['label' => 'Tenant (you)', 'role' => 'tenant', 'you' => true, 'role_word' => 'tenant'];
$integrityActor = ['label' => 'POTVMS integrity check', 'role' => 'system', 'you' => false, 'role_word' => 'system'];

$live = $pvSample('certificate', [
    $pvStep(['id' => 'a1', 'title' => 'Property anchored', 'short' => 'Anchored', 'state' => 'confirmed', 'record' => 'property', 'actor' => $landlord, 'block_number' => 1204]),
    $pvStep(['id' => 'a2', 'title' => 'Council endorsed', 'short' => 'Endorsed', 'state' => 'confirmed', 'record' => 'property', 'actor' => $council, 'block_number' => 1207]),
    $pvStep(['id' => 'a3', 'title' => 'Tenancy proposed', 'short' => 'Proposed', 'state' => 'confirmed', 'record' => 'tenancy', 'actor' => $landlord, 'block_number' => 1251,
        'note' => 'Term 1 Oct 2026 – 30 Sep 2027']),
    $pvStep(['id' => 'a4', 'title' => 'Tenancy confirmed', 'short' => 'Confirmed', 'state' => 'confirmed', 'record' => 'tenancy', 'actor' => $tenant, 'block_number' => 1253,
        'both_parties' => true, 'note' => 'Both parties have signed: neither could create this record alone']),
    $pvStep(['id' => 'a5', 'kind' => 'anchor', 'title' => 'Certificate issue sent', 'short' => 'Sent', 'state' => 'pending', 'stage' => 'pending', 'record' => 'certificate',
        'block_number' => null, 'tx_hash' => $pvTx('a5'), 'note' => 'Sent to the chain, waiting for a block']),
    $pvStep(['id' => 'integrity', 'kind' => 'integrity', 'title' => 'Integrity verified', 'short' => 'Verified', 'state' => 'verified', 'record' => 'integrity',
        'actor' => $integrityActor, 'block_number' => null, 'time' => '2026-09-27 14:32:00',
        'note' => 'Recomputed from the register just now: every record hashes to the commitment the chain recorded',
        'details' => [['label' => 'Property', 'value' => 'Hashes match', 'hash' => false], ['label' => 'Tenancy', 'value' => 'Hashes match', 'hash' => false],
            ['label' => 'Last full check', 'value' => '27 Sep 2026, 02:00 (nightly): these records passed', 'hash' => false]], 'records' => [], 'viewer_admin' => false]),
], ['steps' => 4, 'pending' => 1, 'first_block' => 1204, 'latest_block' => 1253, 'attestation' => 'two_party', 'integrity' => 'verified']);

$history = $pvSample('certificate', [
    $pvStep(['id' => 'b1', 'title' => 'Imported record (pre-chain)', 'short' => 'Imported', 'state' => 'imported',
        'block_number' => 96, 'imported' => true, 'note' => 'Imported as endorsed by the council']),
    $pvStep(['id' => 'b2', 'title' => 'Imported record (pre-chain)', 'short' => 'Imported', 'state' => 'imported',
        'record' => 'tenancy', 'block_number' => 131, 'imported' => true, 'note' => 'Term 1 Mar 2024 – 28 Feb 2026']),
    $pvStep(['id' => 'b3', 'title' => 'Imported record (pre-chain)', 'short' => 'Imported', 'state' => 'imported',
        'record' => 'certificate', 'block_number' => 188, 'imported' => true, 'note' => 'Valid until 31 Aug 2025']),
    $pvStep(['id' => 'd-expired', 'kind' => 'derived', 'title' => 'Expired on chain', 'short' => 'Expired', 'state' => 'derived', 'record' => 'certificate',
        'actor' => ['label' => 'The contract, from the time', 'role' => 'contract', 'you' => false, 'role_word' => 'contract'], 'block_number' => null, 'committed' => null,
        'time' => '2025-08-31 00:00:00', 'note' => 'Past its expiry, so the contract reads it as expired',
        'details' => [['label' => 'Transaction', 'value' => 'None: CertificateRegistry.verify computes this from block.timestamp when it is asked', 'hash' => false]]]),
    $pvStep(['id' => 'b5', 'kind' => 'anchor', 'title' => 'Certificate revocation not anchored', 'short' => 'Failed', 'state' => 'failed', 'stage' => 'failed', 'record' => 'certificate',
        'block_number' => null, 'committed' => null, 'note' => 'The certificate is not valid on chain, so it cannot be revoked there.']),
    $pvStep(['id' => 'integrity', 'kind' => 'integrity', 'title' => 'Integrity mismatch', 'short' => 'Mismatch', 'state' => 'mismatch', 'record' => 'integrity',
        'actor' => $integrityActor, 'block_number' => null, 'committed' => null,
        'note' => 'The register no longer hashes to what was anchored: POTVMS\'s integrity checks report it to the administrator',
        'details' => [['label' => 'Tenancy', 'value' => 'Does not match what was anchored', 'hash' => false]], 'records' => [], 'viewer_admin' => false]),
], ['steps' => 3, 'failed' => 1, 'first_block' => 96, 'latest_block' => 188, 'attestation' => 'imported', 'integrity' => 'mismatch']);

$empty = $pvSample('property', [], [], ['chain_reachable' => false]);

$proofBase = [
    'key' => '0x' . hash('sha256', 'key'),
    'key_formula' => 'keccak256("potvms:certificate:" + the code in the verification link)',
    'available' => true,
    'reason' => null,
    'contract' => ['name' => 'CertificateRegistry', 'address' => '0x254dffcd3277c0b1660f6d42efbb754edababc2b', 'chain_id' => 1337, 'network' => 'POTVMS development chain'],
    'calls' => [
        'verify' => ['signature' => 'verify(bytes32)', 'selector' => '0x75e36616', 'data' => '0x75e36616', 'abi' => '{"type":"function","name":"verify","stateMutability":"view","inputs":[{"name":"key","type":"bytes32"}],"outputs":[{"name":"status","type":"uint8"},{"name":"issuedAt","type":"uint64"},{"name":"expiresAt","type":"uint64"},{"name":"blockNumber","type":"uint256"}]}',
            'request' => '{"jsonrpc":"2.0","id":1,"method":"eth_call","params":[{"to":"0x254dffcd3277c0b1660f6d42efbb754edababc2b","data":"0x75e36616…"},"latest"]}', 'curl' => null],
        'provenanceOf' => ['signature' => 'provenanceOf(bytes32)', 'selector' => '0x627b7043', 'data' => '0x627b7043', 'abi' => '{}',
            'request' => '{"jsonrpc":"2.0","id":1,"method":"eth_call","params":[{"to":"0x254dffcd3277c0b1660f6d42efbb754edababc2b","data":"0x627b7043…"},"latest"]}', 'curl' => null],
    ],
    'rpc_url' => null,
    'status' => 'valid',
    'issued_at' => '2026-09-25 10:12:00',
    'expires_at' => '2026-12-24 10:12:00',
    'block_number' => 1288,
    'provenance' => 'two_party',
    'reenactment' => true,
    'content_hash' => '0x' . hash('sha256', 'content'),
    'issue' => ['event' => 'CertificateIssued', 'tx_hash' => $pvTx('issue'), 'block_number' => 1288, 'anchored_at' => '2026-09-25 10:12:04'],
    'revocation' => null,
    'answer' => [
        ['name' => 'status', 'word' => str_pad('1', 64, '0', STR_PAD_LEFT), 'value' => '1', 'means' => 'Valid (0 unknown, 1 valid, 2 expired, 3 revoked)'],
        ['name' => 'issuedAt', 'word' => str_pad(dechex(1790327520), 64, '0', STR_PAD_LEFT), 'value' => '1790327520', 'means' => '2026-09-25 10:12:00 (Africa/Harare)'],
        ['name' => 'expiresAt', 'word' => str_pad(dechex(1798103520), 64, '0', STR_PAD_LEFT), 'value' => '1798103520', 'means' => '2026-12-24 10:12:00 (Africa/Harare)'],
        ['name' => 'blockNumber', 'word' => str_pad(dechex(1288), 64, '0', STR_PAD_LEFT), 'value' => '1288', 'means' => 'The block that anchored it'],
    ],
    'raw_result' => '0x…',
    'register_status' => 'valid',
    'agrees' => true,
    'stricter' => null,
    'checked_at' => '2026-09-27 14:32:00',
];
?>
<section class="ds-section" id="provenance" aria-labelledby="ds-provenance">
<h2 id="ds-provenance">Provenance and independent verification</h2>
<p class="ds-intro">A record's chain of custody, in the order the chain recorded it: ink nodes for signed steps, the gold
    pill where both parties signed, hollow nodes for imported history, a pulsing gold node for a step on its way, and the
    integrity check last. Every state carries a word as well as a colour. The public panel puts the register's answer
    and the contract's side by side, then hands a sceptical verifier everything needed to ask the chain directly.</p>

<div class="dash">
    <?php $provenance = $live; $provenanceOptions = ['class' => 'span-12', 'id' => 'ds-pv-live']; require __DIR__ . '/../chain/provenance/_timeline.php'; ?>
    <?php $provenance = $history; $provenanceOptions = ['class' => 'span-12', 'id' => 'ds-pv-history']; require __DIR__ . '/../chain/provenance/_timeline.php'; ?>
    <?php $provenance = $empty; $provenanceOptions = ['class' => 'span-12', 'id' => 'ds-pv-empty']; require __DIR__ . '/../chain/provenance/_timeline.php'; ?>

    <section class="focus-panel focus-panel-ink span-12" aria-label="Compact provenance on the tenant's hero">
        <div class="focus-copy">
            <p class="eyebrow">Your proof of residence</p>
            <h3 class="focus-title">Your certificate is valid.</h3>
            <?php $provenance = $live; $provenanceHref = '#ds-pv-live'; require __DIR__ . '/../chain/provenance/_compact.php'; ?>
        </div>
    </section>
</div>

<div class="ds-public-sample">
    <?php $proof = $proofBase; $viIdPrefix = 'ds-vi-agree'; require __DIR__ . '/../verify/_chain-proof.php'; ?>
    <?php $proof = ['status' => 'revoked', 'provenance' => 'imported', 'reenactment' => false, 'agrees' => false, 'stricter' => 'revoked',
        'revocation' => ['tx_hash' => $pvTx('revoke'), 'block_number' => 1301, 'reason' => 'ADMIN_REVOKED', 'revoked_at' => '2026-09-26 09:00:00']] + $proofBase;
    $viIdPrefix = 'ds-vi-disagree';
    require __DIR__ . '/../verify/_chain-proof.php'; ?>
    <?php $proof = ['available' => false, 'reason' => 'chain_unreachable', 'status' => null, 'answer' => [], 'agrees' => null] + $proofBase;
    $viIdPrefix = 'ds-vi-down';
    require __DIR__ . '/../verify/_chain-proof.php'; ?>
</div>
</section>
