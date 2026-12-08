<?php
/**
 * Choose a new password from a reset link.
 *
 * @var string $token
 */
?>
<section class="pub-moment" aria-labelledby="reset-title">
    <div class="pub-moment-art"><?= illustration('feature-encryption') ?></div>
    <div class="pub-moment-body">
        <h1 id="reset-title">Choose a new password</h1>
        <p class="pub-moment-lead">Saving a new password signs your account out everywhere else.</p>

        <!--flash-->
        <?php require __DIR__ . '/../partials/form_errors.php'; ?>

        <form method="post" action="<?= e(url('/recover/' . rawurlencode($token))) ?>" novalidate>
            <?= csrf_field() ?>
            <div class="field<?= error('password') !== null ? ' has-error' : '' ?>">
                <label for="password">New password <span class="req" aria-hidden="true">*</span></label>
                <div class="input-group">
                    <input id="password" name="password" type="password" autocomplete="new-password" required aria-describedby="password_hint">
                    <button type="button" class="btn btn-icon" data-password-toggle="password" aria-pressed="false" hidden>
                        <span data-when="hidden"><?= icon('eye') ?></span>
                        <span data-when="shown" hidden><?= icon('eye-off') ?></span>
                        <span class="sr-only">Show password</span>
                    </button>
                </div>
                <span class="hint" id="password_hint">At least 10 characters, with a letter and a number.</span>
                <?php if (error('password') !== null): ?><span class="error-text"><?= e(error('password')) ?></span><?php endif; ?>
            </div>
            <div class="field">
                <label for="password_confirmation">Repeat new password <span class="req" aria-hidden="true">*</span></label>
                <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" required>
            </div>
            <button type="submit" class="btn btn-primary btn-block btn-large">Save new password <?= icon('arrow-right') ?></button>
        </form>

        <div class="pub-links">
            <p><a href="<?= e(url('/login')) ?>">Back to sign in</a></p>
        </div>
    </div>
</section>
