<?php
/**
 * The development-chain banner (docs/CHAIN-ARCHITECTURE.md §7, prompt "Security rule"): a slim, calm strip under
 * the top bar on every page while POTVMS talks to the Ganache development chain (1337), saying what that means
 * and whether the chain is reachable (the indexer's last probe; never a live call from the page). When the §7
 * guard refuses the configured chain, signed-in users see that instead (the reason only for the admin).
 * Renders nothing while the chain layer is off. Styled in chain.css §1.
 *
 * @var array{enabled: bool, banner: array<string, mixed>|null}|null $chain ChainMode::layoutData()
 */
$chainBanner = $chain['banner'] ?? null;
if (!is_array($chainBanner)) {
    return;
}
$chainState = match ($chainBanner['reachable']) {
    true => 'is-up',
    false => 'is-down',
    default => 'is-unknown',
};
?>
<aside class="chain-banner<?= $chainBanner['state'] === 'refused' ? ' is-refused' : '' ?>" aria-label="<?= e($chainBanner['label']) ?>">
    <div class="chain-banner-inner">
        <span class="chain-banner-tag"><?= icon($chainBanner['state'] === 'refused' ? 'alert-triangle' : 'layers') ?><?= e($chainBanner['label']) ?></span>
        <p class="chain-banner-text"><?= e($chainBanner['text']) ?><?php if ($chainBanner['detail'] !== null): ?> <span class="chain-banner-detail"><?= e($chainBanner['detail']) ?></span><?php endif; ?></p>
        <?php if ($chainBanner['reachable_text'] !== null): ?>
            <span class="chain-banner-state <?= $chainState ?>"><span class="chain-dot" aria-hidden="true"></span><?= e($chainBanner['reachable_text']) ?></span>
        <?php endif; ?>
        <?php if ($chainBanner['demo']): ?>
            <span class="chain-banner-demo">Demo controls on</span>
        <?php endif; ?>
    </div>
</aside>
