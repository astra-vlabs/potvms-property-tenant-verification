<?php
/**
 * One rating as a record, shared by the landlord and tenant rating pages (included, not rendered
 * alone): the tenancy it rates and whether it counts in lookup summaries, the three scores as
 * meters beside their average, the landlord's comment as a quote, the tenant's reply and the
 * dispute. The tenant page adds its reply and dispute forms after it.
 *
 * @var array<string, mixed> $rating      RatingService::show() row
 * @var array<string, string> $criteria
 * @var array<int, string> $scoreLabels
 * @var bool $showTenant                  the tenant's name, reference and the rater's name (not on the tenant's own page)
 * @var array{comment: callable(string): string, dispute: callable(string): string, tenancy: callable(string): string} $badges
 */

use App\Core\Chart;
use App\Services\Dashboards\LandlordPropertyName;

$scores = require __DIR__ . '/_scores.php';
$dispute = (string) $rating['dispute_status'];
$edge = ['disputed' => 'is-expired', 'removed' => 'is-revoked'][$dispute] ?? '';
[$lookupBadge, $lookupText] = match (true) {
    (bool) $rating['outside_retention'] => ['<span class="badge badge-muted">Outside retention</span>', 'Older than the retention period; no longer counted in landlord lookups.'],
    $dispute === 'removed' => ['<span class="badge badge-danger">Excluded</span>', 'Removed after a dispute; not counted in landlord lookups.'],
    $dispute === 'disputed' => ['<span class="badge badge-warning">Disputed</span>', 'Counted as disputed, but its scores are left out of averages until resolved.'],
    default => ['<span class="badge badge-success">Counted</span>', 'Included in the summary other landlords see: scores only, never comments.'],
};
$period = format_date((string) $rating['start_date']) . ' – '
    . ($rating['end_date'] !== null ? format_date((string) $rating['end_date']) : 'open-ended');
?>
<div class="dash">
    <section class="record-hero <?= e($edge) ?> span-12 ws-rate-record" aria-labelledby="rt-title">
        <div class="record-main">
            <h2 class="eyebrow" id="rt-title">Rating of tenancy</h2>
            <div class="record-head">
                <p class="record-ref"><?= e($rating['tenancy_reference']) ?></p>
                <?= $badges['dispute']($dispute) ?>
            </div>
            <dl class="record-facts">
                <div>
                    <dt>Property</dt>
                    <dd><?= e(LandlordPropertyName::withUnit($rating['stand_number'], $rating['unit_label'])) ?>, <?= e($rating['city']) ?></dd>
                </div>
                <div><dt>Tenancy period</dt><dd><?= e($period) ?> <?= $badges['tenancy']((string) $rating['tenancy_status']) ?></dd></div>
                <?php if ($showTenant): ?>
                    <div><dt>Tenant</dt><dd><?= e($rating['tenant_name']) ?><span class="ws-ll-sub ref"><?= e($rating['tvms_reference']) ?></span></dd></div>
                <?php endif; ?>
                <div><dt>Rated by</dt><dd><?= e($rating['institution_name']) ?><?= $showTenant ? ' · ' . e($rating['rated_by_name']) : '' ?></dd></div>
                <div><dt>Recorded</dt><dd><?= e(format_date((string) $rating['created_at'], true)) ?></dd></div>
                <div><dt>Lookup summaries</dt><dd><?= $lookupBadge ?> <span class="ws-rate-lookup"><?= e($lookupText) ?></span></dd></div>
            </dl>
        </div>
        <div class="record-media ws-rate-record-average">
            <?= Chart::hero('Average score', number_format((float) $rating['average'], 1), 'out of 5, across the three criteria') ?>
        </div>
    </section>

    <section class="card span-7" aria-labelledby="rt-scores">
        <div class="section-head">
            <div>
                <h2 id="rt-scores">Scores</h2>
                <p class="muted">Each from 1 (very poor) to 5 (excellent). Scores cannot be edited.</p>
            </div>
        </div>
        <div class="meter-list mb-0">
            <?= $scores['meters']($rating, $criteria, $scoreLabels, 'rt') ?>
        </div>
    </section>

    <section class="card span-5" aria-labelledby="rt-comment">
        <div class="section-head">
            <div><h2 id="rt-comment">Landlord comment</h2></div>
            <?= $badges['comment']((string) $rating['comment_status']) ?>
        </div>
        <?php if ($rating['comment'] === null): ?>
            <p class="ws-tn-quiet">The landlord gave scores only.</p>
        <?php else: ?>
            <figure class="ws-rate-quote">
                <blockquote><p><?= e($rating['comment']) ?></p></blockquote>
                <figcaption>
                    <?php if ($rating['moderated_at'] !== null): ?>
                        Moderated <?= e(format_date((string) $rating['moderated_at'], true)) ?>
                    <?php else: ?>
                        A POTVMS moderator checks every comment before it can be shown more widely.
                    <?php endif; ?>
                </figcaption>
            </figure>
        <?php endif; ?>
    </section>

    <section class="card span-6" aria-labelledby="rt-reply">
        <div class="section-head"><div><h2 id="rt-reply">Tenant's reply</h2></div></div>
        <?php if ($rating['tenant_reply'] === null): ?>
            <p class="ws-tn-quiet">No reply yet.</p>
        <?php else: ?>
            <figure class="ws-rate-quote">
                <blockquote><p><?= e($rating['tenant_reply']) ?></p></blockquote>
                <figcaption>Replied <?= e(format_date((string) $rating['tenant_replied_at'], true)) ?></figcaption>
            </figure>
        <?php endif; ?>
    </section>

    <section class="card span-6" aria-labelledby="rt-dispute">
        <div class="section-head">
            <div><h2 id="rt-dispute">Dispute</h2></div>
            <?= $badges['dispute']($dispute) ?>
        </div>
        <?php if ($dispute === 'none'): ?>
            <p class="ws-tn-quiet">The tenant has not disputed this rating.</p>
        <?php else: ?>
            <figure class="ws-rate-quote">
                <blockquote><p><?= e($rating['dispute_reason']) ?></p></blockquote>
                <figcaption>The tenant's reason · disputed <?= e(format_date((string) $rating['disputed_at'], true)) ?></figcaption>
            </figure>
            <?php if ($rating['dispute_resolved_at'] !== null): ?>
                <dl class="record-facts ws-rate-outcome">
                    <div><dt>Outcome</dt><dd><?= e(label($dispute)) ?></dd></div>
                    <div><dt>Resolved on</dt><dd><?= e(format_date((string) $rating['dispute_resolved_at'], true)) ?></dd></div>
                    <div class="record-fact-prose"><dt>Resolution note</dt><dd><?= e($rating['dispute_resolution_note']) ?></dd></div>
                </dl>
            <?php else: ?>
                <p class="ws-tn-quiet">Awaiting a POTVMS administrator's decision: the rating stands, is amended or is removed.</p>
            <?php endif; ?>
        <?php endif; ?>
    </section>
</div>
