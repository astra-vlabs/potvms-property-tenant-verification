<?php
/**
 * Sticky top bar: brand mark, then either the public links (guests) or the account menu, with
 * the four-colour brand stripe along its lower edge. The account menu is a <details> element,
 * so it opens without JavaScript; sign-out stays a POST form.
 *
 * @var \App\Core\AuthUser|null $user
 * @var bool $hasNav
 * @var string $currentPath
 * @var array{enabled: bool, banner: array<string, mixed>|null}|null $chain the Wallet entry shows while the chain layer is on
 */
$roleNames = [
    'tenant' => 'Tenant',
    'landlord' => 'Landlord',
    'platform_admin' => 'Platform administrator',
    'institution.verifier' => 'Verifier',
    'institution.officer' => 'Officer',
    'institution.supervisor' => 'Supervisor',
    'institution.auditor' => 'Auditor',
];
?>
<header class="topbar">
    <div class="topbar-inner">
        <?php if ($hasNav): ?>
            <button class="btn btn-icon nav-toggle" type="button" aria-controls="sidebar" aria-expanded="false" data-nav-toggle>
                <?= icon('menu', 'nav-toggle-open') ?><?= icon('x', 'nav-toggle-close') ?><span class="sr-only">Menu</span>
            </button>
        <?php endif; ?>

        <a class="brand" href="<?= e(url('/')) ?>">
            <?php $logoVariant = 'ink'; require __DIR__ . '/logo.php'; ?>
        </a>

        <?php if ($user !== null): ?>
            <?php
            $words = array_values(array_filter(
                preg_split('/\s+/u', trim($user->displayName)) ?: [],
                static fn (string $w): bool => preg_match('/^\p{L}/u', $w) === 1 && !str_ends_with($w, '.'),
            ));
            $initials = $words === [] ? '?' : mb_strtoupper(
                mb_substr($words[0], 0, 1) . (count($words) > 1 ? mb_substr($words[count($words) - 1], 0, 1) : ''),
            );
            $roleName = $roleNames[$user->roleKey()] ?? label(str_replace('.', ' ', $user->roleKey()));
            ?>
            <div class="topbar-actions">
                <details class="user-menu" data-menu>
                    <summary>
                        <span class="sr-only">Account menu:</span>
                        <span class="avatar" aria-hidden="true"><?= e($initials) ?></span>
                        <span class="user-meta">
                            <span class="user-name"><?= e($user->displayName) ?></span>
                            <span class="user-role"><?= e($roleName) ?><?= $user->institutionName !== null ? ' · ' . e($user->institutionName) : '' ?></span>
                        </span>
                        <?= icon('chevron-down', 'user-menu-caret') ?>
                    </summary>
                    <div class="user-menu-panel">
                        <div class="user-menu-head">
                            <span class="avatar avatar-lg" aria-hidden="true"><?= e($initials) ?></span>
                            <span class="user-meta">
                                <span class="user-name"><?= e($user->displayName) ?></span>
                                <span class="user-role"><?= e($roleName) ?></span>
                                <?php if ($user->institutionName !== null): ?>
                                    <span class="user-role"><?= e($user->institutionName) ?></span>
                                <?php endif; ?>
                            </span>
                        </div>
                        <ul class="menu-list">
                            <li><a class="menu-item" href="<?= e(url('/account/password')) ?>"><?= icon('key') ?>Change password</a></li>
                            <li><a class="menu-item" href="<?= e(url('/account/mfa')) ?>"><?= icon('shield-check') ?>Two-step sign-in</a></li>
                            <?php if (!empty($chain['enabled'])): ?>
                                <li><a class="menu-item" href="<?= e(url('/account/wallet')) ?>"><?= icon('link') ?>Wallet</a></li>
                            <?php endif; ?>
                        </ul>
                        <div class="menu-sep" role="presentation"></div>
                        <form method="post" action="<?= e(url('/logout')) ?>" class="menu-form">
                            <?= csrf_field() ?>
                            <button type="submit" class="menu-item"><?= icon('logout') ?>Sign out</button>
                        </form>
                    </div>
                </details>
            </div>
        <?php else: ?>
            <nav class="topbar-actions" aria-label="Public">
                <?php /* Phones show the short visible label "Verify"; the full name stays for assistive tech. */ ?>
                <a class="guest-link" href="<?= e(url('/verify')) ?>"<?= $currentPath === '/verify' ? ' aria-current="page"' : (str_starts_with($currentPath, '/verify/') ? ' aria-current="true"' : '') ?>>
                    <?= icon('qr') ?><span class="guest-link-text">Verify<span class="guest-link-more"> a certificate</span></span>
                </a>
                <?php if (!str_starts_with($currentPath, '/register')): ?>
                    <a class="guest-link" href="<?= e(url('/register')) ?>">Register</a>
                <?php endif; ?>
                <?php if ($currentPath !== '/login'): ?>
                    <a class="btn btn-primary btn-small" href="<?= e(url('/login')) ?>">Sign in</a>
                <?php endif; ?>
            </nav>
        <?php endif; ?>
    </div>
    <?php $stripeClass = ''; require __DIR__ . '/brand-stripe.php'; ?>
</header>
