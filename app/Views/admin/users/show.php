<?php
/**
 * One account: details, role and status controls, reset link (§5.2), two-step sign-in status
 * and reset (§5.1 MFA).
 *
 * @var array<string, mixed> $account
 * @var list<string> $institutionRoles
 */
$isSelf = $account['id'] === $user->id;
$status = (string) $account['status'];
$roleText = label(str_replace('.', ' ', (string) $account['role'] . ($account['institution_role'] !== null ? ' ' . $account['institution_role'] : '')));
?>
<div class="page-header">
    <div>
        <h1><?= e($account['display_name']) ?></h1>
        <p class="muted mb-0"><?= status_badge('user', $status) ?> <?= e($roleText) ?> · sign-in <span class="ref"><?= e($account['identifier']) ?></span> · created <?= e(format_date((string) $account['created_at'], true)) ?></p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/admin/users')) ?>">All accounts</a>
    </div>
</div>

<?php require __DIR__ . '/../../partials/form_errors.php'; ?>

<?php if ($account['review_flagged_at'] !== null && $status === 'active'): ?>
    <div class="alert alert-warning">Flagged for access review on <?= e(format_date((string) $account['review_flagged_at'], true)) ?> (no recent sign-in). Confirm it on the <a href="<?= e(url('/admin/users/review')) ?>">access review</a> page, or suspend/deactivate it below.</div>
<?php endif; ?>

<div class="grid grid-2">
    <section class="card">
        <h2>Account</h2>
        <dl class="dl">
            <dt>Role</dt>
            <dd><?= e($roleText) ?></dd>
            <dt>Institution</dt>
            <dd>
                <?php if ($account['institution_id'] !== null): ?>
                    <a href="<?= e(url('/admin/institutions/' . $account['institution_id'])) ?>"><?= e($account['institution_name']) ?></a>
                    (<?= e($account['institution_code']) ?><?= $account['institution_status'] !== 'active' ? ', suspended' : '' ?>)
                <?php else: ?>
                    —
                <?php endif; ?>
            </dd>
            <dt>Registry number</dt>
            <dd><?= e($account['registry_number'] ?? '—') ?></dd>
            <dt>Status</dt>
            <dd><?= status_badge('user', $status) ?></dd>
            <?php if ($account['status_reason'] !== null): ?>
                <dt>Status reason</dt>
                <dd><?= e($account['status_reason']) ?></dd>
            <?php endif; ?>
            <dt>Last sign-in</dt>
            <dd><?= e(format_date($account['last_login_at'] !== null ? (string) $account['last_login_at'] : null, true)) ?></dd>
            <dt>Password changed</dt>
            <dd><?= e(format_date($account['password_changed_at'] !== null ? (string) $account['password_changed_at'] : null, true)) ?><?= (int) $account['must_change_password'] === 1 ? ' (initial password)' : '' ?></dd>
            <dt>Created by</dt>
            <dd><?= e($account['created_by_name'] ?? 'Self-registration / seed') ?></dd>
        </dl>
    </section>

    <section class="card">
        <h2>Status</h2>
        <?php if ($isSelf): ?>
            <p class="muted">You cannot suspend or deactivate your own account. Ask another platform administrator.</p>
        <?php else: ?>
            <p class="muted">A reason is required. Suspension and deactivation end every session of this account immediately.</p>
            <?php if (in_array($status, ['active', 'pending'], true)): ?>
                <form method="post" action="<?= e(url('/admin/users/' . $account['id'] . '/suspend')) ?>" data-confirm="Suspend this account? Its sessions end immediately." class="stack" novalidate>
                    <?= csrf_field() ?>
                    <div class="field">
                        <label for="suspend_reason">Reason for suspension <span class="req" aria-hidden="true">*</span></label>
                        <input id="suspend_reason" name="reason" type="text" required maxlength="255">
                    </div>
                    <button type="submit" class="btn btn-danger">Suspend</button>
                </form>
            <?php endif; ?>
            <?php if ($status !== 'deactivated'): ?>
                <form method="post" action="<?= e(url('/admin/users/' . $account['id'] . '/deactivate')) ?>" data-confirm="Deactivate this account? Its sessions end immediately." class="stack mt-1" novalidate>
                    <?= csrf_field() ?>
                    <div class="field">
                        <label for="deactivate_reason">Reason for deactivation <span class="req" aria-hidden="true">*</span></label>
                        <input id="deactivate_reason" name="reason" type="text" required maxlength="255">
                    </div>
                    <button type="submit" class="btn btn-danger">Deactivate</button>
                </form>
            <?php endif; ?>
            <?php if ($status !== 'active'): ?>
                <form method="post" action="<?= e(url('/admin/users/' . $account['id'] . '/reactivate')) ?>" class="stack mt-1" novalidate>
                    <?= csrf_field() ?>
                    <div class="field">
                        <label for="reactivate_reason">Reason for reactivation <span class="req" aria-hidden="true">*</span></label>
                        <input id="reactivate_reason" name="reason" type="text" required maxlength="255">
                    </div>
                    <button type="submit" class="btn btn-primary">Reactivate</button>
                </form>
            <?php endif; ?>
        <?php endif; ?>
    </section>
