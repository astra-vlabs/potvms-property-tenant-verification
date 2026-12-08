<?php
/**
 * One of the tenant's own identity change requests.
 *
 * @var array<string, mixed> $request
 * @var string $tvms_reference
 * @var array<string, string> $fields
 */
?>
<div class="page-header">
    <div>
        <h1>Identity change request</h1>
        <p class="muted mb-0">Profile <span class="ref"><?= e($tvms_reference) ?></span> · submitted <?= e(format_date((string) $request['created_at'], true)) ?></p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/tenant/profile')) ?>">Back to my profile</a>
    </div>
</div>

<section class="card">
    <dl class="dl">
        <dt>Detail</dt>
        <dd><?= e($fields[$request['field']] ?? label((string) $request['field'])) ?></dd>
        <dt>Requested value</dt>
        <dd class="<?= $request['field'] === 'full_name' ? '' : 'mono' ?>"><?= e($request['new_value_display']) ?></dd>
        <dt>Reason</dt>
        <dd><?= e($request['reason']) ?></dd>
        <dt>Status</dt>
        <dd><?= status_badge('review', (string) $request['status']) ?></dd>
        <dt>Decided</dt>
        <dd><?= e(format_date($request['reviewed_at'] !== null ? (string) $request['reviewed_at'] : null, true)) ?></dd>
        <?php if ($request['review_note'] !== null): ?>
            <dt>Administrator's note</dt>
            <dd><?= e($request['review_note']) ?></dd>
        <?php endif; ?>
    </dl>
</section>
