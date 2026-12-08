<?php
/**
 * The viewer's own ZRP step on chain (docs/CHAIN-ZRP.md), where the page wants the primary action: a refusal
 * of the last attempt to prepare one (the 'chain' error, in plain words), then the step itself with its
 * Transaction Lifecycle Indicator (partials/chain-action.php), if the viewer has one to sign or is signing.
 *
 * @var array<string, mixed> $chain ZrpChainService::panel()
 * @var bool|null $chainErrorInline show the 'chain' error here (default true); false where the page's own error
 *                                  summary already lists it
 */
$chainError = ($chainErrorInline ?? true) ? error('chain') : null;
?>
<?php if ($chainError !== null): ?>
    <p class="chain-message is-bad zrp-chain-refused" role="alert"><?= icon('alert-triangle') ?><span><?= e($chainError) ?></span></p>
<?php endif; ?>
<?php if (($chain['available'] ?? false) && $chain['step'] !== null): ?>
    <?php $chainAction = $chain['step']; require __DIR__ . '/../../partials/chain-action.php'; ?>
<?php endif; ?>
