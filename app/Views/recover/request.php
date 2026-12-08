<?php
/**
 * Request a password reset link (FR1, §5.1). The answer after sending is the same whether or
 * not the identifier exists (RecoveryController::SAME_ANSWER, shown at <!--flash-->).
 *
 * @var int $minutes how long a self-service reset link stays valid
 */
?>
<section class="pub-moment" aria-labelledby="recover-title">
    <div class="pub-moment-art"><?= illustration('feature-encryption') ?></div>
    <div class="pub-moment-body">
        <h1 id="recover-title">Reset your password</h1>
        <p class="pub-moment-lead">Enter the email, phone number, username or registry number you sign in with. If it matches an active account, we will email a one-time reset link to the account’s email address.</p>

        <!--flash-->
        <?php require __DIR__ . '/../partials/form_errors.php'; ?>

        <form method="post" action="<?= e(url('/recover')) ?>" novalidate>
            <?= csrf_field() ?>
            <div class="field<?= error('identifier') !== null ? ' has-error' : '' ?>">
                <label for="identifier">Email, phone, username or registry number <span class="req" aria-hidden="true">*</span></label>
                <input id="identifier" name="identifier" type="text" autocomplete="username" required maxlength="190"
                       value="<?= e(old('identifier')) ?>">
                <?php if (error('identifier') !== null): ?><span class="error-text"><?= e(error('identifier')) ?></span><?php endif; ?>
            </div>
            <button type="submit" class="btn btn-primary btn-block btn-large">Send reset link <?= icon('arrow-right') ?></button>
        </form>

        <ol class="pub-flow pub-flow-steps" aria-label="How resetting works">
            <li><span class="pub-flow-icon"><?= icon('mail') ?></span><span><strong>Check your email</strong>Look in the inbox, and the spam folder, of the account’s address.</span></li>
            <li><span class="pub-flow-icon"><?= icon('clock') ?></span><span><strong>Use the link once</strong>It works one time, within <?= e($minutes) ?> minutes.</span></li>
            <li><span class="pub-flow-icon"><?= icon('key') ?></span><span><strong>Choose a new password</strong>Every other session of the account is signed out.</span></li>
        </ol>

        <p class="pub-fine">If you sign in with a phone number or cannot reach your email, ask the platform administrator to issue you a reset link.</p>

        <div class="pub-links">
            <p><a href="<?= e(url('/login')) ?>">Back to sign in</a></p>
            <p>Not registered yet? <a href="<?= e(url('/register')) ?>">Register as a tenant</a></p>
        </div>
    </div>
</section>
