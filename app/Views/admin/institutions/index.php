<?php
/**
 * Institution list (§5.2).
 *
 * @var list<array<string, mixed>> $rows
 * @var int $total
 * @var int $page
 * @var int $perPage
 * @var array<string, mixed> $filters
 * @var array<string, string> $types
 * @var array<string, string> $levels
 */
$query = array_filter(['type' => $filters['type'], 'status' => $filters['status'], 'q' => $filters['q']], static fn ($v): bool => $v !== null);
?>
<div class="page-header">
    <div>
        <h1>Institutions</h1>
        <p class="muted mb-0">Landlords, agencies, banks, ZIMRA, councils, ZRP and oversight bodies. Institutions are onboarded here only; they never self-register.</p>
    </div>
    <div class="actions">
        <a class="btn btn-primary" href="<?= e(url('/admin/institutions/new')) ?>">New institution</a>
    </div>
</div>

<form method="get" action="<?= e(url('/admin/institutions')) ?>" class="filters">
    <div class="field">
        <label for="q">Name or code</label>
        <input id="q" name="q" type="search" maxlength="100" value="<?= e($filters['q']) ?>">
    </div>
    <div class="field">
        <label for="type">Type</label>
        <select id="type" name="type">
            <option value="">Any type</option>
            <?php foreach ($types as $value => $text): ?>
                <option value="<?= e($value) ?>"<?= $filters['type'] === $value ? ' selected' : '' ?>><?= e($text) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="field">
        <label for="status">Status</label>
        <select id="status" name="status">
            <option value="">Any status</option>
            <option value="active"<?= $filters['status'] === 'active' ? ' selected' : '' ?>>Active</option>
            <option value="suspended"<?= $filters['status'] === 'suspended' ? ' selected' : '' ?>>Suspended</option>
        </select>
    </div>
    <button type="submit" class="btn">Filter</button>
</form>

<?php if ($rows === []): ?>
    <div class="empty-state empty-state-compact">
        <div class="empty-art"><?= illustration('empty-search') ?></div>
        <p>No institutions match these filters.</p>
        <div class="actions"><a class="btn btn-small" href="<?= e(url('/admin/institutions')) ?>">Show every institution</a></div>
    </div>
<?php else: ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
            <tr>
                <th scope="col">Name</th>
                <th scope="col">Code</th>
                <th scope="col">Type</th>
                <th scope="col">Access level</th>
                <th scope="col">Status</th>
                <th scope="col" class="text-right">Accounts</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $row): ?>
                <tr>
                    <td><a href="<?= e(url('/admin/institutions/' . $row['id'])) ?>"><?= e($row['name']) ?></a></td>
                    <td class="ref"><?= e($row['code']) ?></td>
                    <td><?= e($types[$row['type']] ?? label((string) $row['type'])) ?></td>
                    <td><?= e($levels[$row['access_level']] ?? label((string) $row['access_level'])) ?></td>
                    <td><?= status_badge('institution', (string) $row['status']) ?></td>
                    <td class="text-right"><?= e($row['user_count']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<?php
$path = '/admin/institutions';
require __DIR__ . '/../../partials/pagination.php';
?>
