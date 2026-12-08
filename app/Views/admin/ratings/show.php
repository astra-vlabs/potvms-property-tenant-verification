<?php
/**
 * One rating for the moderator (§5.10): the rating as a record with its average, the decision that is
 * waiting (a comment to moderate, a dispute to resolve) beside the three scores, then the landlord's
 * comment, the tenant's reply and the dispute record.
 *
 * @var array<string, mixed> $rating
 * @var array<string, string> $criteria
 * @var array<int, string> $scoreLabels
 * @var int $noteMax
 */

use App\Core\Chart;

$badges = require dirname(__DIR__, 2) . '/admin/ratings/_badges.php';
$dispute = (string) $rating['dispute_status'];
$hasComment = in_array($rating['comment_status'], ['pending', 'approved'], true);
$moderating = $rating['comment_status'] === 'pending';
$resolving = $dispute === 'disputed';
$edge = ['disputed' => 'is-expired', 'removed' => 'is-revoked'][$dispute] ?? '';
[$lookupBadge, $lookupText] = match (true) {
    (bool) $rating['outside_retention'] => ['<span class="badge badge-muted">Outside retention</span>', 'older than the retention period, so no longer in landlord lookups'],
    $dispute === 'removed' => ['<span class="badge badge-danger">Excluded</span>', 'removed after a dispute'],
    $dispute === 'disputed' => ['<span class="badge badge-warning">Held back</span>', 'left out of averages until you decide the dispute'],
    default => ['<span class="badge badge-success">Counted</span>', 'in the summary other landlords see: scores only, never comments'],
};
$unit = $rating['unit_label'] !== null ? ' · ' . $rating['unit_label'] : '';
$period = format_date((string) $rating['start_date']) . ' – ' . ($rating['end_date'] !== null ? format_date((string) $rating['end_date']) : 'open-ended');
?>
<div class="page-header">
    <div>
        <h1>Rating of <span class="ref"><?= e($rating['tenancy_reference']) ?></span></h1>
        <p class="muted mb-0">Scores cannot be edited: you decide whether the landlord's comment is shown and whether a disputed rating counts.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/admin/ratings')) ?>">Back to moderation</a>
    </div>
</div>

<?php require dirname(__DIR__, 2) . '/partials/form_errors.php'; ?>

