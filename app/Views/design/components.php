<?php
/**
 * Component sheet for the design gallery (included by design/index.php). Static sample data
 * only; forms submit nowhere meaningful.
 *
 * @var list<string> $icons
 */
$swatchGroups = [
    'Foundation' => [
        ['sw-ink', 'Ink', '--ink', '#000000'],
        ['sw-ink-hover', 'Ink hover', '--ink-hover', '#2e2e2e'],
        ['sw-ink-raised', 'Ink raised', '--ink-raised', '#1f1f1f'],
        ['sw-paper', 'Paper', '--paper', '#ffffff'],
        ['sw-canvas', 'Canvas', '--canvas', '#f6f6f4'],
        ['sw-chip', 'Chip', '--chip', '#efefef'],
        ['sw-hover', 'Hover', '--hover', '#e2e2e2'],
        ['sw-line', 'Hairline', '--line', '#e7e7e5'],
        ['sw-line-strong', 'Hairline strong', '--line-strong', '#cfcfcc'],
        ['sw-text-body', 'Body text', '--text-body', '#4b4b4b'],
        ['sw-text-muted', 'Muted text', '--text-muted', '#6b6b6b'],
    ],
    'Flag accents and states' => [
        ['sw-green', 'Green', '--zw-green', '#0f7a36'],
        ['sw-green-soft', 'Green tint', '--zw-green-soft', '#e7f3ec'],
        ['sw-gold', 'Gold', '--zw-gold', '#ffd200'],
        ['sw-gold-deep', 'Deep gold', '--zw-gold-deep', '#b07f00'],
        ['sw-gold-soft', 'Gold tint', '--zw-gold-soft', '#fff5c7'],
        ['sw-red', 'Red', '--zw-red', '#c8102e'],
        ['sw-red-soft', 'Red tint', '--zw-red-soft', '#fcebed'],
    ],
    'Data visualisation' => [
        ['sw-series-1', 'Series 1', '--series-1', '#1a8a3a'],
        ['sw-series-2', 'Series 2', '--series-2', '#2f5fd0'],
        ['sw-series-3', 'Series 3', '--series-3', '#b07f00'],
        ['sw-series-4', 'Series 4', '--series-4', '#c8102e'],
        ['sw-series-5', 'Series 5', '--series-5', '#7a4fc8'],
        ['sw-series-other', 'Other', '--series-other', '#a3a3a0'],
        ['sw-ramp-1', 'Ramp 1', '--ramp-1', '#6fbf82'],
        ['sw-ramp-3', 'Ramp 3', '--ramp-3', '#1a8a3a'],
        ['sw-ramp-5', 'Ramp 5', '--ramp-5', '#0d4d20'],
        ['sw-status-good', 'Status good', '--status-good', '#2e9b4d'],
        ['sw-status-warning', 'Status warning', '--status-warning', '#deac22'],
        ['sw-status-serious', 'Status serious', '--status-serious', '#e05d3d'],
        ['sw-status-critical', 'Status critical', '--status-critical', '#9e0c24'],
        ['sw-chart-track', 'Meter track', '--chart-track', '#ebebe8'],
    ],
];
?>
<section class="ds-section" id="colour" aria-labelledby="ds-colour">
    <h2 id="ds-colour">Colour</h2>
    <p class="ds-intro">Roughly 90% black and white. Flag colours mark status, one highlighted figure or the brand
        stripe, never large surfaces. Gold is used as a solid block with black text, or as the halo of the focus
        ring. Blue appears only as chart series 2, never in the interface chrome.</p>
    <?php foreach ($swatchGroups as $group => $swatches): ?>
        <p class="ds-label"><?= e($group) ?></p>
        <div class="ds-swatches mb-2">
            <?php foreach ($swatches as [$class, $name, $token, $hex]): ?>
                <div class="ds-swatch">
                    <div class="ds-swatch-chip <?= e($class) ?>"></div>
                    <div class="ds-swatch-meta"><strong><?= e($name) ?></strong><code><?= e($token) ?></code><code><?= e($hex) ?></code></div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endforeach; ?>
