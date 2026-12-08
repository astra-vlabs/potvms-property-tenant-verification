<?php
/**
 * A reset link that is unknown, used, expired or belongs to an inactive account.
 *
 * @var string $message
 */
?>
<section class="pub-moment" aria-labelledby="recover-invalid-title">
    <div class="pub-moment-art"><?= illustration('error-generic') ?></div>
    <div class="pub-moment-body">
        <p class="pub-status pub-status-danger"><?= icon('x-circle') ?>Link not valid</p>
        <h1 id="recover-invalid-title">This reset link no longer works.</h1>
        <p class="pub-moment-lead"><?= e($message) ?></p>

        <!--flash-->

        <a class="btn btn-primary btn-block btn-large" href="<?= e(url('/recover')) ?>">Request a new reset link <?= icon('arrow-right') ?></a>

        <div class="pub-links">
            <p><a href="<?= e(url('/login')) ?>">Back to sign in</a></p>
        </div>
    </div>
</section>
