<?php
/**
 * One-time display of MFA recovery codes (after setup, or after generating new ones): a clean,
 * numbered grid that prints on its own (the print stylesheet drops the shell and the buttons).
 * Each code stays in <span class="token-box"> (the MFA tests read them there).
 *
 * @var list<string> $codes
 * @var string $heading
 * @var string $intro
 * @var string $continuePath
 * @var string $continueLabel
 */
?>
<div class="page-header">
    <div>
        <h1><?= e($heading) ?></h1>
        <p class="muted mb-0"><?= e($intro) ?></p>
    </div>
</div>

<section class="pub-codes-card" aria-labelledby="codes-title">
    <div class="pub-codes-head">
        <div class="pub-codes-art"><?= illustration('security-mfa') ?></div>
        <div>
            <p class="pub-status pub-status-warning"><?= icon('alert-triangle') ?>Shown once</p>
            <h2 id="codes-title">Recovery codes</h2>
            <p>Save these recovery codes somewhere safe (printed, or in a password manager). Each code signs you in once if you lose your phone. They are not stored in readable form and cannot be displayed again.</p>
        </div>
    </div>

    <ol class="pub-codes">
        <?php foreach ($codes as $i => $code): ?>
            <li><span class="pub-codes-n" aria-hidden="true"><?= e(sprintf('%02d', $i + 1)) ?></span><span class="token-box"><?= e($code) ?></span></li>
        <?php endforeach; ?>
    </ol>

    <div class="pub-codes-foot">
        <p class="pub-note"><?= icon('info') ?><span>Each code works once. When you run low, generate a new set under Two-step sign-in.</span></p>
        <div class="actions">
            <button type="button" class="btn btn-outline" data-print><?= icon('printer') ?>Print codes</button>
            <a class="btn btn-primary" href="<?= e(url($continuePath)) ?>"><?= e($continueLabel) ?> <?= icon('arrow-right') ?></a>
        </div>
    </div>
</section>