</section>

<section class="ds-section" id="type" aria-labelledby="ds-type">
    <h2 id="ds-type">Typography</h2>
    <p class="ds-intro">Manrope variable (200–800). Oversized, tightly tracked display type on public surfaces;
        controlled weights inside the workspace: 450 body, 550–650 interface, 750–800 headings.</p>
    <div class="ds-panel ds-type">
        <div class="ds-type-row"><span>Display · 72 / 800</span><p class="text-display">Verified in seconds.</p></div>
        <div class="ds-type-row"><span>Headline · 52 / 800</span><p class="text-headline">Proof of residence.</p></div>
        <div class="ds-type-row"><span>Title · 36 / 750</span><p class="text-title">Certificates you can check</p></div>
        <div class="ds-type-row"><span>Page heading (h1) · 32 / 750</span><h1>Properties</h1></div>
        <div class="ds-type-row"><span>Section heading (h2) · 20 / 750</span><h2>Work waiting for you</h2></div>
        <div class="ds-type-row"><span>Panel title · 18 / 750 (.section-head h2, .card h2, .chart-title)</span><p class="chart-title">Checks are up 21% on the previous 30 days</p></div>
        <div class="ds-type-row"><span>Lead · 20 / 450</span><p class="lead">Landlords record the tenancy, tenants confirm it, institutions check it.</p></div>
        <div class="ds-type-row"><span>Body · 16 / 450</span><p>Every certificate freezes what it certifies at issue time, and its status is read live from the register.</p></div>
        <div class="ds-type-row"><span>Muted small · 14</span><p class="muted small">Retrieved 25 Sep 2026, 09:14. Every access is logged.</p></div>
        <div class="ds-type-row"><span>Eyebrow · 13 / 650</span><p><span class="eyebrow mb-0">Secure sign-in</span></p></div>
        <div class="ds-type-row"><span>Reference · 650, tabular figures</span><p><span class="ref">TN-7K2P-Q9XD</span> · <span class="ref">POR-2026-FLTVA1</span></p></div>
    </div>
</section>

<section class="ds-section" id="brand" aria-labelledby="ds-brand">
    <h2 id="ds-brand">Brand</h2>
    <p class="ds-intro">The mark is a house enclosing a check, standing on the four-colour stripe. The stripe is the
        signature, so it is rationed: the logo and the rule under the top bar on every page, and at most one more on a
        guest page (an eyebrow marker, or the landing home standing on it). Workspace eyebrows are always plain.</p>
    <div class="ds-grid-2 mb-2">
        <div class="ds-logo-tile"><?php $logoVariant = 'ink'; $logoTag = 'Property & tenant verification'; require __DIR__ . '/../partials/logo.php'; ?></div>
        <div class="ds-logo-tile is-ink"><?php $logoVariant = 'on-dark'; require __DIR__ . '/../partials/logo.php'; ?></div>
    </div>
    <div class="ds-panel">
        <p class="ds-label">Brand stripe (4px, solid blocks, flag order)</p>
        <?php $stripeClass = ''; require __DIR__ . '/../partials/brand-stripe.php'; ?>
        <p class="ds-label mt-2">Short stripe</p>
        <?php $stripeClass = 'brand-stripe-sm'; require __DIR__ . '/../partials/brand-stripe.php'; ?>
    </div>
</section>

