<?php
/**
 * The public landing page (/), rendered in layouts/public for guests only (HomeController).
 *
 * One story in full-width bands, each with its own composition so the page never repeats a
 * formula: hero (split) → 01 problem (asymmetric 8/4 statement) → 02 solution (centred, the
 * qualities around one drawing and a 120px figure) → 03 how it works (one continuous drawing,
 * home/_journey.php) → 04 result (the full-bleed ink stage, home/_stage.php) → 05 who it is for
 * (cards) → 06 safeguards (sticky head beside a list) → closing ink band. Landing drawings stand
 * on the plain band (their grid-paper tiles are dropped in public.css). Every claim is a product
 * fact from POTVMS.md; the page holds no personal data and no statistics, and the one figure is
 * the live certificate validity setting. Page classes (home-*) live in public/assets/css/public.css.
 *
 * @var int         $validityDays   live certificate_validity_days setting
 * @var int         $zrpMaxDays     live zrp_max_access_days setting
 * @var string|null $motto          the configured motto in sentence case, if any
 * @var string      $sampleIssued   Y-m-d: the sample certificate's issue date (today)
 * @var string      $sampleExpires  Y-m-d: today + certificate_validity_days
 */
$facts = [
    ['lock', 'Identity encrypted', 'Names, ID numbers and addresses are stored encrypted.'],
    ['shield-check', 'Every access logged', 'An append-only audit trail records who looked at what.'],
    ['eye-off', 'QR checks reveal no personal data', 'A scan shows valid, expired or revoked. Nothing about the holder.'],
];
$problems = [
    ['clock', 'Queues for a stamp', 'Every affidavit means finding the landlord, then queueing for a Commissioner of Oaths.'],
    ['copy', 'Easy to forge', 'The stamp certifies that a statement was sworn, not that anyone lives at the address. Paper is simple to copy.'],
    ['search', 'Impossible to check', 'No bank, school or office can confirm the claim later, and the address goes stale when the tenant moves.'],
];
$qualitiesFrom = [
    ['building', 'Landlord-recorded', 'The managing landlord records the tenancy on an endorsed property.'],
    ['user-check', 'Tenant-confirmed', 'The tenant accepts it from their own identity-checked account.'],
    ['clipboard-check', 'Admin-certified', 'Every request is reviewed before a certificate is issued.'],
];
$qualitiesThen = [
    ['qr', 'QR-verifiable', 'Anyone can scan it to see whether it is genuine and in force.'],
    ['clock', 'Expiring', 'Valid for ' . $validityDays . ' days at most, and never beyond the tenancy.'],
    ['x-circle', 'Revocable', 'Ending the tenancy revokes it, and the next scan shows it.'],
];
$steps = [
    ['Register the property', 'The landlord registers the property, and it is endorsed before any certificate can rely on it.'],
    ['Invite the tenant', 'The landlord records the tenancy and invites the tenant, who confirms it from their own account.'],
    ['Issue the certificate', 'The tenant requests a certificate. An administrator reviews it and issues a PDF with a QR code.'],
    ['Scan to verify', 'A bank, school or office scans the code and sees valid, expired or revoked in seconds.'],
];
$outcomes = [
    ['badge-success', 'Valid', 'Genuine and in force.'],
    ['badge-warning', 'Expired', 'Genuine, but past its expiry date.'],
    ['badge-danger', 'Revoked', 'Withdrawn: the tenancy ended or it was cancelled.'],
    ['badge-muted', 'Not found', 'No certificate matches, so it is not genuine.'],
];
$roles = [
    ['role-tenant', 'Tenants', 'Register once, confirm the tenancy your landlord records, then request and download your certificate.', 'Register as a tenant', '/register'],
    ['role-landlord', 'Landlords and agents', 'Register properties, invite tenants and keep the history of every tenancy. Accounts are opened by the platform administrator.', 'Sign in', '/login'],
    ['role-institution', 'Institutions', 'Banks, ZIMRA, schools and councils check certificates and, with the tenant’s consent, confirm current residence.', 'Verify a certificate', '/verify'],
    ['role-police', 'Police (ZRP)', 'Officers request scoped, time-limited access for an investigation, and a supervisor decides.', null, null],
];
$safeguards = [
    ['feature-privacy', 'Minimum necessary disclosure', 'Each institution sees only what its access level allows. A public QR check shows the status, the reference and the dates, nothing else.'],
    ['feature-audit', 'An audit trail no one can edit', 'Every sign-in, search, view and decision is logged with the action itself. No one can change or delete an entry, not even an administrator.'],
    ['feature-encryption', 'Encrypted at rest', 'Names, ID numbers, addresses and verification tokens are encrypted field by field. Lookups use one-way keyed hashes.'],
    ['feature-notice', 'Police access, supervised', 'ZRP access needs a lawful purpose, a supervisor’s approval and an expiry of ' . $zrpMaxDays . ' days at most. Tenants whose records were viewed are sent a notice afterwards.'],
];
?>
<div class="home">
    <section class="section home-hero" aria-labelledby="home-title">
        <div class="container">
            <div class="home-hero-grid">
                <div class="home-hero-copy">
                    <p class="eyebrow">Proof of residence for Zimbabwe</p>
                    <h1 class="home-display" id="home-title">Proof of residence you can verify in <span class="home-mark">seconds.</span></h1>
                    <p class="home-lead">Landlords record the tenancy, tenants confirm it, and POTVMS issues a certificate that any institution can check by its QR code.</p>
                    <div class="home-cta">
                        <a class="btn btn-primary btn-large" href="<?= e(url('/register')) ?>">Register as a tenant <?= icon('arrow-right') ?></a>
                        <a class="btn btn-outline btn-large" href="<?= e(url('/verify')) ?>"><?= icon('qr') ?>Verify a certificate</a>
                    </div>
                    <p class="home-signin">Already registered? <a href="<?= e(url('/login')) ?>">Sign in</a></p>
                </div>
                <div class="home-hero-art">
                    <?= illustration('hero-verify', ['title' => 'A home, its digital certificate with a QR code and a gold seal, and a phone that has verified it']) ?>
                </div>
            </div>
            <ul class="home-facts" aria-label="Built for trust">
                <?php foreach ($facts as [$icon, $title, $text]): ?>
                    <li><span class="home-facts-icon"><?= icon($icon) ?></span><span><strong><?= e($title) ?></strong><?= e($text) ?></span></li>
                <?php endforeach; ?>
            </ul>
        </div>
    </section>

    <section class="section section-canvas home-band home-problem" aria-labelledby="home-problem">
        <div class="container">
            <div class="home-problem-grid">
                <div class="home-copy">
                    <p class="home-kicker"><span class="home-kicker-num">01</span>The problem</p>
                    <h2 class="home-h2 home-h2-xl" id="home-problem">A paper affidavit proves only that it was signed.</h2>
                    <p class="home-lead">Without a utility bill in their own name, tenants rely on a landlord’s affidavit sworn before a Commissioner of Oaths. Nobody can check it afterwards.</p>
                </div>
                <figure class="home-art home-problem-art" data-reveal>
                    <?= illustration('problem-affidavit', ['title' => 'A paper affidavit with a signature and a stamp, and a question mark over it']) ?>
                </figure>
            </div>
            <ul class="home-points">
                <?php foreach ($problems as [$icon, $title, $text]): ?>
                    <li data-reveal><span class="home-points-icon"><?= icon($icon) ?></span><strong><?= e($title) ?></strong><span><?= e($text) ?></span></li>
                <?php endforeach; ?>
            </ul>
        </div>
    </section>

    <section class="section home-band home-solution" aria-labelledby="home-solution">
        <div class="container">
            <div class="home-center-head">
                <p class="home-kicker"><span class="home-kicker-num">02</span>The solution</p>
                <h2 class="home-h2" id="home-solution">One certificate, confirmed from both sides.</h2>
                <p class="home-lead">A digital Proof of Residence Certificate replaces the affidavit. POTVMS issues it only when the landlord’s record and the tenant’s identity agree.</p>
            </div>
            <div class="home-solution-grid">
                <ul class="home-spec home-spec-from" aria-label="How a certificate is made">
                    <?php foreach ($qualitiesFrom as [$icon, $title, $text]): ?>
                        <li data-reveal><?= icon($icon) ?><strong><?= e($title) ?></strong><span><?= e($text) ?></span></li>
                    <?php endforeach; ?>
                </ul>
                <div class="home-solution-core">
                    <figure class="home-art home-solution-art" data-reveal>
                        <?= illustration('step-invite-tenant', ['title' => 'A landlord and a tenant linked by one record, confirmed with a green check']) ?>
                    </figure>
                    <p class="home-figure" data-reveal>
                        <span class="home-figure-num"><?= e((string) $validityDays) ?></span>
                        <span class="home-figure-unit">days at most</span>
                        <span class="home-figure-note">Every certificate expires, and never outlives the tenancy.</span>
                    </p>
                </div>
                <ul class="home-spec home-spec-then" aria-label="How a certificate is used">
                    <?php foreach ($qualitiesThen as [$icon, $title, $text]): ?>
                        <li data-reveal><?= icon($icon) ?><strong><?= e($title) ?></strong><span><?= e($text) ?></span></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
    </section>

    <section class="section section-canvas home-band home-process" aria-labelledby="home-process">
        <div class="container">
            <div class="home-head">
                <div>
                    <p class="home-kicker"><span class="home-kicker-num">03</span>How it works</p>
                    <h2 class="home-h2" id="home-process">From front door to verified, in four steps.</h2>
                </div>
                <p class="home-lead">The same certificate travels through every step: recorded, confirmed, issued, then scanned.</p>
            </div>
            <?php require __DIR__ . '/_journey.php'; ?>
        </div>
    </section>

    <?php require __DIR__ . '/_stage.php'; ?>

    <section class="section home-band home-audience" aria-labelledby="home-roles">
        <div class="container">
            <div class="home-stack-head">
                <p class="home-kicker"><span class="home-kicker-num">05</span>Who it is for</p>
                <h2 class="home-h2" id="home-roles">One register, four points of view.</h2>
                <p class="home-lead">Each role gets its own workspace and sees only what that role needs.</p>
            </div>
            <ul class="home-roles">
                <?php foreach ($roles as [$art, $title, $text, $cta, $href]): ?>
                    <li class="home-role il-hover" data-reveal>
                        <div class="home-role-art"><?= illustration($art) ?></div>
                        <div class="home-role-body">
                            <h3><?= e($title) ?></h3>
                            <p><?= e($text) ?></p>
                            <?php if ($cta !== null): ?>
                                <a class="home-link" href="<?= e(url($href)) ?>"><?= e($cta) ?><?= icon('arrow-right') ?></a>
                            <?php else: ?>
                                <p class="home-role-note"><?= icon('lock', 'icon-sm') ?>Access by supervisor approval only</p>
                            <?php endif; ?>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
    </section>

    <section class="section section-canvas home-band home-privacy" aria-labelledby="home-safeguards">
        <div class="container home-privacy-grid">
            <div class="home-privacy-head">
                <p class="home-kicker"><span class="home-kicker-num">06</span>Privacy by design</p>
                <h2 class="home-h2" id="home-safeguards">Built to answer a question, not to open a file.</h2>
                <p class="home-lead">Verification, not surveillance. Every request is authorised and logged before anything is shown.</p>
            </div>
            <ul class="home-guards">
                <?php foreach ($safeguards as [$art, $title, $text]): ?>
                    <li class="home-guard il-hover" data-reveal>
                        <div class="home-guard-art"><?= illustration($art) ?></div>
                        <div>
                            <h3><?= e($title) ?></h3>
                            <p><?= e($text) ?></p>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
    </section>

    <section class="section section-ink home-close" aria-labelledby="home-close">
        <div class="container">
            <div class="home-close-inner" data-reveal>
                <?php if ($motto !== null): ?>
                    <p class="eyebrow eyebrow-plain home-close-motto"><?= e($motto) ?></p>
                <?php endif; ?>
                <h2 class="home-close-title" id="home-close">Leave the paper affidavit behind.</h2>
                <p class="home-close-lead">Register as a tenant to get a certificate, or check one now. Checking needs no account.</p>
                <div class="home-cta">
                    <a class="btn btn-white btn-large" href="<?= e(url('/register')) ?>">Register as a tenant <?= icon('arrow-right') ?></a>
                    <a class="btn btn-large home-btn-on-ink" href="<?= e(url('/verify')) ?>"><?= icon('qr') ?>Verify a certificate</a>
                </div>
                <p class="home-signin home-signin-on-ink">Already registered? <a href="<?= e(url('/login')) ?>">Sign in</a></p>
            </div>
        </div>
    </section>
</div>
