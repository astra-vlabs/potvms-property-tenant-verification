<?php
/**
 * Periodic access review (§5.2): accounts flagged by the inactive-account job.
 *
 * @var list<array<string, mixed>> $rows
 * @var int $total
 * @var int $page
 * @var int $perPage
 */
?>
<div class="page-header">
    <div>
        <h1>Access review</h1>
        <p class="muted mb-0"><?= $total === 1 ? '1 active account is' : e($total) . ' active accounts are' ?> flagged because they have not signed in for the configured period (Settings → inactive account days).</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/admin/users')) ?>">All accounts</a>
    </div>
</div>

<?php require __DIR__ . '/../../partials/form_errors.php'; ?>

<?php if ($rows === []): ?>
    <div class="empty-state empty-state-compact">
        <div class="empty-art"><?= illustration('empty-inbox') ?></div>
        <p>No accounts are waiting for review. The inactive-account job flags accounts that stop signing in.</p>
    </div>
<?php else: ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
            <tr>
                <th scope="col">Account</th>
                <th scope="col">Role</th>
                <th scope="col">Institution</th>
                <th scope="col">Last sign-in</th>
                <th scope="col">Flagged</th>
                <th scope="col">Decision</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $i => $row): ?>
                <tr>
                    <td><a href="<?= e(url('/admin/users/' . $row['id'])) ?>"><?= e($row['display_name']) ?></a><br><span class="muted small"><?= e($row['identifier']) ?></span></td>
                    <td><?= e(label(str_replace('.', ' ', (string) $row['role'] . ($row['institution_role'] !== null ? ' ' . $row['institution_role'] : '')))) ?></td>
                    <td><?= e($row['institution_name'] ?? '—') ?></td>
                    <td class="nowrap"><?= e(format_date($row['last_login_at'] !== null ? (string) $row['last_login_at'] : null, true)) ?></td>
                    <td class="nowrap"><?= e(format_date((string) $row['review_flagged_at'], true)) ?></td>
                    <td>
                        <form method="post" action="<?= e(url('/admin/users/' . $row['id'] . '/confirm-access')) ?>" class="stack" novalidate>
                            <?= csrf_field() ?>
                            <label class="small" for="reason_<?= e($i) ?>">Why is access still needed? <span class="req" aria-hidden="true">*</span></label>
                            <input id="reason_<?= e($i) ?>" name="reason" type="text" required maxlength="255" value="Access still required">
                            <button type="submit" class="btn btn-small">Confirm still needed</button>
                        </form>
                        <a class="small" href="<?= e(url('/admin/users/' . $row['id'])) ?>">Suspend or deactivate…</a>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<?php
$path = '/admin/users/review';
$query = [];
require __DIR__ . '/../../partials/pagination.php';
?>
