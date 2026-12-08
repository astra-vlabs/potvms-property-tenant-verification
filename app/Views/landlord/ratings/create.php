<?php
/**
 * Rate one confirmed tenancy (§5.10): the tenancy as a record, then three 1–5 scores picked on a
 * scale (native radio buttons, so keyboard and screen readers work without a script) and an
 * optional short comment that a moderator reviews.
 *
 * @var array<string, mixed> $tenancy
 * @var array<string, string> $criteria
 * @var array<int, string> $scoreLabels
 * @var int $commentMax
 */

use App\Services\Dashboards\LandlordPropertyName;

$badges = require dirname(__DIR__, 2) . '/admin/ratings/_badges.php';
$hints = [
    'rent_payment' => 'Was the rent paid in full and on time?',
    'property_care' => 'Was the property kept in good condition?',
    'lease_compliance' => 'Were the other terms of the lease kept?',
];
?>
<div class="page-header">
    <div>
        <h1>Rate a tenancy</h1>
        <p class="muted mb-0">Score the tenant on each criterion. Once saved, a rating cannot be edited or withdrawn; the tenant will see it and may reply or dispute it.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/landlord/ratings')) ?>">Back to ratings</a>
    </div>
</div>

<div class="dash">
    <section class="record-hero is-valid span-12 ws-rate-record" aria-labelledby="ll-rate-tenancy">
        <div class="record-main">
            <h2 class="eyebrow" id="ll-rate-tenancy">Tenancy to rate</h2>
            <div class="record-head">
                <p class="record-ref"><?= e($tenancy['reference']) ?></p>
                <?= $badges['tenancy']((string) $tenancy['status']) ?>
            </div>
            <dl class="record-facts">
                <div><dt>Property</dt><dd><?= e(LandlordPropertyName::withUnit($tenancy['stand_number'], $tenancy['unit_label'])) ?>, <?= e($tenancy['city']) ?></dd></div>
                <div><dt>Tenant</dt><dd><?= e($tenancy['tenant_name']) ?><span class="ws-ll-sub ref"><?= e($tenancy['tvms_reference']) ?></span></dd></div>
                <div><dt>Period</dt><dd><?= e(format_date((string) $tenancy['start_date'])) ?> – <?= $tenancy['end_date'] !== null ? e(format_date((string) $tenancy['end_date'])) : 'open-ended' ?></dd></div>
                <div><dt>Confirmed by the tenant</dt><dd><?= e(format_date((string) $tenancy['confirmed_at'], true)) ?></dd></div>
            </dl>
        </div>
    </section>

    <section class="card span-12" aria-labelledby="ll-rate-form">
        <div class="section-head">
            <div>
                <h2 id="ll-rate-form">Your rating</h2>
                <p class="muted">1 is very poor and 5 is excellent. Rate only what your institution saw during this tenancy.</p>
            </div>
        </div>
        <?php require dirname(__DIR__, 2) . '/partials/form_errors.php'; ?>
        <form method="post" action="<?= e(url('/landlord/ratings/tenancies/' . $tenancy['id'])) ?>" novalidate class="ws-rate-form"
              data-confirm="Save this rating? It cannot be changed afterwards.">
            <?= csrf_field() ?>
            <?php foreach ($criteria as $key => $text): ?>
                <fieldset class="ws-rate-field<?= error($key) !== null ? ' has-error' : '' ?>" aria-describedby="<?= e($key) ?>_hint">
                    <legend><?= e($text) ?> <span class="req" aria-hidden="true">*</span></legend>
                    <span class="hint" id="<?= e($key) ?>_hint"><?= e($hints[$key] ?? '') ?></span>
                    <div class="ws-rate-scale">
                        <?php foreach ($scoreLabels as $score => $meaning): ?>
                            <?php $inputId = $key . '_' . $score; ?>
                            <input type="radio" id="<?= e($inputId) ?>" name="<?= e($key) ?>" value="<?= e($score) ?>" required
                                <?= (string) old($key) === (string) $score ? ' checked' : '' ?>>
                            <label for="<?= e($inputId) ?>"><strong><?= e($score) ?></strong><span><?= e($meaning) ?></span></label>
                        <?php endforeach; ?>
                    </div>
                    <?php if (error($key) !== null): ?><span class="error-text"><?= e(error($key)) ?></span><?php endif; ?>
                </fieldset>
            <?php endforeach; ?>

            <div class="field<?= error('comment') !== null ? ' has-error' : '' ?>">
                <label for="comment">Short comment (optional)</label>
                <textarea id="comment" name="comment" maxlength="<?= e($commentMax) ?>" data-counter="comment-count" aria-describedby="comment_hint"><?= e(old('comment')) ?></textarea>
                <span class="hint" id="comment_hint">Up to <?= e($commentMax) ?> characters, factual and about this tenancy only. No links, email addresses or phone numbers. A moderator reviews every comment. <span id="comment-count" class="counter"></span></span>
                <?php if (error('comment') !== null): ?><span class="error-text"><?= e(error('comment')) ?></span><?php endif; ?>
            </div>

            <div class="actions">
                <button type="submit" class="btn btn-primary"><?= icon('star') ?>Save rating</button>
                <a class="btn" href="<?= e(url('/landlord/ratings')) ?>">Cancel</a>
            </div>
        </form>
    </section>
</div>
