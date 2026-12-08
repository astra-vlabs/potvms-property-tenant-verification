<?php
/**
 * Property endorsement queue (§5.3, §5.14): pending first.
 *
 * @var list<array<string, mixed>> $rows
 * @var int $total
 * @var int $page
 * @var int $per_page
 * @var array<string, int> $counts
 * @var array{status: string|null, city: string|null, q: string|null} $filters
 * @var string $retrieved_at
 */

use App\Core\Chart;

$filtered = ($filters['status'] ?? null) !== null || ($filters['city'] ?? null) !== null || ($filters['q'] ?? null) !== null;
?>
<div class="page-header">
    <div>
        <h1>Property endorsement</h1>
        <p class="muted mb-0">Prototype stand-in for council endorsement. Pending properties are listed first, oldest first. Retrieved <?= e(format_date($retrieved_at, true)) ?>.</p>
    </div>
</div>

<div class="kpi-row" aria-label="Endorsement summary">
    <?= Chart::statTile('Awaiting endorsement', (int) ($counts['pending'] ?? 0), [
        'href' => url('/admin/properties', ['status' => 'pending']),
        'hint' => ($counts['pending'] ?? 0) > 0 ? 'certificates wait on these' : 'nothing to review',
        'attention' => true,
    ]) ?>
    <?= Chart::statTile('Endorsed', (int) ($counts['endorsed'] ?? 0), [
        'href' => url('/admin/properties', ['status' => 'endorsed']),
        'hint' => 'certificates can be issued',
    ]) ?>
    <?= Chart::statTile('Rejected', (int) ($counts['rejected'] ?? 0), [
        'href' => url('/admin/properties', ['status' => 'rejected']),
        'hint' => 'sent back to the landlord',
    ]) ?>
</div>

<form method="get" action="<?= e(url('/admin/properties')) ?>" class="filters" role="search">
    <div class="field">
        <label for="status">Endorsement</label>
        <select id="status" name="status">
            <option value="">Any status</option>
            <?php foreach (['pending', 'endorsed', 'rejected'] as $status): ?>
                <option value="<?= e($status) ?>"<?= ($filters['status'] ?? null) === $status ? ' selected' : '' ?>><?= e(label($status)) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="field">
        <label for="city">City/town</label>
        <input id="city" name="city" type="text" maxlength="80" value="<?= e($filters['city'] ?? '') ?>">
    </div>
    <div class="field">
        <label for="q">Stand number or locality</label>
        <input id="q" name="q" type="search" maxlength="60" value="<?= e($filters['q'] ?? '') ?>">
    </div>
    <button type="submit" class="btn">Filter</button>
    <?php if ($filtered): ?>
        <a class="btn btn-link" href="<?= e(url('/admin/properties')) ?>">Clear</a>
    <?php endif; ?>
</form>

<?php if ($rows === []): ?>
    <div class="empty-state empty-state-compact">
        <div class="empty-art"><?= illustration($filtered ? 'empty-search' : 'empty-documents') ?></div>
        <p><?= $filtered ? 'No properties match these filters.' : 'No properties have been registered yet.' ?></p>
        <?php if ($filtered): ?>
            <div class="actions"><a class="btn btn-small" href="<?= e(url('/admin/properties')) ?>">Show every property</a></div>
        <?php endif; ?>
    </div>
<?php else: ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
            <tr>
                <th scope="col">Stand number</th>
                <th scope="col">City / locality</th>
                <th scope="col">Managed by</th>
                <th scope="col">Type</th>
                <th scope="col">Endorsement</th>
                <th scope="col">Last change</th>
                <th scope="col"><span class="sr-only">Actions</span></th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $row): ?>
                <tr>
                    <td><a class="ref" href="<?= e(url('/admin/properties/' . $row['id'])) ?>"><?= e($row['stand_number']) ?></a></td>
                    <td><?= e($row['city']) ?><?php if ($row['locality'] !== null): ?><span class="muted"> · <?= e($row['locality']) ?></span><?php endif; ?></td>
                    <td><?= e($row['institution_name']) ?></td>
                    <td><?= e(label($row['property_type'])) ?> · <?= e($row['occupancy_type'] === 'multi' ? 'multi' : 'single') ?></td>
                    <td><?= status_badge('endorsement', (string) $row['endorsement_status']) ?></td>
                    <td class="nowrap"><?= e(format_date($row['updated_at'], true)) ?></td>
                    <td class="text-right"><a class="btn btn-small<?= $row['endorsement_status'] === 'pending' ? ' btn-primary' : '' ?>" href="<?= e(url('/admin/properties/' . $row['id'])) ?>"><?= $row['endorsement_status'] === 'pending' ? 'Review' : 'View' ?></a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<?php
$perPage = $per_page;
$path = '/admin/properties';
$query = array_filter(['status' => $filters['status'] ?? null, 'city' => $filters['city'] ?? null, 'q' => $filters['q'] ?? null], static fn ($v) => $v !== null);
require __DIR__ . '/../../partials/pagination.php';
?>
