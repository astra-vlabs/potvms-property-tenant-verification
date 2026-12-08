<?php
/**
 * Design gallery: the ZRP grant monitor's cards in every state (prompt feature 9; chain.css §5d; the page is
 * zrp/monitor/index.php). Sample data only, relative to now: a live grant, one ending within 72 hours, one whose
 * supervisor has revoked it in POTVMS and is signing the on-chain revocation (a static chain-action sample, which
 * wallet.js does not bind), and one the contract no longer confirms. zrp-monitor.js ticks the sample rings too.
 * Nothing here reads the chain or the register.
 */
$gNow = time();
$gBits = static fn (int $mask): array => [
    ['bit' => 4, 'on' => ($mask & 4) !== 0, 'scope' => 'tenancy_history'],
    ['bit' => 2, 'on' => ($mask & 2) !== 0, 'scope' => 'current_residence'],
    ['bit' => 1, 'on' => ($mask & 1) !== 0, 'scope' => 'identity_summary'],
];
$gCountdown = static function (int $start, int $end, bool $live) use ($gNow): array {
    $remaining = max(0, $end - $gNow);
    $open = $live && $remaining > 0;
    $fraction = $open ? min(1.0, $remaining / max(1, $end - $start)) : 0.0;
    [$text, $unit] = $open ? \App\Services\Chain\Zrp\GrantCountdown::short($remaining) : ['Ended', ''];

    return [
        'start' => $start, 'end' => $end, 'now' => $gNow, 'remaining' => $open ? $remaining : 0, 'total' => max(1, $end - $start),
        'fraction' => $fraction, 'dash' => round($fraction * 100, 2), 'text' => $text, 'unit' => $unit,
        'words' => $open ? \App\Services\Chain\Zrp\GrantCountdown::words($remaining) . ' left' : 'no longer active on chain',
        'tone' => $open ? ($remaining <= 72 * 3600 ? 'warning' : 'ink') : 'lapsed', 'soon' => $open && $remaining <= 72 * 3600,
    ];
};
$gHistory = static function (int $requested, int $decided, ?array $extra = null) use ($gNow): array {
    $rows = [
        ['label' => 'Approved on chain', 'stage' => 'applied', 'block' => $decided, 'at' => $gNow - 5 * 86400,
            'tx_hash' => '0x9b2c41d7e0a3f5b6c8d9e1f2a3b4c5d6e7f8091a2b3c4d5e6f708192a3b4c5d6', 'actor_name' => 'Insp. Ruvimbo Gumbo'],
        ['label' => 'Requested on chain', 'stage' => 'applied', 'block' => $requested, 'at' => $gNow - 5 * 86400 - 3600,
            'tx_hash' => '0x4e8d7c6b5a49382716f5e4d3c2b1a09f8e7d6c5b4a3928171605f4e3d2c1b0a9', 'actor_name' => 'Sgt. Blessing Chikomo'],
    ];

    return $extra === null ? $rows : array_merge([$extra], $rows);
};
$gGrant = static function (array $over) use ($gBits, $gHistory): array {
    $mask = $over['mask'] ?? 3;
    unset($over['mask']);

    return $over + [
        'id' => '00000000-0000-4000-8000-0000000000a1',
        'reference' => 'IA-2026-SAMPLE',
        'officer_name' => 'Sgt. Blessing Chikomo',
        'db_status' => 'approved',
        'subjects' => [['display' => 'Subject A', 'status' => 'approved']],
        'subject_count' => 1,
        'approved_subject_count' => 1,
        'chain' => ['state' => 'active', 'scope_mask' => $mask, 'scope_bits' => $gBits($mask), 'mismatch' => null,
            'history' => $gHistory(249, 250), 'extended' => 0],
        'live' => ['active' => true, 'status' => 'APPROVED'],
        'live_state' => 'active',
        'step' => null,
        'can_revoke' => true,
        'own_request' => false,
        'can_chain_revoke' => false,
    ];
};
$gSamples = [
    $gGrant([
        'reference' => 'IA-2026-U7PTXB',
        'countdown' => $gCountdown($gNow - 5 * 86400, $gNow + 9 * 86400 + 4 * 3600, true),
        'subjects' => [['display' => 'Subject A', 'status' => 'approved'], ['display' => 'Witness (driver)', 'status' => 'approved']],
        'subject_count' => 2,
        'approved_subject_count' => 2,
    ]),
    $gGrant([
        'id' => '00000000-0000-4000-8000-0000000000a2',
        'reference' => 'IA-2026-GZSR2T',
        'mask' => 2,
        'countdown' => $gCountdown($gNow - 12 * 86400, $gNow + 30 * 3600 + 12 * 60, true),
    ]),
    $gGrant([
        'id' => '00000000-0000-4000-8000-0000000000a3',
        'reference' => 'IA-2026-SJQVUS',
        'db_status' => 'revoked',
        'can_revoke' => false,
        'countdown' => $gCountdown($gNow - 3 * 86400, $gNow + 11 * 86400, true),
        'chain' => ['state' => 'active', 'scope_mask' => 3, 'scope_bits' => $gBits(3), 'extended' => 0,
            'mismatch' => ['tone' => 'warning', 'code' => 'chain_still_active', 'text' => 'Access has ended in POTVMS, but the grant is still'
                . ' active on chain. No data is released (POTVMS says no), and a supervisor can revoke it on chain so the public record matches.'],
            'history' => $gHistory(251, 252, ['label' => 'Revocation awaiting signature', 'stage' => 'signing', 'block' => null, 'at' => null,
                'tx_hash' => null, 'actor_name' => 'Insp. Ruvimbo Gumbo'])],
        'step' => [
            'id' => '00000000-0000-4000-8000-0000000000b3', 'action' => 'revoke_access', 'path' => 'A', 'contract' => 'InvestigativeAccess',
            'function' => 'revoke', 'to' => '0xd833215cbcc3f914bd1c9ece3ee7bf8b14f841bb', 'data' => '0x5a7b' . str_repeat('3c1d', 16),
            'chain_id' => 1337, 'chain_hex' => '0x539', 'from' => '0xaca94ef8bd5ffee41947b4585a84bda5a3d3da6e', 'status' => 'pending',
            'stage' => 'signing', 'tx_hash' => null, 'block_number' => null, 'last_error' => null, 'error_text' => null, 'retryable' => true,
            'applied' => false, 'status_url' => '/chain/anchors/sample', 'post_url' => '/chain/anchors/sample/tx', 'wallet_url' => '/account/wallet',
            'network' => ['chain_id' => 1337, 'chain_hex' => '0x539', 'name' => 'POTVMS development chain', 'rpc_url' => 'http://127.0.0.1:8545', 'currency' => 'ETH'],
            'errors' => [], 'title' => 'Sign the revocation on chain',
            'lead' => 'Access has already ended in POTVMS. Signing records the revocation on chain too, so the public record matches.',
            'button' => 'Sign the revocation', 'done_url' => null, 'return_url' => null, 'static' => true,
        ],
    ]),
    $gGrant([
        'id' => '00000000-0000-4000-8000-0000000000a4',
        'reference' => 'IA-2026-B7W49F',
        'live' => ['active' => false, 'status' => 'EXPIRED'],
        'live_state' => 'ended',
        'db_status' => 'expired',
        'can_revoke' => false,
        'countdown' => $gCountdown($gNow - 16 * 86400, $gNow - 2 * 86400, false),
    ]),
];
?>
<section class="ds-section" id="zrp-monitor" aria-labelledby="ds-zrp-monitor">
<h2 id="ds-zrp-monitor">Grant monitor</h2>
<p class="ds-intro">A supervisor's grants as the InvestigativeAccess contract answers for them. The ring is the part of the
    grant's window still open and runs down to the expiry the contract holds: ink while it runs, gold within 72 hours, grey
    once the contract stops confirming it. Revoking ends access in POTVMS at once and then offers the on-chain signature.</p>
<div class="zrp-mon-grid">
    <?php foreach ($gSamples as $grant): ?>
        <?php require dirname(__DIR__) . '/zrp/monitor/_grant.php'; ?>
    <?php endforeach; ?>
</div>
<?php unset($grant, $gSamples, $gGrant, $gHistory, $gCountdown, $gBits, $gNow); ?>
<script src="<?= e(asset('js/chain/zrp-monitor.js')) ?>" defer></script>
</section>
