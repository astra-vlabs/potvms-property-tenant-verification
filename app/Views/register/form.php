<?php
/**
 * Tenant self-registration (FR2, FR5). The sign-in identifier is an email address: the
 * account is activated from the link emailed to it (see RegistrationService). Split layout:
 * the form, and a sticky panel saying what happens after registering.
 */
$fieldClass = static fn (string $field): string => 'field' . (error($field) !== null ? ' has-error' : '');
$idType = (string) old('id_type', 'national_id');
?>
<div class="auth-split pub-split pub-split-wide">
    <section class="auth-split-form" aria-labelledby="register-title">
        <div class="auth-form-inner">
            <h1 id="register-title">Register as a tenant</h1>
            <p class="pub-sub">Create your POTVMS account and identity profile. Your identity details are stored encrypted and are checked by an administrator before any institution can rely on them.</p>
            <p class="pub-callout"><?= icon('mail') ?><span>We email you a link to finish registering: your account can be used only after you open it.</span></p>

            <?php require __DIR__ . '/../partials/form_errors.php'; ?>

            <form method="post" action="<?= e(url('/register')) ?>" novalidate>
                <?= csrf_field() ?>

                <fieldset class="pub-fieldset">
                    <legend><span class="pub-legend-num" aria-hidden="true">1</span>Your account</legend>
                    <div class="<?= e($fieldClass('display_name')) ?>">
                        <label for="display_name">Display name <span class="req" aria-hidden="true">*</span></label>
                        <input id="display_name" name="display_name" type="text" required maxlength="150" autocomplete="nickname"
                               value="<?= e(old('display_name')) ?>" aria-describedby="display_name_hint">
                        <span class="hint" id="display_name_hint">How POTVMS greets you, e.g. "Tendai".</span>
                        <?php if (error('display_name') !== null): ?><span class="error-text"><?= e(error('display_name')) ?></span><?php endif; ?>
                    </div>

                    <div class="<?= e($fieldClass('identifier')) ?>">
                        <label for="identifier">Email address <span class="req" aria-hidden="true">*</span></label>
                        <input id="identifier" name="identifier" type="email" required maxlength="190" autocomplete="email"
                               value="<?= e(old('identifier')) ?>" aria-describedby="identifier_hint">
                        <span class="hint" id="identifier_hint">You sign in with this address, and we send the link to finish registering to it.</span>
                        <?php if (error('identifier') !== null): ?><span class="error-text"><?= e(error('identifier')) ?></span><?php endif; ?>
                    </div>

                    <div class="form-row">
                        <div class="<?= e($fieldClass('password')) ?>">
                            <label for="password">Password <span class="req" aria-hidden="true">*</span></label>
                            <input id="password" name="password" type="password" required autocomplete="new-password" aria-describedby="password_hint">
                            <span class="hint" id="password_hint">At least 10 characters, with a letter and a number.</span>
                            <?php if (error('password') !== null): ?><span class="error-text"><?= e(error('password')) ?></span><?php endif; ?>
                        </div>
                        <div class="field">
                            <label for="password_confirmation">Repeat password <span class="req" aria-hidden="true">*</span></label>
                            <input id="password_confirmation" name="password_confirmation" type="password" required autocomplete="new-password">
                        </div>
                    </div>
                </fieldset>

                <fieldset class="pub-fieldset">
                    <legend><span class="pub-legend-num" aria-hidden="true">2</span>Your identity</legend>
                    <p class="pub-fieldset-note"><?= icon('lock', 'icon-sm') ?><span>For your protection, identity details are never kept after a failed attempt: if the form comes back with an error, enter them again.</span></p>
                    <div class="<?= e($fieldClass('full_name')) ?>">
                        <label for="full_name">Full name as on your identity document <span class="req" aria-hidden="true">*</span></label>
                        <input id="full_name" name="full_name" type="text" required maxlength="150" autocomplete="name">
                        <?php if (error('full_name') !== null): ?><span class="error-text"><?= e(error('full_name')) ?></span><?php endif; ?>
                    </div>

                    <div class="<?= e($fieldClass('id_type')) ?>">
                        <span class="label">Identity document <span class="req" aria-hidden="true">*</span></span>
                        <div class="pub-choice">
                            <label class="checkbox"><input type="radio" name="id_type" value="national_id"<?= $idType === 'national_id' ? ' checked' : '' ?>> <span><strong>Zimbabwean national ID</strong></span></label>
                            <label class="checkbox"><input type="radio" name="id_type" value="passport"<?= $idType === 'passport' ? ' checked' : '' ?>> <span><strong>Passport</strong> <span class="muted">if you have no national ID</span></span></label>
                        </div>
                        <?php if (error('id_type') !== null): ?><span class="error-text"><?= e(error('id_type')) ?></span><?php endif; ?>
                    </div>

                    <div class="form-row">
                        <div class="<?= e($fieldClass('national_id')) ?>">
                            <label for="national_id">National ID number</label>
                            <input id="national_id" name="national_id" type="text" maxlength="30" autocomplete="off"
                                   aria-describedby="national_id_hint">
                            <span class="hint" id="national_id_hint">Required for a national ID, e.g. 63-123456 A 42.</span>
                            <?php if (error('national_id') !== null): ?><span class="error-text"><?= e(error('national_id')) ?></span><?php endif; ?>
                        </div>
                        <div class="<?= e($fieldClass('passport')) ?>">
                            <label for="passport">Passport number</label>
                            <input id="passport" name="passport" type="text" maxlength="30" autocomplete="off"
                                   aria-describedby="passport_hint">
                            <span class="hint" id="passport_hint">Required for a passport.</span>
                            <?php if (error('passport') !== null): ?><span class="error-text"><?= e(error('passport')) ?></span><?php endif; ?>
                        </div>
                    </div>
                </fieldset>

                <div class="<?= e($fieldClass('consent')) ?> pub-consent">
                    <label class="checkbox">
                        <input type="checkbox" name="consent" value="1">
                        <span>I confirm these details are mine and true, and I consent to POTVMS storing them encrypted and using them only to verify my identity and residence. <span class="req" aria-hidden="true">*</span></span>
                    </label>
                    <?php if (error('consent') !== null): ?><span class="error-text"><?= e(error('consent')) ?></span><?php endif; ?>
                </div>

                <button type="submit" class="btn btn-primary btn-block btn-large">Create my account <?= icon('arrow-right') ?></button>
                <p class="pub-required">Fields marked <span class="req">*</span> are required.</p>
            </form>

            <div class="pub-links">
                <p>Already registered? <a href="<?= e(url('/login')) ?>">Sign in</a></p>
                <p>No email from us? <a href="<?= e(url('/register/resend')) ?>">Resend the confirmation link</a></p>
                <p><a href="<?= e(url('/recover')) ?>">Forgot your password?</a></p>
            </div>
        </div>
    </section>

    <?php
    $panel = [
        'label' => 'What happens after you register',
        'title' => 'From sign-up to certificate.',
        'lead' => 'Registering is the first of four steps. Each one is confirmed before the next is possible.',
        'art' => 'identity-check',
        'steps' => [
            ['Confirm your email', 'Open the link we send you. Your account works only after that.'],
            ['Upload your identity document', 'An administrator checks it against the details you entered.'],
            ['Confirm your tenancy', 'Accept the tenancy your landlord records for your home.'],
            ['Request your certificate', 'An administrator reviews the request, then you download it with its QR code.'],
        ],
        'note' => ['lock', 'Your identity details are stored encrypted, and a public certificate check never shows them.'],
        'sticky' => true,
    ];
    require __DIR__ . '/../auth/_panel.php';
    ?>
</div>
