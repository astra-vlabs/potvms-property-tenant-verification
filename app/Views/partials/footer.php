<?php
/**
 * Black footer anchoring every page. Signed-in workspaces get one compact row; guests get the
 * public link columns and the platform's trust points.
 *
 * @var \App\Core\AuthUser|null $user
 * @var bool|null $footerFull  force the public columns (the marketing layout sets it)
 */
$footerFull = $footerFull ?? ($user === null);
?>
<footer class="footer">
    <?php if ($footerFull): ?>
        <div class="footer-grid">
            <div>
                <?php $logoVariant = 'on-dark'; $logoTag = 'Property & tenant verification'; require __DIR__ . '/logo.php'; ?>
                <p class="footer-blurb">Property Owners and Tenants Verification Management System: tenancies confirmed by both sides, and proof of residence any institution can check.</p>
            </div>
            <nav aria-label="Public services">
                <h2>Public services</h2>
                <ul class="footer-links">
                    <li><a href="<?= e(url('/verify')) ?>">Verify a certificate</a></li>
                    <li><a href="<?= e(url('/register')) ?>">Register as a tenant</a></li>
                    <li><a href="<?= e(url('/login')) ?>">Sign in</a></li>
                    <li><a href="<?= e(url('/recover')) ?>">Forgot your password?</a></li>
                </ul>
            </nav>
            <div>
                <h2>Built for trust</h2>
                <ul class="footer-points">
                    <li><?= icon('lock') ?>Identity details stored encrypted</li>
                    <li><?= icon('shield-check') ?>Every access is logged</li>
                    <li><?= icon('eye-off') ?>Public checks show no personal data</li>
                </ul>
            </div>
        </div>
        <div class="footer-bottom">
            <div class="footer-inner">
                <p class="footer-note">POTVMS prototype · Every access is logged.</p>
                <p class="footer-note">MSU BCom Hons Information Systems</p>
            </div>
        </div>
    <?php else: ?>
        <div class="footer-inner">
            <?php $logoVariant = 'on-dark'; $logoTag = ''; require __DIR__ . '/logo.php'; ?>
            <p class="footer-note">POTVMS prototype · Every access is logged.</p>
        </div>
    <?php endif; ?>
</footer>
