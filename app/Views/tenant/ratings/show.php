<?php
/**
 * One rating about the signed-in tenant (§5.10): the rating as a record, then the right of reply
 * and the dispute form (each usable once).
 *
 * @var array<string, mixed> $rating
 * @var array<string, string> $criteria
 * @var array<int, string> $scoreLabels
 * @var int $replyMax
 * @var int $reasonMax
 */
$badges = require dirname(__DIR__, 2) . '/admin/ratings/_badges.php';
$showTenant = false;
?>
<div class="page-header">
    <div>
        <h1>Rating</h1>
        <p class="muted mb-0">Given by <?= e($rating['institution_name']) ?> on <?= e(format_date((string) $rating['created_at'], true)) ?>. Other landlords see only a summary of scores, never this comment or who rated you.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/tenant/ratings')) ?>">Back to ratings</a>
    </div>
</div>

<?php require dirname(__DIR__, 2) . '/partials/form_errors.php'; ?>

<?php require dirname(__DIR__, 2) . '/landlord/ratings/_detail.php'; ?>

<?php
$canReply = $rating['tenant_reply'] === null;
$canDispute = $rating['dispute_status'] === 'none';
$formSpan = $canReply && $canDispute ? 'span-6' : 'span-12';
?>
<?php if ($canReply || $canDispute): ?>
<div class="dash">
<?php if ($canReply): ?>
    <section class="card <?= e($formSpan) ?>" aria-labelledby="tn-reply-form">
        <h2 id="tn-reply-form">Add your reply</h2>
        <p class="muted">Your reply is shown next to this rating to the landlord who gave it and to POTVMS administrators. You can reply once.</p>
        <form method="post" action="<?= e(url('/tenant/ratings/' . $rating['id'] . '/reply')) ?>" novalidate
              data-confirm="Submit your reply? It cannot be changed afterwards.">
            <?= csrf_field() ?>
            <div class="field<?= error('reply') !== null ? ' has-error' : '' ?>">
                <label for="reply">Your reply <span class="req" aria-hidden="true">*</span></label>
                <textarea id="reply" name="reply" required maxlength="<?= e($replyMax) ?>" data-counter="reply-count"><?= e(old('reply')) ?></textarea>
                <span class="hint">Up to <?= e($replyMax) ?> characters. <span id="reply-count" class="counter"></span></span>
                <?php if (error('reply') !== null): ?><span class="error-text"><?= e(error('reply')) ?></span><?php endif; ?>
            </div>
            <div class="actions">
                <button type="submit" class="btn btn-primary">Submit reply</button>
            </div>
        </form>
    </section>
<?php endif; ?>

<?php if ($canDispute): ?>
    <section class="card <?= e($formSpan) ?>" aria-labelledby="tn-dispute-form">
        <h2 id="tn-dispute-form">Dispute this rating</h2>
        <p class="muted">If you believe this rating is wrong or unfair, explain why. It will be marked as disputed, and left out of score averages, until a POTVMS administrator decides whether it stands, is amended or is removed. You can dispute a rating once.</p>
        <form method="post" action="<?= e(url('/tenant/ratings/' . $rating['id'] . '/dispute')) ?>" novalidate
              data-confirm="Dispute this rating? An administrator will review it.">
            <?= csrf_field() ?>
            <div class="field<?= error('reason') !== null ? ' has-error' : '' ?>">
                <label for="reason">Reason for the dispute <span class="req" aria-hidden="true">*</span></label>
                <textarea id="reason" name="reason" required minlength="10" maxlength="<?= e($reasonMax) ?>" data-min-length="10" data-counter="reason-count"><?= e(old('reason')) ?></textarea>
                <span class="hint">Between 10 and <?= e($reasonMax) ?> characters. <span id="reason-count" class="counter"></span></span>
                <?php if (error('reason') !== null): ?><span class="error-text"><?= e(error('reason')) ?></span><?php endif; ?>
            </div>
            <div class="actions">
                <button type="submit" class="btn btn-danger">Dispute rating</button>
            </div>
        </form>
    </section>
<?php endif; ?>
</div>
<?php endif; ?>
