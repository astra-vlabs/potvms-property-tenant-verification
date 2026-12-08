<?php
/**
 * Sign in (FR1): split layout, the form on the left and the brand story on the right.
 * Flash messages (e.g. "Email address confirmed", the generic failure) render at <!--flash-->.
 *
 * @var array<string, string> $roles
 */
?>
<div class="auth-split pub-split">
    <section class="auth-split-form" aria-labelledby="login-title">
        <div class="auth-form-inner">
            <h1 id="login-title">Sign in</h1>
            <p class="pub-sub">Welcome back. Use the email, phone number, username or registry number on your account.</p>

            <!--flash-->

            <form method="post" action="<?= e(url('/login')) ?>" novalidate>
                <?= csrf_field() ?>

                <div class="field">
                    <label for="identifier">Email, phone, username or registry number <span class="req" aria-hidden="true">*</span></label>
                    <input id="identifier" name="identifier" type="text" autocomplete="username" required maxlength="190"
                           value="<?= e(old('identifier')) ?>">
                </div>

                <div class="field">
                    <div class="field-head">
                        <label for="password">Password <span class="req" aria-hidden="true">*</span></label>
                        <a href="<?= e(url('/recover')) ?>">Forgot your password?</a>
                    </div>
                    <div class="input-group">
                        <input id="password" name="password" type="password" autocomplete="current-password" required>
                        <button type="button" class="btn btn-icon" data-password-toggle="password" aria-pressed="false" hidden>
                            <span data-when="hidden"><?= icon('eye') ?></span>
                            <span data-when="shown" hidden><?= icon('eye-off') ?></span>
                            <span class="sr-only">Show password</span>
                        </button>
                    </div>
                </div>

                <div class="field">
                    <label for="role">Sign in as <span class="req" aria-hidden="true">*</span></label>
                    <select id="role" name="role" required>
                        <?php foreach ($roles as $value => $text): ?>
                            <option value="<?= e($value) ?>"<?= old('role') === $value ? ' selected' : '' ?>><?= e($text) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <button type="submit" class="btn btn-primary btn-block btn-large">Sign in <?= icon('arrow-right') ?></button>
            </form>

            <div class="pub-links">
                <p>New to POTVMS? <a href="<?= e(url('/register')) ?>">Register as a tenant</a></p>
                <p><a href="<?= e(url('/verify')) ?>"><?= icon('qr', 'icon-sm') ?>Verify a certificate</a> <span class="muted">without an account</span></p>
            </div>
        </div>
    </section>

    <?php
    $panel = [
        'label' => 'About POTVMS',
        'eyebrow' => 'Proof of residence, made digital',
        'title' => 'Verified residence, in seconds.',
        'headline' => true,
        'lead' => 'Landlords record the tenancy, tenants confirm it, and any institution checks the certificate by its QR code. No affidavits, no queues.',
        // Not the landing hero: the sign-in panel has its own drawing, the certificate just verified.
        'art' => 'result-verified',
        'facts' => [
            ['lock', 'Encrypted identity', 'ID numbers and addresses are stored encrypted.'],
            ['shield-check', 'Every access logged', 'An append-only audit trail records who saw what.'],
            ['qr', 'Checkable by anyone', 'The QR code confirms validity, never personal data.'],
        ],
    ];
    require __DIR__ . '/_panel.php';
    ?>
</div>