<section class="ds-section" id="buttons" aria-labelledby="ds-buttons">
    <h2 id="ds-buttons">Buttons &amp; chips</h2>
    <p class="ds-intro">Every control is a pill. One primary (black) action per view, always the right-most in a
        header; secondary actions sit on chip gray. Keyboard focus draws a paper gap, a 2px ink ring and a gold
        halo, and the pill keeps its shape.</p>
    <div class="ds-panel">
        <p class="ds-label">Variants</p>
        <div class="ds-row">
            <a class="btn btn-primary" href="#buttons">Primary</a>
            <a class="btn" href="#buttons">Secondary</a>
            <a class="btn btn-outline" href="#buttons">Outline</a>
            <a class="btn btn-ghost" href="#buttons">Ghost</a>
            <a class="btn btn-accent" href="#buttons">Accent</a>
            <a class="btn btn-danger" href="#buttons">Danger</a>
            <button type="button" class="btn btn-link">Link button</button>
        </div>
        <p class="ds-label mt-2">With icons and sizes</p>
        <div class="ds-row">
            <a class="btn btn-primary btn-large" href="#buttons">Request a certificate <?= icon('arrow-right') ?></a>
            <a class="btn" href="#buttons"><?= icon('plus') ?>New tenancy</a>
            <a class="btn btn-small btn-primary" href="#buttons">Review</a>
            <a class="btn btn-small" href="#buttons"><?= icon('download') ?>Download PDF</a>
            <button type="button" class="btn btn-icon" aria-label="Filter"><?= icon('filter') ?></button>
            <button type="button" class="btn btn-icon btn-small" aria-label="More"><?= icon('more') ?></button>
        </div>
        <p class="ds-label mt-2">States</p>
        <div class="ds-row">
            <button type="button" class="btn btn-primary" disabled>Disabled primary</button>
            <button type="button" class="btn" disabled>Disabled</button>
            <span class="btn is-disabled" aria-disabled="true">Previous</span>
        </div>
        <p class="ds-label mt-2">Block</p>
        <button type="button" class="btn btn-primary btn-block">Sign in</button>
    </div>
    <div class="ds-panel ds-panel-ink">
        <p class="ds-label">On black</p>
        <div class="ds-row">
            <a class="btn btn-white" href="#buttons">Check a certificate</a>
            <a class="btn btn-accent" href="#buttons">Register as a tenant</a>
        </div>
    </div>
    <div class="ds-panel">
        <p class="ds-label">Chips (filters and segmented choices)</p>
        <div class="chip-group mb-0" role="group" aria-label="Status filter">
            <a class="chip is-active" href="#buttons" aria-current="true">All <span class="count">24</span></a>
            <a class="chip" href="#buttons">Pending <span class="count">3</span></a>
            <a class="chip" href="#buttons">Endorsed</a>
            <a class="chip" href="#buttons">Rejected</a>
        </div>
    </div>
</section>

<section class="ds-section" id="badges" aria-labelledby="ds-badges">
    <h2 id="ds-badges">Badges</h2>
    <p class="ds-intro">Status pills: a solid tint, a dot, and always a word. Colour never carries meaning alone.</p>
    <div class="ds-panel">
        <div class="ds-row">
            <span class="badge badge-success">Active</span>
            <span class="badge badge-warning">Pending</span>
            <span class="badge badge-danger">Rejected</span>
            <span class="badge badge-info">Identity checked</span>
            <span class="badge badge-muted">Ended</span>
            <span class="badge">Draft</span>
            <span class="badge badge-ink">Current</span>
            <span class="badge badge-muted badge-plain">No dot</span>
            <span class="badge badge-success badge-lg">Valid certificate</span>
        </div>
    </div>
</section>

<section class="ds-section" id="alerts" aria-labelledby="ds-alerts">
    <h2 id="ds-alerts">Alerts</h2>
    <p class="ds-intro">Solid tints with the icon drawn by the stylesheet, so every existing alert gains one.</p>
    <div class="alert alert-success" role="status">Tenancy confirmed. Your landlord has been notified.</div>
    <div class="alert alert-info" role="status">Your identity has been checked. Confirm a tenancy your landlord created to reach the next tier.</div>
    <div class="alert alert-warning" role="status"><p><strong>Access ending soon:</strong> <a href="#alerts" class="ref">IA-2026-ACTV01</a> expires in 12 hours.</p><p class="small">Request an extension from the case page if you still need access.</p></div>
    <div class="alert alert-error" role="alert">
        <p><strong>Please correct the following:</strong></p>
        <ul><li>Stand/cadastre number is required.</li><li>City/town is required.</li></ul>
    </div>
