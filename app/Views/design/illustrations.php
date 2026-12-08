<?php
/**
 * Illustration gallery for the design page (/_design, development only).
 *
 * Self-contained: it needs no variables and uses only illustration() and e(), so the design
 * shell can require it (it owns <section id="illustrations">) or View::partial() can render it.
 * Its own variables are prefixed $il… and unset at the end, so nothing leaks into sibling
 * sheets. Styles live in public/assets/css/illustrations.css (.il-gallery*).
 */
$ilGroups = [
    [
        'id' => 'il-g-story',
        'title' => 'Story: problem, solution, result',
        'intro' => 'The landing narrative. The paper affidavit becomes a digital certificate, and the certificate is verified in seconds.',
        'story' => true,
        'items' => [
            'problem-affidavit' => 'The paper affidavit',
            'solution-certificate' => 'The digital certificate',
            'result-verified' => 'Verified in seconds',
        ],
    ],
    [
        'id' => 'il-g-process',
        'title' => 'Process: how it works',
        'intro' => 'The same certificate card travels through every step: blank, named, issued with its QR block and gold seal, then scanned.',
        'story' => true,
        'items' => [
            'step-register-property' => 'Register the property',
            'step-invite-tenant' => 'Link landlord and tenant',
            'step-issue-certificate' => 'Issue the certificate',
            'step-verify-scan' => 'Scan to verify',
        ],
    ],
    [
        'id' => 'il-g-roles',
        'title' => 'Roles',
        'intro' => 'One object per audience: the tenant holds the certificate, the landlord the key, the institution checks, the police act under a badge and a magnifier.',
        'story' => false,
        'items' => [
            'role-tenant' => 'Tenant',
            'role-landlord' => 'Landlord',
            'role-institution' => 'Institution',
            'role-police' => 'Police (ZRP)',
        ],
    ],
    [
        'id' => 'il-g-features',
        'title' => 'Features',
        'intro' => 'The safeguards behind the product, each reduced to a single idea.',
        'story' => false,
        'items' => [
            'feature-privacy' => 'Private by default',
            'feature-audit' => 'Append-only audit',
            'feature-encryption' => 'Encrypted at rest',
            'feature-notice' => 'Tenant notices',
        ],
    ],
    [
        'id' => 'il-g-account',
        'title' => 'Account moments',
        'intro' => 'Confirmation screens: sign-in, email and identity. Green means confirmed, always next to a text label on the page.',
        'story' => false,
        'items' => [
            'security-mfa' => 'Two-step sign-in',
            'email-sent' => 'Email sent',
            'identity-check' => 'Identity check',
            'chain-wallet' => 'Wallet linked on chain',
        ],
    ],
    [
        'id' => 'il-g-certificate',
        'title' => 'Certificate status',
        'intro' => 'The three states of a certificate. The seal and the QR block carry the state (a gold clock for expired, a red cross for revoked); the page still says it in words.',
        'story' => false,
        'items' => [
            'certificate-valid' => 'Certificate valid',
            'certificate-expired' => 'Certificate expired',
            'certificate-revoked' => 'Certificate revoked',
        ],
    ],
    [
        'id' => 'il-g-workspace',
        'title' => 'Workspace states',
        'intro' => 'One drawing per workspace subject, so a dashboard never repeats the landing art: an identity copy waiting for its check, a household and the people in it, a portfolio and its occupancy, the append-only ledger, and settings. In workspaces the ground is a plain tile (no grid).',
        'story' => false,
        'items' => [
            'id-upload' => 'Identity copy waiting',
            'household' => 'A household and its members',
            'portfolio-occupancy' => 'Portfolio and occupancy',
            'ledger-audit' => 'Append-only ledger',
            'controls-settings' => 'Settings',
        ],
    ],
    [
        'id' => 'il-g-empty',
        'title' => 'Empty states',
        'intro' => 'Smaller and quieter (240 by 180) for .empty-state panels. Pair each with a heading, one sentence and a next action.',
        'story' => false,
        'items' => [
            'empty-inbox' => 'Nothing waiting',
            'empty-search' => 'No results',
            'empty-documents' => 'No documents',
            'empty-chart' => 'No data yet',
        ],
    ],
    [
        'id' => 'il-g-errors',
        'title' => 'Errors',
        'intro' => 'For .error-art on the error page: the status code stays in text, the drawing carries the meaning.',
        'story' => false,
        'items' => [
            'error-404' => 'Not found',
            'error-403' => 'Access denied',
            'error-generic' => 'Something went wrong',
        ],
    ],
];
$ilSpec = [
    'Line' => '2px ink strokes with round caps and joins. Nothing thinner, nothing heavier.',
    'Geometry' => '4px grid. Paper has 4px corners, digital objects 8px, phones 16px.',
    'Fills' => 'Paper objects on a canvas ground tile cut by a paper grid; flat lift planes, never shadows.',
    'Accent' => 'One or two flag colours per drawing as small solid shapes: gold seal, green check, red alert.',
    'Sizes' => 'Hero 640 by 480, spot 320 by 240, empty and error 240 by 180.',
    'Motion' => 'Strokes draw in, badges pop, cards lift 4px on hover. All of it is off under reduced motion.',
];
?>
<section class="ds-section" id="illustrations" aria-labelledby="ds-illustrations">
<h2 id="ds-illustrations">Illustrations</h2>
<p class="ds-intro">A custom family of minimal SVG drawings: the site's visual identity. Each renders inline with
    illustration('name', ['title' => …]), takes every colour from the tokens, and tells one part of the story.</p>
