<?php
/**
 * Ask for a new registration verification link (FR2, §5.2). The answer is the same whether
 * or not a registration is waiting for that address.
 *
 * @var int $hours how long a new link stays valid
 */
?>
<section class="pub-moment" aria-labelledby="resend-title">
    <div class="pub-moment-art"><?= illustration('email-sent') ?></div>
    <div class="pub-moment-body">
        <h1 id="resend-title">Send a new confirmation link</h1>
        <p class="pub-moment-lead">Enter the email address you registered with. If that registration is still waiting for its email confirmation, we will send a new link to it.</p>

        <!--flash-->
        <?php require __DIR__ . '/../partials/form_errors.php'; ?>

        <form method="post" action="<?= e(url('/register/resend')) ?>" novalidate>
            <?= csrf_field() ?>
            <div class="field<?= error('identifier') !== null ? ' has-error' : '' ?>">
                <label for="identifier">Email address <span class="req" aria-hidden="true">*</span></label>
                <input id="identifier" name="identifier" type="email" autocomplete="email" required maxlength="190"
                       value="<?= e(old('identifier')) ?>" aria-describedby="identifier_hint">
                <span class="hint" id="identifier_hint">The new link expires in <?= e($hours) ?> hours, and any earlier link stops working.</span>
                <?php if (error('identifier') !== null): ?><span class="error-text"><?= e(error('identifier')) ?></span><?php endif; ?>
            </div>
            <button type="submit" class="btn btn-primary btn-block btn-large">Send a new link <?= icon('arrow-right') ?></button>
        </form>

        <div class="pub-links">
            <p><a href="<?= e(url('/login')) ?>">Back to sign in</a></p>
            <p>Not registered yet? <a href="<?= e(url('/register')) ?>">Register as a tenant</a></p>
        </div>
    </div>
</section>
