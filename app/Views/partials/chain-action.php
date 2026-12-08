<?php
/**
 * One user-signed chain step with its Transaction Lifecycle Indicator (docs/CHAIN-ARCHITECTURE.md §16, prompt
 * feature 5). Domain views render it from the data AnchorService::viewData() builds:
 *
 *   // controller
 *   'chainAction' => $anchors->viewData($request, ['title' => 'Confirm on chain', 'done_url' => url('/tenant/tenancies/' . $id)]),
 *   // view
 *   <?php require __DIR__ . '/../../partials/chain-action.php'; ?>
 *
 * MARKUP CONTRACT (wallet.js binds every [data-chain-action]; other chain scripts may too):
 *   data-chain-anchor        the chain_anchors id
 *   data-chain-to            the contract address (lowercase 0x)
 *   data-chain-data          the calldata PHP encoded (0x…); sent exactly as is
 *   data-chain-id            decimal chain id; data-chain-hex its 0x form; data-chain-name / -rpc / -currency for
 *                            wallet_addEthereumChain
 *   data-chain-from          the wallet the account linked: the only sender the indexer accepts
 *   data-chain-status-url    GET: the indicator's JSON (AnchorLifecycleService::status)
 *   data-chain-post-url      POST tx_hash (+ _token from the form inside): the browser reports the transaction
 *   data-chain-stage         signing | queued | pending | confirmed | applied | failed (server state at render)
 *   data-chain-tx            the transaction hash, when one is recorded
 *   data-chain-retryable     1 when a (new) transaction may be sent
 *   data-chain-done-url      optional: where to go once POTVMS has applied it
 *   data-chain-errors        JSON {selector: {name, text}} of the contract's custom errors (preflight decoding)
 *   data-chain-static        a sample (the design gallery): drawn, never bound
 *   data-chain-autostart     "1" on the page a save led to (ChainAutostart; §20): wallet.js calls send() by itself
 *                            as the page loads (MetaMask opens with the transaction), scrolls the step into view and
 *                            focuses it. Rendered once, for the step's own actor, only while the stage is signing;
 *                            wallet.js also sends it at most once per anchor per tab (sessionStorage), never without
 *                            a wallet provider (the honest "MetaMask is not available" message stays), and the send
 *                            button stays for retries. Path B steps (queued: POTVMS signs) never carry it.
 * Inside: [data-chain-steps] > li[data-step=sign|submit|mine|confirm] (the indicator), [data-chain-message]
 * (aria-live), [data-chain-send] (primary), [data-chain-retry], [data-chain-cancel], and a no-JavaScript form
 * (paste a transaction hash) with the CSRF token wallet.js reuses.
 *
 * @var array<string, mixed> $chainAction AnchorService::viewData()
 */

