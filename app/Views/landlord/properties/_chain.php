<?php
/**
 * Where a property stands on chain, for its managing landlord (chain-tenancy; docs/CHAIN-ARCHITECTURE.md §2 C4,
 * §5.2, §12), included by landlord/properties/show.php while the chain layer is on: registered in POTVMS,
 * anchored by the landlord's wallet, endorsed by the council's. The anchor and a re-commit after an edit are
 * signed here (partials/chain-action.php); the council endorses from its own workspace.
 *
 * @var array<string, mixed> $property
 * @var array<string, mixed> $onChain PropertyChainService::landlordPanel()
 */

$facts = $onChain['facts'];
$stage = (string) $facts['stage'];
$wallet = $onChain['wallet'];
$chainAction = $onChain['action'];
$short = static fn (?string $hex, int $head = 8, int $tail = 6): string => $hex === null ? '—' : substr($hex, 0, $head) . '…' . substr($hex, -$tail);
$block = static fn (?array $anchor): string => ($anchor['block_number'] ?? null) !== null ? 'Block ' . number_format((int) $anchor['block_number']) : 'On chain';
$committing = $facts['committing'];

[$title, $lead, $badge, $tone] = match ($stage) {
    'none' => [
        'Not on chain yet.',
        'Anchor it so anyone can check this register entry against the chain, and so the council can endorse it there. Tenancies are proposed on chain only on an endorsed property.',
        'Not anchored', 'warning',
    ],
    'anchoring' => [
        'Your anchor is on its way to the chain.',
        'The property counts as anchored once the chain has confirmed the transaction.',
        'Anchoring', 'warning',
    ],
    'anchored' => [
        'Anchored by you. Waiting for the council to endorse it on chain.',
        'A council endorser checks the stand and the address, then signs the endorsement with the council\'s own wallet.',
        'Anchored', 'info',
    ],
    'endorsing' => [
        'The council is endorsing it on chain.',
        'The endorsement counts once the chain has confirmed it.',
        'Being endorsed', 'warning',
    ],
    'endorsed' => [
        'Endorsed on chain by the council.',
        'Its stand and details are the ones the council vouched for. Tenancies can now be proposed on chain for it.',
        'Endorsed on chain', 'success',
    ],
    'changed' => [
        'Changed since you anchored it.',
        'The chain holds the details as they were when you anchored them. Re-commit the new details so the council endorses what the register holds now.',
        'Re-commit needed', 'warning',
    ],
    default => [
        'Changed after the council endorsed it on chain.',
        'The chain still holds the version the council endorsed, and the contract locks an endorsed property for its manager. Until the platform administrator re-commits it, the integrity check reports this property as changed: tamper-evidence working as intended.',
        'Changed since endorsed', 'danger',
    ],
};
$anchoredDone = $facts['anchored'];
$endorsedDone = $facts['endorsed'];
?>
<section class="chain-att span-12" aria-labelledby="ll-prop-chain">
    <div class="chain-att-head">
        <span class="chain-att-seal"><?= icon('nodes') ?></span>
        <div class="chain-att-copy">
            <p class="chain-att-kicker"><?= $facts['imported'] ? 'On chain · imported record (pre-chain)' : 'On chain' ?></p>
            <h2 class="chain-att-title" id="ll-prop-chain"><?= e($title) ?></h2>
            <p class="chain-att-lead"><?= e($lead) ?></p>
        </div>
        <span class="badge badge-<?= e($tone) ?>"><?= e($badge) ?></span>
    </div>

    <ol class="chain-shake" aria-label="The property's path onto the chain">
        <li class="chain-party is-done">
            <span class="chain-party-dot"><?= icon('check') ?></span>
            <span class="chain-party-role">Registered</span>
            <span class="chain-party-name">In POTVMS</span>
            <span class="chain-party-note"><?= e(format_date($property['created_at'])) ?></span>
        </li>
        <?php $anchorClass = $anchoredDone ? 'is-done' : 'is-current' . ($committing !== null && $committing['tx_hash'] !== null ? ' is-busy' : ''); ?>
        <li class="chain-party <?= e($anchorClass) ?>"<?= $anchoredDone ? '' : ' aria-current="step"' ?>>
            <span class="chain-party-dot"><?= icon($anchoredDone ? 'check' : 'key') ?></span>
            <span class="chain-party-role"><?= $facts['imported'] ? 'Imported' : ($anchoredDone ? 'Anchored' : 'Anchor') ?></span>
            <span class="chain-party-name"><?= $facts['imported'] ? 'By the platform' : 'By your wallet' ?></span>
            <span class="chain-party-note"><?= $anchoredDone ? e($block($facts['first'] ?? $facts['commit'])) : e($short($wallet['address'], 6, 4)) ?></span>
        </li>
        <?php $endorseClass = $endorsedDone ? ($stage === 'endorsed_changed' ? 'is-ended' : 'is-done') : ($anchoredDone ? 'is-current' . ($facts['endorsing'] !== null && $facts['endorsing']['tx_hash'] !== null ? ' is-busy' : '') : ''); ?>
        <li class="chain-party <?= e($endorseClass) ?>"<?= str_contains($endorseClass, 'is-current') ? ' aria-current="step"' : '' ?>>
            <span class="chain-party-dot"><?= icon($endorsedDone ? 'check' : 'institution') ?></span>
            <span class="chain-party-role"><?= $endorsedDone ? 'Endorsed' : 'Endorsement' ?></span>
            <span class="chain-party-name">By the council</span>
            <span class="chain-party-note"><?= $endorsedDone ? e($block($facts['endorsement'])) : 'Its own wallet signs' ?></span>
        </li>
    </ol>

    <?php $hasSide = $chainAction !== null || $onChain['offer'] !== null || $onChain['colleague'] || in_array($stage, ['changed', 'none', 'anchoring'], true); ?>
    <div class="chain-att-body<?= $hasSide ? '' : ' is-single' ?>">
        <div class="chain-att-main">
            <dl class="chain-pins">
                <div class="is-lead">
                    <dt>Content commitment on chain (salted hash of the property record)</dt>
                    <dd class="chain-hash"><?= e($facts['commit']['content_hash'] ?? 'Nothing committed yet') ?></dd>
                </div>
                <div><dt>Property key</dt><dd class="chain-hash" title="<?= e($facts['key']) ?>"><?= e($short($facts['key'], 12, 8)) ?></dd></div>
                <div>
                    <dt>Stand hash</dt>
                    <dd class="chain-hash" title="<?= e((string) ($onChain['stand_hash'] ?? '')) ?>"><?= e($short($onChain['stand_hash'] ?? null, 12, 8)) ?><span class="muted">Blinded with a POTVMS secret: the chain still refuses a stand registered twice, and nobody can work the stand out from it</span></dd>
                </div>
                <?php if ($facts['commit'] !== null): ?>
                    <div><dt>Committed in</dt><dd><?= e($block($facts['commit'])) ?><span class="muted chain-hash"><?= e($short($facts['commit']['tx_hash'], 10, 6)) ?></span></dd></div>
                <?php endif; ?>
                <?php if ($facts['endorsement'] !== null): ?>
                    <div><dt>Endorsed in</dt><dd><?= e($block($facts['endorsement'])) ?><span class="muted chain-hash">Council wallet <?= e($short($facts['endorsement']['signer'], 6, 4)) ?></span></dd></div>
                <?php endif; ?>
            </dl>
        </div>
        <?php if ($hasSide): ?>
            <div class="chain-att-side">
                <?php if ($chainAction !== null): ?>
                    <?php require __DIR__ . '/../../partials/chain-action.php'; ?>
                <?php elseif ($onChain['colleague']): ?>
                    <p class="chain-message"><?= icon('users') ?><span>A colleague at your institution is anchoring this property with their wallet.</span></p>
                <?php elseif ($onChain['offer'] !== null): ?>
                    <div class="chain-offer">
                        <?php if ($wallet['state'] !== 'ready'): ?>
                            <p class="chain-offer-title">Link your wallet</p>
                            <p class="chain-message"><?= icon('info') ?><span><?= $wallet['state'] === 'unbound'
                                ? 'Anchoring is signed with your own wallet. Link one to your account first.'
                                : 'Your wallet is linked; its landlord role is being granted on chain. Try again shortly.' ?></span></p>
                            <a class="btn" href="<?= e(url('/account/wallet')) ?>"><?= icon('link') ?>Wallet</a>
                        <?php else: ?>
                            <p class="chain-offer-title"><?= $onChain['offer'] === 'recommit' ? 'Re-commit the new details' : 'Anchor on chain' ?></p>
                            <p>Your wallet signs a salted commitment: a hash of the details, never the details themselves.</p>
                            <form method="post" action="<?= e(url($onChain['post_url'])) ?>" class="chain-offer-form">
                                <?= csrf_field() ?>
                                <button type="submit" class="btn btn-primary"><?= icon($onChain['offer'] === 'recommit' ? 'refresh' : 'key') ?><?= $onChain['offer'] === 'recommit' ? 'Re-commit on chain' : 'Anchor on chain' ?></button>
                            </form>
                            <p class="chain-fine">MetaMask shows the exact transaction before you sign it.</p>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <p class="chain-message"><?= icon('clock') ?><span>A step on this property is on its way to the chain. This page shows the result once it is confirmed.</span></p>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
</section>
