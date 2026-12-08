<?php
/**
 * The landlord institution's tenants (active or disputed tenancies). A confirmed tenancy
 * whose start date is still in the future is upcoming, not current: labelled "Starts <date>".
 *
 * @var list<array<string, mixed>> $rows  each with `upcoming` (1 = not started yet)
 * @var string $retrievedAt
 */

use App\Services\Dashboards\LandlordPropertyName;

$upcomingCount = count(array_filter($rows, static fn (array $row): bool => (int) $row['upcoming'] === 1));
$currentCount = count($rows) - $upcomingCount;
?>
<div class="page-header">
    <div>
        <h1>Tenants</h1>
        <p class="muted mb-0">
            Tenants currently living in the properties your institution manages (tenancies confirmed by both sides).
            A tenancy that has not begun yet is marked with its start date.
            Retrieved <?= e(format_date($retrievedAt, true)) ?>.
        </p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/landlord/tenancies')) ?>">All tenancies</a>
    </div>
</div>

<?php if ($rows === []): ?>
    <div class="card">
        <div class="empty-state empty-state-compact">
            <div class="empty-art"><?= illustration('empty-inbox') ?></div>
            <p>No current tenants. A tenant appears here once they confirm a tenancy you created. <a href="<?= e(url('/landlord/tenancies/new')) ?>">Create a tenancy</a>.</p>
        </div>
    </div>
<?php else: ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
            <tr>
                <th scope="col">POTVMS reference</th>
                <th scope="col">Name</th>
                <th scope="col">Property / unit</th>
                <th scope="col">Since</th>
                <th scope="col">Tenancy</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $row): ?>
                <tr>
                    <td class="ref"><?= e($row['tvms_reference']) ?></td>
                    <td><?= e($row['tenant_name']) ?></td>
                    <td>
                        <?= e(LandlordPropertyName::display($row['stand_number'])) ?>
                        <?php if ($row['unit_label'] !== null): ?><span class="muted"> · <?= e($row['unit_label']) ?></span><?php endif; ?>
                    </td>
                    <td class="nowrap">
                        <?php if ((int) $row['upcoming'] === 1): ?>
                            <span class="badge badge-info">Starts <?= e(format_date($row['start_date'])) ?></span>
                        <?php else: ?>
                            <?= e(format_date($row['start_date'])) ?>
                        <?php endif; ?>
                    </td>
                    <td>
                        <a class="ref" href="<?= e(url('/landlord/tenancies/' . $row['id'])) ?>"><?= e($row['reference']) ?></a>
                        <?php if ($row['status'] === 'disputed'): ?><?= status_badge('tenancy', 'disputed') ?><?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p class="muted small">
        <?= e($currentCount) ?> current <?= $currentCount === 1 ? 'tenant' : 'tenants' ?><?= $upcomingCount > 0 ? '; ' . e($upcomingCount) . ' upcoming (confirmed, not moved in yet)' : '' ?>.
    </p>
<?php endif; ?>
