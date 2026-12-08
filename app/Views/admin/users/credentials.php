<?php
/**
 * One-time display of a new account's first credential or an administrator-issued reset link: the
 * secret itself, the account it belongs to, and what to do with it.
 *
 * @var array{id: string, display_name: string, identifier: string, role_key: string|null, institution: string|null,
 *            password: string|null, link: array{url: string, expires_at: string}|null, created_at: string} $account
 * @var array<string, string> $roles
 * @var string $heading
 */
$isPassword = $account['password'] !== null;
?>
<div class="page-header">
    <div>
        <h1><?= e($heading) ?></h1>
        <p class="muted mb-0">For <?= e($account['display_name']) ?> · <?= e(format_date($account['created_at'], true)) ?>. Recorded in the audit log; the secret itself never is.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/admin/users')) ?>">All accounts</a>
        <a class="btn btn-primary" href="<?= e(url('/admin/users/' . $account['id'])) ?>">Open account <?= icon('arrow-right') ?></a>
    </div>
</div>

<div class="alert alert-warning" role="alert">
    <p><strong>Shown once.</strong> Copy this now and give it to <?= e($account['display_name']) ?> through a trusted channel. It is not stored in readable form and cannot be displayed again; issue a new reset link if it is lost.</p>
</div>

<div class="dash">
    <section class="card span-8" aria-labelledby="credential-title">
        <div class="section-head">
            <div>
                <h2 id="credential-title"><?= $isPassword ? 'Initial password' : 'Password reset link' ?></h2>
                <p class="muted">
                    <?= $isPassword
                        ? 'The person signs in with it once and must choose their own password straight away.'
                        : 'The person opens the link and chooses their own password. It works once.' ?>
                </p>
            </div>
        </div>
        <?php if ($isPassword): ?>
            <div class="ws-admin-secret">
                <p class="ws-admin-secret-label">Password</p>
                <p class="mb-0"><span class="token-box"><?= e($account['password']) ?></span></p>
                <p class="ws-admin-secret-meta">Capital letters and digits in three groups, with no look-alikes such as O and 0, so it reads aloud clearly.</p>
            </div>
        <?php endif; ?>
        <?php if ($account['link'] !== null): ?>
            <div class="ws-admin-secret">
                <p class="ws-admin-secret-label">Reset link</p>
                <p class="ws-admin-secret-value"><?= e($account['link']['url']) ?></p>
                <p class="ws-admin-secret-meta">Expires <?= e(format_date($account['link']['expires_at'], true)) ?>.</p>
            </div>
        <?php endif; ?>
        <dl class="record-facts">
            <div><dt>Name</dt><dd><?= e($account['display_name']) ?></dd></div>
            <div><dt>Signs in with</dt><dd class="ws-admin-break"><?= e($account['identifier']) ?></dd></div>
            <?php if ($account['role_key'] !== null): ?>
                <div><dt>Role</dt><dd><?= e($roles[$account['role_key']] ?? $account['role_key']) ?></dd></div>
                <div><dt>Institution</dt><dd><?= e($account['institution'] ?? '—') ?></dd></div>
            <?php endif; ?>
        </dl>
    </section>

    <aside class="card span-4 ws-admin-guide" aria-labelledby="credential-next">
        <div class="ws-admin-guide-art"><?= illustration('feature-privacy') ?></div>
        <h2 id="credential-next">Hand it over safely</h2>
        <p class="muted">A credential in the wrong hands is an account in the wrong hands.</p>
        <ul class="ws-admin-guide-list">
            <li>
                <span class="ws-admin-guide-icon"><?= icon('user-check') ?></span>
                <div><strong>Confirm who you are giving it to</strong><p>In person or on a phone number you already hold, never by replying to an email.</p></div>
            </li>
            <li>
                <span class="ws-admin-guide-icon"><?= icon('lock') ?></span>
                <div><strong>Keep no copy</strong><p>Do not paste it into a ticket, chat or document. If it is lost, issue a new reset link from the account page.</p></div>
            </li>
            <li>
                <span class="ws-admin-guide-icon"><?= icon('shield-check') ?></span>
                <div><strong>Two-step sign-in follows</strong><p>Supervisors and administrators link an authenticator app at their first sign-in.</p></div>
            </li>
        </ul>
    </aside>
</div>