<div class="dash">
    <section class="record-hero span-12<?= $edge !== '' ? ' ' . e($edge) : '' ?>" aria-labelledby="rating-ref">
        <div class="record-main">
            <p class="eyebrow eyebrow-plain">Tenant conduct rating</p>
            <div class="record-head">
                <p class="record-ref" id="rating-ref"><?= e($rating['tenancy_reference']) ?></p>
                <?= $badges['dispute']($dispute) ?>
            </div>
            <dl class="record-facts">
                <div><dt>Tenant</dt><dd><?= e($rating['tenant_name']) ?><span class="ref ws-admin-fact-sub"><?= e($rating['tvms_reference']) ?></span></dd></div>
                <div><dt>Rated by</dt><dd><?= e($rating['institution_name']) ?><span class="muted ws-admin-fact-sub"><?= e($rating['rated_by_name']) ?></span></dd></div>
                <div><dt>Recorded</dt><dd><?= e(format_date((string) $rating['created_at'], true)) ?></dd></div>
                <div><dt>Property</dt><dd><?= e($rating['stand_number'] . $unit) ?><span class="muted ws-admin-fact-sub"><?= e($rating['city']) ?></span></dd></div>
                <div><dt>Tenancy</dt><dd><?= e($period) ?><span class="ws-admin-fact-sub"><?= $badges['tenancy']((string) $rating['tenancy_status']) ?></span></dd></div>
                <div><dt>Lookup summaries</dt><dd><?= $lookupBadge ?><span class="muted ws-admin-fact-sub"><?= e(ucfirst($lookupText)) ?></span></dd></div>
            </dl>
        </div>
        <div class="record-media ws-admin-average">
            <?= Chart::hero('Average score', number_format((float) $rating['average'], 1), 'out of 5, across the three criteria') ?>
        </div>
    </section>

    <?php if ($moderating || $resolving): ?>
        <div class="span-7 ws-admin-decisions">
            <?php if ($moderating): ?>
                <section class="card" aria-labelledby="rating-moderate">
                    <div class="section-head">
                        <div>
                            <h2 id="rating-moderate">Moderate the comment</h2>
                            <p class="muted">Approve factual, tenancy-related comments. Remove anything defamatory, abusive, discriminatory or containing personal details.</p>
                        </div>
                    </div>
                    <figure class="ws-admin-quote">
                        <blockquote><p><?= e($rating['comment']) ?></p></blockquote>
                        <figcaption>The landlord's comment · hidden until you approve it</figcaption>
                    </figure>
                    <div class="actions">
                        <form method="post" action="<?= e(url('/admin/ratings/' . $rating['id'] . '/moderate')) ?>" class="inline">
                            <?= csrf_field() ?>
                            <input type="hidden" name="decision" value="approve">
                            <button type="submit" class="btn btn-primary">Approve comment</button>
                        </form>
                        <form method="post" action="<?= e(url('/admin/ratings/' . $rating['id'] . '/moderate')) ?>" class="inline"
                              data-confirm="Remove this comment? The scores stay.">
                            <?= csrf_field() ?>
                            <input type="hidden" name="decision" value="remove">
                            <button type="submit" class="btn btn-danger">Remove comment</button>
                        </form>
                    </div>
                </section>
            <?php endif; ?>
            <?php if ($resolving): ?>
                <section class="card" aria-labelledby="rating-resolve">
                    <div class="section-head">
                        <div>
                            <h2 id="rating-resolve">Resolve the dispute</h2>
                            <p class="muted">Until you decide, the rating is left out of every average. The decision is final, and both sides see your note.</p>
                        </div>
                    </div>
                    <figure class="ws-admin-quote">
                        <blockquote><p><?= e($rating['dispute_reason']) ?></p></blockquote>
                        <figcaption>The tenant's reason · disputed <?= e(format_date((string) $rating['disputed_at'])) ?></figcaption>
                    </figure>
                    <form method="post" action="<?= e(url('/admin/ratings/' . $rating['id'] . '/resolve')) ?>" novalidate
                          data-confirm="Record this decision? It is final.">
                        <?= csrf_field() ?>
                        <fieldset>
                            <legend>Outcome <span class="req" aria-hidden="true">*</span></legend>
                            <label class="checkbox"><input type="radio" name="outcome" value="upheld"<?= old('outcome') === 'upheld' ? ' checked' : '' ?>> Upheld: the rating stands as it is</label>
                            <label class="checkbox"><input type="radio" name="outcome" value="amended"<?= old('outcome') === 'amended' ? ' checked' : '' ?><?= $hasComment ? '' : ' disabled' ?>> Amended: the comment is withdrawn, the scores stay<?= $hasComment ? '' : ' (no comment to withdraw)' ?></label>
                            <label class="checkbox"><input type="radio" name="outcome" value="removed"<?= old('outcome') === 'removed' ? ' checked' : '' ?>> Removed: the rating no longer counts in any summary</label>
                            <?php if (error('outcome') !== null): ?><span class="error-text"><?= e(error('outcome')) ?></span><?php endif; ?>
                        </fieldset>
                        <div class="field<?= error('note') !== null ? ' has-error' : '' ?>">
                            <label for="note">Resolution note <span class="req" aria-hidden="true">*</span></label>
                            <textarea id="note" name="note" required maxlength="<?= e($noteMax) ?>" data-counter="note-count"><?= e(old('note')) ?></textarea>
                            <span class="hint">Shown to the tenant and the landlord. Up to <?= e($noteMax) ?> characters. <span id="note-count" class="counter"></span></span>
                            <?php if (error('note') !== null): ?><span class="error-text"><?= e(error('note')) ?></span><?php endif; ?>
                        </div>
                        <div class="ws-admin-form-foot">
                            <p class="muted small mb-0">Fields marked <span class="req">*</span> are required.</p>
                            <button type="submit" class="btn btn-primary">Record decision</button>
                        </div>
                    </form>
                </section>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <section class="card <?= $moderating || $resolving ? 'span-5' : 'span-6' ?>" aria-labelledby="rating-scores">
        <div class="section-head">
            <div>
                <h2 id="rating-scores">Scores</h2>
                <p class="muted">Each criterion from 1 (very poor) to 5 (excellent).</p>
            </div>
        </div>
        <div class="meter-list mb-0">
            <?php foreach ($criteria as $key => $text): ?>
                <?php $score = (int) $rating[$key]; ?>
                <?= Chart::meter($text, $score, 5, [
                    'valueText' => $score . ' / 5',
                    'hint' => $scoreLabels[$score] ?? '',
                    'id' => 'rating-score-' . $key,
                ]) ?>
            <?php endforeach; ?>
        </div>
    </section>

    <?php
    // Below the decisions: three records in a row, or two beside each other when the comment is
    // already quoted in the moderation card above.
    $recordSpan = $resolving && !$moderating ? 'span-4' : 'span-6';
    ?>
    <?php if (!$moderating): ?>
        <section class="card <?= e($recordSpan) ?>" aria-labelledby="rating-comment">
            <div class="section-head">
                <div><h2 id="rating-comment">Landlord comment</h2></div>
                <?= $badges['comment']((string) $rating['comment_status']) ?>
            </div>
            <?php if ($rating['comment'] === null): ?>
                <p class="ws-admin-quiet">The landlord gave scores only.</p>
            <?php else: ?>
                <figure class="ws-admin-quote">
                    <blockquote><p><?= e($rating['comment']) ?></p></blockquote>
                    <figcaption>
                        <?= $rating['moderated_at'] !== null ? 'Moderated ' . e(format_date((string) $rating['moderated_at'], true)) : 'Not moderated yet' ?>
                    </figcaption>
                </figure>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <section class="card <?= e($recordSpan) ?>" aria-labelledby="rating-reply">
        <div class="section-head"><div><h2 id="rating-reply">Tenant's reply</h2></div></div>
        <?php if ($rating['tenant_reply'] === null): ?>
            <p class="ws-admin-quiet">No reply yet.</p>
        <?php else: ?>
            <figure class="ws-admin-quote">
                <blockquote><p><?= e($rating['tenant_reply']) ?></p></blockquote>
                <figcaption>Replied <?= e(format_date((string) $rating['tenant_replied_at'], true)) ?></figcaption>
            </figure>
        <?php endif; ?>
    </section>

    <section class="card <?= e($recordSpan) ?>" aria-labelledby="rating-dispute">
        <div class="section-head">
            <div><h2 id="rating-dispute">Dispute</h2></div>
            <?= $badges['dispute']($dispute) ?>
        </div>
        <?php if ($dispute === 'none'): ?>
            <p class="ws-admin-quiet">The tenant has not disputed this rating.</p>
        <?php elseif ($resolving): ?>
            <p class="ws-admin-quiet">Raised <?= e(format_date((string) $rating['disputed_at'], true)) ?>. Waiting for your decision above.</p>
        <?php else: ?>
            <figure class="ws-admin-quote">
                <blockquote><p><?= e($rating['dispute_reason']) ?></p></blockquote>
                <figcaption>The tenant's reason · disputed <?= e(format_date((string) $rating['disputed_at'], true)) ?></figcaption>
            </figure>
            <?php if ($rating['dispute_resolved_at'] !== null): ?>
                <dl class="record-facts">
                    <div><dt>Outcome</dt><dd><?= e(label($dispute)) ?></dd></div>
                    <div><dt>Resolved</dt><dd><?= e(format_date((string) $rating['dispute_resolved_at'], true)) ?></dd></div>
                    <div><dt>Resolution note</dt><dd><?= e($rating['dispute_resolution_note']) ?></dd></div>
                </dl>
            <?php endif; ?>
        <?php endif; ?>
    </section>
</div>
