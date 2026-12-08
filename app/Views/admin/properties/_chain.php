<?php
/**
 * The administrator's chain steps on one property (docs/CHAIN-ARCHITECTURE.md §18), included by
 * admin/properties/show.php while the chain layer is on. The contract locks an endorsed property for its manager, and
 * only the manager it holds may propose tenancies: after an edit of an endorsed property, or a management transfer,
 * the administrator re-commits the property and moves management on chain here, signing with the administrator's own
 * (deployer) wallet (partials/chain-action.php). Keys, hashes and pseudonymous addresses only.
 *
 * @var array<string, mixed> $property
 * @var array<string, mixed> $onChain PropertyChainService::adminPanel()
 */

$facts = $onChain['facts'];
$stage = (string) $facts['stage'];
$wallet = $onChain['wallet'];
$chainAction = $onChain['action'];
$offers = $onChain['offers'];
$managers = $onChain['managers'];
$short = static fn (?string $hex, int $head = 8, int $tail = 6): string => $hex === null ? '—' : substr($hex, 0, $head) . '…' . substr($hex, -$tail);
$block = static fn (?array $anchor): string => ($anchor['block_number'] ?? null) !== null ? 'Block ' . number_format((int) $anchor['block_number']) : 'On chain';
$managerName = null;
foreach ($managers as $candidate) {
    if ($candidate['address'] === $facts['manager']) {
        $managerName = $candidate['display_name'];
    }
}

