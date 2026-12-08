<?php
/**
 * First sign-in of an MFA role (§5.1): link an authenticator app, then confirm with a code.
 * The key is shown in the first <span class="ref"> of the page (MfaLoginTest reads it there).
 *
 * @var string $secret  base32 key, grouped for manual entry
 * @var string $qr      PNG data URI of the otpauth:// key URI
 * @var string $issuer
 * @var string $account
 */
?>
<div class="auth-split pub-split pub-split-wide">
    <section class="auth-split-form" aria-labelledby="mfa-setup-title">
        <div class="auth-form-inner">
            <h1 id="mfa-setup-title">Set up two-step sign-in</h1>
            <p class="pub-sub">Your role signs in with a password <strong>and</strong> a code from an authenticator app. Set it up once now; you will be asked for a code every time you sign in.</p>

            <!--flash-->
            <?php require __DIR__ . '/../partials/form_errors.php'; ?>

            <ol class="pub-setup">
                <li>
                    <h2>Open an authenticator app</h2>
                    <p>On your phone, for example Google Authenticator, Microsoft Authenticator, Aegis or FreeOTP.</p>
                </li>
                <li>
                    <h2>Scan this QR code</h2>
                    <p>Or add the key below by hand as a time-based key.</p>
                    <div class="pub-qr">
                        <img src="<?= e($qr) ?>" width="176" height="176" alt="QR code to add POTVMS to your authenticator app">
                        <dl class="pub-qr-details">
                            <dt>Key</dt>
                            <dd><span class="ref"><?= e($secret) ?></span></dd>
                            <dt>Account</dt>
                            <dd><?= e($issuer) ?>: <?= e($account) ?></dd>
                            <dt>Type</dt>
                            <dd>Time-based (TOTP), 6 digits, every 30 seconds</dd>
                        </dl>
                    </div>
                    <p class="pub-note"><?= icon('eye-off') ?><span>Keep this key private. Anyone who has it can generate your sign-in codes.</span></p>
                </li>
                <li>
                    <h2>Enter the 6-digit code</h2>
                    <form method="post" action="<?= e(url('/login/mfa/setup')) ?>" novalidate>
                        <?= csrf_field() ?>
                        <div class="field<?= error('one_time_password') !== null ? ' has-error' : '' ?>">
                            <label for="one_time_password">Code from your app <span class="req" aria-hidden="true">*</span></label>
                            <input class="pub-otp" id="one_time_password" name="one_time_password" type="text" inputmode="numeric" autocomplete="one-time-code"
                                   required maxlength="20" autofocus>
                        </div>
                        <button type="submit" class="btn btn-primary btn-block btn-large">Confirm and sign in <?= icon('arrow-right') ?></button>
                    </form>
                </li>
            </ol>

            <div class="pub-links">
                <p><a href="<?= e(url('/login')) ?>">Start again</a></p>
            </div>
        </div>
    </section>

    <?php
    $panel = [
        'label' => 'Why two steps',
        'title' => 'A password and your phone.',
        'lead' => 'Accounts that can approve access or change the platform sign in with two factors, so a stolen password is not enough.',
        'art' => 'security-mfa',
        'steps' => [
            ['A new code every 30 seconds', 'Each code works once and only for a moment.'],
            ['Recovery codes', 'Shown once after setup, for the day you lose your phone.'],
        ],
        'note' => ['shield-check', 'Every sign-in, and every failed code, is recorded in the audit trail.'],
        'sticky' => true,
    ];
    require __DIR__ . '/_panel.php';
    ?>
</div>