</section>

<section class="ds-section" id="forms" aria-labelledby="ds-forms">
    <h2 id="ds-forms">Forms</h2>
    <p class="ds-intro">1px black borders, 8px corners, 48px targets and the gold focus ring. Errors add a red border, a
        red label and an icon; they never rely on colour alone.</p>
    <form class="ds-panel" method="get" action="<?= e(url('/_design')) ?>" novalidate>
        <div class="form-row">
            <div class="field">
                <label for="ds-stand">Stand/cadastre number <span class="req" aria-hidden="true">*</span></label>
                <input id="ds-stand" type="text" value="STAND 4521 AVONDALE" aria-describedby="ds-stand-hint">
                <span class="hint" id="ds-stand-hint">As on the council or deeds record.</span>
            </div>
            <div class="field has-error">
                <label for="ds-city">City/town <span class="req" aria-hidden="true">*</span></label>
                <input id="ds-city" type="text" aria-invalid="true" aria-describedby="ds-city-error">
                <span class="error-text" id="ds-city-error">City/town is required.</span>
            </div>
        </div>
        <div class="form-row">
            <div class="field">
                <label for="ds-type">Property type</label>
                <select id="ds-type"><option>House</option><option>Flat</option><option>Cottage</option></select>
            </div>
            <div class="field">
                <label for="ds-date">Start date</label>
                <input id="ds-date" type="date" value="2026-10-01">
            </div>
        </div>
        <div class="field">
            <label for="ds-note">Reason</label>
            <textarea id="ds-note" placeholder="At least 30 characters, shown to the tenant."></textarea>
        </div>
        <div class="form-row">
            <div class="field">
                <span class="label" id="ds-file-label">Document</span>
                <label class="file-drop" for="ds-file">
                    <span class="file-drop-icon"><?= icon('upload') ?></span>
                    <span class="file-drop-title"><u>Choose a file</u> or drop it here</span>
                    <span class="file-drop-hint">PDF, JPG or PNG, up to 5 MB</span>
                    <span class="file-drop-name" hidden></span>
                    <input id="ds-file" type="file" aria-labelledby="ds-file-label">
                </label>
            </div>
            <div class="field">
                <label for="ds-disabled">Locked field</label>
                <input id="ds-disabled" type="text" value="Endorsed stand" disabled>
            </div>
        </div>
        <fieldset>
            <legend>Identify the tenant by (their POTVMS reference is the quickest way to find them)</legend>
            <div class="field">
                <label class="checkbox"><input type="radio" name="ds-by" checked> POTVMS reference (TV-XXXX-XXXX)</label>
                <label class="checkbox"><input type="radio" name="ds-by"> National ID number</label>
                <label class="checkbox"><input type="radio" name="ds-by" disabled> Passport (not available)</label>
            </div>
        </fieldset>
        <div class="field">
            <label class="checkbox"><input type="checkbox" checked> <span>I confirm these details are true and consent to their encrypted storage.</span></label>
        </div>
        <div class="actions">
            <button type="button" class="btn btn-primary">Save property</button>
            <button type="button" class="btn">Cancel</button>
        </div>
    </form>
    <p class="ds-label">Filter toolbar</p>
    <form class="filters" method="get" action="<?= e(url('/_design')) ?>" role="search">
        <div class="field">
            <label for="ds-q">Stand number or locality</label>
            <input id="ds-q" type="search" placeholder="Search">
        </div>
        <div class="field">
            <label for="ds-status">Endorsement</label>
            <select id="ds-status"><option>Any status</option><option>Pending</option></select>
        </div>
        <button type="button" class="btn">Filter</button>
        <a class="btn btn-link" href="#forms">Clear</a>
    </form>
    <p class="ds-label">Filter grid (.filters-grid: 4 columns, 2 on tablets, 1 on phones)</p>
    <form class="filters filters-grid" method="get" action="<?= e(url('/_design')) ?>" role="search">
        <div class="field span-2">
            <label for="ds-fg-action">Action code</label>
            <input id="ds-fg-action" type="text" placeholder="e.g. tenancy.create or zrp.">
        </div>
        <div class="field">
            <label for="ds-fg-outcome">Outcome</label>
            <select id="ds-fg-outcome"><option>Any outcome</option><option>Denied</option></select>
        </div>
        <div class="field">
            <label for="ds-fg-type">Record type</label>
            <select id="ds-fg-type"><option>Any record</option><option>Tenancy</option></select>
        </div>
        <div class="field">
            <label for="ds-fg-from">From</label>
            <input id="ds-fg-from" type="date">
        </div>
        <div class="field">
            <label for="ds-fg-to">To</label>
            <input id="ds-fg-to" type="date">
        </div>
        <div class="field span-2">
            <label for="ds-fg-actor">Actor (email, username or registry number)</label>
            <input id="ds-fg-actor" type="text">
        </div>
        <div class="filters-actions">
            <button type="button" class="btn btn-primary">Search</button>
            <a class="btn btn-link" href="#forms">Clear filters</a>
        </div>
    </form>
