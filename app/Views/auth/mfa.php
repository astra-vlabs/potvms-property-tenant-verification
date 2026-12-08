<?php
/**
 * Second sign-in step (§5.1 MFA): a code from the authenticator app, or a recovery code.
 */
?>
<section class="pub-moment" aria-labelledby="mfa-title">
    <div class="pub-moment-art"><?= illustration('security-mfa') ?></div>
    <div class="pub-moment-body">
        <p class="pub-status pub-status-good"><?= icon('check-circle') ?>Password accepted</p>
        <h1 id="mfa-title">Two-step sign-in</h1>
        <p class="pub-moment-lead">Enter the 6-digit code shown in your authenticator app to finish signing in.</p>

        <!--flash-->
        <?php require __DIR__ . '/../partials/form_errors.php'; ?>

        <form method="post" action="<?= e(url('/login/mfa')) ?>" novalidate>
            <?= csrf_field() ?>

            <div class="field<?= error('one_time_password') !== null ? ' has-error' : '' ?>">
                <label for="one_time_password">Authentication code <span class="req" aria-hidden="true">*</span></label>
                <input class="pub-otp" id="one_time_password" name="one_time_password" type="text" autocomplete="one-time-code"
                       autocapitalize="characters" spellcheck="false" required maxlength="20" autofocus aria-describedby="otp_hint">
                <span class="hint" id="otp_hint">Lost your phone? Enter one of your recovery codes (for example ABCD-EFGH) instead. Each works once.</span>
            </div>

            <button type="submit" class="btn btn-primary btn-block btn-large">Verify and sign in <?= icon('arrow-right') ?></button>
        </form>

        <div class="pub-links">
            <p><a href="<?= e(url('/login')) ?>">Start again</a></p>
            <p class="muted">No app and no recovery codes? Ask a platform administrator to reset your two-step sign-in.</p>
        </div>
    </div>
</section>
