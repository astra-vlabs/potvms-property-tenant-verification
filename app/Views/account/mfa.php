<?php
/**
 * The signed-in user's own two-step sign-in status (§5.1 MFA): the state, the recovery codes
 * left against a full set (a meter), and, for enrolled MFA roles, replacing the codes.
 *
 * @var array{enrolled: bool, enabled_at: string|null, remaining: int, required: bool} $status
 * @var int $codeSetSize  recovery codes in a full set (config mfa.recovery_codes)
 */

use App\Core\Chart;

$low = $status['enrolled'] && $status['remaining'] <= 3;
?>
<div class="page-header">
    <div>
        <h1>Two-step sign-in</h1>
        <p class="muted mb-0">A code from an authenticator app, asked for after your password.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/account/password')) ?>"><?= icon('key') ?>Change password</a>
    </div>
</div>

<?php require __DIR__ . '/../partials/form_errors.php'; ?>

<div class="pub-account">
    <section class="card card-featured pub-account-main" aria-labelledby="mfa-status-title">
        <div class="pub-account-art"><?= illustration('security-mfa') ?></div>
        <div class="pub-account-body">
            <h2 id="mfa-status-title" class="pub-account-kicker">Status</h2>
            <?php if ($status['enrolled']): ?>
                <p class="pub-account-state"><span class="badge badge-success badge-lg">On</span></p>
                <p class="pub-account-big">Your account asks for a code at every sign-in.</p>
            <?php else: ?>
                <p class="pub-account-state"><span class="badge badge-muted badge-lg">Not set up</span></p>
                <p class="pub-account-big"><?= $status['required'] ? 'Required for your role, not linked yet.' : 'Your account signs in with a password.' ?></p>
            <?php endif; ?>

            <dl class="dl pub-account-dl">
                <?php if ($status['enrolled']): ?>
                    <dt>Set up on</dt>
                    <dd><?= e(format_date($status['enabled_at'], true)) ?></dd>
                <?php endif; ?>
                <dt>Required for your role</dt>
                <dd><?= $status['required'] ? 'Yes' : 'No' ?></dd>
            </dl>

            <?php if ($status['enrolled']): ?>
                <?= Chart::meter('Recovery codes left', $status['remaining'], $codeSetSize, [
                    'unit' => 'codes',
                    'status' => $low ? 'warning' : 'good',
                    'statusLabel' => $low ? 'Generate new codes' : 'Enough left',
                    'class' => 'pub-account-meter',
                ]) ?>
            <?php endif; ?>

            <?php if ($status['required'] && $status['enrolled']): ?>
                <p class="pub-note"><?= icon('info') ?><span>Your role must sign in with two steps, so it cannot be switched off. If you replace your phone, sign in with a recovery code and ask a platform administrator to reset your two-step sign-in; you will then set it up again.</span></p>
            <?php elseif ($status['required']): ?>
                <p class="pub-note"><?= icon('info') ?><span>You will be asked to link an authenticator app the next time you sign in.</span></p>
            <?php else: ?>
                <p class="pub-note"><?= icon('info') ?><span>Two-step sign-in is required for platform administrators and ZRP supervisors. Your role signs in with a password only.</span></p>
            <?php endif; ?>
        </div>
    </section>

    <?php if ($status['enrolled'] && $status['required']): ?>
        <section class="card pub-account-side" aria-labelledby="mfa-codes-title">
            <h2 id="mfa-codes-title">New recovery codes</h2>
            <p class="muted">Generate a new set of recovery codes, for example after using some. Your current codes stop working and the new ones are shown once.</p>
            <form method="post" action="<?= e(url('/account/mfa/recovery-codes')) ?>" data-confirm="Replace your recovery codes? The current ones stop working." novalidate>
                <?= csrf_field() ?>
                <div class="field<?= error('one_time_password') !== null ? ' has-error' : '' ?>">
                    <label for="one_time_password">Current code from your app <span class="req" aria-hidden="true">*</span></label>
                    <input class="pub-otp" id="one_time_password" name="one_time_password" type="text" inputmode="numeric" autocomplete="one-time-code" required maxlength="20">
                </div>
                <button type="submit" class="btn btn-primary btn-block">Generate new recovery codes</button>
            </form>
        </section>
    <?php endif; ?>
</div>
