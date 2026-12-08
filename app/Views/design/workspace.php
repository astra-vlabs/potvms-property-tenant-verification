<?php
/**
 * Design gallery: workspace patterns (/_design#workspace). The composition primitives every role
 * dashboard is built from (public/assets/css/app.css §25, docs/design-system.md §8), each shown with
 * realistic POTVMS sample data. Static sample data only: this sheet never reads the database.
 * Its own variables are prefixed $ws… and unset at the end.
 */

use App\Core\Chart;

$wsDays = ['12 Sep', '13 Sep', '14 Sep', '15 Sep', '16 Sep', '17 Sep', '18 Sep', '19 Sep', '20 Sep', '21 Sep', '22 Sep', '23 Sep', '24 Sep', '25 Sep'];
$wsChecks = [459, 225, 154, 532, 483, 526, 465, 525, 224, 144, 521, 499, 539, 528];
$wsQueues = [
    ['icon' => 'id-card', 'label' => 'Identity checks', 'hint' => 'Tenants waiting for an identity check', 'count' => 3],
    ['icon' => 'inbox', 'label' => 'Certificate requests', 'hint' => 'Requests to approve or decline', 'count' => 1],
    ['icon' => 'building', 'label' => 'Property endorsement', 'hint' => 'Stands awaiting council endorsement', 'count' => 0],
    ['icon' => 'star', 'label' => 'Rating disputes', 'hint' => 'Disputed comments to moderate', 'count' => 0],
];
$wsFeed = [
    ['icon' => 'check', 'tone' => 'is-good', 'who' => 'Tendai Moyo', 'what' => 'confirmed tenancy', 'ref' => 'TN-7K2P-Q9XD', 'when' => '12 min ago'],
    ['icon' => 'certificate', 'tone' => '', 'who' => 'Platform administrator', 'what' => 'issued certificate', 'ref' => 'POR-2026-DEMO01', 'when' => '1 h ago'],
    ['icon' => 'alert-triangle', 'tone' => 'is-warning', 'who' => 'CBZ Bank verifier', 'what' => 'checked an expired certificate', 'ref' => 'POR-2025-8QHM2A', 'when' => '3 h ago'],
    ['icon' => 'x', 'tone' => 'is-bad', 'who' => 'Sign-in', 'what' => 'refused after five failed attempts for', 'ref' => 'landlord@kopje.test', 'when' => 'Yesterday'],
];
?>
<section class="ds-section" id="workspace" aria-labelledby="ds-workspace">
<h2 id="ds-workspace">Workspace patterns</h2>
<p class="ds-intro">The primitives every role dashboard is built from. One focal block (<code>.focus-panel</code>) says
    what matters now; a <code>.kpi-row</code> gives the few figures worth a glance; queues, activity and meters follow,
    each under a <code>.section-head</code>. Everything sits on the 12-column <code>.dash</code> grid, which falls to 6
    columns on tablets and one on phones.</p>