<div class="il-gallery">
    <ul class="il-gallery-spec">
        <?php foreach ($ilSpec as $ilTerm => $ilText): ?>
            <li><strong><?= e($ilTerm) ?></strong><?= e($ilText) ?></li>
        <?php endforeach; ?>
    </ul>

    <section class="il-gallery-group" aria-labelledby="il-g-hero">
        <h3 id="il-g-hero">Hero</h3>
        <p>The landing scene: a home, its floating certificate and the phone that has just verified it. It reads as verifiable proof of residence before a word is read.</p>
        <figure class="il-gallery-item il-gallery-hero il-hover">
            <div class="il-gallery-art"><?= illustration('hero-verify', ['title' => 'A home, its digital residence certificate and a phone showing it verified']) ?></div>
            <figcaption><strong>Verifiable proof of residence</strong><code>illustration('hero-verify')</code></figcaption>
        </figure>
    </section>

    <?php foreach ($ilGroups as $ilGroup): ?>
        <section class="il-gallery-group<?= $ilGroup['story'] ? ' il-gallery-story' : '' ?>" aria-labelledby="<?= e($ilGroup['id']) ?>">
            <h3 id="<?= e($ilGroup['id']) ?>"><?= e($ilGroup['title']) ?></h3>
            <p><?= e($ilGroup['intro']) ?></p>
            <div class="il-gallery-grid il-cols-<?= e(min(4, count($ilGroup['items']))) ?>">
                <?php foreach ($ilGroup['items'] as $ilName => $ilCaption): ?>
                    <figure class="il-gallery-item il-hover">
                        <div class="il-gallery-art"><?= illustration($ilName) ?></div>
                        <figcaption><strong><?= e($ilCaption) ?></strong><code><?= e($ilName) ?></code></figcaption>
                    </figure>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endforeach; ?>

    <section class="il-gallery-group" aria-labelledby="il-g-surfaces">
        <h3 id="il-g-surfaces">Surfaces</h3>
        <p>The same drawing on paper, on canvas (the ground tile steps one tone deeper) and on ink (lines and objects invert; accents stay).</p>
        <div class="il-gallery-surfaces">
            <figure class="il-gallery-surface">
                <?= illustration('result-verified') ?>
                <figcaption>Paper</figcaption>
            </figure>
            <figure class="il-gallery-surface il-on-canvas">
                <?= illustration('result-verified') ?>
                <figcaption>Canvas: .section-canvas, .empty-state, .error-art</figcaption>
            </figure>
            <figure class="il-gallery-surface is-ink">
                <?= illustration('result-verified', ['class' => 'il-on-ink']) ?>
                <figcaption>Ink: .section-ink, .card-ink</figcaption>
            </figure>
        </div>
    </section>

    <section class="il-gallery-group" aria-labelledby="il-g-ground">
        <h3 id="il-g-ground">Ground</h3>
        <p>The tile a drawing stands on: the paper grid on public pages, a plain tile in workspaces (the default there), or none.
            Pick one with illustration('name', ['ground' => 'grid|plain|none']).</p>
        <div class="il-gallery-surfaces">
            <figure class="il-gallery-surface">
                <?= illustration('portfolio-occupancy', ['ground' => 'grid']) ?>
                <figcaption>'grid': the public story</figcaption>
            </figure>
            <figure class="il-gallery-surface">
                <?= illustration('portfolio-occupancy', ['ground' => 'plain']) ?>
                <figcaption>'plain': workspaces</figcaption>
            </figure>
            <figure class="il-gallery-surface">
                <?= illustration('portfolio-occupancy', ['ground' => 'none']) ?>
                <figcaption>'none': objects and shade planes only</figcaption>
            </figure>
        </div>
    </section>
</div>
</section>
<?php unset($ilGroups, $ilGroup, $ilSpec, $ilTerm, $ilText, $ilName, $ilCaption); ?>
