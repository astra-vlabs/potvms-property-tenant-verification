<?php
/**
 * Landlord workspace: audit activity of the landlord's own institution (read-only).
 *
 * @var list<array<string, mixed>> $entries
 * @var int $total
 * @var int $page
 * @var int $perPage
 * @var array{action: string|null, from: string|null, to: string|null} $filters
 * @var array{name: string} $institution
 * @var array{reference: string, generated_at: string} $meta
 */
$query = array_filter($filters, static fn ($v): bool => $v !== null && $v !== '');
?>
<div class="page-header">
    <div>
        <h1>Activity</h1>
        <p class="muted">Actions recorded for staff of <?= e($institution['name']) ?>. The audit trail is read-only.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/landlord/reports')) ?>">Reports</a>
    </div>
</div>

<?php require __DIR__ . '/../../partials/form_errors.php'; ?>

<form method="get" action="<?= e(url('/landlord/activity')) ?>" class="filters" novalidate>
    <div class="field">
        <label for="action">Action starts with</label>
        <input id="action" name="action" type="text" maxlength="64" placeholder="e.g. tenancy." value="<?= e($filters['action'] ?? '') ?>">
    </div>
    <div class="field">
        <label for="from">From</label>
        <input id="from" name="from" type="date" value="<?= e($filters['from'] ?? '') ?>">
    </div>
    <div class="field">
        <label for="to">To</label>
        <input id="to" name="to" type="date" value="<?= e($filters['to'] ?? '') ?>">
    </div>
    <button type="submit" class="btn">Filter</button>
    <a class="btn btn-link" href="<?= e(url('/landlord/activity')) ?>">Clear</a>
</form>

<section class="card">
    <div class="card-header">
        <h2><?= e(number_format($total)) ?> recorded <?= $total === 1 ? 'action' : 'actions' ?></h2>
        <p class="muted small mb-0">
            Reference <span class="ref"><?= e($meta['reference']) ?></span> · <?= e(format_date($meta['generated_at'], true)) ?>
        </p>
    </div>
    <?php if ($entries === []): ?>
        <div class="empty-state empty-state-compact">
            <div class="empty-art"><?= illustration('empty-search') ?></div>
            <p>No activity recorded for these filters.</p>
            <div class="actions"><a class="btn btn-small" href="<?= e(url('/landlord/activity')) ?>">Clear the filters</a></div>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr><th scope="col">When</th><th scope="col">Staff member</th><th scope="col">Action</th><th scope="col">Record</th><th scope="col">Outcome</th></tr>
                </thead>
                <tbody>
                <?php foreach ($entries as $entry): ?>
                    <tr>
                        <td class="nowrap"><?= e(format_date($entry['when'], true)) ?></td>
                        <td><?= e($entry['actor']) ?></td>
                        <td>
                            <?php if (($entry['action_label'] ?? '') !== ''): ?><strong class="ws-ll-action"><?= e($entry['action_label']) ?></strong><br><?php endif; ?>
                            <code><?= e($entry['action']) ?></code>
                        </td>
                        <td>
                            <?php if ($entry['subject_type'] !== null): ?>
                                <span class="muted small"><?= e(label($entry['subject_type'])) ?></span>
                                <?= $entry['subject'] !== null ? '<br><span class="ref">' . e($entry['subject']) . '</span>' : '' ?>
                            <?php else: ?>
                                —
                            <?php endif; ?>
                        </td>
                        <td><?= status_badge('audit', (string) $entry['outcome']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php $path = '/landlord/activity'; require __DIR__ . '/../../partials/pagination.php'; ?>
    <?php endif; ?>
</section>