[$title, $lead, $badge, $tone] = match (true) {
    !$facts['anchored'] => [
        'Not on chain yet.',
        'Its landlord anchors it with their own wallet and becomes its manager on chain; the council then endorses it there.',
        'Not anchored', 'warning',
    ],
    $stage === 'endorsed_changed' => [
        'Changed after the council endorsed it on chain.',
        'The contract locks an endorsed property for its manager, so only you can re-commit it.'
            . ($onChain['resets_endorsement'] ? ' The register reset its endorsement after the edit, so the re-commit returns it to "not endorsed" on chain too, and the council endorses the new details.' : ''),
        'Re-commit needed', 'danger',
    ],
    $stage === 'changed' => [
        'Changed since it was anchored.',
        'The chain holds the earlier details. Its landlord can re-commit them while the council has not endorsed it, and so can you.',
        'Re-commit needed', 'warning',
    ],
    !$onChain['manager_ok'] => [
        'Another wallet manages it on chain.',
        'The contract lets only the manager it holds propose tenancies. Move management on chain to a landlord of the institution that manages it in the register.',
        'Manager differs', 'warning',
    ],
    default => [
        'On chain as the register holds it.',
        'The details, the endorsement and the manager on chain all match the register.',
        $facts['endorsed'] ? 'Endorsed on chain' : 'Anchored', $facts['endorsed'] ? 'success' : 'info',
    ],
};
?>
<section class="chain-att" aria-labelledby="admin-prop-chain">
    <div class="chain-att-head">
        <span class="chain-att-seal"><?= icon('nodes') ?></span>
        <div class="chain-att-copy">
            <p class="chain-att-kicker"><?= $facts['imported'] ? 'On chain · imported record (pre-chain)' : 'On chain' ?></p>
            <h2 class="chain-att-title" id="admin-prop-chain"><?= e($title) ?></h2>
            <p class="chain-att-lead"><?= e($lead) ?></p>
        </div>
        <span class="badge badge-<?= e($tone) ?>"><?= e($badge) ?></span>
    </div>

    <?php $hasSide = $chainAction !== null || $offers !== []; ?>
    <div class="chain-att-body<?= $hasSide ? '' : ' is-single' ?>">
        <div class="chain-att-main">
            <dl class="chain-pins">
                <div class="is-lead">
                    <dt>Content commitment on chain (salted hash of the property record)</dt>
                    <dd class="chain-hash"><?= e($facts['commit']['content_hash'] ?? 'Nothing committed yet') ?></dd>
                </div>
                <div><dt>Property key</dt><dd class="chain-hash" title="<?= e($facts['key']) ?>"><?= e($short($facts['key'], 12, 8)) ?></dd></div>
                <div>
                    <dt>Manager on chain</dt>
                    <dd class="chain-hash" title="<?= e($facts['manager'] ?? '') ?>"><?= e($short($facts['manager'], 8, 6)) ?><span class="muted"><?= e($managerName !== null
                        ? $managerName . ', a landlord of the managing institution'
                        : ($facts['manager'] === null ? 'No manager on chain' : 'Not a landlord of the managing institution')) ?></span></dd>
                </div>
                <?php if ($facts['commit'] !== null): ?>
                    <div><dt>Committed in</dt><dd><?= e($block($facts['commit'])) ?><span class="muted chain-hash"><?= e($short($facts['commit']['tx_hash'], 10, 6)) ?></span></dd></div>
                <?php endif; ?>
                <div><dt>Endorsed on chain</dt><dd><?= $facts['endorsement'] !== null ? e($block($facts['endorsement'])) : 'No' ?></dd></div>
            </dl>
        </div>
        <?php if ($hasSide): ?>
            <div class="chain-att-side">
                <?php if ($chainAction !== null): ?>
                    <?php require __DIR__ . '/../../partials/chain-action.php'; ?>
                <?php elseif ($wallet['state'] !== 'ready'): ?>
                    <div class="chain-offer">
                        <p class="chain-offer-title">Link the administrator wallet</p>
                        <p class="chain-message"><?= icon('info') ?><span><?= e($wallet['state'] === 'unbound'
                            ? 'These steps are signed with the platform administrator\'s own wallet, the one that deployed the contracts. Link it to your account first.'
                            : 'Your linked wallet does not hold the administrator role on chain. Link the wallet that deployed the contracts.') ?></span></p>
                        <a class="btn" href="<?= e(url('/account/wallet')) ?>"><?= icon('link') ?>Wallet</a>
                    </div>
                <?php else: ?>
                    <?php if (in_array('transfer', $offers, true)): ?>
                        <div class="chain-offer">
                            <p class="chain-offer-title">Move management on chain</p>
                            <?php if ($onChain['candidates'] === []): ?>
                                <p class="chain-message"><?= icon('info') ?><span>No landlord of the managing institution has a wallet with the landlord role on chain yet. One of them links a wallet first.</span></p>
                            <?php else: ?>
                                <p><?= e($onChain['manager_ok']
                                    ? 'Another landlord of the managing institution can become the manager on chain. The wallet you choose becomes the only one the contract lets propose tenancies on this property.'
                                    : 'The wallet you choose becomes the only one the contract lets propose tenancies on this property.') ?></p>
                                <form method="post" action="<?= e(url($onChain['transfer_url'])) ?>" class="chain-offer-form">
                                    <?= csrf_field() ?>
                                    <div class="field">
                                        <label for="chain-new-manager">New manager</label>
                                        <select id="chain-new-manager" name="wallet" required>
                                            <?php foreach ($onChain['candidates'] as $candidate): ?>
                                                <option value="<?= e($candidate['address']) ?>"><?= e($candidate['display_name'] . ' · ' . $short($candidate['address'], 6, 4)) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <button type="submit" class="btn btn-primary"><?= icon('users') ?>Prepare the transfer</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                    <?php if (in_array('recommit', $offers, true)): ?>
                        <div class="chain-offer">
                            <p class="chain-offer-title">Re-commit the register's details</p>
                            <p>Your wallet signs a new salted commitment of the property as the register holds it: a hash, never the details.</p>
                            <form method="post" action="<?= e(url($onChain['recommit_url'])) ?>" class="chain-offer-form">
                                <?= csrf_field() ?>
                                <button type="submit" class="btn btn-primary"><?= icon('refresh') ?>Prepare the re-commit</button>
                            </form>
                        </div>
                    <?php endif; ?>
                    <p class="chain-fine">MetaMask shows the exact transaction before you sign it.</p>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
</section>