$ca = $chainAction;
$short = static fn (?string $hex): string => $hex === null ? '' : substr($hex, 0, 10) . '…' . substr($hex, -6);
$stageOrder = ['signing' => 0, 'queued' => 0, 'pending' => 2, 'confirmed' => 3, 'applied' => 4, 'failed' => -1];
$reached = $stageOrder[$ca['stage']] ?? 0;
$failedAt = $ca['tx_hash'] === null ? 1 : 3;
$systemSigned = $ca['path'] !== 'A';
$steps = [
    'sign' => $systemSigned ? ['Queued', 'POTVMS signs it with its own key'] : ['Sign in your wallet', 'MetaMask asks you to confirm'],
    'submit' => ['Submitted', $ca['tx_hash'] !== null ? $short($ca['tx_hash']) : 'Transaction sent to the chain'],
    'mine' => ['Pending', $ca['block_number'] !== null ? 'Block ' . number_format((int) $ca['block_number']) : 'Waiting for a block'],
    'confirm' => ['Confirmed', $ca['applied'] ? 'Recorded in POTVMS' : 'Checked against the chain'],
];
$messages = [
    'signing' => 'Ready. Nothing has been sent yet: your wallet will show exactly this transaction before you sign it.',
    'queued' => 'Queued: POTVMS sends this to the chain for you. No wallet is needed; this page follows it until it is confirmed.',
    'pending' => 'Sent. Waiting for the chain to include and confirm it.',
    'confirmed' => 'Confirmed on chain. POTVMS is recording it now.',
    'applied' => 'Done. The chain holds this, and POTVMS has recorded it.',
    'failed' => $ca['error_text'] ?? 'This did not go through.',
];
$stateClass = match ($ca['stage']) {
    'applied', 'confirmed' => 'is-good',
    'failed' => 'is-bad',
    default => '',
};
$badge = match ($ca['stage']) {
    'applied' => ['Done', 'success'],
    'confirmed' => ['Confirmed', 'success'],
    'pending' => ['Pending', 'warning'],
    'failed' => ['Did not go through', 'danger'],
    'queued' => ['Queued', 'info'],
    default => ['Awaiting your signature', 'warning'],
};
$titleId = 'chain-action-' . $ca['id'];
?>
<section class="chain-action <?= e($stateClass) ?>" aria-labelledby="<?= e($titleId) ?>" data-chain-action
         data-chain-anchor="<?= e($ca['id']) ?>"
         data-chain-to="<?= e($ca['to']) ?>"
         data-chain-data="<?= e($ca['data']) ?>"
         data-chain-id="<?= e($ca['chain_id']) ?>"
         data-chain-hex="<?= e($ca['chain_hex']) ?>"
         data-chain-name="<?= e($ca['network']['name']) ?>"
         data-chain-rpc="<?= e($ca['network']['rpc_url']) ?>"
         data-chain-currency="<?= e($ca['network']['currency']) ?>"
         data-chain-from="<?= e($ca['from'] ?? '') ?>"
         data-chain-status-url="<?= e(url($ca['status_url'])) ?>"
         data-chain-post-url="<?= e(url($ca['post_url'])) ?>"
         data-chain-stage="<?= e($ca['stage']) ?>"
         data-chain-tx="<?= e($ca['tx_hash'] ?? '') ?>"
         data-chain-retryable="<?= $ca['retryable'] ? '1' : '0' ?>"
         data-chain-wallet-url="<?= e(url($ca['wallet_url'])) ?>"
         <?= $ca['done_url'] !== null ? 'data-chain-done-url="' . e($ca['done_url']) . '"' : '' ?>
         <?= !empty($ca['static']) ? 'data-chain-static' : '' ?>
         <?= !empty($ca['autostart']) && $ca['path'] === 'A' && $ca['stage'] === 'signing' ? 'data-chain-autostart="1" tabindex="-1"' : '' ?>
         data-chain-errors="<?= e(json_encode($ca['errors'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) ?>">
    <div class="chain-action-head">
        <span class="chain-action-icon"><?= icon('nodes') ?></span>
        <div class="chain-action-copy">
            <h3 class="chain-action-title" id="<?= e($titleId) ?>"><?= e($ca['title']) ?></h3>
            <p class="chain-action-lead"><?= e($ca['lead']) ?></p>
        </div>
        <span class="badge badge-<?= e($badge[1]) ?>" data-chain-badge><?= e($badge[0]) ?></span>
    </div>

    <ol class="chain-steps" data-chain-steps aria-label="Transaction progress">
        <?php $n = 0; ?>
        <?php foreach ($steps as $key => [$stepLabel, $stepNote]): ?>
            <?php
            $n++;
            $class = $ca['stage'] === 'failed'
                ? ($n < $failedAt ? 'is-done' : ($n === $failedAt ? 'is-failed' : ''))
                : ($n <= $reached ? 'is-done' : ($n === $reached + 1 ? 'is-current' : ''));
            if ($ca['stage'] === 'pending' && $key === 'mine') {
                $class = 'is-current is-busy';
            }
            ?>
            <li class="<?= e($class) ?>" data-step="<?= e($key) ?>"<?= str_contains($class, 'is-current') ? ' aria-current="step"' : '' ?>>
                <span class="chain-step-label"><?= e($stepLabel) ?></span>
                <span class="chain-step-note" data-step-note><?= e($stepNote) ?></span>
            </li>
        <?php endforeach; ?>
    </ol>

    <p class="chain-message <?= e($stateClass) ?>" data-chain-message role="status" aria-live="polite">
        <?= icon($ca['stage'] === 'failed' ? 'alert-triangle' : ($stateClass === 'is-good' ? 'check-circle' : 'info')) ?>
        <span><?= e($messages[$ca['stage']] ?? '') ?><?php if ($ca['stage'] === 'failed' && $ca['last_error'] !== null): ?> <span class="chain-code"><?= e($ca['last_error']) ?></span><?php endif; ?></span>
    </p>

    <div class="actions">
        <?php if ($ca['path'] === 'A'): ?>
            <button type="button" class="btn btn-primary" data-chain-send hidden><?= icon('key') ?><?= e($ca['button']) ?></button>
            <button type="button" class="btn" data-chain-retry hidden><?= icon('refresh') ?>Try again</button>
            <button type="button" class="btn btn-ghost" data-chain-cancel hidden>Stop waiting</button>
        <?php endif; ?>
        <?php if ($ca['stage'] === 'applied' && $ca['done_url'] !== null): ?>
            <a class="btn" href="<?= e($ca['done_url']) ?>">Continue <?= icon('arrow-right') ?></a>
        <?php endif; ?>
    </div>

    <?php if ($ca['path'] === 'A' && $ca['retryable']): ?>
        <details class="details-flush chain-manual">
            <summary>Sign without MetaMask</summary>
            <p class="muted">Send this transaction from the wallet linked to your account (<span class="mono"><?= e($short($ca['from'])) ?></span>) on chain <?= e($ca['chain_id']) ?>, then paste its hash. It counts only once the chain has confirmed it.</p>
            <dl class="dl chain-tx-details">
                <dt>To</dt><dd class="chain-hash"><?= e($ca['to']) ?></dd>
                <dt>Chain ID</dt><dd class="mono"><?= e($ca['chain_id']) ?></dd>
                <dt>Value</dt><dd class="mono">0</dd>
                <dt>Data</dt><dd class="chain-hash chain-calldata"><?= e($ca['data']) ?></dd>
            </dl>
            <form method="post" action="<?= e(url($ca['post_url'])) ?>" class="chain-manual-form" data-chain-form novalidate>
                <?= csrf_field() ?>
                <?php if ($ca['return_url'] !== null): ?><input type="hidden" name="return" value="<?= e($ca['return_url']) ?>"><?php endif; ?>
                <div class="field">
                    <label for="<?= e($titleId) ?>-tx">Transaction hash</label>
                    <input id="<?= e($titleId) ?>-tx" name="tx_hash" type="text" class="mono" autocomplete="off" spellcheck="false" maxlength="66" placeholder="0x…" required>
                </div>
                <button type="submit" class="btn">Record transaction</button>
            </form>
        </details>
    <?php else: ?>
        <form method="post" action="<?= e(url($ca['post_url'])) ?>" data-chain-form hidden><?= csrf_field() ?></form>
    <?php endif; ?>
    <noscript><p class="pub-note chain-noscript"><?= icon('info') ?><span>JavaScript is off, so this page cannot ask MetaMask to sign. Use “Sign without MetaMask”, or reload this page to see the latest status.</span></p></noscript>
</section>