</section>

<section class="ds-section" id="stats" aria-labelledby="ds-stats">
    <h2 id="ds-stats">Stat tiles</h2>
    <p class="ds-intro">One family for hand-written tiles and <code>Chart::statTile()</code>: the label on top, the
        figure below it in proportional numerals, then the delta pill and hint. A link inside makes the whole tile a
        target and shows the arrow. A zero is calm (<code>.is-zero</code>); the one queue that needs action now is an ink
        tile (<code>.is-attention</code>). Rows of tiles always fill: here 4, then 3, then 5.</p>
    <div class="grid grid-4">
        <div class="stat is-attention"><div class="stat-value">12</div><div class="stat-label"><a href="#stats">Identity checks waiting</a></div></div>
        <div class="stat"><div class="stat-value">3</div><div class="stat-label"><a href="#stats">Certificate requests to decide</a></div></div>
        <div class="stat is-zero"><div class="stat-value">0</div><div class="stat-label">Disputed tenancies</div></div>
        <div class="stat stat-ink"><div class="stat-value">1,284</div><div class="stat-label"><a href="#stats">Certificates issued</a></div></div>
    </div>
    <div class="grid grid-3">
        <div class="stat">
            <div class="stat-label">Checks returning valid</div>
            <div class="stat-value">96%</div>
            <div class="stat-meta"><span class="stat-delta is-good">+4 pts</span> vs August</div>
        </div>
        <div class="stat">
            <div class="stat-label">Median decision time</div>
            <div class="stat-value">18 h</div>
            <div class="stat-meta">requests decided this week</div>
        </div>
        <div class="stat">
            <div class="stat-label">Failed sign-ins today</div>
            <div class="stat-value">7</div>
            <div class="stat-meta"><span class="stat-delta is-bad">+5</span> vs yesterday</div>
        </div>
    </div>
    <p class="ds-label">Chart::statTile(): the same family, with a sparkline beside the figure (on every tile of a row, or on none)</p>
    <div class="kpi-row">
        <?= \App\Core\Chart::statTile('Verifications today', 528, ['delta' => 6.5, 'deltaGood' => true, 'hint' => 'vs last Friday', 'spark' => [437, 421, 452, 426, 473, 463, 493, 449, 459, 532, 483, 528]]) ?>
        <?= \App\Core\Chart::statTile('Identity checks waiting', 37, ['delta' => 9, 'deltaSuffix' => '', 'deltaGood' => false, 'hint' => 'since yesterday', 'attention' => true, 'href' => '#stats', 'spark' => [18, 22, 19, 25, 21, 27, 24, 29, 26, 31, 28, 37]]) ?>
        <?= \App\Core\Chart::statTile('Median time to verify', 2.4, ['suffix' => ' s', 'delta' => -0.2, 'deltaSuffix' => ' s', 'deltaGood' => true, 'hint' => 'vs last week', 'spark' => [3.1, 3.0, 2.9, 3.0, 2.8, 2.7, 2.7, 2.6, 2.6, 2.5, 2.5, 2.4]]) ?>
        <?= \App\Core\Chart::statTile('Disputed tenancies', 0, ['hint' => 'Nothing to review', 'href' => '#stats', 'spark' => [2, 1, 1, 2, 1, 0, 1, 0, 0, 1, 0, 0]]) ?>
        <?= \App\Core\Chart::statTile('Certificates issued', 12873, ['delta' => 4.3, 'deltaGood' => true, 'hint' => 'last 12 months', 'spark' => [842, 876, 790, 951, 1003, 1068, 1112, 1087, 1154, 1198, 1231, 1284]]) ?>
    </div>
