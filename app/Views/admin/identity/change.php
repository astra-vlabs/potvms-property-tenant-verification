<?php
/**
 * Decide an identity change request (§5.4).
 *
 * @var array<string, mixed> $change
 * @var array<string, string> $fields
 * @var string $inUseNote  neutral note suggested when the proposed number is held by another profile
 */
$pending = $change['status'] === 'pending';
$mono = $change['field'] === 'full_name' ? '' : 'mono';
?>
<div class="page-header">
    <div>
        <h1>Identity change request</h1>
        <p class="muted mb-0">Profile <span class="ref"><?= e($change['tvms_reference']) ?></span> · submitted <?= e(format_date((string) $change['created_at'], true)) ?></p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/admin/identity/' . $change['profile_id'])) ?>">Open profile</a>
        <a class="btn" href="<?= e(url('/admin/identity')) ?>">Back to queue</a>
    </div>
</div>

<?php require __DIR__ . '/../../partials/form_errors.php'; ?>

<?php if ($pending && $change['identity_in_use']): ?>
    <div class="alert alert-error" role="alert">
        <p><strong>This change cannot be approved: another tenant profile already holds this identity number.</strong></p>
        <p class="mb-0">Reject it with the neutral note suggested below. Do not tell the tenant that the number is registered elsewhere or whose profile holds it.</p>
    </div>
<?php endif; ?>

<div class="grid grid-2">
    <section class="card">
        <h2><?= e($fields[$change['field']] ?? label((string) $change['field'])) ?></h2>
        <dl class="dl">
            <dt>Current value</dt>
            <dd class="<?= e($mono) ?>"><?= e($change['current_value'] ?? '—') ?></dd>
            <dt>Requested value</dt>
            <dd class="<?= e($mono) ?>"><strong><?= e($change['new_value']) ?></strong></dd>
            <dt>Tenant's reason</dt>
            <dd><?= e($change['reason']) ?></dd>
            <dt>Trust tier</dt>
            <dd><?= e(label((string) $change['trust_tier'])) ?> (kept on approval)</dd>
            <dt>Status</dt>
            <dd><?= status_badge('review', (string) $change['status']) ?></dd>
            <?php if (!$pending): ?>
                <dt>Decided</dt>
                <dd><?= e(format_date($change['reviewed_at'] !== null ? (string) $change['reviewed_at'] : null, true)) ?></dd>
                <?php if ($change['review_note'] !== null): ?>
                    <dt>Note</dt>
                    <dd><?= e($change['review_note']) ?></dd>
                <?php endif; ?>
            <?php endif; ?>
        </dl>
    </section>

    <section class="card">
        <h2>Supporting documents</h2>
        <?php if ($change['documents'] === []): ?>
            <p class="empty">No documents uploaded on this profile.</p>
        <?php else: ?>
            <ul class="stack">
                <?php foreach ($change['documents'] as $document): ?>
                    <li>
                        <a href="<?= e(url('/admin/documents/' . $document['id'])) ?>"><?= e($document['original_name']) ?></a>
                        <span class="muted small"><?= e(label((string) $document['document_type'])) ?> · <?= e(format_date((string) $document['created_at'], true)) ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
</div>

<?php if ($pending): ?>
    <div class="grid grid-2">
        <section class="card">
            <h2>Approve</h2>
            <?php if ($change['identity_in_use']): ?>
                <p class="muted">Approval is not available: another tenant profile already holds this identity number.</p>
            <?php else: ?>
                <p class="muted">The profile is re-encrypted with the new value<?= $change['field'] !== 'full_name' ? ' and its lookup hash is replaced (refused if another profile holds this number)' : '' ?>.</p>
                <form method="post" action="<?= e(url('/admin/identity/changes/' . $change['id'] . '/approve')) ?>" data-confirm="Approve this identity change?">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-primary">Approve change</button>
                </form>
            <?php endif; ?>
        </section>
        <section class="card">
            <h2>Reject</h2>
            <form method="post" action="<?= e(url('/admin/identity/changes/' . $change['id'] . '/reject')) ?>" novalidate>
                <?= csrf_field() ?>
                <div class="field<?= error('note') !== null ? ' has-error' : '' ?>">
                    <label for="note">Note to the tenant <span class="req" aria-hidden="true">*</span></label>
                    <textarea id="note" name="note" required maxlength="255"><?= e(old('note', $change['identity_in_use'] ? $inUseNote : '')) ?></textarea>
                    <span class="hint">The tenant reads this note. Never mention other people's records.</span>
                    <?php if (error('note') !== null): ?><span class="error-text"><?= e(error('note')) ?></span><?php endif; ?>
                </div>
                <button type="submit" class="btn btn-danger">Reject change</button>
            </form>
        </section>
    </div>
<?php endif; ?>
