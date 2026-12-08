<?php
/**
 * Builds $flashHtml: the one-time success / error messages set by the previous request.
 * Layouts place it where the page writes the marker <!--flash-->, otherwise above the page.
 *
 * @var string|null $flashSuccess
 * @var string|null $flashError
 * @var array{text: string, wallet: bool}|null $flashChainNotice a save whose on-chain step was not prepared
 *      (App\Services\Chain\ChainAutostart): why, and with no linked wallet a link to /account/wallet
 */
$flashChainNotice ??= null;
$chainNotice = is_array($flashChainNotice) && isset($flashChainNotice['text']) ? $flashChainNotice : null;
$flashHtml = '';
if ($flashSuccess !== null || $flashError !== null || $chainNotice !== null) {
    ob_start();
    ?>
<div class="flash">
    <?php if ($flashSuccess !== null): ?>
        <div class="alert alert-success" role="status"><?= e($flashSuccess) ?></div>
    <?php endif; ?>
    <?php if ($chainNotice !== null): ?>
        <div class="alert <?= !empty($chainNotice['wallet']) ? 'alert-info' : 'alert-warning' ?> chain-notice" role="status" data-chain-notice>
            <p><?= e((string) $chainNotice['text']) ?></p>
            <?php if (!empty($chainNotice['wallet'])): ?>
                <p><a class="btn btn-small" href="<?= e(url('/account/wallet')) ?>"><?= icon('link') ?>Link your wallet</a></p>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <?php if ($flashError !== null): ?>
        <div class="alert alert-error" role="alert"><?= e($flashError) ?></div>
    <?php endif; ?>
</div>
    <?php
    $flashHtml = (string) ob_get_clean();
}