</section>

<section class="ds-section" id="cards" aria-labelledby="ds-cards">
    <h2 id="ds-cards">Cards</h2>
    <p class="ds-intro">8px corners and a hairline; 12px for featured panels. Shadows only where something floats.</p>
    <div class="grid grid-2">
        <section class="card">
            <div class="card-header"><h2>Accounts by role</h2><a href="#cards">Manage accounts</a></div>
            <p class="muted mb-0">A standard card: header with a quiet link, then content. Tables inside bleed to its edges.</p>
        </section>
        <section class="card card-featured">
            <h2 class="card-title">Featured card</h2>
            <p class="muted">12px corners and roomier padding for a single focal block.</p>
            <div class="card-footer"><a class="btn btn-small btn-primary" href="#cards">Primary action</a></div>
        </section>
        <section class="card card-raised">
            <h2>Raised card</h2>
            <p class="muted mb-0">Whisper shadow (--shadow-1) for elements that float above the page.</p>
        </section>
        <section class="card card-canvas">
            <h2>Canvas card</h2>
            <p class="muted mb-0">A recessed plane for secondary groupings.</p>
        </section>
    </div>
    <section class="card card-ink">
        <h2>Ink card</h2>
        <p class="muted">Black blocks create contrast for one moment per page, never as decoration. Focus on black
            turns to an ink gap and a gold ring.</p>
        <a class="btn btn-white btn-small" href="#cards">Open the register</a>
    </section>
</section>

