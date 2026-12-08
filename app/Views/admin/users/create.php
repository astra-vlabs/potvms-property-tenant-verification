<?php
/**
 * Create an institution, landlord or administrator account (§5.2): the form, and beside it which
 * institution each role needs and what happens after the account is created.
 *
 * @var list<array<string, mixed>> $institutions  active institutions (code, name, type, access_level)
 * @var array<string, string> $roles  creatable role keys
 */
$fieldClass = static fn (string $field): string => 'field' . (error($field) !== null ? ' has-error' : '');
$delivery = (string) old('delivery', 'reset_link');

// Role => [icon, what the role needs]. Two-step sign-in is required for supervisors and administrators.
$roleGuide = [
    'landlord' => ['building', 'An individual landlord or managing agency institution.'],
    'institution.verifier' => ['certificate', 'A Level 1 or Level 2 institution, such as a bank or school.'],
    'institution.officer' => ['police-badge', 'A ZRP unit. Sees data only through an approved grant.'],
    'institution.supervisor' => ['shield-check', 'A ZRP unit. Approves grants; sets up two-step sign-in first.'],
    'institution.auditor' => ['clipboard-check', 'An audit or oversight body. Reads the audit log and reports.'],
    'platform_admin' => ['settings', 'No institution. Sets up two-step sign-in at the first sign-in.'],
];
?>
<div class="page-header">
    <div>
        <h1>New account</h1>
        <p class="muted mb-0">Tenants register themselves; create accounts here for landlords, institution staff and administrators.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/admin/users')) ?>">Cancel</a>
    </div>
</div>

<div class="dash">
<section class="card span-8" aria-labelledby="account-form-title">
    <div class="section-head">
        <div>
            <h2 id="account-form-title">About the person</h2>
            <p class="muted">The name they are known by at work, and the email or phone number they will sign in with.</p>
        </div>
    </div>
    <?php require __DIR__ . '/../../partials/form_errors.php'; ?>
    <form method="post" action="<?= e(url('/admin/users')) ?>" novalidate>
        <?= csrf_field() ?>

        <div class="form-row">
            <div class="<?= e($fieldClass('display_name')) ?>">
                <label for="display_name">Name <span class="req" aria-hidden="true">*</span></label>
                <input id="display_name" name="display_name" type="text" required maxlength="150" value="<?= e(old('display_name')) ?>">
                <?php if (error('display_name') !== null): ?><span class="error-text"><?= e(error('display_name')) ?></span><?php endif; ?>
            </div>
            <div class="<?= e($fieldClass('identifier')) ?>">
                <label for="identifier">Email or phone number <span class="req" aria-hidden="true">*</span></label>
                <input id="identifier" name="identifier" type="text" required maxlength="190" autocomplete="off" value="<?= e(old('identifier')) ?>">
                <?php if (error('identifier') !== null): ?><span class="error-text"><?= e(error('identifier')) ?></span><?php endif; ?>
            </div>
        </div>

        <div class="form-row">
            <div class="<?= e($fieldClass('role_key')) ?>">
                <label for="role_key">Role <span class="req" aria-hidden="true">*</span></label>
                <select id="role_key" name="role_key" required>
                    <?php foreach ($roles as $value => $text): ?>
                        <option value="<?= e($value) ?>"<?= old('role_key') === $value ? ' selected' : '' ?>><?= e($text) ?></option>
                    <?php endforeach; ?>
                </select>
                <?php if (error('role_key') !== null): ?><span class="error-text"><?= e(error('role_key')) ?></span><?php endif; ?>
            </div>
            <div class="<?= e($fieldClass('institution_code')) ?>">
                <label for="institution_code">Institution</label>
                <select id="institution_code" name="institution_code" aria-describedby="institution_hint">
                    <option value="">— none (platform administrator) —</option>
                    <?php foreach ($institutions as $institution): ?>
                        <option value="<?= e($institution['code']) ?>"<?= old('institution_code') === $institution['code'] ? ' selected' : '' ?>>
                            <?= e($institution['name']) ?> (<?= e($institution['code']) ?> · <?= e(label((string) $institution['access_level'])) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
                <span class="hint" id="institution_hint">Required for every role except platform administrator: see Roles for the kind each role needs.</span>
                <?php if (error('institution_code') !== null): ?><span class="error-text"><?= e(error('institution_code')) ?></span><?php endif; ?>
            </div>
        </div>

        <div class="<?= e($fieldClass('registry_number')) ?>">
            <label for="registry_number">Registry / staff number</label>
            <input id="registry_number" name="registry_number" type="text" maxlength="40" autocomplete="off" value="<?= e(old('registry_number')) ?>" aria-describedby="registry_hint">
            <span class="hint" id="registry_hint">Optional alternative sign-in, e.g. a ZRP force number such as ZRP-0421.</span>
            <?php if (error('registry_number') !== null): ?><span class="error-text"><?= e(error('registry_number')) ?></span><?php endif; ?>
        </div>

        <fieldset>
            <legend>First sign-in <span class="req" aria-hidden="true">*</span></legend>
            <label class="checkbox"><input type="radio" name="delivery" value="reset_link"<?= $delivery === 'reset_link' ? ' checked' : '' ?>>
                <span>Reset link — the person chooses their own password (link valid 24 hours)</span></label>
            <label class="checkbox"><input type="radio" name="delivery" value="password"<?= $delivery === 'password' ? ' checked' : '' ?>>
                <span>Initial password — generated now and shown once</span></label>
            <p class="muted small mb-0">Either is shown once, on the next screen, and never stored in readable form.</p>
            <?php if (error('delivery') !== null): ?><span class="error-text"><?= e(error('delivery')) ?></span><?php endif; ?>
        </fieldset>

        <div class="ws-admin-form-foot">
            <p class="muted small mb-0">Fields marked <span class="req">*</span> are required.</p>
            <button type="submit" class="btn btn-primary">Create account</button>
        </div>
    </form>
</section>

<aside class="card span-4 ws-admin-guide" aria-labelledby="account-guide">
    <div class="ws-admin-guide-art"><?= illustration('security-mfa') ?></div>
    <h2 id="account-guide">Roles</h2>
    <p class="muted">Tenants register themselves. Each role here needs the right kind of institution.</p>
    <ul class="ws-admin-guide-list">
        <?php foreach ($roles as $key => $text): ?>
            <?php [$icon, $need] = $roleGuide[$key] ?? ['user', '']; ?>
            <li>
                <span class="ws-admin-guide-icon"><?= icon($icon) ?></span>
                <div>
                    <strong><?= e($text) ?></strong>
                    <?php if ($need !== ''): ?><p><?= e($need) ?></p><?php endif; ?>
                </div>
            </li>
        <?php endforeach; ?>
    </ul>
</aside>
</div>
