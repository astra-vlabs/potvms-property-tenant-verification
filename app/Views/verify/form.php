<?php
/**
 * Public: check a certificate by its verification link or code (no login; §5.8, TC22). One big
 * field, a QR hint, and a panel saying exactly what a check can show: never personal data.
 */
$outcomes = [
    ['badge-success', 'Valid', 'Genuine and in force.'],
    ['badge-warning', 'Expired', 'Genuine, but past its expiry date.'],
    ['badge-danger', 'Revoked', 'Withdrawn and no longer proof of residence.'],
    ['badge-muted', 'Not found', 'No certificate matches, so it is not genuine.'],
];
?>
<div class="auth-split pub-split">
    <section class="auth-split-form" aria-labelledby="verify-title">
        <div class="auth-form-inner pub-verify">
            <h1 id="verify-title">Verify a certificate</h1>
            <p class="pub-sub">Scan the QR code on a POTVMS Proof of Residence Certificate, or paste the verification link printed under it.</p>

            <!--flash-->
            <?php require __DIR__ . '/../partials/form_errors.php'; ?>

            <form method="get" action="<?= e(url('/verify')) ?>" novalidate>
                <div class="field<?= error('code') !== null ? ' has-error' : '' ?>">
                    <label for="code">Verification link or code <span class="req" aria-hidden="true">*</span></label>
                    <input class="pub-code-input" id="code" name="code" type="text" required maxlength="300" autocomplete="off" spellcheck="false"
                           placeholder="<?= e(url('/verify/')) ?>…" aria-describedby="code_hint">
                    <span class="hint" id="code_hint">It is printed under the QR code on the certificate.</span>
                </div>
                <button type="submit" class="btn btn-primary btn-block btn-large">Check certificate <?= icon('arrow-right') ?></button>
            </form>

            <p class="pub-qr-hint"><span class="pub-qr-hint-icon"><?= icon('scan') ?></span><span><strong>Have the paper copy?</strong>Point your phone camera at its QR code: it opens this check with the answer.</span></p>

            <p class="pub-fine">This page shows only whether a certificate is valid, its reference and its validity dates. It never shows the holder’s name, address or ID number. Checks are logged without identifying you.</p>

            <?php if ($user === null): ?>
                <div class="pub-links">
                    <p>Have an account? <a href="<?= e(url('/login')) ?>">Sign in</a></p>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <aside class="auth-split-panel surface-canvas pub-panel" aria-label="What a check shows">
        <div class="pub-panel-head">
            <h2 class="pub-panel-title">One question, answered in seconds.</h2>
            <p class="lead">Is this certificate genuine and in force? The answer is read live from the POTVMS register.</p>
        </div>
        <div class="art-frame pub-panel-art"><?= illustration('step-verify-scan') ?></div>
        <dl class="pub-outcomes" aria-label="What a check can show">
            <?php foreach ($outcomes as [$badge, $title, $text]): ?>
                <div><dt><span class="badge <?= e($badge) ?>"><?= e($title) ?></span></dt><dd><?= e($text) ?></dd></div>
            <?php endforeach; ?>
        </dl>
        <p class="pub-note"><?= icon('eye-off') ?><span>Never shown: the holder’s name, address or ID number.</span></p>
    </aside>
</div>