<section class="ds-section" id="tables" aria-labelledby="ds-tables">
    <h2 id="ds-tables">Tables</h2>
    <p class="ds-intro">Dense, sentence-case headers, hairline rows, a canvas hover and tabular figures in numeric columns.
        Whenever the columns do not fit (always on phones, and on a tablet or in a narrow cell when the table would
        overflow) each row becomes a card: the first cell is its title and opens the row, the others read heading and
        value. Key/count tables (two columns, or all-number columns) and matrices (<code>.table-scroll</code>) keep their
        columns, with a visible cue when they must scroll.</p>
    <section class="card">
        <div class="card-header"><h2>Where you live now</h2><a class="btn btn-small" href="#tables">All my tenancies</a></div>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th scope="col">Reference</th><th scope="col">Property</th><th scope="col">Landlord</th><th scope="col">Period</th><th scope="col">Status</th><th scope="col" class="text-right">Rating</th></tr></thead>
                <tbody>
                <tr><td><a class="ref" href="#tables">TN-7K2P-Q9XD</a></td><td><span class="ref">STAND 4521</span> · Flat 2, Harare</td><td>Kopje Property Managers</td><td class="nowrap">1 Mar 2026 – open-ended</td><td><span class="badge badge-success">Active</span></td><td class="text-right">4.6</td></tr>
                <tr><td><a class="ref" href="#tables">TN-3HFD-8WQM</a></td><td><span class="ref">STAND 118</span>, Bulawayo</td><td>Chipo Mutasa</td><td class="nowrap">1 Jan 2025 – 28 Feb 2026</td><td><span class="badge badge-muted">Ended</span></td><td class="text-right">4.1</td></tr>
                <tr><td><a class="ref" href="#tables">TN-9QPL-2ZKA</a></td><td><span class="ref">STAND 77</span>, Gweru</td><td>Kopje Property Managers</td><td class="nowrap">1 Nov 2026 – open-ended</td><td><span class="badge badge-info">Starts 1 Nov 2026</span></td><td class="text-right">—</td></tr>
                </tbody>
            </table>
        </div>
    </section>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th scope="col">Stand number</th><th scope="col">City / locality</th><th scope="col">Endorsement</th><th scope="col" class="text-right">Active tenancies</th><th scope="col"><span class="muted">Actions</span></th></tr></thead>
            <tbody>
            <tr><td><a class="ref" href="#tables">STAND 4521 AVONDALE</a></td><td>Harare<span class="muted"> · Avondale</span></td><td><span class="badge badge-success">Endorsed</span></td><td class="text-right">3</td><td class="nowrap"><a class="btn btn-small" href="#tables">View</a> <a class="btn btn-small" href="#tables">Units</a></td></tr>
            <tr><td><a class="ref" href="#tables">STAND 88 HILLSIDE</a></td><td>Bulawayo</td><td><span class="badge badge-warning">Pending</span></td><td class="text-right">0</td><td class="nowrap"><a class="btn btn-small btn-primary" href="#tables">Review</a></td></tr>
            </tbody>
        </table>
    </div>
    <section class="card">
        <div class="card-header"><h2>Accounts by role</h2><a href="#tables">Manage accounts</a></div>
        <div class="table-wrap">
            <table class="table table-scroll">
                <thead><tr><th scope="col">Role</th><th scope="col" class="text-right">Total</th><th scope="col" class="text-right">Active</th><th scope="col" class="text-right">Suspended</th><th scope="col" class="text-right">Deactivated</th></tr></thead>
                <tbody>
                <tr><td>Institution verifiers</td><td class="text-right">4</td><td class="text-right">4</td><td class="text-right">0</td><td class="text-right">0</td></tr>
                <tr><td>Landlords</td><td class="text-right">3</td><td class="text-right">2</td><td class="text-right">0</td><td class="text-right">1</td></tr>
                <tr><td>Tenants</td><td class="text-right">2</td><td class="text-right">2</td><td class="text-right">0</td><td class="text-right">0</td></tr>
                </tbody>
            </table>
        </div>
    </section>
    <nav class="pagination" aria-label="Pagination (sample)">
        <span class="pagination-status">Page <strong>2</strong> of <strong>5</strong> · 93 records</span>
        <span class="pagination-controls">
            <a class="btn btn-small" href="#tables"><?= icon('chevron-left') ?>Previous</a>
            <a class="btn btn-small" href="#tables">Next<?= icon('chevron-right') ?></a>
        </span>
    </nav>
</section>

<section class="ds-section" id="lists" aria-labelledby="ds-lists">
    <h2 id="ds-lists">Lists &amp; timeline</h2>
    <div class="grid grid-2">
        <section class="card">
            <h2>Definition list</h2>
            <dl class="dl">
                <dt>POTVMS reference</dt><dd class="ref">TV-TEND-AI01</dd>
                <dt>Trust tier</dt><dd><span class="badge badge-info">Identity checked</span></dd>
                <dt>Registered</dt><dd>4 Feb 2026</dd>
                <dt>Address</dt><dd>14 Samora Machel Avenue, Harare</dd>
            </dl>
        </section>
        <section class="card">
            <h2>Timeline</h2>
            <ol class="timeline">
                <li><strong>Tenancy confirmed by tenant</strong><div class="when">2 Mar 2026, 10:14 · Tendai Moyo</div></li>
                <li><strong>Invitation sent</strong><div class="when">1 Mar 2026, 16:02 · Farai Ncube</div></li>
                <li><strong>Property endorsed</strong><div class="when">20 Feb 2026, 09:30 · Platform administrator</div></li>
            </ol>
        </section>
    </div>
    <div class="ds-panel">
        <p class="ds-label">Disclosure, code and one-time token</p>
        <details><summary>Reason given by the supervisor</summary><p class="muted mb-0">Access narrowed to the current residence only.</p></details>
        <p>Last <code>cron.run</code> audit entry of each job.</p>
        <span class="token-box">K7QD-2M9X</span>
    </div>
    <div class="ds-panel">
        <p class="ds-label">Check list</p>
        <ul class="list-check mb-0">
            <li>Identity checked by an administrator</li>
            <li>Tenancy confirmed by both sides</li>
            <li>Property endorsed by the council</li>
        </ul>
    </div>