<p class="ds-label">A dashboard, composed (platform administration, sample data)</p>
<div class="dash">
    <section class="focus-panel span-12" aria-labelledby="ws-focus-title">
        <div class="focus-copy">
            <p class="eyebrow">Needs you today</p>
            <h3 class="focus-title" id="ws-focus-title">3 tenants are waiting for an identity check.</h3>
            <p class="focus-lead">A tenant cannot confirm a tenancy until their identity has been checked. The oldest
                request has waited 2 days.</p>
            <div class="actions">
                <a class="btn btn-primary" href="#workspace">Review identity checks <?= icon('arrow-right') ?></a>
                <a class="btn" href="#workspace">All queues</a>
            </div>
        </div>
        <div class="focus-media"><?= illustration('identity-check') ?></div>
    </section>

    <div class="kpi-row span-12">
        <?= Chart::statTile('Verifications today', 528, ['delta' => 6.5, 'deltaGood' => true, 'hint' => 'vs last Thursday', 'spark' => array_slice($wsChecks, -12)]) ?>
        <?= Chart::statTile('Identity checks waiting', 3, ['attention' => true, 'hint' => 'oldest 2 days', 'href' => '#workspace', 'spark' => [5, 4, 6, 4, 3, 5, 4, 2, 3, 4, 2, 3]]) ?>
        <?= Chart::statTile('Certificates in force', 1284, ['delta' => 4.3, 'deltaGood' => true, 'hint' => 'vs last month', 'spark' => [1180, 1192, 1201, 1210, 1215, 1224, 1236, 1241, 1250, 1262, 1271, 1284]]) ?>
        <?= Chart::statTile('Disputed tenancies', 0, ['hint' => 'Nothing to review', 'href' => '#workspace', 'spark' => [2, 1, 1, 2, 1, 0, 1, 0, 0, 1, 0, 0]]) ?>
    </div>

    <section class="span-8" aria-labelledby="ws-queues">
        <div class="section-head">
            <div>
                <h3 id="ws-queues">Work waiting for you</h3>
                <p class="muted">Oldest first. A clear queue needs nothing from you.</p>
            </div>
            <a class="section-link" href="#workspace">Open all queues <?= icon('arrow-right') ?></a>
        </div>
        <ul class="queue-list">
            <?php foreach ($wsQueues as $wsQueue): ?>
                <li class="<?= $wsQueue['count'] > 0 ? 'is-attention' : 'is-zero' ?>">
                    <a href="#workspace">
                        <span class="queue-icon"><?= icon($wsQueue['icon']) ?></span>
                        <span class="queue-text"><strong><?= e($wsQueue['label']) ?></strong><span class="queue-hint"><?= e($wsQueue['hint']) ?></span></span>
                        <span class="queue-count"><?= $wsQueue['count'] > 0 ? e($wsQueue['count']) : 'Clear' ?></span>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>

    <section class="span-4" aria-labelledby="ws-feed">
        <div class="section-head">
            <div><h3 id="ws-feed">Recent activity</h3></div>
            <a class="section-link" href="#workspace">Audit log <?= icon('arrow-right') ?></a>
        </div>
        <ol class="activity-feed">
            <?php foreach ($wsFeed as $wsEvent): ?>
                <li>
                    <span class="feed-icon <?= e($wsEvent['tone']) ?>"><?= icon($wsEvent['icon']) ?></span>
                    <p class="feed-text"><strong><?= e($wsEvent['who']) ?></strong> <?= e($wsEvent['what']) ?> <span class="ref"><?= e($wsEvent['ref']) ?></span></p>
                    <span class="feed-time"><?= e($wsEvent['when']) ?></span>
                </li>
            <?php endforeach; ?>
        </ol>
    </section>

    <section class="span-8" aria-label="Verifications per day">
        <?= Chart::line('Verifications per day', $wsDays, [['name' => 'Verifications', 'values' => $wsChecks]], [
            'subtitle' => 'Last 14 days, all institutions',
            'summary' => ['value' => array_sum($wsChecks), 'label' => 'in 14 days'],
            'xLabel' => 'Day',
            'height' => 176,
            'panel' => true,
            'heading' => 'h3',
        ]) ?>
    </section>

    <section class="card span-4" aria-labelledby="ws-meters">
        <div class="section-head"><div><h3 id="ws-meters">Service levels</h3></div></div>
        <div class="meter-list mb-0">
            <?= Chart::meter('Occupancy across managed units', 412, 474, ['unit' => 'units']) ?>
            <?= Chart::meter('Identity checks inside 48 hours', 181, 188, ['status' => 'good', 'statusLabel' => 'On target']) ?>
            <?= Chart::meter('Certificates expiring in 30 days', 64, 1284, ['status' => 'warning', 'statusLabel' => 'Renewals due', 'unit' => 'certificates']) ?>
        </div>
    </section>
</div>

