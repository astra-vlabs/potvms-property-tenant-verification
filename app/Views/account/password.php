<?php
/**
 * Change the signed-in user's own password. With must_change_password this is the only page
 * the account can reach (besides signing out), so it stands on its own.
 *
 * @var bool $mustChange
 */
?>
<div class="page-header">
    <div>
        <h1>Change password</h1>
        <p class="muted mb-0">Choose a password only you know. Saving it ends every other signed-in session.</p>
    </div>
    <?php if (!$mustChange): ?>
        <div class="actions">
            <a class="btn" href="<?= e(url('/account/mfa')) ?>"><?= icon('shield-check') ?>Two-step sign-in</a>
        </div>
    <?php endif; ?>
</div>

<div class="pub-account">
    <section class="card card-featured pub-account-main" aria-labelledby="password-form-title">
        <div class="pub-account-body">
            <h2 id="password-form-title" class="pub-account-kicker">New password</h2>
            <?php if ($mustChange): ?>
                <div class="alert alert-warning" role="status">
                    Your account was set up with an initial password. Choose your own password to continue.
                </div>
            <?php endif; ?>
            <?php require __DIR__ . '/../partials/form_errors.php'; ?>

            <form method="post" action="<?= e(url('/account/password')) ?>" novalidate>
                <?= csrf_field() ?>
                <div class="field<?= error('current_password') !== null ? ' has-error' : '' ?>">
                    <label for="current_password">Current password <span class="req" aria-hidden="true">*</span></label>
                    <input id="current_password" name="current_password" type="password" autocomplete="current-password" required>
                </div>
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
                    <span class="hint" id="password_hint">At least 10 characters, with at least one letter and one number.</span>
                </div>
                <div class="field">
                    <label for="password_confirmation">Confirm new password <span class="req" aria-hidden="true">*</span></label>
                    <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" required>
                </div>
                <button type="submit" class="btn btn-primary btn-block btn-large">Change password</button>
            </form>
        </div>
    </section>

    <aside class="card pub-account-side" aria-labelledby="password-tips-title">
        <div class="pub-account-side-art"><?= illustration('feature-encryption') ?></div>
        <h2 id="password-tips-title">A strong password</h2>
        <ul class="list-check">
            <li>At least 10 characters, with a letter and a number.</li>
            <li>A few unrelated words are long and easy to remember.</li>
            <li>Not used for any other account.</li>
        </ul>
        <p class="pub-note"><?= icon('shield-check') ?><span>The change is recorded in the audit trail, and any other signed-in sessions are ended.</span></p>
    </aside>
</div>
