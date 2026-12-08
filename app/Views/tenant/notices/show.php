<?php
/**
 * Tenant: one notice of investigative access to the tenant's record (§5.9). The same content
 * as the notice email: institution, reference, categories viewed, access period and where to
 * ask questions, with the safeguards that applied to the access.
 *
 * @var array<string, mixed> $notice
 */
$categories = (array) $notice['categories'];
?>
<div class="page-header">
    <div>
        <h1>Your record was accessed</h1>
        <p class="muted mb-0">Notice received on <?= e(format_date($notice['sent_at'], true)) ?>.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/tenant/notices')) ?>">Back to notices</a>
    </div>
</div>

<div class="dash">
    <section class="record-hero span-12 ws-tn-notice" aria-labelledby="tn-notice-title">
        <div class="record-main">
            <h2 class="eyebrow" id="tn-notice-title">Notice of investigative access</h2>
            <div class="record-head">
                <p class="record-ref"><?= e($notice['request_reference']) ?></p>
                <span class="badge badge-ink badge-lg">Access ended</span>
            </div>
            <p class="ws-tn-notice-lead">
                <?= e($notice['institution_name']) ?> viewed information from your POTVMS record under an approved investigative access
                request. The access was approved by a supervisor, limited to the information listed below and to a fixed period, and
                every view was recorded in the POTVMS audit log.
            </p>
            <dl class="record-facts">
                <div><dt>Institution</dt><dd><?= e($notice['institution_name']) ?></dd></div>
                <div><dt>Access period</dt><dd><?= e(format_date($notice['access_from'])) ?> to <?= e(format_date($notice['access_until'])) ?></dd></div>
                <div><dt>Reference</dt><dd class="ref"><?= e($notice['request_reference']) ?></dd></div>
            </dl>
        </div>
        <div class="record-media"><?= illustration('feature-notice') ?></div>
    </section>

    <section class="card span-7" aria-labelledby="tn-notice-viewed">
        <div class="section-head">
            <div>
                <h2 id="tn-notice-viewed">Information viewed</h2>
                <p class="muted">Only these parts of your record, and only during the access period.</p>
            </div>
            <span class="ws-tn-count"><?= e(count($categories)) ?><span class="sr-only"> <?= count($categories) === 1 ? 'category' : 'categories' ?></span></span>
        </div>
        <ul class="ws-tn-notice-list">
            <?php foreach ($categories as $category): ?>
                <li><span class="ws-tn-notice-icon"><?= icon('eye') ?></span><span><?= e($category) ?></span></li>
            <?php endforeach; ?>
        </ul>
    </section>

    <section class="card card-canvas span-5" aria-labelledby="tn-notice-safeguards">
        <h2 id="tn-notice-safeguards">How the access was limited</h2>
        <ul class="ws-ll-howto-list">
            <li><?= icon('user-check') ?><span>A supervisor approved it before anything could be viewed.</span></li>
            <li><?= icon('lock') ?><span>Only the information listed here, and only for this period.</span></li>
            <li><?= icon('shield') ?><span>Every view was recorded in the append-only audit log.</span></li>
        </ul>
        <h3 class="ws-tn-subhead">Questions</h3>
        <p class="ws-tn-quiet mb-0"><?= e($notice['questions']) ?></p>
    </section>
</div>
