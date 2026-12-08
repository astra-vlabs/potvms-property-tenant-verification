<?php
/**
 * A verification link that is unknown, expired, already used or whose registration is gone.
 * One neutral answer for all of them (FR2, §5.2).
 */
?>
<section class="pub-moment" aria-labelledby="register-invalid-title">
    <div class="pub-moment-art"><?= illustration('error-generic') ?></div>
    <div class="pub-moment-body">
        <p class="pub-status pub-status-danger"><?= icon('x-circle') ?>Link not valid</p>
        <h1 id="register-invalid-title">This link no longer works.</h1>
        <p class="pub-moment-lead">This link is invalid or has expired. Register again, or ask for a new link if your registration is still waiting for confirmation.</p>

        <!--flash-->

        <div class="pub-actions">
            <a class="btn btn-primary btn-large" href="<?= e(url('/register')) ?>">Register again</a>
            <a class="btn btn-outline btn-large" href="<?= e(url('/register/resend')) ?>">Send me a new link</a>
        </div>

        <div class="pub-links">
            <p>Already confirmed? <a href="<?= e(url('/login')) ?>">Sign in</a></p>
        </div>
    </div>
</section>