</section>

<section class="ds-section" id="results" aria-labelledby="ds-results">
    <h2 id="ds-results">Result panels</h2>
    <p class="ds-intro">Verification outcomes: an icon disc, a heavy title in the state colour and plain words.</p>
    <div class="result result-valid result-lg" role="status"><p class="result-title">Valid</p><p class="mb-0">This certificate is genuine and in force.</p></div>
    <div class="result result-warning result-lg" role="status"><p class="result-title">Expired</p><p class="mb-0">This certificate was genuine but has expired. The holder must obtain a new one.</p></div>
    <div class="result result-invalid result-lg" role="status"><p class="result-title">Not found</p><p class="mb-0">No certificate matches this code. A certificate that cannot be found here is not genuine.</p></div>
    <p class="ds-label">Compact (system health)</p>
    <div class="grid grid-3">
        <div class="result result-valid"><p class="result-title">Migrations</p><p class="mb-0">All 38 migrations applied.</p></div>
        <div class="result result-valid"><p class="result-title">Encryption</p><p class="mb-0">Key loaded; round trip verified.</p></div>
        <div class="result result-warning"><p class="result-title">Latest backup</p><p class="mb-0">No encrypted backup found.</p></div>
    </div>
</section>

<section class="ds-section" id="empty" aria-labelledby="ds-empty">
    <h2 id="ds-empty">Empty states</h2>
    <p class="ds-intro">The quiet default for lists, an illustrated version for first-run moments, and the compact
        version for inside a card (the card is the box, so the state has no plane of its own).</p>
    <p class="empty">You have not registered any properties yet. <a href="#empty">Register your first property</a>.</p>
    <div class="grid grid-2">
        <section class="card">
            <div class="card-header"><h2>Invitations waiting for you</h2></div>
            <div class="empty-state empty-state-compact">
                <div class="empty-art"><?= illustration('empty-inbox') ?></div>
                <p>No invitations to confirm. When a landlord records a tenancy for you, it appears here.</p>
            </div>
        </section>
        <section class="card">
            <div class="card-header"><h2>Grants expiring</h2></div>
            <p class="empty">No access grants expire in the next 7 days.</p>
        </section>
    </div>
    <div class="empty-state">
        <?php if (is_file(__DIR__ . '/../illustrations/empty-inbox.php')): ?>
            <div class="empty-art"><?= illustration('empty-inbox') ?></div>
        <?php endif; ?>
        <h3>No invitations to confirm</h3>
        <p>When a landlord records a tenancy for you, it appears here for you to confirm or decline.</p>
        <div class="actions"><a class="btn btn-primary" href="#empty">Complete your profile</a></div>
    </div>
</section>

<section class="ds-section" id="icons" aria-labelledby="ds-icons">
    <h2 id="ds-icons">Icons</h2>
    <p class="ds-intro"><?= e(count($icons)) ?> hand-drawn symbols on a 24px grid: 1.75px strokes, round caps and joins,
        currentColor. Render with <code>icon('name')</code>.</p>
    <ul class="ds-icons">
        <?php foreach ($icons as $name): ?>
            <li><?= icon($name) ?><code><?= e($name) ?></code></li>
        <?php endforeach; ?>
    </ul>
</section>