<p class="ds-label">.focus-panel-ink with the media first on phones (a tenant's home screen)</p>
<section class="focus-panel focus-panel-ink focus-media-first" aria-labelledby="ws-ink-title">
    <div class="focus-copy">
        <p class="eyebrow">Your proof of residence</p>
        <h3 class="focus-title" id="ws-ink-title">Your certificate is valid until 25 March 2027.</h3>
        <p class="focus-lead">Share its reference or QR code with a bank, employer or letting agent. They see only
            whether it is valid, never your identity number.</p>
        <div class="actions">
            <a class="btn btn-accent" href="#workspace"><?= icon('download') ?>Download PDF</a>
            <a class="btn" href="#workspace">View certificate</a>
        </div>
    </div>
    <div class="focus-media"><?= illustration('certificate-valid') ?></div>
</section>

<p class="ds-label">.focus-panel-canvas with a hero figure and a chart as its media (a landlord)</p>
<section class="focus-panel focus-panel-canvas" aria-labelledby="ws-canvas-title">
    <div class="focus-copy">
        <p class="eyebrow eyebrow-plain" id="ws-canvas-title">Occupancy across your properties</p>
        <p class="focus-figure">87%</p>
        <p class="focus-lead">412 of 474 managed units have a confirmed tenancy. 9 invitations are waiting for tenants
            to confirm.</p>
        <p class="kv-inline"><span><strong>18</strong> properties</span><span><strong>62</strong> vacant units</span><span><strong>9</strong> invitations open</span></p>
    </div>
    <div class="focus-media">
        <?= Chart::bars('Occupied units by city', ['Harare' => 214, 'Bulawayo' => 96, 'Gweru' => 58, 'Mutare' => 44], [
            'subtitle' => 'Confirmed tenancies, today',
            'xLabel' => 'City',
            'valueLabel' => 'Occupied units',
            'heading' => 'h4',
        ]) ?>
    </div>
</section>

<p class="ds-label">.record-hero: one key record as a document (.is-valid, .is-expired, .is-revoked)</p>
<section class="record-hero is-valid" aria-labelledby="ws-record-ref">
    <div class="record-main">
        <p class="eyebrow eyebrow-plain">Proof of residence certificate</p>
        <div class="record-head">
            <p class="record-ref" id="ws-record-ref">POR-2026-DEMO01</p>
            <span class="badge badge-success badge-lg">Valid</span>
        </div>
        <dl class="record-facts">
            <div><dt>Holder</dt><dd>Tendai Moyo</dd></div>
            <div><dt>Residence</dt><dd>Flat 2, 4521 Avondale, Harare</dd></div>
            <div><dt>Landlord</dt><dd>Kopje Property Managers</dd></div>
            <div><dt>Issued</dt><dd>25 Sep 2026</dd></div>
            <div><dt>Valid until</dt><dd>25 Mar 2027</dd></div>
            <div><dt>Checked by institutions</dt><dd>3 times</dd></div>
        </dl>
        <div class="actions">
            <a class="btn btn-primary" href="#workspace"><?= icon('download') ?>Download PDF</a>
            <a class="btn" href="#workspace"><?= icon('qr') ?>Show QR code</a>
        </div>
    </div>
    <div class="record-media"><?= illustration('certificate-valid') ?></div>
</section>
<div class="dash">
    <section class="record-hero is-expired span-6" aria-labelledby="ws-record-exp">
        <div class="record-main">
            <div class="record-head"><p class="record-ref" id="ws-record-exp">POR-2025-8QHM2A</p><span class="badge badge-warning">Expired</span></div>
            <dl class="record-facts"><div><dt>Valid until</dt><dd>1 Aug 2026</dd></div><div><dt>Holder</dt><dd>Rudo Chirwa</dd></div></dl>
        </div>
    </section>
    <section class="record-hero is-revoked span-6" aria-labelledby="ws-record-rev">
        <div class="record-main">
            <div class="record-head"><p class="record-ref" id="ws-record-rev">POR-2026-3JX9LK</p><span class="badge badge-danger">Revoked</span></div>
            <dl class="record-facts">
                <div><dt>Revoked</dt><dd>2 Sep 2026</dd></div>
                <div class="record-fact-wide"><dt>Residence</dt><dd>STAND 2417 WARREN PARK · Room 6, 2417 Mukuvisi Road, Warren Park, Harare</dd></div>
                <div class="record-fact-prose"><dt>Reason</dt><dd>The tenancy ended on 31 August: the keys were returned and the room was inspected, so the certificate no longer describes a current residence.</dd></div>
            </dl>
        </div>
    </section>
</div>

<p class="ds-label">.record-hero-compact: the same document in a list (a smaller reference, a small drawing); the reference opens it. In blocks of 540px or less the drawing drops</p>
<article class="record-hero record-hero-compact is-expired" aria-labelledby="ws-compact-a">
    <div class="record-main">
        <div class="record-head"><a class="record-ref" id="ws-compact-a" href="#workspace">POR-2025-8QHM2A</a><span class="badge badge-warning">Expired</span></div>
        <dl class="record-facts">
            <div><dt>Residence</dt><dd>Flat 2, 4521 Avondale, Harare</dd></div>
            <div><dt>Issued</dt><dd>1 May 2026</dd></div>
            <div><dt>Expired</dt><dd>1 Aug 2026</dd></div>
        </dl>
    </div>
    <div class="record-media"><?= illustration('certificate-expired') ?></div>
</article>
<div class="dash">
    <article class="record-hero record-hero-compact is-valid span-6" aria-labelledby="ws-compact-b">
        <div class="record-main">
            <div class="record-head"><a class="record-ref" id="ws-compact-b" href="#workspace">POR-2026-DEMO01</a><span class="badge badge-success">Valid</span></div>
            <dl class="record-facts"><div><dt>Residence</dt><dd>STAND 889 BELVEDERE · Flat 1</dd></div><div><dt>Valid until</dt><dd>25 Mar 2027</dd></div></dl>
        </div>
        <div class="record-media"><?= illustration('certificate-valid') ?></div>
    </article>
    <article class="record-hero record-hero-compact is-revoked span-6" aria-labelledby="ws-compact-c">
        <div class="record-main">
            <div class="record-head"><a class="record-ref" id="ws-compact-c" href="#workspace">POR-2026-3JX9LK</a><span class="badge badge-danger">Revoked</span></div>
            <dl class="record-facts"><div><dt>Residence</dt><dd>Room 6, 2417 Warren Park</dd></div><div><dt>Revoked</dt><dd>2 Sep 2026</dd></div></dl>
        </div>
        <div class="record-media"><?= illustration('certificate-revoked') ?></div>
    </article>
</div>

<p class="ds-label">.toolbar: filter chips on the left (aria-current="true" on the current one), a search on the right</p>
<div class="toolbar">
    <nav class="chip-group" aria-label="Filter by status">
        <a class="chip" href="#workspace" aria-current="true">All <span class="count">24</span></a>
        <a class="chip" href="#workspace">Awaiting tenant <span class="count">5</span></a>
        <a class="chip" href="#workspace">Active <span class="count">12</span></a>
        <a class="chip" href="#workspace">Disputed <span class="count">3</span></a>
        <a class="chip" href="#workspace">Ended <span class="count">4</span></a>
    </nav>
    <form class="toolbar-search" method="get" action="#workspace" role="search">
        <label class="sr-only" for="ws-toolbar-q">Search tenancies</label>
        <input type="search" id="ws-toolbar-q" name="q" placeholder="Reference, tenant or stand">
        <button class="btn" type="submit"><?= icon('search') ?>Search</button>
    </form>
</div>

<div class="dash">
    <section class="card span-6" aria-labelledby="ws-flush">
        <div class="section-head"><div><h3 id="ws-flush">.details-flush: a disclosure with no box</h3></div></div>
        <p class="muted">Inside a card, a record or a table row the disclosure is a plain 44px text row.</p>
        <details class="details-flush">
            <summary>Show the 6 applied migrations</summary>
            <ul class="list-plain small">
                <li>001_core.sql</li><li>002_accounts.sql</li><li>003_properties.sql</li>
                <li>004_tenancies.sql</li><li>005_certificates.sql</li><li>006_zrp.sql</li>
            </ul>
        </details>
    </section>
    <section class="card span-6" aria-labelledby="ws-drop">
        <div class="section-head"><div><h3 id="ws-drop">.file-drop: the one file picker</h3></div></div>
        <div class="field mb-0">
            <label class="file-drop" for="ws-file">
                <span class="file-drop-icon"><?= icon('upload') ?></span>
                <span class="file-drop-title"><u>Choose a file</u> or drop it here</span>
                <span class="file-drop-hint">PDF, JPG or PNG, up to 5 MB</span>
                <span class="file-drop-name" hidden></span>
                <input type="file" id="ws-file" name="document" accept=".pdf,.jpg,.jpeg,.png">
            </label>
        </div>
    </section>
</div>

<div class="dash">
    <section class="card span-6" aria-labelledby="ws-rail">
        <div class="section-head"><div><h3 id="ws-rail">.timeline-rail: tenancy TN-7K2P-Q9XD</h3></div></div>
        <ol class="timeline-rail mb-0">
            <li class="is-done"><span class="rail-label">Invited</span><span class="rail-date">1 Mar 2026</span></li>
            <li class="is-done"><span class="rail-label">Confirmed</span><span class="rail-date">2 Mar 2026</span></li>
            <li class="is-current" aria-current="step"><span class="rail-label">Certificate issued</span><span class="rail-date">25 Sep 2026</span></li>
            <li><span class="rail-label">Renewal due</span><span class="rail-date">25 Mar 2027</span></li>
        </ol>
    </section>
    <section class="card span-6" aria-labelledby="ws-empty">
        <div class="section-head"><div><h3 id="ws-empty">.empty-state-compact</h3></div></div>
        <div class="empty-state empty-state-compact">
            <div class="empty-art"><?= illustration('empty-documents') ?></div>
            <p>No documents uploaded yet. Add a lease or utility bill to support a certificate request.</p>
            <div class="actions"><a class="btn btn-small" href="#workspace"><?= icon('upload') ?>Upload a document</a></div>
        </div>
    </section>
</div>
</section>
<?php unset($wsDays, $wsChecks, $wsQueues, $wsQueue, $wsFeed, $wsEvent); ?>
