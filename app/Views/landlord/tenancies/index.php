<?php
/**
 * The landlord institution's tenancies (§5.5), filterable by status (chips with the institution's
 * count per status) and by property.
 *
 * @var list<array<string, mixed>> $rows
 * @var int $total
 * @var int $page
 * @var int $perPage
 * @var list<array<string, mixed>> $properties
 * @var list<string> $statuses
 * @var array<string, int> $statusCounts
 * @var array{status: string|null, property: string|null} $filters
 * @var string $retrievedAt
 */

use App\Services\Dashboards\LandlordPropertyName;

$status = $filters['status'] ?? null;
$propertyId = $filters['property'] ?? null;
$filtered = $status !== null || $propertyId !== null;
$all = array_sum($statusCounts);
// Chip order: the work first, then the record.
$chipOrder = ['active', 'awaiting_tenant_confirmation', 'disputed', 'draft', 'ended', 'terminated', 'rejected'];
$chipText = ['awaiting_tenant_confirmation' => 'Awaiting tenant'];
$today = substr($retrievedAt, 0, 10); // the database clock, as "current" residence uses
?>
<div class="page-header">
    <div>
        <h1>Tenancies</h1>
        <p class="muted mb-0">
            Tenancies on the properties your institution manages. A tenancy counts for proof of residence only
            once the tenant has confirmed it. Retrieved <?= e(format_date($retrievedAt, true)) ?>.
        </p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/landlord/tenant-lookup')) ?>"><?= icon('search') ?>Look up a tenant</a>
        <a class="btn btn-primary" href="<?= e(url('/landlord/tenancies/new')) ?>"><?= icon('plus') ?>New tenancy</a>
    </div>
</div>

<?php if ($all > 0): ?>
    <div class="toolbar">
        <nav class="chip-group" aria-label="Tenancy status">
            <?php $query = array_filter(['property' => $propertyId], static fn ($v) => $v !== null); ?>
            <a class="chip<?= $status === null ? ' is-active' : '' ?>" href="<?= e(url('/landlord/tenancies', $query)) ?>"<?= $status === null ? ' aria-current="true"' : '' ?>>
                All <span class="count"><?= e($all) ?></span>
            </a>
            <?php foreach ($chipOrder as $key): ?>
                <?php if (($statusCounts[$key] ?? 0) === 0 && $status !== $key) {
                    continue;
                } ?>
                <a class="chip<?= $status === $key ? ' is-active' : '' ?>" href="<?= e(url('/landlord/tenancies', $query + ['status' => $key])) ?>"<?= $status === $key ? ' aria-current="true"' : '' ?>>
                    <?= e($chipText[$key] ?? label($key)) ?> <span class="count"><?= e($statusCounts[$key] ?? 0) ?></span>
                </a>
            <?php endforeach; ?>
        </nav>
        <form method="get" action="<?= e(url('/landlord/tenancies')) ?>" class="toolbar-search" role="search">
            <?php if ($status !== null): ?><input type="hidden" name="status" value="<?= e($status) ?>"><?php endif; ?>
            <label class="sr-only" for="property">Property</label>
            <select id="property" name="property">
                <option value="">Any property</option>
                <?php foreach ($properties as $property): ?>
                    <option value="<?= e($property['id']) ?>"<?= $propertyId === $property['id'] ? ' selected' : '' ?>><?= e(LandlordPropertyName::display($property['stand_number'])) ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn"><?= icon('filter') ?>Filter</button>
            <?php if ($filtered): ?>
                <a class="btn btn-link" href="<?= e(url('/landlord/tenancies')) ?>">Clear</a>
            <?php endif; ?>
        </form>
    </div>
<?php endif; ?>

<?php if ($rows === []): ?>
    <div class="card">
        <?php if (!$filtered && $total === 0): ?>
            <div class="empty-state empty-state-compact">
                <div class="empty-art"><?= illustration('empty-inbox') ?></div>
                <p>No tenancies yet. <a href="<?= e(url('/landlord/tenancies/new')) ?>">Create the first tenancy</a>
                    and invite the tenant by POTVMS reference or national ID.</p>
            </div>
        <?php else: ?>
            <div class="empty-state empty-state-compact">
                <div class="empty-art"><?= illustration('empty-search') ?></div>
                <p>No tenancies match these filters.</p>
                <div class="actions"><a class="btn btn-small" href="<?= e(url('/landlord/tenancies')) ?>">Show all tenancies</a></div>
            </div>
        <?php endif; ?>
    </div>
<?php else: ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
            <tr>
                <th scope="col">Reference</th>
                <th scope="col">Tenant</th>
                <th scope="col">Property / unit</th>
                <th scope="col">Period</th>
                <th scope="col">Status</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $row): ?>
                <tr>
                    <td><a class="ref" href="<?= e(url('/landlord/tenancies/' . $row['id'])) ?>"><?= e($row['reference']) ?></a></td>
                    <td>
                        <?php if ($row['tenant_profile_id'] === null): ?>
                            <span class="muted">Invited by national ID (not yet registered)</span>
                        <?php else: ?>
                            <?= e($row['tenant_name']) ?><br><span class="ref small muted"><?= e($row['tvms_reference']) ?></span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?= e(LandlordPropertyName::display($row['stand_number'])) ?>
                        <?php if ($row['unit_label'] !== null): ?><span class="muted"> · <?= e($row['unit_label']) ?></span><?php endif; ?>
                    </td>
                    <td class="nowrap">
                        <?= e(format_date($row['start_date'])) ?> –
                        <?= $row['end_date'] !== null ? e(format_date($row['end_date'])) : '<span class="muted">open-ended</span>' ?>
                    </td>
                    <td>
                        <?= status_badge('tenancy', (string) $row['status']) ?>
                        <?php if (in_array($row['status'], ['active', 'disputed'], true) && substr((string) $row['start_date'], 0, 10) > $today): ?>
                            <span class="badge badge-info">Starts <?= e(format_date($row['start_date'])) ?></span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<?php
$path = '/landlord/tenancies';
$query = array_filter(['status' => $status, 'property' => $propertyId], static fn ($v) => $v !== null);
require __DIR__ . '/../../partials/pagination.php';
?>
