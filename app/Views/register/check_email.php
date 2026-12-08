<?php
/**
 * The one neutral answer to every valid registration (FR2, §5.2): it never says whether the
 * email address or identity number was already registered. The page must render byte-for-byte
 * the same for every outcome apart from the typed address (RegistrationOracleTest).
 *
 * @var string|null $email  the address typed (normalised); null when the page is reopened
 * @var int $hours          how long the verification link stays valid
 */
?>
<section class="pub-moment" aria-labelledby="check-email-title">
    <div class="pub-moment-art"><?= illustration('email-sent') ?></div>
    <div class="pub-moment-body">
        <h1 id="check-email-title">Check your email</h1>
        <?php if ($email !== null): ?>
            <p class="pub-moment-lead">If the details can be registered, we have emailed a link to <strong><?= e($email) ?></strong> to finish registering.</p>
        <?php else: ?>
            <p class="pub-moment-lead">If the details can be registered, we have emailed a link to the address you entered to finish registering.</p>
        <?php endif; ?>

        <!--flash-->

        <ol class="pub-flow">
            <li><span class="pub-flow-icon"><?= icon('mail') ?></span><span><strong>Open the link</strong>It confirms your email address; your account can be used only after that.</span></li>
            <li><span class="pub-flow-icon"><?= icon('clock') ?></span><span><strong>Within <?= e($hours) ?> hours</strong>The link expires in <?= e($hours) ?> hours.</span></li>
        </ol>

        <p class="pub-fine">No email after a few minutes? Check your spam or junk folder, and that the address above is spelled correctly. Whatever happened, the email we sent explains what to do next.</p>

        <a class="btn btn-primary btn-block btn-large" href="<?= e(url('/login')) ?>">Go to sign in <?= icon('arrow-right') ?></a>

        <div class="pub-links">
            <p>Link expired or lost? <a href="<?= e(url('/register/resend')) ?>">Send me a new link</a></p>
            <p><a href="<?= e(url('/recover')) ?>">Forgot your password?</a></p>
        </div>
    </div>
</section>
