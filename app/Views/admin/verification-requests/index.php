<?php
/**
 * Platform administrator: certificate request queue.
 *
 * @var list<array<string, mixed>> $rows
 * @var int $total
 * @var int $page
 * @var int $per_page
 * @var string $status
 */
$filters = [
    'open' => 'Open',
    'requested' => 'Requested',
    'under_review' => 'Under review',
    'more_info_requested' => 'Waiting for the tenant',
    'approved' => 'Approved',
    'rejected' => 'Rejected',
    'all' => 'All requests',
];
// A request needs a confirmed tenancy, so nearly every tenant is tenancy-confirmed: that tier reads as
// quiet text, and only the exception (identity only checked, or still pending) gets a pill.
$settledTiers = ['tenancy_confirmed', 'biometric_verified'];
$descriptions = [
    'open' => 'awaiting your action or the tenant\'s reply',
    'requested' => 'not opened yet',
    'under_review' => 'being reviewed',
    'more_info_requested' => 'waiting for more information from the tenant',
    'approved' => 'approved',
    'rejected' => 'declined',
    'all' => 'in total',
];
?>
<div class="page-header">
    <div>
        <h1>Certificate requests</h1>
        <p class="muted mb-0">Review tenants' requests for a Proof of Residence Certificate. Oldest first.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/admin/certificates')) ?>">Issued certificates</a>
    </div>
</div>

<nav class="chip-group" aria-label="Filter requests by status">
    <?php foreach ($filters as $value => $text): ?>
        <a class="chip" href="<?= e(url('/admin/verification-requests', ['status' => $value])) ?>"<?= $status === $value ? ' aria-current="true"' : '' ?>><?= e($text) ?></a>
    <?php endforeach; ?>
</nav>

<section class="card" aria-labelledby="requests-title">
    <div class="section-head">
        <div>
            <h2 id="requests-title"><?= e($filters[$status] ?? 'Requests') ?></h2>
            <p class="muted"><?= $total === 1 ? '1 request' : e(number_format($total)) . ' requests' ?> <?= e($descriptions[$status] ?? '') ?>.</p>
        </div>
    </div>
    <?php if ($rows === []): ?>
        <div class="empty-state empty-state-compact">
            <div class="empty-art"><?= illustration($status === 'open' ? 'empty-inbox' : 'empty-search') ?></div>
            <p><?= $status === 'open' ? 'No certificate requests are waiting. New requests from tenants appear here, oldest first.' : 'No requests match this filter.' ?></p>
            <?php if ($status !== 'all'): ?>
                <div class="actions"><a class="btn btn-small" href="<?= e(url('/admin/verification-requests', ['status' => 'all'])) ?>">Show all requests</a></div>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr>
                    <th scope="col">Request</th>
                    <th scope="col">Tenant and tenancy</th>
                    <th scope="col">Property</th>
                    <th scope="col">Identity</th>
                    <th scope="col">Status</th>
                    <th scope="col"><span class="sr-only">Action</span></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $row): ?>
                    <?php $actionable = in_array($row['status'], ['requested', 'under_review'], true); ?>
                    <tr>
                        <td>
                            <span class="ref"><?= e($row['reference']) ?></span>
                            <span class="ws-admin-cell-sub"><?= e(format_date($row['created_at'], true)) ?></span>
                        </td>
                        <td>
                            <span class="ref"><?= e($row['tvms_reference']) ?></span>
                            <span class="ws-admin-cell-sub"><span class="ref"><?= e($row['tenancy_reference']) ?></span></span>
                        </td>
                        <td>
                            <?= e($row['stand_number']) ?><?= $row['unit_label'] !== null ? ' · ' . e($row['unit_label']) : '' ?>
                            <span class="ws-admin-cell-sub"><?= e($row['city']) ?>
                                <?php if ($row['endorsement_status'] !== 'endorsed'): ?>
                                    <span class="badge badge-warning">Not endorsed</span>
                                <?php endif; ?>
                            </span>
                        </td>
                        <td>
                            <?php if (in_array($row['trust_tier'], $settledTiers, true)): ?>
                                <span class="muted"><?= e(label((string) $row['trust_tier'])) ?></span>
                            <?php else: ?>
                                <?= status_badge('trust', (string) $row['trust_tier']) ?>
                            <?php endif; ?>
                        </td>
                        <td><?= status_badge('request', (string) $row['status']) ?></td>
                        <td class="text-right"><a class="btn btn-small<?= $actionable ? ' btn-primary' : '' ?>" href="<?= e(url('/admin/verification-requests/' . $row['id'])) ?>"><?= $actionable ? 'Review' : 'View' ?></a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <?php
    $perPage = $per_page;
    $path = '/admin/verification-requests';
    $query = ['status' => $status];
    require __DIR__ . '/../../partials/pagination.php';
    ?>
</section>
