<?php
/**
 * Design gallery — the chain layer's core components (docs/CHAIN-ARCHITECTURE.md §16; chain.css §1), rendered
 * inside /_design (?only=chain): the development-chain banner in its states, and one user-signed chain step
 * (partials/chain-action.php) at each stage of its Transaction Lifecycle Indicator. Sample data only; the
 * samples are marked static, so wallet.js does not bind them.
 */
$chainSample = static function (string $stage, array $over = []): array {
    $tx = '0x7a3f19c0de4b5a6e8d2f1c3b5a7e9d0c2f4b6a8e0d2c4f6b8a0e2d4c6f8b0a3f';

    return $over + [
        'id' => '00000000-0000-4000-8000-00000000000' . strlen($stage),
        'action' => 'confirm_tenancy',
        'path' => 'A',
        'contract' => 'TenancyAttestation',
        'function' => 'confirmTenancy',
        'to' => '0x5b1869d9a4c187f2eaa108f3062412ecf0526b24',
        'data' => '0x8f0e1d2c' . str_repeat('0a1b2c3d', 16),
        'chain_id' => 1337,
        'chain_hex' => '0x539',
        'from' => '0xd03ea8624c8c5987235048901fb614fdca89b117',
        'status' => $stage === 'signing' ? 'pending' : 'confirmed',
        'stage' => $stage,
        'tx_hash' => $stage === 'signing' ? null : $tx,
        'block_number' => in_array($stage, ['pending', 'signing'], true) ? null : 1253,
        'last_error' => null,
        'error_text' => null,
        'retryable' => in_array($stage, ['signing', 'failed'], true),
        'applied' => $stage === 'applied',
        'status_url' => '/chain/anchors/sample',
        'post_url' => '/chain/anchors/sample/tx',
        'wallet_url' => '/account/wallet',
        'network' => ['chain_id' => 1337, 'chain_hex' => '0x539', 'name' => 'POTVMS development chain', 'rpc_url' => 'http://127.0.0.1:8545', 'currency' => 'ETH'],
        'errors' => [],
        'title' => 'Confirm this tenancy on chain',
        'lead' => 'Your wallet signs the confirmation, so the record needs both you and your landlord. No one can make it for you.',
        'button' => 'Sign with MetaMask',
        'done_url' => null,
        'return_url' => null,
        'static' => true,
    ];
};
$chainBannerSamples = [
    ['state' => 'development', 'chain_id' => 1337, 'label' => 'Development chain', 'reachable' => true, 'reachable_text' => 'Chain reachable', 'demo' => true],
    ['state' => 'development', 'chain_id' => 1337, 'label' => 'Development chain', 'reachable' => false,
        'reachable_text' => 'Chain unreachable: records still save and wait to be anchored', 'demo' => false],
    ['state' => 'refused', 'chain_id' => 1, 'label' => 'Blockchain checks off', 'reachable' => null, 'reachable_text' => null, 'demo' => false],
];
?>
<section class="ds-section" id="chain" aria-labelledby="ds-chain">
<h2 id="ds-chain">Chain layer</h2>
<p class="ds-intro">The dev-chain banner sits under the top bar on every page while POTVMS talks to the Ganache chain: calm,
    honest and compact, never an alarm. A user-signed step shows its lifecycle (sign, submitted, pending, confirmed) with
    the decoded reason when it fails, and always a way out: try again, stop waiting, or sign without MetaMask.</p>

<div class="stack-lg">
    <?php foreach ($chainBannerSamples as $chainBannerSample): ?>
        <?php
        $chain = ['enabled' => true, 'banner' => $chainBannerSample + [
            'text' => $chainBannerSample['state'] === 'refused'
                ? 'The configured chain is not the development chain and production use has not been allowed, so POTVMS is not talking to it. Records save as usual.'
                : 'A local test network (chain 1337). Its keys are public test keys with no value: this shows the mechanism, not a production trust model.',
            'detail' => null,
        ]];
        require dirname(__DIR__) . '/partials/chain-banner.php';
        ?>
    <?php endforeach; ?>

    <?php
    foreach (['signing', 'pending', 'applied'] as $chainStage) {
        $chainAction = $chainSample($chainStage);
        require dirname(__DIR__) . '/partials/chain-action.php';
    }
    // A system-signed (Path B) write the page follows after a save: queued, POTVMS signs it (§20).
    $chainAction = $chainSample('queued', [
        'id' => '00000000-0000-4000-8000-00000000000b',
        'action' => 'issue_certificate',
        'path' => 'B',
        'status' => 'pending',
        'tx_hash' => null,
        'block_number' => null,
        'retryable' => false,
        'from' => null,
        'title' => 'Certificate on chain',
        'lead' => 'POTVMS anchors the certificate with its own system key. No wallet is needed; this follows it until the chain has confirmed it.',
    ]);
    require dirname(__DIR__) . '/partials/chain-action.php';
    $chainAction = $chainSample('failed', [
        'status' => 'reverted',
        'last_error' => 'TenancyOverlap',
        'error_text' => 'Another active tenancy already occupies this space for these dates.',
        'block_number' => 1251,
    ]);
    require dirname(__DIR__) . '/partials/chain-action.php';
    unset($chain, $chainAction, $chainBanner, $chainState, $chainStage, $chainBannerSample, $chainBannerSamples, $chainSample);
    ?>
</div>
</section>