</div>

<div class="grid grid-2">
    <?php if ($account['role'] === 'institution'): ?>
        <section class="card">
            <h2>Institution role</h2>
            <p class="muted">Changing the role is a privilege change: the account's sessions end.</p>
            <form method="post" action="<?= e(url('/admin/users/' . $account['id'] . '/institution-role')) ?>" novalidate>
                <?= csrf_field() ?>
                <div class="field">
                    <label for="institution_role">New role <span class="req" aria-hidden="true">*</span></label>
                    <select id="institution_role" name="institution_role" required>
                        <?php foreach ($institutionRoles as $role): ?>
                            <option value="<?= e($role) ?>"<?= $account['institution_role'] === $role ? ' selected' : '' ?>><?= e(label($role)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field">
                    <label for="role_reason">Reason <span class="req" aria-hidden="true">*</span></label>
                    <input id="role_reason" name="reason" type="text" required maxlength="255">
                </div>
                <button type="submit" class="btn">Change role</button>
            </form>
        </section>
    <?php endif; ?>

    <section class="card">
        <h2>Two-step sign-in</h2>
        <dl class="dl">
            <dt>Status</dt>
            <dd>
                <?php if ($account['mfa_enabled_at'] !== null): ?>
                    <span class="badge badge-success">On</span> since <?= e(format_date((string) $account['mfa_enabled_at'], true)) ?>
                <?php else: ?>
                    <span class="badge badge-muted">Not set up</span>
                <?php endif; ?>
            </dd>
            <?php if ($account['mfa_enabled_at'] !== null): ?>
                <dt>Recovery codes left</dt>
                <dd><?= e($account['mfa_recovery_codes_left']) ?></dd>
            <?php endif; ?>
            <dt>Required for the role</dt>
            <dd><?= $account['mfa_required'] ? 'Yes — set up at first sign-in' : 'No' ?></dd>
        </dl>
        <?php if ($account['mfa_enabled_at'] !== null && $isSelf): ?>
            <p class="muted">You cannot reset your own two-step sign-in. Ask another platform administrator.</p>
        <?php elseif ($account['mfa_enabled_at'] !== null): ?>
            <p class="muted">Reset it when the person has lost both their authenticator app and their recovery codes. Their sessions end and they link a new app at their next sign-in. Confirm who is asking before you do this.</p>
            <form method="post" action="<?= e(url('/admin/users/' . $account['id'] . '/reset-mfa')) ?>" data-confirm="Reset two-step sign-in for this account? Its sessions end immediately." novalidate>
                <?= csrf_field() ?>
                <div class="field">
                    <label for="mfa_reason">Reason <span class="req" aria-hidden="true">*</span></label>
                    <input id="mfa_reason" name="reason" type="text" required maxlength="255">
                </div>
                <button type="submit" class="btn btn-danger">Reset two-step sign-in</button>
            </form>
        <?php endif; ?>
    </section>

    <?php if ($status === 'active'): ?>
        <section class="card">
            <h2>Reissue credentials</h2>
            <p class="muted">Issue a one-time password reset link (valid 24 hours). It is shown once; older links stop working.</p>
            <form method="post" action="<?= e(url('/admin/users/' . $account['id'] . '/reset-link')) ?>" novalidate>
                <?= csrf_field() ?>
                <div class="field">
                    <label for="reset_reason">Reason <span class="req" aria-hidden="true">*</span></label>
                    <input id="reset_reason" name="reason" type="text" required maxlength="255" value="Forgotten password">
                </div>
                <button type="submit" class="btn">Issue reset link</button>
            </form>
        </section>
    <?php endif; ?>
</div>
